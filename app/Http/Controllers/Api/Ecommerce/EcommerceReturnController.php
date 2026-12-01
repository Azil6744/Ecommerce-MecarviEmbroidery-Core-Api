<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Services\ReturnRefundService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EcommerceReturnController extends Controller
{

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
                $query->whereIn(\DB::raw('LOWER(status)'), ['pending', 'return_requested', 'processing', 'under_review', 'investigation', 'more_details_requested', 'approved', 'item_returned', 'item_received', 'inspection', 'resolution']);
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
            ($statusCounts['approved'] ?? 0) +
            ($statusCounts['return_requested'] ?? 0) + ($statusCounts['investigation'] ?? 0) + ($statusCounts['item_returned'] ?? 0) +
            ($statusCounts['item_received'] ?? 0) + ($statusCounts['inspection'] ?? 0) + ($statusCounts['resolution'] ?? 0)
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
            'customer_explanation' => ['nullable', 'string', 'max:2000'],
            'additional_details' => ['nullable', 'string', 'max:2000'],
            'additionalDetails' => ['nullable', 'string', 'max:2000'],
            'refund_origin' => ['nullable', Rule::in(['return_refund', 'direct_refund'])],
            'claim_type' => ['nullable', 'string', 'max:150'],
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

        if ($order->is_replacement) {
            return response()->json([
                'success' => false,
                'message' => 'A complimentary replacement cannot be returned for a refund. Please request a replacement or contact us.',
            ], 422);
        }

        $isDirect = ($validated['refund_origin'] ?? 'return_refund') === ReturnRefundService::DIRECT;
        if (! $isDirect && ($problem = $this->returnProblem($order, $validated['return_items'] ?? null, (string) ($validated['reason'] ?? '')))) {
            return response()->json(['success' => false, 'message' => $problem], 422);
        }

        $normalizedItems = $this->normalizeReturnItems($order, $validated['return_items'] ?? null);

        $isDirectRefund = ($validated['refund_origin'] ?? 'return_refund') === ReturnRefundService::DIRECT;
        $claimed = 0.0;
        if ($isDirectRefund) {
            if (! in_array($validated['claim_type'] ?? null, ReturnRefundService::CLAIM_TYPES, true)) {
                return response()->json(['success' => false, 'message' => 'Please choose a valid claim type.'], 422);
            }
            $openClaim = EcommerceReturn::where('order_id', $order->id)
                ->where('refund_origin', ReturnRefundService::DIRECT)
                ->where('claim_type', $validated['claim_type'])
                ->whereNotIn(\DB::raw('LOWER(status)'), ReturnRefundService::CLOSED_STATUSES)
                ->exists();
            if ($openClaim) {
                return response()->json(['success' => false, 'message' => 'You already have an open refund claim of this type for this order.'], 422);
            }
            $paid = ReturnRefundService::orderPaid($order);
            if (! in_array($validated['claim_type'], \App\Services\ReplacementEligibilityService::MONEY_ONLY_CLAIMS, true)) {
                if (\App\Services\ReplacementEligibilityService::fullyReplaced($order)) {
                    return response()->json(['success' => false, 'message' => 'The items on this order are already covered by a replacement request, so they cannot be refunded as well.'], 422);
                }
                $paid = max(0, round($paid - \App\Services\ReplacementEligibilityService::replacedValue($order), 2));
            }
            $claimed = round((float) ($validated['refund_amount'] ?? $paid), 2);
            if ($claimed <= 0 || $claimed > $paid + 0.009) {
                return response()->json(['success' => false, 'message' => 'The claimed amount must be between $0.01 and $' . number_format($paid, 2) . '.'], 422);
            }
        }

        // Per-item duplicate/quantity validation (allows returning other unreturned items from the same order)
        $existingReturns = EcommerceReturn::where('order_id', $order->id)
            ->whereNotIn(\DB::raw('LOWER(status)'), ['rejected', 'cancelled', 'declined'])
            ->where(function ($q) {
                // A direct claim is about money: it does not use up the order's items.
                $q->whereNull('refund_origin')->orWhere('refund_origin', '!=', ReturnRefundService::DIRECT);
            })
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
        foreach (($isDirectRefund ? [] : $normalizedItems) as $ni) {
            $oid = (int) ($ni['order_item_id'] ?? 0);
            if ($oid > 0 && $orderItemsById->has($oid)) {
                $purchased = (int) $orderItemsById->get($oid)->quantity;
                $replaced = \App\Services\ReplacementEligibilityService::replacementQty($oid);
                // A return that ended in a replacement is counted once, through its replacement.
                $viaReturn = $existingReturns
                    ->filter(fn ($er) => strtolower((string) $er->status) === 'completed' && $er->resolution === 'replacement')
                    ->flatMap(fn ($er) => (array) ($er->return_items ?? []))
                    ->filter(fn ($eri) => (int) ($eri['order_item_id'] ?? $eri['id'] ?? 0) === $oid)
                    ->sum(fn ($eri) => (int) ($eri['quantity'] ?? $eri['qty'] ?? 1));
                if ($replaced > 0 && (int) ($alreadyReturnedQty[$oid] ?? 0) - $viaReturn + $replaced + (int) ($ni['quantity'] ?? 1) > $purchased) {
                    return response()->json([
                        'success' => false,
                        'message' => ($ni['product_name'] ?? 'This item') . ' is already covered by a replacement request, so it cannot also be returned or refunded.',
                    ], 422);
                }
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

        $settings = \App\Services\ReturnSettingsService::get();
        $evidenceUrls = \App\Services\ReplacementEvidenceService::store($request, (int) $settings['maxPhotoEvidenceCount'], 'returns');
        if (! $isDirect && ! $evidenceUrls) {
            $reasons = array_merge([(string) ($validated['reason'] ?? '')], array_column($normalizedItems, 'reason'));
            foreach ($reasons as $itemReason) {
                if (\App\Services\ReturnSettingsService::needsEvidence((string) $itemReason)) {
                    return response()->json(['success' => false, 'message' => "Please add photos for the reason \"{$itemReason}\"."], 422);
                }
            }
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

        $origin = $isDirectRefund ? ReturnRefundService::DIRECT : 'return_refund';
        $refundAmount = $isDirectRefund ? $claimed : min((float) ($validated['refund_amount'] ?? $itemsSubtotal), $itemsSubtotal);
        $claimType = $validated['claim_type'] ?? null;
        $reason = $validated['reason'] ?: ($isDirectRefund ? ($claimType ?: 'Direct refund claim requested by customer') : 'Return requested by customer');
        $customerNotes = $validated['customer_explanation'] ?? $validated['customer_notes'] ?? $validated['additional_details'] ?? $validated['additionalDetails'] ?? null;

        $numberPrefix = $isDirectRefund ? '#RFN-' : '#RTN-';
        $returnNumber = $isDirectRefund
            ? str_replace('#RTN-', '#RFN-', $this->generateReturnNumber())
            : $this->generateReturnNumber();

        $payload = [
            'return_number' => $returnNumber,
            'user_id' => optional($request->user())->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name ?: optional($request->user())->name ?: 'Customer',
            'reason' => $reason,
            'status' => 'pending',
            'refund_origin' => $origin,
            'claim_type' => $claimType,
            'return_status' => $isDirectRefund ? 'Refund Requested' : 'Pending Review',
            'return_status_detail' => $isDirectRefund
                ? 'Direct refund claim submitted, awaiting review.'
                : 'Return request submitted, awaiting review.',
            'items_subtotal' => $itemsSubtotal,
            'refund_amount' => $refundAmount,
            'estimated_refund_amount' => $refundAmount,
            'refund_method' => $validated['refund_method'] ?? $order->payment_method ?? 'Original Payment Method',
            'currency' => $order->currency ?? 'USD',
            'return_address' => $isDirectRefund ? null : ($validated['return_address'] ?? $this->defaultReturnAddress()),
            'resolution' => $validated['resolution'] ?? 'original_payment',
            'item_condition' => $isDirectRefund ? null : ($validated['item_condition'] ?? $validated['condition'] ?? 'Unopened'),
            'return_method' => $isDirectRefund ? null : ($validated['return_method'] ?? 'customer_ship'),
            'customer_notes' => $customerNotes,
            'customer_explanation' => $customerNotes,
            'evidence_urls' => $evidenceUrls,
            'requested_at' => now(),
            'return_items' => $normalizedItems,
        ];
        if (! $isDirectRefund) { // return_window_days is NOT NULL, so a claim leaves it at the column default
            $payload['return_window_days'] = (int) $settings['customerReturnDeadlineDays'];
        }

        $item = EcommerceReturn::create($this->filterWritableColumns($payload));
        $this->log($request, $item, 'submitted', ['reason' => $reason], \App\Services\ReturnNotificationService::send(
            $item,
            'submitted',
            ($isDirectRefund ? 'Refund claim ' : 'Return request ') . $item->return_number . ' received',
            'We received your request and will review it.'
        ));

        return response()->json([
            'success' => true,
            'message' => $isDirectRefund ? 'Refund claim submitted successfully.' : 'Return request submitted successfully.',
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
            'refund_method' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        if (ReturnRefundService::isClosed($item) || ReturnRefundService::payoutStarted($item)) {
            return response()->json(['success' => false, 'message' => 'This request can no longer be changed.'], 422);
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
        if (! in_array($status, ReturnRefundService::REVIEW_STATUSES, true) && $status !== 'investigation') {
            return response()->json(['success' => false, 'message' => 'Only a request that has not been decided yet can be cancelled.'], 422);
        }
        if (ReturnRefundService::payoutStarted($item)) {
            return response()->json(['success' => false, 'message' => 'A refund is already being issued for this request.'], 422);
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

        $item->update($updateData + ['return_status' => 'Cancelled', 'return_status_detail' => 'Cancelled by customer.']);
        $this->log($request, $item, 'cancelled_by_customer', ['reason' => $validated['cancellation_reason'] ?? null], \App\Services\ReturnNotificationService::send(
            $item, 'cancelled', "Request {$item->return_number} cancelled", 'Your request was cancelled as you asked.'
        ));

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

        if (ReturnRefundService::status($item) !== 'more_details_requested') {
            return response()->json(['success' => false, 'message' => 'No more details are needed for this request.'], 422);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
            'response_text' => ['nullable', 'string', 'max:2000'],
            'files' => ['nullable'],
        ]);

        $responseText = $validated['notes'] ?? $validated['message'] ?? $validated['response_text'] ?? '';

        $added = \App\Services\ReplacementEvidenceService::store($request, (int) \App\Services\ReturnSettingsService::get()['maxPhotoEvidenceCount'], 'returns');
        if (trim($responseText) === '' && ! $added) {
            return response()->json(['success' => false, 'message' => 'Please write a message or add a file.'], 422);
        }
        $newEvidence = array_merge((array) ($item->evidence_urls ?: []), $added);

        $item->update([
            'status' => 'under_review',
            'return_status' => 'Under Review',
            'return_status_detail' => 'Customer submitted additional requested information.',
            'customer_response' => $responseText,
            'evidence_urls' => array_values(array_unique($newEvidence)),
        ]);
        $this->log($request, $item, 'customer_responded', ['files' => count($added)], \App\Services\ReturnNotificationService::send(
            $item, 'under_review', "Response received for {$item->return_number}", 'Thank you. We received your details and will review them.'
        ));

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
            return response()->json(['success' => false, 'message' => 'Return request or order not found.'], 404);
        }

        if (! $this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (ReturnRefundService::isDirect($item) || ! in_array(ReturnRefundService::status($item), ['approved', 'item_returned'], true)) {
            return response()->json(['success' => false, 'message' => 'Tracking can be added once your return is approved.'], 422);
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

        $carrier = $validated['carrier'] ?? $validated['tracking_carrier'] ?? 'Carrier not stated';
        $trackingNumber = $validated['tracking_number'];
        $shippingDate = !empty($validated['shipping_date']) ? date('Y-m-d', strtotime($validated['shipping_date'])) : date('Y-m-d');
        $estimatedDelivery = !empty($validated['estimated_delivery']) ? date('Y-m-d', strtotime($validated['estimated_delivery'])) : null;
        $confirmed = filter_var($validated['customer_confirmed'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $uploadedLabels = (array) ($item->return_shipping_label_urls ?: []);
        $uploadedReceipts = (array) ($item->return_receipt_urls ?: []);

        // Real files only; links and other text are ignored.
        $uploadedReceipts = array_merge($uploadedReceipts, \App\Services\ReplacementEvidenceService::store($request, 5, 'returns'));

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
            'status' => 'item_returned',
            'return_status' => 'Item Returned',
            'return_status_detail' => 'Customer has shipped the item back. Tracking: ' . $carrier . ' ' . $trackingNumber,
        ];

        $item->update($this->filterWritableColumns($updateData));
        $this->log($request, $item, 'return_shipped', ['carrier' => $carrier, 'tracking_number' => $trackingNumber], \App\Services\ReturnNotificationService::send(
            $item, 'item_returned', "Return shipment recorded for {$item->return_number}", "We recorded your shipment ({$carrier}: {$trackingNumber}). We will let you know when it arrives."
        ));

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

    /** Why these items cannot be returned, or null. */
    private function returnProblem(EcommerceOrder $order, ?array $items, string $reason): ?string
    {
        $settings = \App\Services\ReturnSettingsService::get();
        if (! in_array(strtolower((string) $order->status), ['delivered', 'completed'], true)) {
            return 'Only delivered orders can be returned.';
        }
        $deliveredAt = $order->delivered_at ?? $order->statusEvents()->whereIn('status', ['delivered', 'completed'])->oldest()->first()?->created_at;
        if ($deliveredAt && $deliveredAt->copy()->addDays((int) $settings['returnWindowDays'])->isPast()) {
            return "The {$settings['returnWindowDays']}-day return window for this order has ended.";
        }

        $byId = $order->items()->get()->keyBy('id');
        $ids = array_map(fn ($i) => (int) ($i['order_item_id'] ?? 0), $items ?? []);
        if (count($ids) !== count(array_unique($ids))) {
            return 'Each item can only be listed once.';
        }
        foreach ($items ?? $byId->map(fn ($i) => ['order_item_id' => $i->id])->values()->all() as $row) {
            $item = $byId->get((int) ($row['order_item_id'] ?? 0));
            if (! $item) {
                return 'One of the items does not belong to this order.';
            }
            if (\App\Services\ReturnSettingsService::isCustomized((array) ($item->product_options ?? []))) {
                if (! $settings['allowCustomizedProductReturns']) {
                    return "{$item->product_name} is customized and cannot be returned.";
                }
                $allowed = array_map('strtolower', (array) $settings['allowedCustomizedReasons']);
                $itemReason = strtolower(trim((string) (($row['reason'] ?? null) ?: $reason)));
                if ($allowed && ! in_array($itemReason, $allowed, true)) {
                    return "{$item->product_name} is customized and cannot be returned for this reason.";
                }
            } elseif (! $settings['allowStandardProductReturns']) {
                return 'Returns are currently not accepted.';
            }
        }

        return null;
    }

    private function log(Request $request, EcommerceReturn $item, string $action, array $details, array $notification): void
    {
        $adjustments = (array) ($item->adjustments ?: []);
        $adjustments['audit_log'][] = [
            'action' => $action,
            'actor_id' => $request->user()?->id,
            'actor_name' => $request->user()?->name ?: 'Customer',
            'timestamp' => now()->toIso8601String(),
            'details' => $details + ['notification' => $notification],
        ];
        $item->update(['adjustments' => $adjustments]);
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

        // Fees are shown only once staff set them on a processed refund.
        $adjustments = (array) ($return->adjustments ?: []);
        $fee = fn (string $key) => -abs((float) ($adjustments[$key] ?? 0));
        $restockingFee = $fee('restockingFee');
        $originalShippingFee = $fee('originalShippingCost');
        $returnShippingFee = $fee('returnShippingCost');
        $otherFee = $fee('otherFee');

        $estimatedRefund = (float) ($return->approved_amount ?: $return->estimated_refund_amount ?: $return->refund_amount ?: max(0, $subtotal + $restockingFee + $originalShippingFee + $returnShippingFee + $otherFee));

        $approvedAt = $return->approved_at;
        $approvedOnDate = $approvedAt ? $approvedAt->format('M d, Y') : '';
        $approvedOnTime = $approvedAt ? $approvedAt->format('h:i A') : '';
        $deadline = $return->return_window_deadline ? $return->return_window_deadline->format('M d, Y') : '';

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
                'name' => $orig?->product_name ?? $it['product_name'] ?? ('Item ' . ($idx + 1)),
                'variant' => $it['variant'] ?? 'Standard',
                'sku' => $orig?->product_sku ?? $it['product_sku'] ?? '',
                'image' => $img ?: '',
                'qty' => $qty,
                'price' => $price,
                'reason' => $it['reason'] ?? 'Return requested',
                'itemTotal' => round($qty * $price, 2),
            ];
        }, $items, array_keys($items));

        $timeline = $this->customerTimeline($return, $status);

        // Format for ReturnRequestApprovedContent page
        $approvedViewData = [
            'returnRequestId' => $return->return_number,
            'orderId' => $return->order_number ?: optional($order)->order_number,
            'approvedOnDate' => $approvedOnDate,
            'approvedOnTime' => $approvedOnTime,
            'approvedBy' => $return->approved_at ? 'Mecarvi' : '',
            'refundMethod' => $return->refund_method ?: 'Original payment method',
            'orderDate' => optional(optional($order)->created_at ?: $return->created_at)->format('M d, Y'),
            'totalItems' => count($approvedItems),
            'orderAmount' => (float) (optional($order)->total_amount ?: $subtotal),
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
            'declined', 'rejected', 'cancelled' => 'Declined',
            'more_details_requested' => 'More Details Requested',
            'completed', 'refunded' => 'Completed',
            default => 'Processing',
        };

        $customerRefundModalData = [
            'id' => (string) $return->id,
            'refundNumber' => $return->return_number,
            'orderNumber' => $return->order_number ?: optional($order)->order_number,
            'status' => $modalStatus,
            'requestedAtDate' => optional($return->requested_at ?: $return->created_at)->format('M d, Y'),
            'requestedAtTime' => optional($return->requested_at ?: $return->created_at)->format('h:i A'),
            'reviewedAtDate' => optional($return->approved_at ?: $return->updated_at)->format('M d, Y'),
            'reviewedAtTime' => optional($return->approved_at ?: $return->updated_at)->format('h:i A'),
            'refundAmount' => (float) ($return->approved_amount ?: $return->refund_amount ?: $estimatedRefund),
            'totalItemsCount' => count($approvedItems),
            'paymentMethod' => [
                'type' => $return->refund_method ?: (optional($order)->payment_method ?: 'Original payment method'),
                'last4' => is_array(optional($order)->metadata) ? ($order->metadata['card_last_four'] ?? $order->metadata['card_last4'] ?? '') : '',
            ],
            'refundType' => count($approvedItems) === 1 ? 'Full Refund' : 'Partial Refund',
            'refundReason' => $return->reason,
            'declineReason' => trim(($return->decline_reason ?: $return->cancellation_reason ?: '') . ' ' . ($return->decline_details ?: '')),
            'requestedInfo' => (array) ($return->requested_info ?: []),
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

        return [
            'id' => $return->id,
            'return_number' => $return->return_number,
            'user_id' => $return->user_id,
            'order_id' => $return->order_id,
            'order_number' => $return->order_number ?: $order?->order_number,
            'customer_name' => $return->customer_name ?: $order?->customer_name,
            'reason' => $return->reason,
            'refund_origin' => $return->refund_origin ?: 'return_refund',
            'claim_type' => $return->claim_type,
            'status' => $status,
            'return_status' => $return->return_status ?: ucfirst($status),
            'return_status_detail' => $return->return_status_detail,
            'refund_amount' => (float) ($return->refund_amount ?? $order?->total_amount ?? 0),
            'items_subtotal' => round($subtotal, 2),
            'estimated_refund_amount' => round($estimatedRefund, 2),
            'approved_amount' => (float) ($return->approved_amount ?: 0),
            'rma_number' => $return->rma_number,
            'who_pays_shipping' => $return->who_pays_shipping,
            'received_at' => optional($return->received_at)->toIso8601String(),
            'decline_reason' => $return->decline_reason ?: $return->cancellation_reason,
            'decline_details' => $return->decline_details,
            'can_cancel' => in_array($status, array_merge(ReturnRefundService::REVIEW_STATUSES, ['investigation']), true),
            'can_respond' => $status === 'more_details_requested',
            'can_upload_tracking' => ! ReturnRefundService::isDirect($return) && in_array($status, ['approved', 'item_returned'], true),
            'refund_method' => $return->refund_method ?: $order?->payment_method ?: 'Original payment method',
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
            'adjustments' => ReturnRefundService::isClosed($return) ? array_intersect_key($adjustments, array_flip(['restockingFee', 'originalShippingCost', 'returnShippingCost', 'otherFee', 'otherFeeReason'])) : [],
            'replacement' => $adjustments['replacement'] ?? null,
            'timeline' => $timeline,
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
            'order' => $order ? [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'total_amount' => (float) $order->total_amount,
                'currency' => $order->currency,
                'customer_phone' => $order->customer_phone,
                'created_at' => optional($order->created_at)->toIso8601String(),
                'items' => $order->items,
            ] : null,
            'return_items' => $items,
            'approved_view_data' => $approvedViewData,
            'customer_refund_modal_data' => $customerRefundModalData,
        ];
    }

    /** Steps of the case, ticked by where it really is. */
    private function customerTimeline(EcommerceReturn $return, string $status): array
    {
        $date = fn ($d, $f) => $d ? $d->format($f) : null;
        $row = fn (string $step, bool $done, $at = null) => ['step' => $step, 'date' => $date($at, 'M d'), 'time' => $date($at, 'h:i A'), 'completed' => $done];
        $requested = $return->requested_at ?: $return->created_at;
        $closedBad = in_array($status, ['declined', 'rejected', 'cancelled'], true);
        $label = $status === 'cancelled' ? 'Cancelled' : 'Declined';
        $direct = ReturnRefundService::isDirect($return);

        // The furthest stage reached; a declined case keeps the stages it passed.
        $rank = ['pending' => 0, 'return_requested' => 0, 'processing' => 1, 'under_review' => 1, 'more_details_requested' => 1, 'investigation' => 2, 'approved' => 3, 'item_returned' => 4, 'item_received' => 5, 'inspection' => 6, 'resolution' => 7, 'refunded' => 8, 'completed' => 8];
        $at = $closedBad
            ? ($return->inspection_condition ? 6 : ($return->received_at ? 5 : ($return->approved_at ? 3 : 1)))
            : ($rank[$status] ?? 0);

        $steps = $direct
            ? [$row('Refund Requested', true, $requested), $row('Under Review', $at >= 1), $row('Investigation', $at >= 2)]
            : [
                $row('Return Requested', true, $requested), $row('Under Review', $at >= 1), $row('Approved', $at >= 3, $return->approved_at),
                $row('Item Returned', $at >= 4 || (bool) $return->return_tracking_number, $return->return_shipping_date), $row('Item Received', $at >= 5, $return->received_at),
                $row('Inspection', $at >= 6),
            ];
        if ($closedBad) {
            $steps = array_values(array_filter($steps, fn ($s) => $s['completed']));
            $steps[] = $row($label, true, $return->cancelled_at);
        } else {
            $steps[] = $row($return->resolution === 'replacement' ? 'Replacement Created' : 'Refund Issued', $at >= 8, $return->refunded_at);
        }
        // The last finished step is where the case stands now.
        foreach (array_reverse(array_keys($steps)) as $i) {
            if ($steps[$i]['completed']) {
                $steps[$i]['current'] = true;
                break;
            }
        }

        return $steps;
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
        return \App\Services\ReturnSettingsService::address();
    }
}
