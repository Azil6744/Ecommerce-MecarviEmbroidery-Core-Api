<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\EcommerceAddress;
use App\Models\EcommerceCart;
use App\Models\EcommerceOrder;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EcommerceOrderController extends Controller
{
    private const CANCELABLE_STATUSES = ['pending', 'payment_pending', 'confirmed', 'processing'];

    public function index(Request $request)
    {
        $user = $request->user();

        $query = EcommerceOrder::with('items.product');

        if (! ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            $userEmail = strtolower(trim((string) ($user->email ?? '')));
            $userId = $user?->id;

            // Include orders linked by user_id OR guest orders placed with the same email
            $query->where(function ($q) use ($userId, $userEmail) {
                $q->where('user_id', $userId);
                if ($userEmail !== '') {
                    $q->orWhere(function ($sub) use ($userEmail) {
                        $sub->whereNull('user_id')
                            ->whereRaw('LOWER(customer_email) = ?', [$userEmail]);
                    });
                }
            });

            // Also opportunistically link any found guest orders to this user now
            if ($userId && $userEmail !== '') {
                EcommerceOrder::whereNull('user_id')
                    ->whereRaw('LOWER(customer_email) = ?', [$userEmail])
                    ->update(['user_id' => $userId]);
            }
        }

        if ($request->filled('status')) {
            $status = strtolower(trim((string) $request->status));
            if ($status === 'processing') {
                $query->whereIn('status', ['processing', 'confirmed', 'in_production', 'proof_ready', 'proof_revision', 'approved', 'pending', 'payment_pending']);
            } elseif ($status === 'completed') {
                $query->whereIn('status', ['completed', 'delivered', 'shipped']);
            } elseif ($status === 'refunded') {
                $query->where('status', 'refunded');
            } elseif ($status === 'cancelled') {
                $query->where('status', 'cancelled');
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('tracking_number', 'like', "%{$search}%")
                    ->orWhereHas('items', function ($itemQuery) use ($search) {
                        $itemQuery->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_sku', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $perPage = min((int) $request->get('per_page', 10), 50);
        $orders = $query->latest()->paginate($perPage);
        $orders->getCollection()->transform(fn (EcommerceOrder $order) => $this->orderPayload($order));

        return response()->json(['success' => true, 'data' => $orders]);
    }

    public function stats(Request $request)
    {
        $user = $request->user();
        $query = EcommerceOrder::query();

        if (! ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            $userEmail = strtolower(trim((string) ($user->email ?? '')));
            $userId = $user?->id;

            $query->where(function ($q) use ($userId, $userEmail) {
                $q->where('user_id', $userId);
                if ($userEmail !== '') {
                    $q->orWhere(function ($sub) use ($userEmail) {
                        $sub->whereNull('user_id')
                            ->whereRaw('LOWER(customer_email) = ?', [$userEmail]);
                    });
                }
            });
        }

        $statusCounts = (clone $query)
            ->selectRaw('LOWER(status) as status_key, COUNT(*) as total')
            ->groupBy('status_key')
            ->pluck('total', 'status_key');

        $processingCount = 0;
        foreach (['processing', 'confirmed', 'in_production', 'proof_ready', 'proof_revision', 'approved', 'pending', 'payment_pending'] as $st) {
            $processingCount += (int) ($statusCounts[$st] ?? 0);
        }

        $completedCount = 0;
        foreach (['completed', 'delivered', 'shipped'] as $st) {
            $completedCount += (int) ($statusCounts[$st] ?? 0);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (clone $query)->count(),
                'pending' => (int) ($statusCounts['pending'] ?? 0),
                'processing' => $processingCount,
                'completed' => $completedCount,
                'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
                'refunded' => (int) ($statusCounts['refunded'] ?? 0),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->all();
        if(Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            $data['user_id'] = $request->user()->id;
        }
        $item = EcommerceOrder::create($data);
        return response()->json(['success' => true, 'data' => $item]);
    }

    public function show(Request $request, $id)
    {
        $query = EcommerceOrder::with(['items.product', 'proofs', 'verifications', 'statusEvents']);
        
        $raw = trim((string) $id);
        $clean = ltrim($raw, '#');

        if (is_numeric($clean)) {
            $query->where(function ($q) use ($clean, $raw) {
                $q->where('id', (int) $clean)
                  ->orWhere('order_number', $raw)
                  ->orWhere('order_number', $clean)
                  ->orWhere('order_number', '#' . $clean);
            });
        } else {
            $query->where(function ($q) use ($clean, $raw) {
                $q->where('order_number', $raw)
                  ->orWhere('order_number', $clean)
                  ->orWhere('order_number', '#' . $clean)
                  ->orWhereRaw('LOWER(order_number) = ?', [strtolower($clean)])
                  ->orWhereRaw('LOWER(order_number) = ?', [strtolower($raw)]);
            });
        }

        $user = $request->user();
        if (! ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            if ($user) {
                $userEmail = strtolower(trim((string) ($user->email ?? '')));
                $query->where(function ($q) use ($user, $userEmail) {
                    $q->where('user_id', $user->id);
                    if ($userEmail !== '') {
                        $q->orWhereRaw('LOWER(customer_email) = ?', [$userEmail]);
                    }
                });
            }
            // Guest (unauthenticated): no user_id filter — order_number in URL is the access control
        }
        
        $item = $query->firstOrFail();

        return response()->json(['success' => true, 'data' => $this->orderPayload($item)]);
    }

    public function track(Request $request)
    {
        $validated = $request->validate([
            'order_number' => ['nullable', 'string', 'max:255', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:order_number'],
        ]);

        $query = EcommerceOrder::with(['items.product', 'proofs', 'verifications', 'statusEvents', 'returns']);

        if (! empty($validated['order_number'])) {
            $raw = trim($validated['order_number']);
            $orderNumber = ltrim($raw, '#');
            $query->where(function ($q) use ($raw, $orderNumber) {
                $q->where('order_number', $raw)
                  ->orWhere('order_number', $orderNumber)
                  ->orWhere('order_number', '#' . $orderNumber)
                  ->orWhereRaw('LOWER(order_number) = ?', [strtolower($orderNumber)])
                  ->orWhereRaw('LOWER(order_number) = ?', ['#' . strtolower($orderNumber)]);
                if (is_numeric($orderNumber)) {
                    $q->orWhere('id', (int) $orderNumber);
                }
            });
        }

        if (! empty($validated['email'])) {
            $email = strtolower(trim($validated['email']));
            $query->whereRaw('LOWER(customer_email) = ?', [$email]);
        }

        $order = $query->latest()->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'No order found matching the provided order number or email.',
            ], 404);
        }

        return response()->json(['success' => true, 'data' => $this->orderPayload($order)]);
    }

    public function update(Request $request, $id)
    {
        $item = $this->resolveOrderForUser($request, $id);
        $allowed = $request->only(['notes', 'shipping_address', 'billing_address']);
        if (! empty($allowed)) {
            $item->update($allowed);
        }
        return response()->json([
            'success' => true,
            'data' => $this->orderPayload($item->fresh(['items.product', 'proofs', 'verifications', 'statusEvents'])),
        ]);
    }

    public function updateNotes(Request $request, $id)
    {
        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        $order = $this->resolveOrderForUser($request, $id);
        $order->forceFill(['notes' => trim($validated['notes'])])->save();

        return response()->json([
            'success' => true,
            'message' => 'Order notes updated successfully.',
            'data' => $this->orderPayload($order->fresh(['items.product', 'proofs', 'verifications', 'statusEvents'])),
        ]);
    }

    public function updateAddress(Request $request, $id)
    {
        $validated = $request->validate([
            'type' => ['required', 'in:shipping,billing'],
            'name' => ['required', 'string', 'max:255'],
            'street' => ['required', 'string', 'max:255'],
            'city_state_zip' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'zip' => ['nullable', 'string', 'max:40'],
            'country' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:60'],
        ]);

        $order = $this->resolveOrderForUser($request, $id);
        $nameParts = preg_split('/\s+/', trim($validated['name']), 2);

        $cityStateZip = trim((string) ($validated['city_state_zip'] ?? ''));
        $city = $validated['city'] ?? '';
        $state = $validated['state'] ?? '';
        $zip = $validated['zip'] ?? '';

        if ($cityStateZip !== '' && ($city === '' && $state === '' && $zip === '')) {
            if (preg_match('/^([^,]+),\s*([A-Za-z]{2,})\s+(.+)$/', $cityStateZip, $m)) {
                $city = trim($m[1]);
                $state = trim($m[2]);
                $zip = trim($m[3]);
            } else {
                $city = $cityStateZip;
            }
        }

        $addressPayload = [
            'name' => trim($validated['name']),
            'first_name' => $nameParts[0] ?? trim($validated['name']),
            'last_name' => $nameParts[1] ?? '',
            'street' => trim($validated['street']),
            'address' => trim($validated['street']),
            'address_line_1' => trim($validated['street']),
            'city_state_zip' => $cityStateZip !== '' ? $cityStateZip : trim("{$city}, {$state} {$zip}"),
            'city' => $city,
            'state' => $state,
            'zip' => $zip,
            'zip_code' => $zip,
            'country' => trim($validated['country']),
            'phone' => trim((string) ($validated['phone'] ?? '')),
        ];

        $column = $validated['type'] === 'billing' ? 'billing_address' : 'shipping_address';
        $order->forceFill([$column => $addressPayload])->save();

        return response()->json([
            'success' => true,
            'message' => ucfirst($validated['type']) . ' address updated successfully.',
            'data' => $this->orderPayload($order->fresh(['items.product', 'proofs', 'verifications', 'statusEvents'])),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $item = EcommerceOrder::findOrFail($id);
        $item->delete();
        return response()->json(['success' => true, 'message' => 'Deleted successfully']);
    }

    public function cancel(Request $request, $id)
    {
        $order = $this->resolveOrderForUser($request, $id);

        if (! in_array(strtolower($order->status), self::CANCELABLE_STATUSES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'This order can no longer be cancelled from the customer panel.',
            ], 422);
        }

        $reason = $request->input('reason') ?: 'Changed my mind';
        $details = $request->input('details');

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $metadata['cancellation_reason'] = $reason;
        if ($details) {
            $metadata['cancellation_details'] = $details;
        }
        $metadata['cancelled_at'] = now()->toIso8601String();
        $metadata['refund_status'] = 'Refund Initiated';
        $metadata['refund_amount'] = (float) ($order->total_amount ?? 0);

        if (empty($metadata['stock_restored'])) {
            foreach ($order->items()->get() as $orderItem) {
                if ($orderItem->product_id) {
                    $prod = \App\Models\Product::find($orderItem->product_id);
                    if ($prod && !$prod->is_digital && strtolower((string) $prod->product_type) !== 'quotation' && $prod->stock_quantity !== null) {
                        $newStock = (int) $prod->stock_quantity + max(0, (int) $orderItem->quantity);
                        $attrs = is_array($prod->attributes) ? $prod->attributes : [];
                        if (array_key_exists('stockQuantity', $attrs)) {
                            $attrs['stockQuantity'] = (string) $newStock;
                        }
                        $prod->forceFill(['stock_quantity' => $newStock, 'attributes' => $attrs])->save();
                    }
                }
            }
            $metadata['stock_restored'] = true;
        }

        $order->update([
            'status' => 'cancelled',
            'metadata' => $metadata,
        ]);

        // Gift card / voucher share goes back to the same gift card / voucher, never to the wallet.
        \App\Services\OrderTenderRefundService::restoreAll($order, 'order cancelled by customer', $request->user()?->id, $request->user()?->name ?? 'Customer');
        $order->refresh();
        $metadata = is_array($order->metadata) ? $order->metadata : $metadata;

        // Mecarvi Cash Settings → "Automatically Restore Wallet Payments"
        if (($restored = \App\Services\MecarviCashService::restoreOrderWalletPayment($order, 'Order cancelled by customer')) > 0) {
            $metadata['refund_status'] = 'Refunded to Wallet';
            $metadata['wallet_restored_amount'] = $restored;
            $order->update(['metadata' => $metadata]);
        }

        // Reverse earned/pending points and restore redeemed points
        \App\Services\LoyaltyService::reverseOrderPoints($order, null, 'Customer cancelled order');
        \App\Services\LoyaltyService::restoreRedeemedPoints($order, 'Restored redeemed points due to order cancellation');

        // Mark associated donations and split ledger rows as refunded/cancelled
        \App\Models\Donation::where('order_id', $order->order_number)
            ->where('status', '!=', 'Refunded')
            ->update([
                'status' => 'Refunded',
                'reversed_by' => $request->user()?->name ?? 'Customer',
                'reversed_at' => now(),
                'refund_reason' => 'Order cancelled by customer: ' . $reason,
            ]);
        $order->transactions()->update(['status' => 'refunded']);

        $order->statusEvents()->create([
            'user_id' => $request->user()->id,
            'status' => 'cancelled',
            'label' => 'Order cancelled: ' . $reason,
            'note' => $details,
        ]);

        app(EmailNotificationService::class)->sendOrderEvent('order_cancelled', $order->fresh('items'));

        return response()->json([
            'success' => true,
            'message' => 'Order cancelled successfully.',
            'data' => $this->orderPayload($order->fresh(['items.product', 'proofs', 'verifications', 'statusEvents'])),
        ]);
    }

    public function invoice(Request $request, $id)
    {
        $order = $this->resolveOrderForUser($request, $id);

        return response()->json([
            'success' => true,
            'data' => [
                'invoice_number' => 'INV-' . $order->order_number,
                'issued_at' => now()->toIso8601String(),
                'seller' => [
                    'name' => config('app.name', 'Mecarvi'),
                    'email' => config('mail.from.address'),
                ],
                'order' => $this->orderPayload($order->load(['items.product', 'proofs', 'verifications', 'statusEvents'])),
            ],
        ]);
    }

    public function reorder(Request $request, $id)
    {
        $order = $this->resolveOrderForUser($request, $id);

        if ($order->items()->count() === 0) {
            return response()->json([
                'success' => false,
                'message' => 'This order has no items to reorder.',
            ], 422);
        }

        $cart = DB::transaction(function () use ($request, $order) {
            $cart = EcommerceCart::firstOrCreate(
                ['user_id' => $request->user()->id, 'status' => 'active'],
                ['total_amount' => 0]
            );

            foreach ($order->items()->with('product')->get() as $orderItem) {
                if (! $orderItem->product_id) {
                    continue;
                }

                $options = $orderItem->product_options ?? [];
                $normalizedOptions = is_array($options) ? $options : [];
                ksort($normalizedOptions);

                $cartItem = $cart->items()
                    ->where('product_id', $orderItem->product_id)
                    ->get()
                    ->first(function ($item) use ($normalizedOptions) {
                        $itemOptions = is_array($item->options) ? $item->options : [];
                        ksort($itemOptions);
                        return $itemOptions === $normalizedOptions;
                    });

                if ($cartItem) {
                    $quantity = (int) $cartItem->quantity + (int) $orderItem->quantity;
                    $cartItem->update([
                        'quantity' => $quantity,
                        'unit_price' => $orderItem->unit_price,
                        'total_price' => round((float) $orderItem->unit_price * $quantity, 2),
                    ]);
                } else {
                    $cart->items()->create([
                        'product_id' => $orderItem->product_id,
                        'quantity' => $orderItem->quantity,
                        'unit_price' => $orderItem->unit_price,
                        'total_price' => $orderItem->total_price,
                        'options' => $options,
                    ]);
                }
            }

            $cart->forceFill(['total_amount' => $cart->items()->sum('total_price')])->save();

            return $cart->load('items.product');
        });

        return response()->json([
            'success' => true,
            'message' => 'Order items were added to your cart.',
            'data' => [
                'cart' => $cart,
                'redirect_to' => '/cart',
            ],
        ]);
    }

    public function tip(Request $request, $id)
    {
        $validated = $request->validate([
            'tip_amount' => ['required', 'numeric', 'min:0.5'],
        ]);

        $order = $this->resolveOrderForUser($request, $id);
        if (! in_array(strtolower($order->status), ['completed', 'delivered'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Tips can only be added after the order is completed.',
            ], 422);
        }

        $tipAmount = round((float) $validated['tip_amount'], 2);
        $order->forceFill([
            'tip_amount' => round(((float) ($order->tip_amount ?? 0)) + $tipAmount, 2),
            'total_amount' => round(((float) $order->total_amount) + $tipAmount, 2),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Tip added successfully.',
            'data' => $this->orderPayload($order->fresh(['items.product', 'proofs', 'verifications', 'statusEvents'])),
        ]);
    }

    private function resolveOrderForUser(Request $request, $id): EcommerceOrder
    {
        $query = EcommerceOrder::with(['items.product', 'proofs', 'verifications', 'statusEvents']);

        $raw = trim((string) $id);
        $clean = ltrim($raw, '#');

        if (is_numeric($clean)) {
            $query->where(function ($q) use ($clean, $raw) {
                $q->where('id', (int) $clean)
                  ->orWhere('order_number', $raw)
                  ->orWhere('order_number', $clean)
                  ->orWhere('order_number', '#' . $clean);
            });
        } else {
            $query->where(function ($q) use ($clean, $raw) {
                $q->where('order_number', $raw)
                  ->orWhere('order_number', $clean)
                  ->orWhere('order_number', '#' . $clean)
                  ->orWhereRaw('LOWER(order_number) = ?', [strtolower($clean)])
                  ->orWhereRaw('LOWER(order_number) = ?', [strtolower($raw)]);
            });
        }

        $user = $request->user();
        if (! ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) && Schema::hasColumn((new EcommerceOrder)->getTable(), 'user_id')) {
            if ($user) {
                $userEmail = strtolower(trim((string) ($user->email ?? '')));
                $query->where(function ($q) use ($user, $userEmail) {
                    $q->where('user_id', $user->id);
                    if ($userEmail !== '') {
                        $q->orWhereRaw('LOWER(customer_email) = ?', [$userEmail]);
                    }
                });
            }
        }

        return $query->firstOrFail();
    }

    private function orderPayload(EcommerceOrder $order): array
    {
        $order->loadMissing(['items.product', 'proofs', 'verifications', 'statusEvents', 'returns', 'replacements.items']);
        $subtotal = (float) ($order->subtotal ?: $order->items->sum('total_price'));

        $returnedQtyByItem = [];
        foreach ($order->returns as $ret) {
            $st = strtolower((string) $ret->status);
            if (in_array($st, ['rejected', 'cancelled', 'declined'], true)) {
                continue;
            }
            foreach ((array) ($ret->return_items ?? []) as $ri) {
                $oid = (int) ($ri['order_item_id'] ?? $ri['id'] ?? 0);
                if ($oid > 0) {
                    $returnedQtyByItem[$oid] = ($returnedQtyByItem[$oid] ?? 0) + (int) ($ri['quantity'] ?? $ri['qty'] ?? 1);
                }
            }
        }
        foreach ($order->replacements as $rep) {
            if (in_array($rep->status, ['declined', 'withdrawn', 'expired'], true)) {
                continue;
            }
            foreach ($rep->items as $ri) {
                $oid = (int) ($ri->original_order_item_id ?? 0);
                if ($oid > 0) {
                    $returnedQtyByItem[$oid] = ($returnedQtyByItem[$oid] ?? 0) + (int) ($ri->approved_qty ?: $ri->requested_qty ?: 1);
                }
            }
        }

        $shippingAddress = $order->shipping_address;
        if (is_string($shippingAddress) && str_starts_with(trim($shippingAddress), '{')) {
            $shippingAddress = json_decode($shippingAddress, true);
        }

        $billingAddress = $order->billing_address;
        if (is_string($billingAddress) && str_starts_with(trim($billingAddress), '{')) {
            $billingAddress = json_decode($billingAddress, true);
        }
        if (! $billingAddress && $shippingAddress) {
            $billingAddress = $shippingAddress;
        }

        $items = $order->items->map(function ($item) use ($returnedQtyByItem) {
            $options = $item->product_options ?? $item->options ?? [];
            $options = is_array($options) ? $options : (is_string($options) ? (json_decode($options, true) ?: []) : []);
            
            $variantParts = [];
            if (is_array($options)) {
                $priorityKeys = ['product_color', 'color', 'Size', 'size', 'size_label', 'placement', 'embroidery_type', 'preview_side', 'Thread Type', 'Embroidery Placement'];
                foreach ($priorityKeys as $pk) {
                    if (isset($options[$pk]) && is_scalar($options[$pk]) && trim((string)$options[$pk]) !== '') {
                        $val = trim((string)$options[$pk]);
                        if (!in_array($val, $variantParts, true)) {
                            $variantParts[] = $val;
                        }
                    }
                }
                if (empty($variantParts)) {
                    foreach ($options as $k => $v) {
                        if (is_scalar($v) && !empty($v) && !in_array(strtolower((string)$k), ['logo_url', 'uploaded_logo_path', 'product_image', 'additional_details', 'logo_coords'], true)) {
                            $variantParts[] = (string) $v;
                        }
                    }
                }
            }
            $variantStr = count($variantParts) > 0 ? implode(' | ', $variantParts) : 'Standard';
            
            $prod = $item->product;
            $prodName = $item->product_name ?: optional($prod)->name ?: 'Embroidered Product';
            $lowerName = strtolower($prodName);
            
            $img = null;
            if ($prod) {
                $images = $prod->images;
                if (is_array($images) && count($images) > 0) {
                    $img = $images[0];
                } elseif (is_string($images) && !empty($images)) {
                    $img = $images;
                }
                if (!$img && !empty($prod->thumbnail)) {
                    $img = $prod->thumbnail;
                }
            }

            if (!$img && is_array($options)) {
                if (!empty($options['product_image']) && is_string($options['product_image'])) {
                    $img = $options['product_image'];
                } elseif (!empty($options['uploaded_logo_path']) && is_string($options['uploaded_logo_path'])) {
                    $img = $options['uploaded_logo_path'];
                } elseif (!empty($options['logo_url']) && is_string($options['logo_url'])) {
                    $img = $options['logo_url'];
                }
            }

            if ($img) {
                if (!str_starts_with($img, 'http://') && !str_starts_with($img, 'https://')) {
                    if (str_starts_with($img, 'storage/') || str_starts_with($img, '/storage/')) {
                        $img = asset(ltrim($img, '/'));
                    } elseif (str_starts_with($img, 'products/') || str_starts_with($img, '/products/')) {
                        $img = asset('storage/' . ltrim($img, '/'));
                    } elseif (!str_starts_with($img, '/')) {
                        $img = '/' . $img;
                    }
                }
            } else {
                if (str_contains($lowerName, 'cap') || str_contains($lowerName, 'hat')) $img = '/images/products/cap_black.jpg';
                elseif (str_contains($lowerName, 'hoodie')) $img = '/images/products/hoodie_green.jpg';
                elseif (str_contains($lowerName, 'tote') || str_contains($lowerName, 'bag')) $img = '/images/products/tote_natural.jpg';
                else $img = '/images/products/polo_navy.jpg';
            }

            $color = $options['color'] ?? $options['Color'] ?? $options['product_color'] ?? (is_array($options['product_colors'] ?? null) ? ($options['product_colors'][0] ?? 'Black') : 'Black');
            if (is_array($color)) {
                $color = reset($color) ?: 'Black';
            }

            $size = $options['size'] ?? $options['Size'] ?? $options['size_label'] ?? (str_contains($lowerName, 'cap') || str_contains($lowerName, 'tote') ? null : 'L');
            if (is_array($size)) {
                $size = reset($size) ?: 'L';
            }

            $decoration = $options['decoration'] ?? $options['Decoration'] ?? $options['embroidery_type'] ?? $options['placement'] ?? (
                str_contains($lowerName, 'cap') ? 'Front 3D Puff' :
                (str_contains($lowerName, 'hoodie') ? 'Full Front' :
                (str_contains($lowerName, 'tote') ? 'Center' : 'Left Chest'))
            );
            if (is_array($decoration)) {
                $decoration = reset($decoration) ?: 'Standard';
            }

            $returnedQty = (int) ($returnedQtyByItem[$item->id] ?? 0);

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $prodName,
                'product_sku' => $item->product_sku ?: optional($prod)->sku ?: 'EMB-PROD',
                'variant' => (string) $variantStr,
                'options' => $options,
                'color' => (string) $color,
                'size' => $size !== null ? (string) $size : null,
                'decoration' => (string) $decoration,
                'quantity' => (int) $item->quantity,
                'returned_qty' => $returnedQty,
                'already_returned' => $returnedQty >= (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
                'image' => $img,
            ];
        });

        $proofs = $order->proofs->map(function ($p, $idx) use ($order) {
            $meta = is_array($p->metadata) ? $p->metadata : [];
            $previewUrl = $p->preview_url ?: $p->file_url;
            $status = strtolower((string) ($p->status ?: 'awaiting_approval'));
            $statusLabel = match ($status) {
                'approved' => 'Approved',
                'revision_requested' => 'Revision Requested',
                'rejected' => 'Rejected',
                default => 'Awaiting Approval',
            };
            $title = $p->title ?: ($p->proof_type ?: 'Artwork Proof #' . ($idx + 1));

            return [
                'id' => $p->id,
                'title' => $title,
                'short_title' => ($idx + 1) . '. ' . $title,
                'version' => $meta['version'] ?? ('Version ' . ($p->version ?? 1)),
                'status' => $status,
                'status_label' => $statusLabel,
                'approved_on' => $p->approved_at ? $p->approved_at->format('M d, Y - h:i A') : null,
                'approved_by' => $meta['approved_by'] ?? ($p->approved_at ? ($order->customer_name ?: $order->user?->name) : null),
                'notes' => $p->rejection_reason ?: ($meta['notes'] ?? null),
                'preview_url' => $previewUrl,
                'file_url' => $p->file_url ?: $previewUrl,
                'proof_type' => $p->proof_type ?: 'Embroidery Mockup',
                'history' => $meta['history'] ?? ($p->comments ? $p->comments->map(fn($c) => [
                    'version' => $meta['version'] ?? 'v1',
                    'date' => optional($c->created_at)->format('M d, Y - h:i A'),
                    'action' => $c->comment,
                    'user' => $c->user?->name ?: ($order->customer_name ?: 'Customer'),
                ])->values()->all() : []),
            ];
        });

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'user_id' => $order->user_id,
            'customer_name' => $order->customer_name ?: ($order->user?->name ?: 'Customer'),
            'customer_email' => $order->customer_email ?: ($order->user?->email ?: ''),
            'customer_phone' => $order->customer_phone ?: ($order->user?->phone ?: ''),
            'company_name' => $order->company_name ?: '',
            'status' => strtolower($order->status),
            'payment_status' => ucfirst($order->payment_status ?: 'paid'),
            'payment_method' => $order->payment_method ?: 'Credit Card',
            'shipping_method' => $order->shipping_method ?: 'Standard Shipping',
            'currency' => $order->currency ?? 'USD',
            'subtotal' => round($subtotal, 2),
            'shipping_amount' => (float) ($order->shipping_amount ?? 0),
            'discount_amount' => (float) ($order->discount_amount ?? 0),
            'membership_discount_amount' => (float) ($order->membership_discount_amount ?? 0),
            'membership_plan_name' => $order->membership_plan_name,
            'membership_benefits_snapshot' => $order->membership_benefits_snapshot,
            'membership_benefit_usage' => $order->membership_benefit_usage,
            'tax_amount' => (float) ($order->tax_amount ?? 0),
            'tax_rate' => is_array($order->metadata) && isset($order->metadata['tax_rate'])
                ? $order->metadata['tax_rate']
                : (($subtotal - (float) ($order->discount_amount ?? 0)) > 0 && (float) ($order->tax_amount ?? 0) > 0
                    ? round(((float) $order->tax_amount / max(1, ($subtotal - (float) ($order->discount_amount ?? 0)))) * 100, 4) . '%'
                    : null),
            'tip_amount' => (float) ($order->tip_amount ?? 0),
            'donation_amount' => (float) ($order->donation_amount ?? 0),
            // Payment split: order / shipping per address / turnaround / tip / each donation
            'transactions' => $order->transactions->map(fn($t) => [
                'id' => $t->id,
                'type' => $t->type,
                'label' => $t->label,
                'amount' => (float) $t->amount,
                'refunded_amount' => (float) $t->refunded_amount,
                'status' => $t->status,
                'charity_name' => $t->charity_name,
                'shipment_group' => $t->shipment_group,
                'meta' => $t->meta,
            ])->values(),
            'total_amount' => (float) ($order->total_amount ?? round(max(0, $subtotal + ($order->shipping_amount ?? 0) - ($order->discount_amount ?? 0)), 2)),
            'loyalty_points_earned' => (int) ($order->loyalty_points_earned ?? 0),
            'return_eligible_until' => optional($order->created_at ? $order->created_at->addDays(14) : now()->addDays(14))->format('M d, Y'),
            'shipping_address' => $shippingAddress,
            'billing_address' => $billingAddress,
            'tracking_carrier' => $order->tracking_carrier,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url ?: ($order->tracking_carrier && $order->tracking_number ? match(strtolower($order->tracking_carrier)) {
                'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=' . urlencode($order->tracking_number),
                'ups' => 'https://www.ups.com/track?tracknum=' . urlencode($order->tracking_number),
                'usps' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . urlencode($order->tracking_number),
                'dhl' => 'https://www.dhl.com/en/express/tracking.html?AWB=' . urlencode($order->tracking_number),
                default => 'https://www.google.com/search?q=' . urlencode($order->tracking_carrier . ' ' . $order->tracking_number),
            } : null),
            'estimated_delivery_at' => optional($order->estimated_delivery_at)->toIso8601String(),
            'shipped_at' => optional($order->shipped_at)->toIso8601String(),
            'delivered_at' => optional($order->delivered_at)->toIso8601String(),
            'notes' => $order->notes,
            'metadata' => $order->metadata,
            'packaging_option' => is_array($order->metadata) && isset($order->metadata['packaging_option']) ? $order->metadata['packaging_option'] : 'Standard Packaging',
            'packaging_mode' => is_array($order->metadata) && isset($order->metadata['packaging_mode']) ? $order->metadata['packaging_mode'] : 'together',
            'packaging_style' => is_array($order->metadata) && isset($order->metadata['packaging_style']) ? $order->metadata['packaging_style'] : 'standard',
            'packaging_amount' => is_array($order->metadata) && isset($order->metadata['packaging_amount']) ? (float) $order->metadata['packaging_amount'] : 0,
            'add_thank_you_card' => is_array($order->metadata) && !empty($order->metadata['add_thank_you_card']),
            'add_extra_protection' => is_array($order->metadata) && !empty($order->metadata['add_extra_protection']),
            'add_package_insurance' => is_array($order->metadata) && !empty($order->metadata['add_package_insurance']),
            'gift_details' => is_array($order->metadata) && isset($order->metadata['gift_details']) ? $order->metadata['gift_details'] : null,
            'recipient_name' => is_array($order->metadata) ? ($order->metadata['recipient_name'] ?? ($order->metadata['gift_details']['recipient_name'] ?? null)) : null,
            'gift_message' => is_array($order->metadata) ? ($order->metadata['gift_message'] ?? ($order->metadata['gift_details']['special_message'] ?? ($order->metadata['gift_details']['message'] ?? null))) : null,
            'card_orientation' => is_array($order->metadata) ? ($order->metadata['card_orientation'] ?? ($order->metadata['gift_details']['card_orientation'] ?? 'horizontal')) : 'horizontal',
            'additional_instructions' => is_array($order->metadata) ? ($order->metadata['additional_instructions'] ?? ($order->metadata['gift_details']['additional_instructions'] ?? null)) : null,
            'order_date' => optional($order->order_date ?: $order->created_at)->toIso8601String(),
            'created_at' => optional($order->created_at)->toIso8601String(),
            'updated_at' => optional($order->updated_at)->toIso8601String(),
            'payment_type' => is_array($order->metadata) && isset($order->metadata['payment_type']) ? $order->metadata['payment_type'] : ($order->payment_method ?: 'Credit Card'),
            'card_brand' => is_array($order->metadata) && isset($order->metadata['card_brand']) ? $order->metadata['card_brand'] : null,
            'card_last_four' => is_array($order->metadata) && isset($order->metadata['card_last_four']) ? $order->metadata['card_last_four'] : null,
            'card_expires' => is_array($order->metadata) && isset($order->metadata['card_expires']) ? $order->metadata['card_expires'] : null,
            'payment_date' => is_array($order->metadata) && isset($order->metadata['payment_date']) ? $order->metadata['payment_date'] : (optional($order->created_at ?: $order->order_date)->format('M d, Y h:i A')),
            'items' => $items,
            'proofs' => $proofs,
            'verifications' => $order->verifications,
            'status_events' => $order->statusEvents,
            'returns' => $order->returns,
            'active_return' => $order->returns()->latest()->first(),
            'timeline' => (function () use ($order) {
                $placedAt = optional($order->order_date ?: $order->created_at)->copy();
                $eventsByStatus = $order->statusEvents->keyBy(fn($e) => strtolower((string) $e->status));
                $statusLower = strtolower((string) $order->status);
                $paymentDone = in_array($statusLower, ['confirmed', 'in_production', 'processing', 'shipped', 'out_for_delivery', 'delivered', 'completed'], true)
                    || strtolower((string) $order->payment_status) === 'paid';
                $prodDone = in_array($statusLower, ['in_production', 'processing', 'shipped', 'out_for_delivery', 'delivered', 'completed'], true);
                $shippedDone = in_array($statusLower, ['shipped', 'out_for_delivery', 'delivered', 'completed'], true);
                $deliveredDone = in_array($statusLower, ['delivered', 'completed'], true);

                $confirmedAt = optional($eventsByStatus->get('confirmed')?->created_at)->copy() ?? ($paymentDone ? $placedAt : null);
                $prodAt = optional($eventsByStatus->get('in_production')?->created_at ?? $eventsByStatus->get('processing')?->created_at)->copy() ?? ($prodDone ? $placedAt : null);
                $shippedAt = optional($order->shipped_at ?? $eventsByStatus->get('shipped')?->created_at)->copy();
                $deliveredAt = optional($order->delivered_at ?? $eventsByStatus->get('delivered')?->created_at ?? $eventsByStatus->get('completed')?->created_at)->copy();

                return [
                    [
                        'key' => 'placed',
                        'title' => 'Order Placed',
                        'date' => $placedAt?->format('M d, Y'),
                        'time' => $placedAt?->format('h:i A'),
                        'timestamp' => $placedAt?->format('M d, Y h:i A'),
                        'completed' => true,
                    ],
                    [
                        'key' => 'payment_confirmed',
                        'title' => 'Payment Confirmed',
                        'date' => $paymentDone ? $confirmedAt?->format('M d, Y') : null,
                        'time' => $paymentDone ? $confirmedAt?->format('h:i A') : null,
                        'timestamp' => $paymentDone ? $confirmedAt?->format('M d, Y h:i A') : null,
                        'completed' => $paymentDone,
                    ],
                    [
                        'key' => 'in_production',
                        'title' => 'In Production',
                        'date' => $prodDone ? $prodAt?->format('M d, Y') : null,
                        'time' => $prodDone ? $prodAt?->format('h:i A') : null,
                        'timestamp' => $prodDone ? $prodAt?->format('M d, Y h:i A') : null,
                        'completed' => $prodDone,
                    ],
                    [
                        'key' => 'shipped',
                        'title' => 'Shipped',
                        'date' => $shippedDone ? $shippedAt?->format('M d, Y') : null,
                        'time' => $shippedDone ? $shippedAt?->format('h:i A') : null,
                        'timestamp' => $shippedDone ? $shippedAt?->format('M d, Y h:i A') : null,
                        'completed' => $shippedDone,
                    ],
                    [
                        'key' => 'delivered',
                        'title' => 'Delivered',
                        'date' => $deliveredDone ? $deliveredAt?->format('M d, Y') : null,
                        'time' => $deliveredDone ? $deliveredAt?->format('h:i A') : null,
                        'timestamp' => $deliveredDone ? $deliveredAt?->format('M d, Y h:i A') : null,
                        'completed' => $deliveredDone,
                    ],
                ];
            })(),
            'can_cancel' => in_array(strtolower($order->status), self::CANCELABLE_STATUSES, true),
            'can_return' => in_array(strtolower($order->status), ['delivered', 'completed'], true),
            'can_dispute' => ! in_array(strtolower($order->status), ['cancelled', 'refunded'], true),
            'can_reorder' => $items->isNotEmpty(),
            'cancellation_reason' => is_array($order->metadata) && isset($order->metadata['cancellation_reason'])
                ? $order->metadata['cancellation_reason']
                : ($order->status === 'cancelled' ? 'Changed my mind' : null),
            'cancellation_details' => is_array($order->metadata) && isset($order->metadata['cancellation_details'])
                ? $order->metadata['cancellation_details']
                : null,
            'cancelled_at' => is_array($order->metadata) && isset($order->metadata['cancelled_at'])
                ? $order->metadata['cancelled_at']
                : ($order->status === 'cancelled' ? optional($order->updated_at)->toIso8601String() : null),
            'refund_status' => is_array($order->metadata) && isset($order->metadata['refund_status'])
                ? $order->metadata['refund_status']
                : ($order->status === 'cancelled' ? 'Refund Initiated' : null),
            'refund_amount' => (float) ($order->total_amount ?? 0),
            'invoice_url' => url('/api/ecommerce/orders/' . $order->id . '/invoice'),
        ];
    }

    public static function formatAddress($address): ?string
    {
        if (! $address) {
            return null;
        }

        if (is_array($address)) {
            $address = (object) $address;
        }

        return implode("\n", array_values(array_filter([
            trim(($address->first_name ?? '') . ' ' . ($address->last_name ?? '')) ?: null,
            $address->company ?? null,
            $address->address ?? $address->address_line_1 ?? null,
            $address->address_line_2 ?? null,
            trim(($address->city ?? '') . ', ' . ($address->state ?? '') . ' ' . ($address->zip_code ?? $address->postal_code ?? '')) ?: null,
            $address->country ?? null,
            $address->phone ?? null,
        ])));
    }
}
