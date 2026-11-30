<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceReturn;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Carbon\Carbon;

class AdminReturnController extends Controller
{
    /**
     * Resolve return by ID or return number string
     */
    protected function resolveReturn($return): EcommerceReturn
    {
        if ($return instanceof EcommerceReturn) {
            return $return;
        }

        $query = EcommerceReturn::query();
        if (is_numeric($return)) {
            $query->where('id', (int) $return);
        } else {
            $clean = str_replace('#', '', (string) $return);
            $query->where(function ($q) use ($return, $clean) {
                $q->where('return_number', (string) $return)
                    ->orWhere('return_number', '#' . $clean)
                    ->orWhere('return_number', $clean)
                    ->orWhere('order_number', (string) $return)
                    ->orWhere('order_number', '#' . $clean)
                    ->orWhere('order_number', $clean);
            });
        }

        $found = $query->first();
        if (! $found && preg_match('/(?:ret|rtn|ord|rfn)[-_]?(\d+)/i', (string) $return, $m)) {
            $found = EcommerceReturn::where('id', (int) $m[1])->first();
        }

        if (! $found) {
            abort(404, 'Return request not found.');
        }

        return $found;
    }

    /**
     * Transform a single return into UI-ready representation
     */
    public function transformReturn(EcommerceReturn $return): array
    {
        $user = $return->user;
        $order = $return->order;

        $customerName = $return->customer_name ?: optional($user)->name ?: 'Customer';
        $nameParts = explode(' ', trim($customerName));
        $initials = count($nameParts) > 1 
            ? strtoupper(substr($nameParts[0], 0, 1) . substr(end($nameParts), 0, 1))
            : strtoupper(substr($customerName, 0, 2));

        $isVip = (bool) ($user && ($user->is_vip || ((int) ($user->loyalty_points ?? 0) >= 100)));

        $phone = optional($user)->phone ?: optional($order)->customer_phone ?: '';
        $email = optional($user)->email ?: optional($order)->customer_email ?: '';
        $location = '';
        if (optional($order)->shipping_city && optional($order)->shipping_state) {
            $location = $order->shipping_city . ', ' . $order->shipping_state . (optional($order)->shipping_country ? ', ' . $order->shipping_country : '');
        } elseif (optional($order)->shipping_address) {
            $addressLines = array_values(array_filter(array_map('trim', explode("\n", (string) $order->shipping_address))));
            $location = !empty($addressLines) ? end($addressLines) : '';
        } elseif (optional($user)->city && optional($user)->state) {
            $location = $user->city . ', ' . $user->state;
        }

        // Normalize Status
        $rawStatus = strtolower($return->status ?? 'pending');
        $status = 'Pending';
        if ($rawStatus === 'approved') {
            $status = 'Approved';
        } elseif (in_array($rawStatus, ['declined', 'rejected'], true)) {
            $status = 'Declined';
        } elseif (in_array($rawStatus, ['processing', 'under_review', 'more_details_requested'], true)) {
            $status = 'Processing';
        } elseif (in_array($rawStatus, ['completed', 'refunded'], true)) {
            $status = 'Completed';
        }

        // Items
        $items = [];
        $returnedOrderItemIds = [];
        $orderItemsById = collect();
        if ($order) {
            $order->loadMissing('items.product');
            $orderItemsById = $order->items->keyBy('id');
        }

        if (!empty($return->return_items) && is_array($return->return_items)) {
            foreach ($return->return_items as $idx => $it) {
                $oid = !empty($it['order_item_id']) ? (int) $it['order_item_id'] : null;
                $origItem = $oid ? $orderItemsById->get($oid) : null;
                $unitPrice = $origItem
                    ? (float) $origItem->unit_price
                    : (float) ($it['unitPrice'] ?? $it['unit_price'] ?? $it['price'] ?? 0);
                $qty = (int) ($it['quantity'] ?? $it['qty'] ?? 1);
                if ($oid) {
                    $returnedOrderItemIds[] = $oid;
                }
                $items[] = [
                    'id' => $it['id'] ?? $oid ?? ('item-' . ($idx + 1)),
                    'order_item_id' => $oid,
                    'productName' => $origItem?->product_name ?? $it['productName'] ?? $it['product_name'] ?? $it['name'] ?? 'Mecarvi Product',
                    'variant' => $it['variant'] ?? $it['variant_title'] ?? 'Standard',
                    'sku' => $origItem?->product_sku ?? $it['sku'] ?? $it['product_sku'] ?? ('SKU-' . ($idx + 1)),
                    'unitPrice' => $unitPrice,
                    'quantity' => $qty,
                    'refundAmount' => round($qty * $unitPrice, 2),
                    'image' => $origItem?->product?->image_url ?: ($it['image'] ?? ''),
                    'approvedProofImage' => $it['approvedProofImage'] ?? null,
                    'isCustomized' => (bool) ($it['isCustomized'] ?? false),
                    'conditionStatus' => $it['conditionStatus'] ?? $return->inspection_condition ?? null,
                    'conditionNote' => $it['conditionNote'] ?? $return->inspection_notes ?? null,
                ];
            }
        }

        $computedItemsSubtotal = count($items) > 0
            ? round(array_reduce($items, fn ($sum, $it) => $sum + ($it['unitPrice'] * $it['quantity']), 0.0), 2)
            : (float) ($return->items_subtotal ?: $return->refund_amount ?: 0);

        $orderItems = [];
        if ($order) {
            $order->loadMissing('items.product');
            foreach ($order->items as $oi) {
                $opts = is_array($oi->product_options) ? $oi->product_options : [];
                $variantParts = array_filter([
                    $opts['color'] ?? null,
                    $opts['size'] ?? null,
                ]);
                $orderItems[] = [
                    'id' => $oi->id,
                    'productName' => $oi->product_name,
                    'sku' => $oi->product_sku ?: 'MC-ITEM',
                    'variant' => !empty($variantParts) ? implode(' | ', $variantParts) : 'Standard',
                    'quantity' => (int) $oi->quantity,
                    'unitPrice' => (float) $oi->unit_price,
                    'totalPrice' => (float) $oi->total_price,
                    'image' => $oi->product?->image_url ?? '',
                    'isReturned' => in_array((int) $oi->id, $returnedOrderItemIds, true),
                ];
            }
        }

        $paymentMethod = $return->payment_method_details;
        if (empty($paymentMethod) || !is_array($paymentMethod)) {
            $orderMeta = is_array(optional($order)->metadata) ? $order->metadata : [];
            $rawPm = (string) (optional($order)->payment_method ?: $return->refund_method ?: '');
            $pmLower = strtolower($rawPm);
            $pmType = 'Card';
            if (str_contains($pmLower, 'visa')) {
                $pmType = 'VISA';
            } elseif (str_contains($pmLower, 'master')) {
                $pmType = 'Mastercard';
            } elseif (str_contains($pmLower, 'paypal')) {
                $pmType = 'PayPal';
            } elseif (str_contains($pmLower, 'discover')) {
                $pmType = 'Discover';
            } elseif (str_contains($pmLower, 'amex') || str_contains($pmLower, 'american')) {
                $pmType = 'Amex';
            } elseif (str_contains($pmLower, 'apple')) {
                $pmType = 'Apple Pay';
            } elseif (str_contains($pmLower, 'google')) {
                $pmType = 'Google Pay';
            } elseif (str_contains($pmLower, 'wallet') || str_contains($pmLower, 'cash')) {
                $pmType = 'Mecarvi Wallet';
            } elseif ($rawPm !== '') {
                $pmType = $rawPm;
            }
            $last4 = $orderMeta['card_last4'] ?? null;
            if (!$last4 && $rawPm && preg_match('/\b(\d{4})\b/', $rawPm, $m)) {
                $last4 = $m[1];
            }
            $paymentMethod = [
                'type' => $pmType,
                'last4' => $last4,
            ];
        }

        $orderMeta = is_array(optional($order)->metadata) ? $order->metadata : [];
        $firstTxn = $order && $order->relationLoaded('transactions') ? $order->transactions->first() : null;
        $realProcessorRef = $orderMeta['charge_id']
            ?? $firstTxn?->gateway_reference
            ?? '';
        $realPaymentTxnId = $orderMeta['transaction_id']
            ?? optional($order)->payment_intent_id
            ?? ($firstTxn && is_array($firstTxn->meta) ? ($firstTxn->meta['transaction_id'] ?? '') : '')
            ?? '';

        $origin = $return->refund_origin ?: 'return_refund';
        $refundSource = $origin === 'direct_refund' ? 'Dispute' : 'Order Return Request';

        $notificationMsg = 'Your request is under review.';
        if (in_array(strtolower((string) $return->status), ['completed', 'refunded'], true)) {
            $notificationMsg = 'Refund has been processed and the customer has been notified.';
        } elseif (strtolower((string) $return->status) === 'approved') {
            $notificationMsg = 'Return/refund request has been approved.';
        } elseif (in_array(strtolower((string) $return->status), ['declined', 'rejected'], true)) {
            $notificationMsg = 'Refund request has been declined.';
        }

        $attachments = [];
        if (is_array($return->evidence_urls)) {
            foreach ($return->evidence_urls as $idx => $ev) {
                if (is_string($ev) && $ev !== '') {
                    $path = parse_url($ev, PHP_URL_PATH) ?: $ev;
                    $fileName = basename($path) ?: ('Attachment-' . ($idx + 1));
                    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    $fileType = $ext === 'pdf' ? 'pdf' : (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? 'image' : 'document');
                    $attachments[] = [
                        'id' => 'att-' . ($idx + 1),
                        'fileName' => $fileName,
                        'fileType' => $fileType,
                        'url' => $ev,
                        'uploadedAt' => $return->requested_at ? $return->requested_at->format('M d, Y') : ($return->created_at ? $return->created_at->format('M d, Y') : ''),
                    ];
                } elseif (is_array($ev)) {
                    $url = $ev['url'] ?? '';
                    $fileName = $ev['fileName'] ?? $ev['name'] ?? ($url ? basename(parse_url($url, PHP_URL_PATH) ?: $url) : ('Attachment-' . ($idx + 1)));
                    $attachments[] = [
                        'id' => $ev['id'] ?? ('att-' . ($idx + 1)),
                        'fileName' => $fileName,
                        'fileSize' => $ev['fileSize'] ?? null,
                        'fileType' => $ev['fileType'] ?? 'image',
                        'url' => $url,
                        'uploadedAt' => $ev['uploadedAt'] ?? ($return->requested_at ? $return->requested_at->format('M d, Y') : ''),
                    ];
                }
            }
        }

        return [
            'id' => (string) $return->id,
            'refundNumber' => $return->return_number,
            'status' => $status,
            'requestedAt' => $return->requested_at ? $return->requested_at->format('M d, Y • h:i A') : ($return->created_at ? $return->created_at->format('M d, Y • h:i A') : ''),
            'customer' => [
                'id' => $return->user_id ?: ('CUST-' . $return->id),
                'name' => $customerName,
                'initials' => $initials ?: 'CU',
                'initialColor' => $isVip ? 'bg-indigo-100 text-indigo-700' : 'bg-blue-100 text-blue-700',
                'isVip' => $isVip,
                'email' => $email,
                'phone' => $phone,
                'location' => $location,
                'avatar' => optional($user)->avatar ?? '',
            ],
            'order' => [
                'orderNumber' => $return->order_number ?: ('#ORD-' . $return->id),
                'orderDate' => $return->order && $return->order->created_at ? $return->order->created_at->format('M d, Y') : ($return->created_at ? $return->created_at->format('M d, Y') : ''),
                'totalAmount' => (float) ($return->order ? ($return->order->total_amount ?: $return->order->subtotal) : ($return->refund_amount ?: 0)),
                'totalItems' => count($orderItems) ?: count($items) ?: 1,
                'items' => $orderItems,
                'deliveryDate' => $return->order && $return->order->delivered_at ? $return->order->delivered_at->format('M d, Y') : ($return->received_at ? $return->received_at->format('M d, Y') : null),
            ],
            'refundAmount' => (float) ($return->approved_amount ?: $computedItemsSubtotal ?: $return->refund_amount ?: 0),
            'refundAmountToProcess' => (float) ($return->approved_amount ?: $computedItemsSubtotal ?: $return->refund_amount ?: 0),
            'itemsSubtotal' => $computedItemsSubtotal,
            'estimatedRefundAmount' => (float) ($computedItemsSubtotal ?: $return->estimated_refund_amount ?: $return->refund_amount ?: 0),
            'adjustmentSubtotal' => (float) (isset($return->adjustments['adjustmentSubtotal']) ? $return->adjustments['adjustmentSubtotal'] : 0),
            'refundType' => ($return->order && (float) ($return->approved_amount ?: $return->refund_amount) >= (float) ($return->order->total_amount ?: 0) && (float) ($return->order->total_amount ?: 0) > 0) ? 'Full Refund' : 'Partial Refund',
            'refundSource' => $refundSource,
            'refundOrigin' => $origin,
            'claimType' => $return->claim_type,
            'refundReason' => $return->reason ?: '',
            'returnReason' => $return->reason,
            'customerExplanation' => $return->customer_explanation ?: $return->customer_notes,
            'refundMethod' => $return->refund_method ?: 'Original Payment Method',
            'paymentMethod' => [
                'type' => $paymentMethod['type'] ?? 'Card',
                'last4' => $paymentMethod['last4'] ?? null,
                'accountEmail' => $paymentMethod['accountEmail'] ?? null,
            ],
            'processorReferenceId' => $realProcessorRef,
            'originalPaymentTransactionId' => $realPaymentTxnId,
            'items' => $items,
            'customerNotes' => $return->customer_notes,
            'adminInternalNote' => $return->admin_note,
            'customerNotificationMessage' => $notificationMsg,
            'attachments' => $attachments,
            'adjustments' => $return->adjustments ?: [
                'restockingFee' => 0.00,
                'restockingFeeTaxable' => false,
                'originalShippingCost' => 0.00,
                'originalShippingCostTaxable' => false,
                'returnShippingCost' => 0.00,
                'returnShippingCostTaxable' => false,
                'otherFee' => 0.00,
                'otherFeeTaxable' => false,
                'otherFeeReason' => '',
            ],
            'rmaNumber' => $return->rma_number ?: $return->return_number,
            'returnRequestId' => $return->return_number,
            'returnStatus' => $return->return_status ?: ucfirst($status),
            'returnStatusDetail' => $return->return_status_detail ?: '',
            'whoPaysShipping' => $return->who_pays_shipping === 'mecarvi' ? 'Mecarvi' : 'Customer',
            'returnMethodType' => $return->return_method ?: 'Ship to Mecarvi',
            'returnWindowDays' => $return->return_window_days ?: 7,
            'returnDeadline' => $return->return_window_deadline ? $return->return_window_deadline->format('M d, Y') : null,
            'receivedDate' => $return->received_at ? $return->received_at->format('M d, Y • h:i A') : null,
            'inspectionCondition' => $return->inspection_condition ?: null,
            'inspectionNotes' => $return->inspection_notes ?: null,
            'declineReason' => $return->decline_reason ?: $return->cancellation_reason,
            'additionalInfo' => [
                'refundReasonCategory' => $return->claim_type ?: $return->reason ?: 'General',
                'approvedBy' => $return->approved_by,
                'refundProcessedBy' => in_array(strtolower((string) $return->status), ['completed', 'refunded'], true) ? ($order?->payment_method ?: $return->refund_method ?: 'Payment Gateway') : null,
                'approvalDate' => $return->approved_at ? $return->approved_at->format('M d, Y') : null,
                'refundProcessedOn' => $return->refunded_at ? $return->refunded_at->format('M d, Y') : null,
                'customerNotifiedOn' => $return->approved_at ? $return->approved_at->format('M d, Y • h:i A') : null,
            ],
            'raw' => $return->toArray(),
        ];
    }

