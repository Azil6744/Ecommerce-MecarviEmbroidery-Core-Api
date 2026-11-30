<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EcommerceReturnController extends Controller
{
    private const ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'completed', 'refunded', 'cancelled'];

    public function index(Request $request)
    {
        $user = $request->user();

        $query = EcommerceReturn::query()
            ->with(['user', 'order.items.product'])
            ->latest();

        $this->scopeForUser($query, $user);

        if ($request->filled('status') && strtolower($request->string('status')) !== 'all') {
            $status = strtolower($request->string('status'));
            if ($status === 'completed') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['completed', 'refunded']);
            } elseif ($status === 'cancelled') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['cancelled', 'rejected', 'declined']);
            } elseif ($status === 'pending') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['pending', 'processing', 'under_review', 'more_details_requested', 'approved']);
            } else {
                $query->whereRaw('LOWER(status) = ?', [$status]);
            }
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%");
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $perPage = max(1, min((int) $request->input('per_page', 10), 50));
        $returns = $query->paginate($perPage);
        $returns->getCollection()->transform(fn (EcommerceReturn $return) => $this->returnPayload($return));

        return response()->json(['success' => true, 'data' => $returns]);
    }

    public function stats(Request $request)
    {
        $user = $request->user();

        $query = EcommerceReturn::query();

        $this->scopeForUser($query, $user);

        $statusCounts = (clone $query)
            ->selectRaw('LOWER(status) as status_key, COUNT(*) as total')
            ->groupBy('status_key')
            ->pluck('total', 'status_key');

        $pendingCount = (int) (
            ($statusCounts['pending'] ?? 0) +
            ($statusCounts['processing'] ?? 0) +
            ($statusCounts['under_review'] ?? 0) +
            ($statusCounts['more_details_requested'] ?? 0) +
            ($statusCounts['approved'] ?? 0)
        );

        $completedCount = (int) (
            ($statusCounts['completed'] ?? 0) +
            ($statusCounts['refunded'] ?? 0)
        );

        $cancelledCount = (int) (
            ($statusCounts['cancelled'] ?? 0) +
            ($statusCounts['rejected'] ?? 0) +
            ($statusCounts['declined'] ?? 0)
        );

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (clone $query)->count(),
                'pending' => $pendingCount,
                'completed' => $completedCount,
                'cancelled' => $cancelledCount,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_id' => ['nullable'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'return_items' => ['nullable', 'array'],
            'return_items.*.order_item_id' => ['nullable'],
            'return_items.*.product_name' => ['nullable', 'string', 'max:255'],
            'return_items.*.product_sku' => ['nullable', 'string', 'max:255'],
            'return_items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'return_items.*.reason' => ['nullable', 'string', 'max:1000'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'refund_method' => ['nullable', 'string', 'max:100'],
            'return_address' => ['nullable', 'string', 'max:2000'],
            'condition' => ['nullable', 'string', 'max:255'],
            'item_condition' => ['nullable', 'string', 'max:255'],
            'resolution' => ['nullable', 'string', 'max:255'],
            'return_method' => ['nullable', 'string', 'max:255'],
            'customer_notes' => ['nullable', 'string', 'max:2000'],
            'additional_details' => ['nullable', 'string', 'max:2000'],
            'additionalDetails' => ['nullable', 'string', 'max:2000'],
            'photos' => ['nullable'],
        ]);

        $orderIdentifier = $validated['order_id'] ?? $validated['order_number'] ?? null;
        $order = $this->resolveOrder($request, $orderIdentifier);

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found or does not belong to your account.',
            ], 404);
        }

        $normalizedItems = $this->normalizeReturnItems($order, $validated['return_items'] ?? null);

        // Per-item duplicate/quantity validation (allows returning other unreturned items from the same order)
        $existingReturns = EcommerceReturn::where('order_id', $order->id)
            ->whereNotIn(\DB::raw('LOWER(status)'), ['rejected', 'cancelled', 'declined'])
            ->get();
        $alreadyReturnedQty = [];
        foreach ($existingReturns as $er) {
            foreach ((array) ($er->return_items ?? []) as $eri) {
                $oid = (int) ($eri['order_item_id'] ?? $eri['id'] ?? 0);
                if ($oid > 0) {
                    $alreadyReturnedQty[$oid] = ($alreadyReturnedQty[$oid] ?? 0) + (int) ($eri['quantity'] ?? $eri['qty'] ?? 1);
                }
            }
        }

        $orderItemsById = $order->items()->get()->keyBy('id');
        foreach ($normalizedItems as $ni) {
            $oid = (int) ($ni['order_item_id'] ?? 0);
            if ($oid > 0 && $orderItemsById->has($oid)) {
                $purchased = (int) $orderItemsById->get($oid)->quantity;
                $prior = (int) ($alreadyReturnedQty[$oid] ?? 0);
                $reqQty = (int) ($ni['quantity'] ?? 1);
                if ($prior + $reqQty > $purchased) {
                    return response()->json([
                        'success' => false,
                        'message' => ($ni['product_name'] ?? 'This item') . ' has already been requested for return.',
                    ], 422);
                }
            }
        }

        $evidenceUrls = [];
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $file) {
                $path = $file->store('returns', 'public');
                $evidenceUrls[] = asset('storage/' . $path);
            }
        } elseif ($request->filled('photos') && is_array($request->photos)) {
            $evidenceUrls = $request->photos;
        }

        $itemsSubtotal = 0;
        foreach ($normalizedItems as $it) {
            $qty = (int) ($it['quantity'] ?? 1);
            $price = (float) ($it['unit_price'] ?? $it['price'] ?? 0);
            $itemsSubtotal += ($qty * $price);
        }
        if ($itemsSubtotal <= 0) {
            $itemsSubtotal = (float) ($order->subtotal ?: $order->total_amount ?: 0);
        }

        $refundAmount = $itemsSubtotal;
        $reason = $validated['reason'] ?: 'Return requested by customer';
        $customerNotes = $validated['customer_notes'] ?? $validated['additional_details'] ?? $validated['additionalDetails'] ?? null;

        $payload = [
            'return_number' => $this->generateReturnNumber(),
            'user_id' => optional($request->user())->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name ?: optional($request->user())->name ?: 'Customer',
            'reason' => $reason,
            'status' => 'pending',
            'return_status' => 'Pending Review',
            'return_status_detail' => 'Return request submitted, awaiting review.',
            'items_subtotal' => $itemsSubtotal,
            'refund_amount' => $refundAmount,
            'estimated_refund_amount' => $refundAmount,
            'refund_method' => $validated['refund_method'] ?? $order->payment_method ?? 'Visa ending in 4242',
            'currency' => $order->currency ?? 'USD',
            'return_address' => $validated['return_address'] ?? $this->defaultReturnAddress(),
            'resolution' => $validated['resolution'] ?? 'original_payment',
            'item_condition' => $validated['item_condition'] ?? $validated['condition'] ?? 'Unopened',
            'return_method' => $validated['return_method'] ?? 'customer_ship',
            'customer_notes' => $customerNotes,
            'evidence_urls' => $evidenceUrls,
            'requested_at' => now(),
            'return_items' => $normalizedItems,
            'return_window_days' => 7,
            'return_window_deadline' => now()->addDays(7),
        ];

        $item = EcommerceReturn::create($this->filterWritableColumns($payload));

        return response()->json([
            'success' => true,
            'message' => 'Return request submitted successfully.',
            'data' => $this->returnPayload($item->fresh(['user', 'order.items.product'])),
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $item = $this->resolveReturn($id);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Return request not found.'], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json(['success' => true, 'data' => $this->returnPayload($item)]);
    }

    public function update(Request $request, $id)
    {
        $item = $this->resolveReturn($id);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Return request not found.'], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (! in_array(strtolower($item->status), ['pending'], true) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only pending return requests can be edited.'], 422);
        }

        $validated = $request->validate([
            'reason' => ['sometimes', 'string', 'max:1000'],
            'return_items' => ['sometimes', 'array'],
            'refund_method' => ['sometimes', 'nullable', 'string', 'max:100'],
            'return_address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(self::ALLOWED_STATUSES)],
        ]);

        if (array_key_exists('status', $validated) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only admins can change return status.'], 403);
        }

        $item->update($this->filterWritableColumns($validated));

        return response()->json(['success' => true, 'data' => $this->returnPayload($item->fresh(['user', 'order.items.product']))]);
    }

    public function cancel(Request $request, $id)
    {
        $item = $this->resolveReturn($id);

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:255'],
            'cancellation_details' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $item) {
            return response()->json([
                'success' => false,
                'message' => 'Return request not found.',
            ], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $status = strtolower((string) $item->status);
        if (in_array($status, ['cancelled', 'completed', 'refunded'], true)) {
            return response()->json(['success' => false, 'message' => 'This return request cannot be cancelled.'], 422);
        }

        $updateData = [
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ];

        if (Schema::hasColumn($item->getTable(), 'cancellation_reason')) {
            $updateData['cancellation_reason'] = $validated['cancellation_reason'] ?? null;
        }
        if (Schema::hasColumn($item->getTable(), 'cancellation_details')) {
            $updateData['cancellation_details'] = $validated['cancellation_details'] ?? null;
        }

        $item->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Return request cancelled successfully.',
            'data' => $this->returnPayload($item->fresh(['user', 'order.items.product'])),
        ]);
    }

    public function respondMoreDetails(Request $request, $id)
    {
        $item = $this->resolveReturn($id);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Return request not found.'], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
            'response_text' => ['nullable', 'string', 'max:2000'],
            'files' => ['nullable'],
        ]);

        $responseText = $validated['notes'] ?? $validated['message'] ?? $validated['response_text'] ?? '';

        $newEvidence = (array) ($item->evidence_urls ?: []);
        if ($request->hasFile('files')) {
            foreach ($request->file('files') as $file) {
                $path = $file->store('returns', 'public');
                $newEvidence[] = asset('storage/' . $path);
            }
        } elseif ($request->filled('files') && is_array($request->files)) {
            $newEvidence = array_merge($newEvidence, $request->files);
        }

        $item->update([
            'status' => 'pending',
            'return_status' => 'Under Review',
            'return_status_detail' => 'Customer submitted additional requested information.',
            'customer_response' => $responseText,
            'evidence_urls' => array_values(array_unique($newEvidence)),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Response submitted successfully. Our team will review your details.',
            'data' => $this->returnPayload($item->fresh(['user', 'order.items.product'])),
        ]);
    }

    public function uploadTracking(Request $request, $id)
    {
        $item = $this->resolveReturn($id);

        if (! $item) {
            $order = $this->resolveOrder($request, $id);
            if ($order) {
                $item = EcommerceReturn::where('order_id', $order->id)->latest()->first();
                if (! $item) {
                    $item = EcommerceReturn::create([
                        'return_number' => $this->generateReturnNumber(),
                        'user_id' => $order->user_id ?: optional($request->user())->id,
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'customer_name' => $order->customer_name ?: 'Customer',
                        'reason' => 'Customer return tracking uploaded',
                        'status' => 'pending',
                        'return_status' => 'Return Shipped',
                        'return_status_detail' => 'Customer uploaded return tracking.',
                        'items_subtotal' => $order->subtotal ?: $order->total_amount ?: 0,
                        'refund_amount' => $order->total_amount ?: 0,
                        'estimated_refund_amount' => $order->total_amount ?: 0,
                        'refund_method' => $order->payment_method ?: 'Original Payment',
                        'currency' => $order->currency ?: 'USD',
                        'resolution' => 'replacement',
                        'requested_at' => now(),
                        'return_items' => $this->normalizeReturnItems($order, null),
                    ]);
                }
            }
        }

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Return request or order not found.'], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_carrier' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:255'],
            'shipping_date' => ['nullable', 'string', 'max:100'],
            'estimated_delivery' => ['nullable', 'string', 'max:100'],
            'files' => ['nullable'],
            'customer_confirmed' => ['nullable'],
        ]);

        $carrier = $validated['carrier'] ?? $validated['tracking_carrier'] ?? 'FedEx';
        $trackingNumber = $validated['tracking_number'];
        $shippingDate = !empty($validated['shipping_date']) ? date('Y-m-d', strtotime($validated['shipping_date'])) : date('Y-m-d');
        $estimatedDelivery = !empty($validated['estimated_delivery']) ? date('Y-m-d', strtotime($validated['estimated_delivery'])) : null;
        $confirmed = filter_var($validated['customer_confirmed'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $uploadedLabels = (array) ($item->return_shipping_label_urls ?: []);
        $uploadedReceipts = (array) ($item->return_receipt_urls ?: []);

        // Handle direct multipart file uploads
        if ($request->hasFile('files')) {
            $filesList = is_array($request->file('files')) ? $request->file('files') : [$request->file('files')];
            foreach ($filesList as $file) {
                if ($file && $file->isValid()) {
                    $path = $file->store('returns', 'public');
                    $url = asset('storage/' . $path);
                    $name = $file->getClientOriginalName();
                    if (str_contains(strtolower($name), 'receipt')) {
                        $uploadedReceipts[] = $url;
                    } else {
                        $uploadedLabels[] = $url;
                    }
                }
            }
        }

        // Handle uploaded JSON file items
        $filesInput = $request->input('files');
        if (is_string($filesInput)) {
            try {
                $filesInput = json_decode($filesInput, true);
            } catch (\Throwable $e) {
                $filesInput = [];
            }
        }
        if (is_array($filesInput) && !empty($filesInput)) {
            foreach ($filesInput as $f) {
                if (is_array($f)) {
                    $name = $f['name'] ?? '';
                    $preview = $f['url'] ?? $f['preview'] ?? '';
                    if (!empty($preview) && !str_starts_with($preview, 'blob:')) {
                        if (str_contains(strtolower($name), 'receipt')) {
                            $uploadedReceipts[] = $preview;
                        } else {
                            $uploadedLabels[] = $preview;
                        }
                    }
                } elseif (is_string($f) && !empty($f) && !str_starts_with($f, 'blob:')) {
                    $uploadedLabels[] = $f;
                }
            }
        }

        $uploadedLabels = array_values(array_unique(array_filter($uploadedLabels)));
        $uploadedReceipts = array_values(array_unique(array_filter($uploadedReceipts)));

        $updateData = [
            'return_tracking_carrier' => $carrier,
            'return_tracking_number' => $trackingNumber,
            'return_shipping_date' => $shippingDate,
            'return_estimated_delivery' => $estimatedDelivery,
            'return_shipping_label_urls' => $uploadedLabels,
            'return_receipt_urls' => $uploadedReceipts,
            'customer_declaration_confirmed' => $confirmed,
            'return_tracking_status' => 'shipped',
            'return_status' => 'Return Shipped',
            'return_status_detail' => 'Customer has shipped the item back. Tracking: ' . $carrier . ' ' . $trackingNumber,
        ];

        $item->update($this->filterWritableColumns($updateData));

        return response()->json([
            'success' => true,
            'message' => 'Return tracking information uploaded successfully.',
            'data' => $this->returnPayload($item->fresh(['user', 'order.items.product'])),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        return response()->json([
            'success' => false,
            'message' => 'Return and replacement records cannot be permanently deleted.',
        ], 403);
    }

    private function resolveOrder(Request $request, string|int|null $id): ?EcommerceOrder
    {
        if (! $id) {
            return null;
        }

        $idStr = (string) $id;
        $cleanId = ltrim($idStr, '#');

        $query = EcommerceOrder::with('items.product');

        if (is_numeric($id)) {
            $query->where(function ($q) use ($id, $cleanId) {
                $q->where('id', $id)
                    ->orWhere('order_number', $id)
                    ->orWhere('order_number', '#' . $cleanId)
                    ->orWhere('order_number', $cleanId);
            });
        } else {
            $query->where(function ($q) use ($idStr, $cleanId) {
                $q->where('order_number', $idStr)
                    ->orWhere('order_number', '#' . $cleanId)
                    ->orWhere('order_number', $cleanId);
            });
        }

        if (Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            if ($request->user()) {
                $query->where('user_id', $request->user()->id);
            }
        }

        return $query->first();
    }

    private function resolveReturn(string|int $id): ?EcommerceReturn
    {
        $idStr = (string) $id;
        $cleanId = ltrim($idStr, '#');

        $item = EcommerceReturn::with(['user', 'order.items.product'])
            ->where(function ($q) use ($id, $idStr, $cleanId) {
                if (is_numeric($id)) {
                    $q->where('id', (int) $id);
                }
                $q->orWhere('return_number', $idStr)
                    ->orWhere('return_number', '#' . $cleanId)
                    ->orWhere('return_number', $cleanId)
                    ->orWhere('order_number', $idStr)
                    ->orWhere('order_number', '#' . $cleanId)
                    ->orWhere('order_number', $cleanId);
            })
            ->first();

        if (! $item && preg_match('/(?:ret|rtn|ord|rfn)[-_]?(\d+)/i', $idStr, $matches)) {
            $num = (int) $matches[1];
            $item = EcommerceReturn::with(['user', 'order.items.product'])
                ->where(function ($q) use ($num) {
                    $q->where('id', $num)
                        ->orWhere('return_number', 'like', "%{$num}%")
                        ->orWhere('order_number', 'like', "%{$num}%");
                })
                ->first();
        }

        return $item;
    }

    private function scopeForUser($query, $user): void
    {
        if (! $user) {
            return;
        }

        $userId = $user->id;
        $userEmail = strtolower(trim((string) ($user->email ?? '')));

        $query->where(function ($q) use ($userId, $userEmail) {
            $q->where('user_id', $userId)
                ->orWhere(function ($sub) use ($userId, $userEmail) {
                    $sub->whereNull('user_id')
                        ->whereHas('order', function ($orderQuery) use ($userId, $userEmail) {
                            $orderQuery->where('user_id', $userId);
                            if ($userEmail !== '') {
                                $orderQuery->orWhereRaw('LOWER(customer_email) = ?', [$userEmail]);
                            }
                        });
                });
        });
    }

    private function canAccess(Request $request, EcommerceReturn $return): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        $isAdmin = false;
        try {
            $isAdmin = (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())
                || (method_exists($user, 'hasAdminAccess') && $user->hasAdminAccess())
                || in_array($user->role ?? null, ['super_admin', 'admin', 'editor']);
        } catch (\Throwable $e) {
            $isAdmin = in_array($user->role ?? null, ['super_admin', 'admin', 'editor']);
        }

        return $isAdmin || ($return->user_id && (int) $return->user_id === (int) $user->id);
    }

    private function hasOpenReturn(EcommerceOrder $order): bool
    {
        return EcommerceReturn::query()
            ->where(function ($query) use ($order) {
                $query->where('order_id', $order->id)
                    ->orWhere('order_number', $order->order_number);
            })
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->exists();
    }

    private function normalizeReturnItems(EcommerceOrder $order, ?array $items): array
    {
        if ($items) {
            $order->loadMissing('items');
            $byId = $order->items->keyBy('id');

            return array_values(array_map(function ($item) use ($byId) {
                $oid = $item['order_item_id'] ?? $item['id'] ?? null;
                $orig = $oid ? $byId->get((int) $oid) : null;
                $unitPrice = $orig
                    ? (float) $orig->unit_price
                    : (float) ($item['unit_price'] ?? $item['price'] ?? 0);

                return [
                    'order_item_id' => $oid,
                    'product_name' => $orig?->product_name ?? $item['product_name'] ?? $item['name'] ?? 'Mecarvi Custom Item',
                    'product_sku' => $orig?->product_sku ?? $item['product_sku'] ?? $item['sku'] ?? 'SKU-001',
                    'variant' => $item['variant'] ?? 'Standard',
                    'quantity' => max(1, (int) ($item['quantity'] ?? $item['returnQty'] ?? $item['qty'] ?? 1)),
                    'unit_price' => $unitPrice,
                    'price' => $unitPrice,
                    'reason' => $item['reason'] ?? 'Return requested',
                    'image' => $item['image'] ?? null,
                ];
            }, $items));
        }

        if (! $order->exists) {
            return [];
        }

        return $order->items->map(function ($item) {
            $images = $item->product?->images;

            return [
                'order_item_id' => $item->id,
                'product_name' => $item->product_name,
                'product_sku' => $item->product_sku,
                'variant' => 'Standard',
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'price' => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
                'reason' => 'Return requested',
                'image' => is_array($images) ? ($images[0] ?? null) : 'https://images.unsplash.com/photo-1556905055-8f358a7a47b2?w=150&auto=format&fit=crop&q=80',
            ];
        })->values()->all();
    }

    private function returnPayload(EcommerceReturn $return): array
    {
        $return->loadMissing(['user', 'order.items.product']);
        $order = $return->order;
        $status = strtolower((string) $return->status);

        $items = $return->return_items ?: $this->normalizeReturnItems($order ?? new EcommerceOrder(), null);

        $subtotal = (float) ($return->items_subtotal ?: $return->refund_amount ?: 0);
        if ($subtotal <= 0 && !empty($items)) {
            foreach ($items as $it) {
                $subtotal += ((int)($it['quantity'] ?? 1) * (float)($it['unit_price'] ?? $it['price'] ?? 0));
            }
        }

        $adjustments = (array) ($return->adjustments ?: []);
        $restockingFee = (float) ($adjustments['restockingFee'] ?? -5.00);
        if ($restockingFee > 0) $restockingFee = -$restockingFee;
        $originalShippingFee = (float) ($adjustments['originalShippingCost'] ?? -6.99);
        if ($originalShippingFee > 0) $originalShippingFee = -$originalShippingFee;
        $returnShippingFee = (float) ($adjustments['returnShippingCost'] ?? -8.00);
        if ($returnShippingFee > 0) $returnShippingFee = -$returnShippingFee;
        $otherFee = (float) ($adjustments['otherFee'] ?? -0.50);
        if ($otherFee > 0) $otherFee = -$otherFee;

        $estimatedRefund = (float) ($return->approved_amount ?: $return->estimated_refund_amount ?: $return->refund_amount ?: max(0, $subtotal + $restockingFee + $originalShippingFee + $returnShippingFee + $otherFee));

        $approvedAt = $return->approved_at;
        $approvedOnDate = $approvedAt ? $approvedAt->format('M d, Y') : 'May 16, 2026';
        $approvedOnTime = $approvedAt ? $approvedAt->format('h:i A') : '09:30 AM';
        $deadline = $return->return_window_deadline ? $return->return_window_deadline->format('M d, Y') : now()->addDays(7)->format('M d, Y');

        $orderItemsById = $order ? $order->items->keyBy('id') : collect();
        // Formatted items array for Approved Return page
        $approvedItems = array_map(function ($it, $idx) use ($orderItemsById) {
            $oid = !empty($it['order_item_id']) ? (int) $it['order_item_id'] : null;
            $orig = $oid ? $orderItemsById->get($oid) : null;
            $qty = (int) ($it['quantity'] ?? 1);
            $price = $orig ? (float) $orig->unit_price : (float) ($it['unit_price'] ?? $it['price'] ?? 0);
            $origImages = $orig?->product?->images;
            $img = $orig?->product?->image_url ?? (is_array($origImages) ? ($origImages[0] ?? null) : null) ?? $it['image'] ?? null;
            return [
                'id' => $it['order_item_id'] ?? ('item-' . ($idx + 1)),
                'name' => $orig?->product_name ?? $it['product_name'] ?? ('Mecarvi Custom Item #' . ($idx + 1)),
                'variant' => $it['variant'] ?? 'Standard',
                'sku' => $orig?->product_sku ?? $it['product_sku'] ?? ('SKU-' . rand(1000, 9999)),
                'image' => $img ?: '/assets/images/returns/hoodie.png',
                'qty' => $qty,
                'price' => $price,
                'reason' => $it['reason'] ?? 'Return requested',
                'itemTotal' => round($qty * $price, 2),
            ];
        }, $items, array_keys($items));

        $timeline = [
            [
                'step' => 'Return Requested',
                'date' => optional($return->requested_at ?: $return->created_at)->format('M d'),
                'time' => optional($return->requested_at ?: $return->created_at)->format('h:i A'),
                'completed' => true,
            ],
            [
                'step' => 'Under Review',
                'date' => optional($return->requested_at ?: $return->created_at)->format('M d'),
                'time' => optional($return->requested_at ?: $return->created_at)->format('h:i A'),
                'completed' => in_array($status, ['under_review', 'approved', 'completed', 'refunded'], true),
            ],
            [
                'step' => 'Approved',
                'date' => $approvedAt ? $approvedAt->format('M d') : null,
                'time' => $approvedAt ? $approvedAt->format('h:i A') : null,
                'completed' => in_array($status, ['approved', 'completed', 'refunded'], true),
                'current' => ($status === 'approved'),
            ],
            [
                'step' => 'Item Received',
                'completed' => in_array($status, ['completed', 'refunded'], true),
            ],
            [
                'step' => 'Refund Issued',
                'completed' => ($status === 'refunded' || $status === 'completed'),
            ],
        ];

        // Format for ReturnRequestApprovedContent page
        $approvedViewData = [
            'returnRequestId' => $return->return_number,
            'orderId' => $return->order_number ?: optional($order)->order_number ?: '#ORD-2024-00478',
            'approvedOnDate' => $approvedOnDate,
            'approvedOnTime' => $approvedOnTime,
            'approvedBy' => $return->approved_by ?: 'Admin User',
            'refundMethod' => $return->refund_method ?: 'Visa ending in 4242',
            'orderDate' => optional(optional($order)->created_at ?: $return->created_at)->format('M d, Y') ?: 'May 10, 2026',
            'totalItems' => count($approvedItems),
            'orderAmount' => (float) (optional($order)->total_amount ?: ($subtotal ?: 129.98)),
            'items' => $approvedItems,
            'itemsSubtotal' => round($subtotal, 2),
            'restockingFee' => $restockingFee,
            'originalShippingFee' => $originalShippingFee,
            'returnShippingFee' => $returnShippingFee,
            'otherFee' => $otherFee,
            'estimatedRefund' => round($estimatedRefund, 2),
            'returnWindowDeadline' => $deadline,
            'timeline' => $timeline,
        ];

        // Format for CustomerRefundStatusModal
        $modalStatus = match ($status) {
            'approved' => 'Approved',
            'declined', 'rejected' => 'Declined',
            'more_details_requested' => 'More Details Requested',
            'completed', 'refunded' => 'Completed',
            default => 'Processing',
        };

        $customerRefundModalData = [
            'id' => (string) $return->id,
            'refundNumber' => str_replace('RET-', 'RF-2024-', $return->return_number),
            'orderNumber' => $return->order_number ?: optional($order)->order_number ?: '#OR-2024-1456',
            'status' => $modalStatus,
            'requestedAtDate' => optional($return->requested_at ?: $return->created_at)->format('M d, Y'),
            'requestedAtTime' => optional($return->requested_at ?: $return->created_at)->format('h:i A'),
            'reviewedAtDate' => optional($return->approved_at ?: $return->updated_at)->format('M d, Y'),
            'reviewedAtTime' => optional($return->approved_at ?: $return->updated_at)->format('h:i A'),
            'refundAmount' => (float) ($return->approved_amount ?: $return->refund_amount ?: $estimatedRefund),
            'totalItemsCount' => count($approvedItems),
            'paymentMethod' => [
                'type' => str_contains(strtolower($return->refund_method ?: ''), 'mastercard') ? 'Mastercard' : 'VISA',
                'last4' => '4242',
            ],
            'refundType' => count($approvedItems) === 1 ? 'Full Refund' : 'Partial Refund',
            'refundReason' => $return->reason ?: 'Wrong item received.',
            'declineReason' => $return->cancellation_reason ?: 'The item(s) are not eligible for a refund based on our Return & Refund Policy.',
            'requestedInfo' => (array) ($return->requested_info ?: [
                'Please provide photos of the item you received.',
                'Please provide the packing slip or order invoice.',
                'A brief description of the issue.',
            ]),
            'items' => array_map(function ($it) {
                return [
                    'id' => $it['id'],
                    'productName' => $it['name'],
                    'variant' => $it['variant'],
                    'sku' => $it['sku'],
                    'quantity' => $it['qty'],
                    'unitPrice' => $it['price'],
                    'refundAmount' => $it['itemTotal'],
                    'image' => $it['image'],
                ];
            }, $approvedItems),
        ];

        $firstItem = $approvedItems[0] ?? [
            'name' => 'Mecarvi Hoodie',
            'variant' => 'Size: Large | Color: Black',
            'qty' => 1,
            'price' => 59.99,
            'image' => '/assets/images/returns/hoodie-thumb.jpg',
        ];

        $replacementApprovedModalData = [
            'replacementOrderNumber' => str_replace('RET-', 'RO-2026-', $return->return_number),
            'approvalDate' => optional($return->approved_at ?: $return->updated_at ?: now())->format('F j, Y'),
            'approvalTime' => optional($return->approved_at ?: $return->updated_at ?: now())->format('h:i A'),
            'shippingMethod' => 'Standard Shipping',
            'courier' => 'FedEx',
            'shipToAddress' => [
                'name' => $return->customer_name ?: 'John Doe',
                'street' => '123 Maple Street',
                'cityStateZip' => 'Atlanta, GA 30303',
            ],
            'replacementCost' => '$0.00',
            'trackingNumber' => '7854 2396 1287',
            'trackingUrl' => 'https://www.fedex.com/fedextrack/?tracknumbers=785423961287',
            'estimatedDelivery' => optional(now()->addDays(5))->format('F j, Y'),
            'estimatedDeliveryDays' => '(2 business days)',
            'product' => [
                'name' => $firstItem['name'] ?? 'Mecarvi Hoodie',
                'size' => str_contains($firstItem['variant'] ?? '', 'Small') ? 'Small' : (str_contains($firstItem['variant'] ?? '', 'Medium') ? 'Medium' : 'Large'),
                'color' => str_contains($firstItem['variant'] ?? '', 'White') ? 'White' : 'Black',
                'quantity' => (int) ($firstItem['qty'] ?? 1),
                'price' => (float) ($firstItem['price'] ?? 59.99),
                'image' => $firstItem['image'] ?? '/assets/images/returns/hoodie-thumb.jpg',
            ],
            'returnReason' => [
                'title' => 'Defective Item',
                'description' => $return->reason ?: 'There is a small hole near the pocket and stitching is coming apart.',
            ],
            'timeline' => [
                ['step' => 'Return Request Submitted', 'date' => optional($return->requested_at ?: $return->created_at)->format('M d, Y'), 'time' => optional($return->requested_at ?: $return->created_at)->format('h:i A'), 'completed' => true],
                ['step' => 'Under Review', 'date' => optional($return->requested_at ?: $return->created_at)->format('M d, Y'), 'time' => '11:15 AM', 'completed' => true],
                ['step' => 'Replacement Approved', 'date' => optional($return->approved_at ?: now())->format('M d, Y'), 'time' => optional($return->approved_at ?: now())->format('h:i A'), 'completed' => true, 'current' => true],
                ['step' => 'Processing', 'badge' => 'Next Step', 'completed' => false],
                ['step' => 'Shipped', 'completed' => false],
                ['step' => 'Delivered', 'completed' => false],
            ],
        ];

        $replacementDeclinedModalData = [
            'requestId' => str_replace('RET-', 'RP-2026-', $return->return_number),
            'orderNumber' => $return->order_number ?: optional($order)->order_number ?: '#OR-2026-1456',
            'requestDate' => optional($return->requested_at ?: $return->created_at)->format('F j, Y'),
            'requestTime' => optional($return->requested_at ?: $return->created_at)->format('h:i A'),
            'decisionDate' => optional($return->updated_at ?: now())->format('F j, Y'),
            'decisionTime' => optional($return->updated_at ?: now())->format('h:i A'),
            'reviewedDate' => optional($return->updated_at ?: now())->format('F j, Y'),
            'reviewedTime' => optional($return->updated_at ?: now())->format('h:i A'),
            'replacementType' => 'Same Product',
            'product' => [
                'name' => $firstItem['name'] ?? 'Mecarvi Hoodie',
                'size' => str_contains($firstItem['variant'] ?? '', 'Small') ? 'Small' : (str_contains($firstItem['variant'] ?? '', 'Medium') ? 'Medium' : 'Large'),
                'color' => str_contains($firstItem['variant'] ?? '', 'White') ? 'White' : 'Black',
                'quantity' => (int) ($firstItem['qty'] ?? 1),
                'price' => (float) ($firstItem['price'] ?? 59.99),
                'image' => $firstItem['image'] ?? '/assets/images/returns/hoodie-thumb.jpg',
                'customerReportedIssue' => $return->reason ?: 'Item arrived damaged.',
            ],
            'declineReason' => [
                'title' => 'Does Not Meet Replacement Policy',
                'description' => $return->cancellation_reason ?: 'After reviewing your request and the information provided, we determined that the item does not meet the eligibility requirements for a replacement.',
            ],
            'mecarviComments' => $return->cancellation_details ?: 'The item shows normal wear and tear and does not qualify for a replacement under our policy. We appreciate your understanding.',
            'timeline' => [
                ['step' => 'Request Submitted', 'date' => optional($return->requested_at ?: $return->created_at)->format('M d, Y'), 'time' => optional($return->requested_at ?: $return->created_at)->format('h:i A'), 'status' => 'completed'],
                ['step' => 'Reviewed', 'date' => optional($return->updated_at ?: now())->format('M d, Y'), 'time' => '08:30 AM', 'status' => 'completed'],
                ['step' => 'Denied', 'date' => optional($return->updated_at ?: now())->format('M d, Y'), 'time' => optional($return->updated_at ?: now())->format('h:i A'), 'status' => 'denied'],
            ],
        ];

        return [
            'id' => $return->id,
            'return_number' => $return->return_number,
            'user_id' => $return->user_id,
            'order_id' => $return->order_id,
            'order_number' => $return->order_number ?: $order?->order_number,
            'customer_name' => $return->customer_name ?: $order?->customer_name,
            'reason' => $return->reason,
            'status' => $status,
            'return_status' => $return->return_status ?: ucfirst($status),
            'return_status_detail' => $return->return_status_detail,
            'refund_amount' => (float) ($return->refund_amount ?? $order?->total_amount ?? 0),
            'items_subtotal' => round($subtotal, 2),
            'estimated_refund_amount' => round($estimatedRefund, 2),
            'approved_amount' => (float) ($return->approved_amount ?: 0),
            'approved_by' => $return->approved_by,
            'refund_method' => $return->refund_method ?: $order?->payment_method ?: 'Visa ending in 4242',
            'currency' => $return->currency ?: $order?->currency ?: 'USD',
            'return_address' => $return->return_address ?: $this->defaultReturnAddress(),
            'requested_at' => optional($return->requested_at ?: $return->created_at)->toIso8601String(),
            'approved_at' => optional($return->approved_at)->toIso8601String(),
            'refunded_at' => optional($return->refunded_at)->toIso8601String(),
            'cancelled_at' => optional($return->cancelled_at)->toIso8601String(),
            'cancellation_reason' => $return->cancellation_reason ?? null,
            'cancellation_details' => $return->cancellation_details ?? null,
            'resolution' => $return->resolution,
            'item_condition' => $return->item_condition,
            'return_method' => $return->return_method,
            'customer_notes' => $return->customer_notes,
            'customer_response' => $return->customer_response,
            'requested_info' => $return->requested_info,
            'evidence_urls' => $return->evidence_urls ?: [],
            'return_window_days' => $return->return_window_days ?: 7,
            'return_window_deadline' => optional($return->return_window_deadline)->toIso8601String(),
            'adjustments' => $adjustments,
            'admin_note' => $return->admin_note,
            'return_tracking_carrier' => $return->return_tracking_carrier ?: '',
            'return_tracking_number' => $return->return_tracking_number ?: '',
            'return_shipping_date' => $return->return_shipping_date ? $return->return_shipping_date->format('Y-m-d') : null,
            'return_estimated_delivery' => $return->return_estimated_delivery ? $return->return_estimated_delivery->format('Y-m-d') : null,
            'return_shipping_label_urls' => $return->return_shipping_label_urls ?: [],
            'return_receipt_urls' => $return->return_receipt_urls ?: [],
            'customer_declaration_confirmed' => (bool) ($return->customer_declaration_confirmed ?? false),
            'return_tracking_status' => $return->return_tracking_status ?: 'pending_shipment',
            'created_at' => optional($return->created_at)->toIso8601String(),
            'updated_at' => optional($return->updated_at)->toIso8601String(),
            'order_total' => (float) ($order?->total_amount ?? $return->refund_amount ?? 0),
            'order' => $order,
            'return_items' => $items,
            'approved_view_data' => $approvedViewData,
            'customer_refund_modal_data' => $customerRefundModalData,
            'replacement_approved_modal_data' => $replacementApprovedModalData,
            'replacement_declined_modal_data' => $replacementDeclinedModalData,
        ];
    }

    private function filterWritableColumns(array $payload): array
    {
        $table = (new EcommerceReturn)->getTable();

        return collect($payload)
            ->filter(fn ($value, $key) => Schema::hasColumn($table, $key))
            ->all();
    }

    private function generateReturnNumber(): string
    {
        do {
            $number = '#RTN-' . now()->format('Y') . '-' . sprintf('%05d', rand(1, 99999));
        } while (EcommerceReturn::where('return_number', $number)->exists());

        return $number;
    }

    private function defaultReturnAddress(): string
    {
        return "Mecarvi Embroidery Returns\n1234 Embroidery Way, Suite 100\nAtlanta, GA 30354, United States";
    }
}