    /**
     * Get all return requests with filters and pagination
     */
    public function index(Request $request)
    {
        $query = EcommerceReturn::with(['order.items.product', 'order.transactions', 'user'])->orderBy('id', 'desc');

        // Status Filter
        if ($request->filled('status') && strtolower($request->status) !== 'all' && strtolower($request->status) !== 'all status' && strtolower($request->status) !== 'all refunds') {
            $statusVal = strtolower($request->status);
            if ($statusVal === 'pending') {
                $query->whereRaw('LOWER(status) = ?', ['pending']);
            } elseif ($statusVal === 'approved') {
                $query->whereRaw('LOWER(status) = ?', ['approved']);
            } elseif ($statusVal === 'processing' || $statusVal === 'under review') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['processing', 'under_review', 'more_details_requested']);
            } elseif ($statusVal === 'completed') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['completed', 'refunded']);
            } elseif ($statusVal === 'declined') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['declined', 'rejected']);
            } else {
                $query->whereRaw('LOWER(status) = ?', [$statusVal]);
            }
        }

        // Refund Origin / Source Filter
        if ($request->filled('source') && $request->source !== 'All Sources') {
            $src = $request->source;
            if ($src === 'Order Return Request' || $src === 'return_refund') {
                $query->where(function ($q) {
                    $q->where('refund_origin', 'return_refund')->orWhereNull('refund_origin');
                });
            } elseif ($src === 'Dispute' || $src === 'Customer Request' || $src === 'direct_refund') {
                $query->where('refund_origin', 'direct_refund');
            }
        }

        if ($request->filled('refund_origin')) {
            $query->where('refund_origin', $request->refund_origin);
        }

        // Payment Method Filter
        if ($request->filled('payment_method') && $request->payment_method !== 'All Methods') {
            $pm = $request->payment_method;
            $query->where(function ($q) use ($pm) {
                $q->whereJsonContains('payment_method_details->type', $pm)
                  ->orWhere('refund_method', 'like', "%{$pm}%");
            });
        }

        // Amount range
        if ($request->filled('min_amount')) {
            $query->where('refund_amount', '>=', (float) $request->min_amount);
        }
        if ($request->filled('max_amount')) {
            $query->where('refund_amount', '<=', (float) $request->max_amount);
        }

        // Date range
        if ($request->filled('start_date')) {
            try {
                $start = Carbon::parse($request->start_date)->startOfDay();
                $query->whereRaw('COALESCE(requested_at, created_at) >= ?', [$start->toDateTimeString()]);
            } catch (\Throwable $e) {}
        }
        if ($request->filled('end_date')) {
            try {
                $end = Carbon::parse($request->end_date)->endOfDay();
                $query->whereRaw('COALESCE(requested_at, created_at) <= ?', [$end->toDateTimeString()]);
            } catch (\Throwable $e) {}
        }

        // VIP customers only
        if ($request->boolean('vip_only')) {
            $query->whereHas('user', function ($uq) {
                $uq->where('is_vip', true)->orWhere('loyalty_points', '>=', 100);
            });
        }

        // Search Query
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                    ->orWhere('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhere('rma_number', 'like', "%{$search}%")
                    ->orWhere('claim_type', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                           ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = min((int) $request->get('per_page', 10), 100);
        $paginated = $query->paginate($perPage);

        $transformedData = collect($paginated->items())->map(function ($item) {
            return $this->transformReturn($item);
        });

        return response()->json([
            'current_page' => $paginated->currentPage(),
            'data' => $transformedData,
            'first_page_url' => $paginated->url(1),
            'from' => $paginated->firstItem(),
            'last_page' => $paginated->lastPage(),
            'last_page_url' => $paginated->url($paginated->lastPage()),
            'links' => $paginated->linkCollection(),
            'next_page_url' => $paginated->nextPageUrl(),
            'path' => $paginated->path(),
            'per_page' => $paginated->perPage(),
            'prev_page_url' => $paginated->previousPageUrl(),
            'to' => $paginated->lastItem(),
            'total' => $paginated->total(),
        ]);
    }

    /**
     * Show return details
     */
    public function show($return)
    {
        $return = $this->resolveReturn($return);
        $return->loadMissing(['order.items.product', 'user']);

        return response()->json([
            'success' => true,
            'data' => $this->transformReturn($return),
        ]);
    }

    /**
     * Update return status
     */
    public function updateStatus(Request $request, $return)
    {
        $return = $this->resolveReturn($return);
        $request->validate([
            'status' => 'required|in:pending,approved,rejected,declined,completed,refunded,processing,under_review',
        ]);

        $payload = ['status' => $request->status];

        if ($request->status === 'approved') {
            $payload['approved_at'] = now();
            $payload['return_status'] = 'Approved';
        }

        if (in_array($request->status, ['completed', 'refunded'], true)) {
            $payload['refunded_at'] = now();
            $payload['return_status'] = 'Completed';
        }

        if (in_array($request->status, ['declined', 'rejected'], true)) {
            $payload['return_status'] = 'Declined';
        }

        $return->update($payload);

        return response()->json([
            'success' => true,
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Process return approval and refund
     */
    public function approve(Request $request, $return)
    {
        $return = $this->resolveReturn($return);
        $return->loadMissing(['order.items.product', 'user']);

        // Check if this is a Return Authorization or Refund Processing
        $isReturnAuthorization = $request->boolean('is_return_authorization', false) || $request->get('type') === 'return_authorization';

        if ($isReturnAuthorization) {
            $rmaNumber = $request->get('rma_number') ?: ($return->rma_number ?: ('RMA-2026-' . str_pad($return->id, 5, '0', STR_PAD_LEFT)));
            $returnMethod = $request->get('return_method', $return->return_method ?: 'Ship to Mecarvi');
            $whoPaysShipping = $request->get('who_pays_shipping', $return->who_pays_shipping ?: 'customer');
            $adminNote = $request->get('admin_note', $return->admin_note);

            $restockingFee = (float) ($request->input('adjustments.restockingFee', $request->get('restocking_fee', 0)));
            $returnShippingCost = (float) ($request->input('adjustments.returnShippingCost', $request->get('return_shipping_cost', $request->get('shipping_fee', $request->get('pickup_fee', 0)))));
            $otherFee = (float) ($request->input('adjustments.otherFee', $request->get('additional_fees', 0)));
            $itemsSubtotal = $request->filled('items_subtotal')
                ? (float) $request->items_subtotal
                : (float) ($return->items_subtotal ?: 0);
            $estimatedRefund = $request->filled('estimated_refund_amount')
                ? (float) $request->estimated_refund_amount
                : ($request->filled('estimated_refund') ? (float) $request->estimated_refund : (float) ($return->estimated_refund_amount ?: $itemsSubtotal));

            $adjustments = is_array($return->adjustments) ? $return->adjustments : [];
            $adjustments['restockingFee'] = $restockingFee;
            $adjustments['returnShippingCost'] = $returnShippingCost;
            $adjustments['otherFee'] = $otherFee;
            $adjustments['adjustmentSubtotal'] = round($restockingFee + $otherFee + ($whoPaysShipping === 'mecarvi' ? 0 : $returnShippingCost), 2);
            if ($request->filled('adjustments.restockingFeePercent')) {
                $adjustments['restockingFeePercent'] = (float) $request->input('adjustments.restockingFeePercent');
            }

            $updateData = [
                'status' => 'approved',
                'return_status' => 'Approved',
                'return_status_detail' => 'Return authorized. Customer sent RMA and shipping instructions.',
                'rma_number' => $rmaNumber,
                'return_method' => $returnMethod,
                'who_pays_shipping' => $whoPaysShipping,
                'admin_note' => $adminNote,
                'adjustments' => $adjustments,
                'estimated_refund_amount' => $estimatedRefund,
                'approved_at' => now(),
                'approved_by' => optional(auth()->user())->name ?: 'Admin',
                'return_window_days' => 7,
                'return_window_deadline' => now()->addDays(7),
            ];
            if ($itemsSubtotal > 0) {
                $updateData['items_subtotal'] = $itemsSubtotal;
            }

            $return->update($updateData);

            return response()->json([
                'success' => true,
                'message' => 'Return request authorized successfully.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        }

        // Standard Refund Approval
        $approvedAmount = $request->filled('approved_amount')
            ? (float) $request->approved_amount
            : (float) ($request->get('refund_amount', $return->refund_amount ?: $return->items_subtotal ?: 0));

        $refundMethod = $request->get('refund_method', $return->refund_method ?: 'Original Payment Method');
        $adminNote = $request->get('admin_note', $return->admin_note);
        $adjustments = $request->get('adjustments', $return->adjustments);
        $itemsSubtotal = $request->filled('items_subtotal')
            ? (float) $request->items_subtotal
            : (float) ($return->items_subtotal ?: $approvedAmount);
        $estimatedRefundAmount = $request->filled('estimated_refund_amount')
            ? (float) $request->estimated_refund_amount
            : $approvedAmount;
        $approvedBy = $request->get('approved_by', optional(auth()->user())->name ?: 'Admin');

        // Gift cards and vouchers never mix with the wallet: the share of this refund that was paid with a
        // gift card / voucher goes back to that gift card / voucher. Only the rest uses $refundMethod.
        $split = $return->order
            ? \App\Services\OrderTenderRefundService::split($return->order, $approvedAmount)
            : ['gift_card' => 0.0, 'voucher' => 0.0, 'other' => $approvedAmount];
        $methodAmount = $split['other'];

        // Mecarvi Cash Settings → Refund Settings
        $walletMethods = ['wallet', 'mecarvi wallet', 'mecarvi_wallet', 'customer wallet', 'customer_wallet', 'refund to wallet'];
        $isWalletMethod = in_array(strtolower($refundMethod), $walletMethods, true);
        if ($methodAmount > 0 && $isWalletMethod) {
            $cash = \App\Services\MecarviCashService::settings();
            if (empty($cash['enabled']) || empty($cash['allow_refunds_to_wallet'])) {
                return response()->json(['success' => false, 'message' => 'Refunds to wallet are turned off in Mecarvi Cash Settings. Choose another refund method.'], 422);
            }
            $orderTotal = (float) optional($return->order)->total_amount; // already net of gift cards / vouchers
            if (empty($cash['allow_partial_refunds']) && $orderTotal > 0 && $methodAmount < $orderTotal - 0.009) {
                return response()->json(['success' => false, 'message' => 'Partial refunds to wallet are turned off in Mecarvi Cash Settings. Refund the full order amount or choose another refund method.'], 422);
            }
            if ($return->user && \App\Services\MecarviCashService::account($return->user)->status !== 'active') {
                return response()->json(['success' => false, 'message' => "This customer's wallet is disabled. Enable it or choose another refund method."], 422);
            }
        }

        $return->update([
            'status' => 'refunded',
            'return_status' => $request->get('return_status', 'Refunded'),
            'return_status_detail' => $request->get('return_status_detail', 'Items received and inspected. Refund processed.'),
            'approved_at' => now(),
            'approved_by' => $approvedBy,
            'refund_amount' => $approvedAmount,
            'approved_amount' => $approvedAmount,
            'items_subtotal' => $itemsSubtotal,
            'estimated_refund_amount' => $estimatedRefundAmount,
            'refund_method' => $refundMethod,
            'adjustments' => $adjustments,
            'admin_note' => $adminNote,
            'refunded_at' => now(),
        ]);

        // Gift card / voucher share back to where it came from.
        $actor = auth()->user();
        $tenderBack = ['gift_card' => 0.0, 'voucher' => 0.0];
        $refundVouchers = [];
        if ($return->order && ($split['gift_card'] > 0 || $split['voucher'] > 0)) {
            $why = 'refund for return ' . $return->return_number;
            $tenderBack['gift_card'] = \App\Services\OrderTenderRefundService::restoreGiftCards($return->order, $split['gift_card'], $why, $actor?->id);
            // Voucher share comes back as a NEW voucher linked to the one that was used.
            $issued = \App\Services\OrderTenderRefundService::issueRefundVouchers($return->order, $split['voucher'], $why, $actor?->id, $actor?->name ?? 'Admin');
            $tenderBack['voucher'] = $issued['amount'];
            $refundVouchers = $issued['vouchers'];
        }
        $return->update(['adjustments' => array_merge(is_array($return->adjustments) ? $return->adjustments : [], [
            'refund_breakdown' => [
                'gift_card' => $tenderBack['gift_card'],
                'voucher' => $tenderBack['voucher'],
                'refund_vouchers' => $refundVouchers,
                'refund_method' => $refundMethod,
                'refund_method_amount' => $methodAmount,
            ],
        ])]);

        // Process refund to user wallet if requested (never includes the gift card / voucher share)
        if ($return->user_id && $methodAmount > 0 && $isWalletMethod) {
            try {
                $credited = \App\Services\WalletService::adjustWallet(
                    $return->user_id,
                    $methodAmount,
                    'Refund credit',
                    'Refund for returned order #' . $return->order_number,
                    (string) $return->order_id
                );
                if (!$credited) {
                    \Illuminate\Support\Facades\Log::warning('Wallet credit returned false on refund approval for return #' . $return->return_number);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Wallet credit failed on refund approval: ' . $e->getMessage());
            }
        }

        // Process store credit (gift card) if requested
        $isGiftCardMethod = in_array(strtolower($refundMethod), [
            'gift card',
            'gift_card',
            'store_credit',
            'store credit',
            'store credit (gift card)',
            'voucher',
            'refund to voucher',
        ]);
        if ($methodAmount > 0 && $isGiftCardMethod) {
            try {
                $email = optional($return->user)->email ?: optional($return->order)->customer_email;
                if ($email && class_exists(\App\Models\EcommerceGiftCard::class)) {
                    \App\Models\EcommerceGiftCard::create([
                        'user_id' => $return->user_id,
                        'order_id' => $return->order_id,
                        'code' => 'GC-REF-' . strtoupper(\Illuminate\Support\Str::random(8)),
                        'recipient_name' => $return->customer_name ?: 'Valued Customer',
                        'recipient_email' => $email,
                        'sender_name' => config('app.name', 'Mecarvi Embroidery'),
                        'initial_balance' => $methodAmount,
                        'current_balance' => $methodAmount,
                        'status' => 'active',
                        'issue_type' => 'refund_credit',
                        'currency' => 'USD',
                        'message' => 'Refund credit for return ' . $return->return_number,
                        'purchased_at' => now(),
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Gift card creation on refund failed: ' . $e->getMessage());
            }
        }

        // Reverse earned loyalty points on refund and restore redeemed points
        if ($return->user_id && $return->order) {
            try {
                \App\Services\LoyaltyService::reverseOrderPoints(
                    $return->order,
                    $approvedAmount,
                    "Refund approved for return #{$return->return_number}"
                );
                \App\Services\LoyaltyService::restoreRedeemedPoints(
                    $return->order,
                    "Restored redeemed points due to return refund #{$return->return_number}"
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Loyalty points reversal failed: ' . $e->getMessage());
            }
        }

        // Trigger refund email notifications
        if ($request->boolean('notify_customer', true)) {
            try {
                $email = optional($return->user)->email ?: optional($return->order)->customer_email;
                if ($email) {
                    $service = app(\App\Services\EmailNotificationService::class);
                    $payload = [
                        'customer_name' => $return->customer_name ?: optional($return->user)->name ?: 'Customer',
                        'customer_email' => $email,
                        'order_number' => $return->order_number,
                        'amount' => '$' . number_format($approvedAmount, 2),
                        'site_name' => config('app.name', 'Mecarvi Embroidery'),
                    ];
                    $service->sendEvent('customer_refund', $payload, $email);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed sending return refund emails: ' . $e->getMessage());
            }
        }

        $parts = [];
        if ($tenderBack['gift_card'] > 0) {
            $parts[] = '$' . number_format($tenderBack['gift_card'], 2) . ' back to gift card';
        }
        foreach ($refundVouchers as $rv) {
            $parts[] = '$' . number_format($rv['amount'], 2) . ' as new voucher ' . $rv['code'];
        }
        if ($parts && $methodAmount > 0) {
            $parts[] = '$' . number_format($methodAmount, 2) . ' via ' . $refundMethod;
        }

        return response()->json([
            'success' => true,
            'message' => 'Refund request approved successfully' . ($parts ? ' (' . implode(', ', $parts) . ')' : ''),
            'refund_breakdown' => [
                'gift_card' => $tenderBack['gift_card'],
                'voucher' => $tenderBack['voucher'],
                'refund_vouchers' => $refundVouchers,
                'refund_method' => $refundMethod,
                'refund_method_amount' => $methodAmount,
            ],
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Decline return/refund request
     */
    public function decline(Request $request, $return)
    {
        $return = $this->resolveReturn($return);
        $request->validate([
            'reason' => 'nullable|string',
            'admin_note' => 'nullable|string|max:1000',
            'decline_details' => 'nullable|string|max:1000',
            'inspection_evidence' => 'nullable|array',
        ]);

        $reason = $request->reason ?: 'Return requirements were not met';

        $return->update([
            'status' => 'declined',
            'return_status' => 'Declined',
            'admin_note' => $request->admin_note,
            'cancellation_reason' => $reason,
            'decline_reason' => $reason,
            'decline_details' => $request->decline_details ?: $request->admin_note,
            'inspection_evidence' => $request->inspection_evidence ?: $return->inspection_evidence,
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Refund request declined successfully',
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Get aggregate statistics for return & refund requests
     */
    public function stats()
    {
        $amountExpr = 'COALESCE(NULLIF(approved_amount, 0), refund_amount, 0)';

        $totalOrdersCount = EcommerceReturn::count();

        $lifetimeRefundTotal = (float) EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['approved', 'completed', 'refunded'])
            ->sum(\DB::raw($amountExpr));

        $pendingQuery = EcommerceReturn::whereRaw('LOWER(status) = ?', ['pending']);
        $pendingCount = (clone $pendingQuery)->count();
        $pendingAmount = (float) $pendingQuery->sum(\DB::raw($amountExpr));

        $approvedQuery = EcommerceReturn::whereRaw('LOWER(status) = ?', ['approved']);
        $approvedCount = (clone $approvedQuery)->count();
        $approvedAmount = (float) $approvedQuery->sum(\DB::raw($amountExpr));

        $declinedQuery = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['declined', 'rejected']);
        $declinedCount = (clone $declinedQuery)->count();
        $declinedAmount = (float) $declinedQuery->sum(\DB::raw($amountExpr));

        $processingCount = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['processing', 'under_review', 'more_details_requested'])->count();
        $completedCount = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['completed', 'refunded'])->count();

        return response()->json([
            'totalOrdersCount' => $totalOrdersCount,
            'lifetimeRefundTotal' => round($lifetimeRefundTotal, 2),
            'pendingOrdersCount' => $pendingCount,
            'pendingRefundAmount' => round($pendingAmount, 2),
            'approvedOrdersCount' => $approvedCount,
            'approvedRefundAmount' => round($approvedAmount, 2),
            'declinedOrdersCount' => $declinedCount,
            'declinedRefundAmount' => round($declinedAmount, 2),
            'processingCount' => $processingCount,
            'completedCount' => $completedCount,
        ]);
    }

    /**
     * Update internal admin note
     */
    public function updateNote(Request $request, $return)
    {
        $return = $this->resolveReturn($return);
        $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $return->update([
            'admin_note' => $request->note,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->transformReturn($return),
        ]);
    }

    /**
     * Request more info/details from customer
     */
    public function requestInfo(Request $request, $return)
    {
        $return = $this->resolveReturn($return);

        $request->validate([
            'message' => 'nullable|string|max:1000',
            'admin_note' => 'nullable|string|max:1000',
            'requested_info' => 'nullable|array',
        ]);

        $message = $request->get('message', $request->get('admin_note', 'Please provide photos of the item and packing slip.'));
        $requestedInfo = $request->get('requested_info', [
            'Please provide photos of the item received.',
            'Please provide the packing slip or order invoice.',
            'A brief description of the issue.',
        ]);

        $return->update([
            'status' => 'more_details_requested',
            'return_status' => 'More Details Requested',
            'return_status_detail' => 'Admin requested additional photos or information.',
            'admin_note' => $message,
            'requested_info' => $requestedInfo,
        ]);

        try {
            $email = optional($return->user)->email ?: optional($return->order)->customer_email;
            if ($email) {
                $service = app(\App\Services\EmailNotificationService::class);
                $service->sendEvent('customer_refund_more_info', [
                    'customer_name' => $return->customer_name ?: 'Customer',
                    'order_number' => $return->order_number,
                    'return_number' => $return->return_number,
                    'message' => $message,
                ], $email);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending return more info email: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Requested more details from customer successfully.',
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Get global refund & return settings
     */
    public function getSettings()
    {
        $defaultSettings = [
            'returnWindowDays' => 30,
            'allowStandardProductReturns' => true,
            'allowCustomizedProductReturns' => true,
            'allowedCustomizedReasons' => [
                'Item arrived damaged',
                'Wrong item received',
                'Embroidery error',
                'Incorrect logo/design embroidered',
                'Incorrect placement',
                'Incorrect spelling/text',
                'Product defect',
                'Item does not match approved proof',
            ],
            'requirePhotoEvidence' => true,
            'maxPhotoEvidenceCount' => 5,
            'returnShippingResponsibility' => 'Seller (Prepaid Label)',
            'autoGenerateRmaNumber' => true,
            'rmaPrefix' => 'RF-2024-',
            'returnAddress' => [
                'name' => 'Mecarvi Returns Facility',
                'street' => '1420 Embroidery Way, Suite 300',
                'city' => 'Atlanta',
                'state' => 'GA',
                'zip' => '30303',
                'country' => 'USA',
            ],
            'customerReturnDeadlineDays' => 14,
            'refundShippingCharges' => false,
            'allowPartialRefunds' => true,
            'allowRefundWithoutReturn' => true,
            'allowReplacements' => true,
            'allowRemakes' => true,
            'requireInspectionBeforeRefund' => true,
            'highValueRefundThreshold' => 500,
        ];

        try {
            if (class_exists(SiteSetting::class)) {
                $saved = SiteSetting::where('key', 'refund_return_settings')->value('value');
                if ($saved) {
                    $decoded = is_array($saved) ? $saved : json_decode($saved, true);
                    if ($decoded) {
                        return response()->json([
                            'success' => true,
                            'data' => array_merge($defaultSettings, $decoded),
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'data' => $defaultSettings,
        ]);
    }

    /**
     * Save global refund & return settings
     */
    public function saveSettings(Request $request)
    {
        $settings = $request->all();

        try {
            if (class_exists(SiteSetting::class)) {
                SiteSetting::updateOrCreate(
                    ['key' => 'refund_return_settings'],
                    ['value' => $settings]
                );
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'message' => 'Return and refund settings updated successfully.',
            'data' => $settings,
        ]);
    }
}
