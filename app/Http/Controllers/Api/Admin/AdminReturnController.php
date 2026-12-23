<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\ReturnRefundException;
use App\Http\Controllers\Controller;
use App\Models\EcommerceReturn;
use App\Services\ReturnInspectionService;
use App\Services\ReturnNotificationService;
use App\Services\ReturnRefundService;
use App\Services\ReturnSettingsService;
use Illuminate\Http\Request;
use Carbon\Carbon;

class AdminReturnController extends Controller
{
    use \App\Http\Controllers\Api\Concerns\ChecksStaffPermission;

    public function __construct()
    {
        $this->guardStaff(['view-orders', 'orders-management'], ['manage-returns-replacements', 'manage-refunds'], ['index', 'show', 'stats', 'getSettings']);
        // Money is a separate permission.
        $this->middleware(function ($request, $next) {
            $paying = $request->route()->getActionMethod() === 'approve'
                && ! $request->boolean('is_return_authorization') && $request->input('type') !== 'return_authorization';
            if (($paying || $request->route()->getActionMethod() === 'saveSettings') && ! self::staffAllowed($request->user(), ['manage-refunds'])) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to issue refunds.'], 403);
            }

            return $next($request);
        });
    }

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
                    ->orWhere('return_number', $clean);
            });
        }

        $found = $query->first();
        if (! $found) {
            abort(404, 'Return request not found.');
        }

        return $found;
    }

    /**
     * Run one step on a return under a lock, always on fresh data, and turn rule violations into a clear 422.
     */
    protected function guarded($return, \Closure $step)
    {
        $return = $this->resolveReturn($return);
        $lock = \Illuminate\Support\Facades\Cache::lock('return-refund-' . $return->id, 120);
        if (! $lock->get()) {
            return response()->json(['success' => false, 'code' => 'busy', 'message' => 'This request is being processed. Please wait a moment and refresh.'], 409);
        }

        try {
            return $step($return->fresh(['order.items.product', 'user']));
        } catch (ReturnRefundException $e) {
            if ($e->errorCode === 'payout_failed' && $e->status === 502 && $return->order) {
                $this->refundFailed($return->fresh(['order', 'user']), request('refund_method'), request('approved_amount', request('amount')));
            }

            return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        } finally {
            $lock->release();
        }
    }

    /** The money could not be sent: the customer hears it once per day at most, whatever the admin tries next. */
    private function refundFailed(EcommerceReturn $return, $method, $amount): void
    {
        \App\Services\EmailNotificationService::queue('order_refund_failed', [
            'customer_name' => $return->customer_name ?: $return->user?->name,
            'order_number' => $return->order_number,
            'return_number' => $return->return_number,
            'amount' => is_numeric($amount) && $amount > 0 ? '$' . number_format((float) $amount, 2) : null,
            'refund_method' => is_string($method) ? ucwords(str_replace('_', ' ', $method)) : null,
        ], $return->user?->email ?: $return->order?->customer_email, ['about' => $return->order, 'once' => 'return-' . $return->id . '-' . now()->toDateString()]);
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
            $location = \App\Support\ReplacementAddress::cityLine(\App\Support\ReplacementAddress::fromOrder($order));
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
        } elseif ($rawStatus === 'item_returned') {
            $status = 'Item Returned';
        } elseif ($rawStatus === 'item_received') {
            $status = 'Item Received';
        } elseif ($rawStatus === 'inspection') {
            $status = 'Inspection';
        } elseif ($rawStatus === 'investigation') {
            $status = 'Investigation';
        } elseif ($rawStatus === 'cancelled') {
            $status = 'Cancelled';
        } elseif ($rawStatus === 'resolution') {
            $status = 'Resolution';
        } elseif ($rawStatus === 'under_review') {
            $status = 'Under Review';
        } elseif (in_array($rawStatus, ['processing', 'more_details_requested'], true)) {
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
                    // Colour and size as chosen on the order (return popups).
                    ...(function () use ($it, $origItem) {
                        $opts = $origItem && is_array($origItem->product_options) ? $origItem->product_options : [];
                        $parts = array_map('trim', explode('|', (string) ($opts['variant'] ?? '')));
                        $pick = fn (array $keys) => collect($keys)->map(fn ($k) => is_array($opts[$k] ?? null) ? reset($opts[$k]) : ($opts[$k] ?? null))->first(fn ($v) => is_scalar($v) && trim((string) $v) !== '');
                        return [
                            'color' => $it['color'] ?? $pick(['color', 'Color', 'product_color']) ?? (count($parts) > 1 ? $parts[0] : null),
                            'size' => $it['size'] ?? $pick(['size', 'Size', 'size_label']) ?? (count($parts) > 1 ? $parts[1] : null),
                        ];
                    })(),
                    'sku' => $origItem?->product_sku ?? $it['sku'] ?? $it['product_sku'] ?? ('SKU-' . ($idx + 1)),
                    'unitPrice' => $unitPrice,
                    'quantity' => $qty,
                    'refundAmount' => round($qty * $unitPrice, 2),
                    'image' => $origItem?->product?->image_url ?: ($it['image'] ?? ''),
                    'approvedProofImage' => $it['approvedProofImage'] ?? null,
                    'isCustomized' => (bool) ($it['isCustomized'] ?? false),
                    'conditionStatus' => $it['conditionStatus'] ?? $return->inspection_condition ?? null,
                    'conditionNote' => $it['conditionNote'] ?? $return->inspection_notes ?? null,
                    'acceptedQty' => isset($it['accepted_qty']) ? (int) $it['accepted_qty'] : null,
                    'reason' => $it['reason'] ?? null,
                    'decision' => $it['decision'] ?? null,
                ];
            }
        }

        $computedItemsSubtotal = count($items) > 0
            ? round(array_reduce($items, fn ($sum, $it) => $sum + (($it['decision'] ?? null) === 'declined' ? 0 : $it['unitPrice'] * $it['quantity']), 0.0), 2)
            : (float) ($return->items_subtotal ?: $return->refund_amount ?: 0);

        // A direct claim is for the amount the customer claimed, not for the order's items.
        $requestedAmount = ReturnRefundService::isDirect($return) ? (float) $return->refund_amount : $computedItemsSubtotal;
        $resolvedByReplacement = $return->resolution === 'replacement' && $rawStatus === 'completed';
        $displayAmount = $resolvedByReplacement
            ? 0.0
            : ((float) $return->approved_amount ?: $requestedAmount ?: (float) $return->refund_amount);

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
            'statusKey' => $rawStatus,
            'trackingCarrier' => $return->return_tracking_carrier,
            'trackingNumber' => $return->return_tracking_number,
            // What the customer submitted with their return shipment (Return Tracking Details popup).
            'returnTrackingDetails' => $return->return_tracking_number ? [
                'orderNumber' => $return->order_number ?: optional($order)->order_number,
                'rmaNumber' => $return->rma_number,
                'submittedAt' => optional($return->return_tracking_submitted_at)->toIso8601String(),
                'carrier' => $return->return_tracking_carrier,
                'trackingNumber' => $return->return_tracking_number,
                'shippingDate' => optional($return->return_shipping_date)->format('Y-m-d'),
                'estimatedDelivery' => optional($return->return_estimated_delivery)->format('Y-m-d'),
                'files' => \App\Services\ReplacementEvidenceService::describeFiles((array) ($return->return_receipt_urls ?: []), $return->return_tracking_submitted_at),
                'declarationConfirmed' => (bool) $return->customer_declaration_confirmed,
            ] : null,
            'orderTracking' => $order ? ['carrier' => $order->tracking_carrier, 'number' => $order->tracking_number, 'deliveredAt' => optional($order->delivered_at)->format('M d, Y'), 'status' => $order->status] : null,
            'declineDetails' => $return->decline_details,
            'customerResponse' => $return->customer_response,
            'maxRefund' => rescue(fn () => ReturnRefundService::isClosed($return) ? 0.0 : ReturnRefundService::maxRefund($return, (array) ($return->adjustments ?: [])), 0.0, false),
            'refundNumber' => $return->return_number,
            // Order Refunds list: where the refund money goes, the request date and the date it was resolved.
            'refundSplit' => rescue(fn () => $this->refundSplit($return, $order, $displayAmount), [], false),
            'requestedDate' => ($return->requested_at ?: $return->created_at)?->format('M d, Y'),
            'resolutionDate' => in_array($rawStatus, ['completed', 'refunded'], true)
                ? ($return->refunded_at ?: $return->updated_at)?->format('M d, Y')
                : (in_array($rawStatus, ['declined', 'rejected', 'cancelled'], true) ? ($return->cancelled_at ?: $return->updated_at)?->format('M d, Y') : null),
            'orderItemsCount' => $order ? (int) $order->items->sum('quantity') : (int) array_sum(array_column($items, 'quantity')),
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
            'refundAmount' => $displayAmount,
            'refundAmountToProcess' => $displayAmount,
            'itemsSubtotal' => $computedItemsSubtotal,
            'requestedAmount' => round($requestedAmount, 2),
            'canProcessRefund' => ! ReturnRefundService::isClosed($return)
                && (ReturnRefundService::isDirect($return) || ($return->received_at && filled($return->inspection_condition))),
            'estimatedRefundAmount' => (float) ($requestedAmount ?: $return->estimated_refund_amount ?: $return->refund_amount ?: 0),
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
            'inspectionEvidence' => is_array($return->inspection_evidence) ? $return->inspection_evidence : [],
            'inspection' => $return->received_at && ! ReturnRefundService::isDirect($return)
                ? ReturnInspectionService::payload($return, true, request()->user())
                : null,
            'requestedResolution' => $return->resolution ?: 'original_payment',
            'auditLog' => is_array($return->adjustments) && isset($return->adjustments['audit_log']) ? $return->adjustments['audit_log'] : [],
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
     * Where the refund money goes, one entry per destination ("Mecarvi Wallet $10", "Card xxxx4455 $12").
     * Once refunded: what was actually paid out (refund_breakdown). Before that: the amount split the way
     * the order was paid (gift card / voucher share, then wallet and card in proportion).
     *
     * @return array<int, array{kind: string, label: string, detail: ?string, amount: float}>
     */
    protected function refundSplit(EcommerceReturn $return, ?\App\Models\EcommerceOrder $order, float $amount): array
    {
        $parts = [];
        $add = function (string $kind, string $label, ?string $detail, float $amt) use (&$parts) {
            $amt = round($amt, 2);
            if ($amt <= 0.004) {
                return;
            }
            foreach ($parts as $i => $p) {
                if ($p['kind'] === $kind && $p['label'] === $label) {
                    $parts[$i]['amount'] = round($p['amount'] + $amt, 2);

                    return;
                }
            }
            $parts[] = ['kind' => $kind, 'label' => $label, 'detail' => $detail, 'amount' => $amt];
        };

        $adjustments = (array) ($return->adjustments ?: []);
        $breakdown = $adjustments['refund_breakdown'] ?? null;
        if ($return->refunded_at && is_array($breakdown)) {
            $add('gift_card', 'Gift Card', null, (float) ($breakdown['gift_card'] ?? 0));
            $add('voucher', 'Voucher', null, (float) ($breakdown['voucher'] ?? 0));
            $method = (string) ($breakdown['refund_method'] ?? $return->refund_method ?? '');
            $this->addMethodShare($add, $method, (float) ($breakdown['refund_method_amount'] ?? 0), $order);
        } else {
            if ($amount <= 0) {
                return [];
            }
            $split = $order
                ? \App\Services\OrderTenderRefundService::split($order, $amount)
                : ['gift_card' => 0.0, 'voucher' => 0.0, 'other' => $amount];
            $add('gift_card', 'Gift Card', null, (float) $split['gift_card']);
            $add('voucher', 'Voucher', null, (float) $split['voucher']);
            $this->addMethodShare($add, (string) ($return->refund_method ?: 'Original Payment Method'), (float) $split['other'], $order);
        }

        return $parts;
    }

    /** Adds the share refunded through $method; "original payment method" follows how the order was paid. */
    protected function addMethodShare(\Closure $add, string $method, float $amount, ?\App\Models\EcommerceOrder $order): void
    {
        if ($amount <= 0.004) {
            return;
        }
        $type = ReturnRefundService::methodType($method ?: 'Original Payment Method', $order);
        if ($type === 'wallet') {
            $add('wallet', 'Mecarvi Wallet', null, $amount);

            return;
        }
        if ($type === 'gift_card') {
            $add('gift_card', 'Store Credit', null, $amount);

            return;
        }
        if ($type === 'bank_transfer') {
            $add('bank', 'Bank Transfer', null, $amount);

            return;
        }

        $meta = $order && is_array($order->metadata) ? $order->metadata : [];
        $walletPaid = (float) ($meta['wallet_amount'] ?? 0);
        $otherPaid = (float) ($meta['wallet_secondary_amount'] ?? 0);
        if (! empty($meta['wallet_secondary_method']) && $walletPaid > 0 && $otherPaid > 0) {
            $walletShare = round($amount * $walletPaid / ($walletPaid + $otherPaid), 2);
            $add('wallet', 'Mecarvi Wallet', null, $walletShare);
            [$kind, $label, $detail] = $this->orderTender((string) $meta['wallet_secondary_method'], $meta);
            $add($kind, $label, $detail, $amount - $walletShare);

            return;
        }

        [$kind, $label, $detail] = $this->orderTender((string) optional($order)->payment_method, $meta);
        $add($kind, $label, $detail, $amount);
    }

    /** [kind, label, detail] for a payment method an order was paid with. */
    protected function orderTender(string $method, array $meta): array
    {
        $m = strtolower(trim($method));
        $last4 = (string) ($meta['card_last_four'] ?? $meta['card_last4'] ?? '');
        $last4 = preg_match('/^\d{4}$/', $last4) ? $last4 : '';
        $funding = strtolower((string) ($meta['card_funding'] ?? ''));
        $brand = strtolower((string) ($meta['card_brand'] ?? ''));

        return match (true) {
            $m === '' => ['card', 'Original Payment', null],
            str_contains($m, 'wallet') => ['wallet', 'Mecarvi Wallet', null],
            str_contains($m, 'paypal') => ['paypal', 'PayPal', null],
            str_contains($m, 'cashapp') || str_contains($m, 'cash app') => ['other', 'Cash App', null],
            str_contains($m, 'financ') => ['other', 'Financing', null],
            str_contains($m, 'voucher') => ['voucher', 'Voucher', null],
            str_contains($m, 'gift') => ['gift_card', 'Gift Card', null],
            in_array($m, ['card', 'stripe', 'saved_card', 'credit_card', 'debit_card'], true) || str_contains($m, 'card') || str_contains($m, 'visa') || str_contains($m, 'master') => [
                'card',
                $funding === 'debit' || $m === 'debit_card' ? 'Debit Card'
                    : ($funding === 'credit' || $m === 'credit_card' ? 'Credit Card'
                    : (in_array($brand, ['visa', 'mastercard', 'amex', 'discover'], true) ? ucfirst($brand) . ' Card' : 'Card')),
                $last4 !== '' ? 'xxxx' . $last4 : null,
            ],
            default => ['other', ucwords(str_replace('_', ' ', $m)), null],
        };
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
            if ($statusVal === 'returned') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['item_returned', 'item_received', 'inspection', 'resolution', 'refunded', 'completed']);
            } elseif ($statusVal === 'pending') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['pending', 'return_requested']);
            } elseif ($statusVal === 'approved') {
                $query->whereRaw('LOWER(status) = ?', ['approved']);
            } elseif ($statusVal === 'processing' || $statusVal === 'under review') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['processing', 'under_review', 'investigation', 'more_details_requested']);
            } elseif ($statusVal === 'completed') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['completed', 'refunded']);
            } elseif ($statusVal === 'declined') {
                $query->whereIn(\DB::raw('LOWER(status)'), ['declined', 'rejected', 'cancelled']);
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
                $like = '%' . strtolower($search) . '%';
                foreach (['return_number', 'order_number', 'customer_name', 'reason', 'rma_number', 'claim_type'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                }
                $q->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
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

    /** Activity log entry made by the system (notification sent, label issued, return completed). */
    protected function appendSystemLog(EcommerceReturn $return, string $action, array $details = []): void
    {
        $adjustments = is_array($return->adjustments) ? $return->adjustments : [];
        $adjustments['audit_log'][] = \App\Support\ReturnAuditContext::system($action, $details);
        $return->adjustments = $adjustments;
        $return->save();
    }

    /**
     * Append an entry to the return/refund audit log
     */
    protected function appendAuditLog(EcommerceReturn $return, string $action, array $details = []): void
    {
        $actor = auth()->user();
        $adjustments = is_array($return->adjustments) ? $return->adjustments : [];
        $log = isset($adjustments['audit_log']) && is_array($adjustments['audit_log']) ? $adjustments['audit_log'] : [];

        $entry = [
            'action' => $action,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name ?: 'Admin',
            'timestamp' => now()->toIso8601String(),
            'details' => $details,
        ] + \App\Support\ReturnAuditContext::fields(null, 'Admin');

        $log[] = $entry;
        $adjustments['audit_log'] = $log;
        $return->adjustments = $adjustments;
        $return->save();

        \Illuminate\Support\Facades\Log::info('Return/Refund Audit: ' . $action, [
            'return_id' => $return->id,
            'return_number' => $return->return_number,
            'refund_origin' => $return->refund_origin ?: 'return_refund',
            'actor_id' => $actor?->id,
            'details' => $details,
        ]);
    }

    /**
     * Log merchandise receipt at facility (Item Received stage)
     */
    public function markReceived(Request $request, $return)
    {
        $request->validate([
            'received_at' => 'nullable|date',
            'admin_note' => 'nullable|string|max:1000',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            ReturnRefundService::assertOpen($return);
            if (ReturnRefundService::isDirect($return)) {
                throw new ReturnRefundException('A direct refund claim has no returned item to receive.', 'not_a_return');
            }
            if (! in_array(ReturnRefundService::status($return), ['approved', 'item_returned'], true)) {
                throw new ReturnRefundException('Approve the return before logging the item as received.', 'not_approved');
            }

            $receivedAt = $request->filled('received_at') ? Carbon::parse($request->received_at) : now();

            $return->update([
                'status' => 'item_received',
                'return_status' => 'Item Received',
                'return_status_detail' => 'Returned merchandise received at facility, awaiting inspection.',
                'received_at' => $receivedAt,
                'admin_note' => $request->filled('admin_note') ? $request->admin_note : $return->admin_note,
            ]);

            $this->appendAuditLog($return, 'item_received', [
                'received_at' => $receivedAt->toIso8601String(),
                'admin_note' => $request->admin_note,
                'notification' => ReturnNotificationService::send($return, 'item_received', "Returned item received for {$return->return_number}", 'We received your returned item and will inspect it.'),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Merchandise receipt logged successfully.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    /**
     * Record inspection results for returned merchandise (Inspection stage)
     */
    public function recordInspection(Request $request, $return)
    {
        if ($request->filled('report')) {
            return $this->recordInspectionReport($request, $return);
        }

        $request->validate([
            'inspection_condition' => 'required|string|max:255',
            'inspection_notes' => 'nullable|string|max:2000',
            'inspection_evidence' => 'nullable|array|max:20',
            'inspection_evidence.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'items' => 'nullable|array',
            'items.*.order_item_id' => 'required_with:items|integer|distinct',
            'items.*.condition' => 'required_with:items|string|max:255',
            'items.*.accepted_qty' => 'required_with:items|integer|min:0',
            'items.*.notes' => 'nullable|string|max:1000',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            ReturnRefundService::assertOpen($return);
            if (ReturnRefundService::isDirect($return)) {
                throw new ReturnRefundException('A direct refund claim has no returned item to inspect.', 'not_a_return');
            }
            if (! $return->received_at) {
                throw new ReturnRefundException('Log the returned item as received before recording the inspection.', 'not_received');
            }

            $evidence = is_array($return->inspection_evidence) ? $return->inspection_evidence : [];
            if ($request->hasFile('inspection_evidence')) {
                $files = is_array($request->file('inspection_evidence'))
                    ? $request->file('inspection_evidence')
                    : [$request->file('inspection_evidence')];
                foreach ($files as $file) {
                    if ($file && $file->isValid()) {
                        $path = $file->store('returns/inspection', 'public');
                        $evidence[] = asset('storage/' . $path);
                    }
                }
            }

            // Each item has its own result; only the accepted quantity is refunded or replaced.
            $results = collect($request->input('items', []))->keyBy(fn ($i) => (int) $i['order_item_id']);
            $items = array_map(function ($it) use ($results) {
                $result = $results->get((int) ($it['order_item_id'] ?? 0));
                if (! $result) {
                    return $it;
                }
                $qty = (int) ($it['quantity'] ?? $it['qty'] ?? 1);
                if ((int) $result['accepted_qty'] > $qty) {
                    throw new ReturnRefundException('The accepted quantity cannot be more than the returned quantity.', 'accepted_too_high');
                }

                return array_merge($it, ['conditionStatus' => $result['condition'], 'conditionNote' => $result['notes'] ?? null, 'accepted_qty' => (int) $result['accepted_qty']]);
            }, (array) ($return->return_items ?: []));
            if ($results->keys()->diff(collect($items)->map(fn ($i) => (int) ($i['order_item_id'] ?? 0)))->isNotEmpty()) {
                throw new ReturnRefundException('An inspected item does not belong to this return.', 'unknown_item');
            }

            $return->update([
                'return_items' => $items,
                'status' => 'inspection',
                'return_status' => 'Inspection',
                'return_status_detail' => 'Merchandise inspected: ' . $request->inspection_condition,
                'inspection_condition' => $request->inspection_condition,
                'inspection_notes' => $request->inspection_notes,
                'inspection_evidence' => $evidence,
            ]);

            $this->appendAuditLog($return, 'inspection_recorded', [
                'condition' => $request->inspection_condition,
                'notes' => $request->inspection_notes,
                'evidence_count' => count($evidence),
                'items' => $results->values()->all(),
                'notification' => ReturnNotificationService::send($return, 'inspected', "Returned item inspected for {$return->return_number}", 'Your returned item was inspected. We will now complete your request.'),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Inspection results recorded successfully.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    /**
     * Save the full Return Inspection popup (per-product findings, checklist, evidence, result).
     */
    protected function recordInspectionReport(Request $request, $return)
    {
        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            ReturnRefundService::assertOpen($return);
            if (ReturnRefundService::isDirect($return)) {
                throw new ReturnRefundException('A direct refund claim has no returned item to inspect.', 'not_a_return');
            }
            if (! $return->received_at) {
                throw new ReturnRefundException('Log the returned item as received before recording the inspection.', 'not_received');
            }
            if (ReturnRefundService::payoutStarted($return)) {
                throw new ReturnRefundException('A payout was already started for this request. The inspection can no longer change.', 'payout_started');
            }
            if (filled($return->inspection_report)) {
                throw new ReturnRefundException('This return has already been inspected. A submitted inspection can only be viewed.', 'already_inspected');
            }

            $actor = $request->user();
            [$report, $items, $evidence] = ReturnInspectionService::build($request, $return, $actor);
            $resultLabel = ReturnInspectionService::RESULTS[$report['result']];
            $again = filled($return->inspection_report);

            $return->update([
                'return_items' => $items,
                'status' => 'inspection',
                'return_status' => 'Inspection',
                'return_status_detail' => mb_substr("Merchandise inspected: {$resultLabel}. Recommended: {$report['recommended_action']}.", 0, 255),
                'inspection_condition' => $resultLabel,
                'inspection_notes' => $report['details'],
                'inspection_evidence' => $evidence,
                'inspection_report' => $report,
            ]);

            $this->appendAuditLog($return, $again ? 'inspection_updated' : 'inspection_recorded', [
                'result' => $resultLabel,
                'issue_verified' => ReturnInspectionService::ISSUE_VERIFIED[$report['issue_verified']],
                'disposition' => $report['disposition'],
                'recommended_action' => $report['recommended_action'],
                'inspected_by' => $report['inspected_by'],
                'inspected_at' => $report['inspection_date'] . ' ' . $report['inspection_time'],
                'products' => collect($report['products'])->map(fn ($p) => [
                    'received_qty' => $p['received_qty'],
                    'condition' => $p['condition'],
                    'score' => $p['score'],
                ])->all(),
                'evidence_count' => count($evidence),
                'notification' => $again ? null : ReturnNotificationService::send($return, 'inspected', "Returned item inspected for {$return->return_number}", "Your returned item was inspected ({$resultLabel}). We will now complete your request."),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Inspection submitted successfully.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    /**
     * Update return status
     */
    public function updateStatus(Request $request, $return)
    {
        $request->validate([
            'status' => 'required|in:pending,return_requested,under_review,investigation,approved,rejected,declined,item_returned,item_received,inspection,resolution,completed,refunded,processing,more_details_requested',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            $to = $request->status;
            if (in_array($to, ['approved', 'declined', 'rejected', 'item_received', 'more_details_requested'], true)) {
                throw new ReturnRefundException('Use the ' . str_replace('_', ' ', $to) . ' action for this, so its details are recorded.', 'use_action');
            }
            // Money only moves through approve(); a refunded request can only be closed.
            if ($to === 'refunded') {
                throw new ReturnRefundException('Use Approve Refund to issue a refund.', 'use_approve');
            }
            if ($to === 'completed') {
                if (ReturnRefundService::status($return) !== 'refunded') {
                    throw new ReturnRefundException('Only a refunded request can be marked completed.', 'not_refunded');
                }
            } else {
                ReturnRefundService::assertOpen($return);
                if (ReturnRefundService::payoutStarted($return)) {
                    throw new ReturnRefundException('A payout was already started for this request. Finish the refund first.', 'payout_started');
                }
                $direct = ReturnRefundService::isDirect($return);
                if ($direct && in_array($to, ['item_returned', 'item_received', 'inspection', 'resolution'], true)) {
                    throw new ReturnRefundException('This status is only for returns.', 'not_a_return');
                }
                if (! $direct && in_array($to, ['item_returned', 'item_received'], true) && ! in_array(ReturnRefundService::status($return), ['approved', 'item_returned'], true)) {
                    throw new ReturnRefundException('Approve the return first.', 'not_approved');
                }
                if (! $direct && in_array($to, ['inspection', 'resolution'], true) && ! $return->received_at) {
                    throw new ReturnRefundException('Log the returned item as received first.', 'not_received');
                }
                if (! $direct && $to === 'resolution' && ! filled($return->inspection_condition)) {
                    throw new ReturnRefundException('Record the inspection result first.', 'not_inspected');
                }
                // A decided case does not go back to review.
                if (in_array($to, array_merge(ReturnRefundService::REVIEW_STATUSES, ['investigation']), true)
                    && ! in_array(ReturnRefundService::status($return), array_merge(ReturnRefundService::REVIEW_STATUSES, ['investigation']), true)) {
                    throw new ReturnRefundException('This request was already decided.', 'already_decided');
                }
                if (! $direct && $to === 'investigation') {
                    throw new ReturnRefundException('Investigation is only for refund claims.', 'not_a_claim');
                }
            }

            $oldStatus = $return->status;
            $newStatus = $request->status;
            $payload = ['status' => $newStatus];

            if ($newStatus === 'approved') {
                $payload['approved_at'] = now();
                $payload['return_status'] = 'Approved';
            } elseif ($newStatus === 'item_returned') {
                $payload['return_status'] = 'Item Returned';
            } elseif ($newStatus === 'item_received') {
                $payload['received_at'] = $return->received_at ?: now();
                $payload['return_status'] = 'Item Received';
                $payload['return_status_detail'] = 'Returned merchandise received at facility.';
            } elseif ($newStatus === 'inspection') {
                $payload['return_status'] = 'Inspection';
            } elseif ($newStatus === 'investigation') {
                $payload['return_status'] = 'Investigation';
            } elseif ($newStatus === 'under_review') {
                $payload['return_status'] = 'Under Review';
            } elseif (in_array($newStatus, ['completed', 'refunded'], true)) {
                $payload['return_status'] = 'Completed';
            } elseif (in_array($newStatus, ['declined', 'rejected'], true)) {
                $payload['return_status'] = 'Declined';
            }

            $payload['return_status'] ??= ucwords(str_replace('_', ' ', $newStatus));
            $return->update($payload);
            [$event, $body] = match ($newStatus) {
                'under_review', 'processing' => ['under_review', 'Our team is reviewing your request.'],
                'investigation' => ['investigation', 'Our team is investigating your claim.'],
                'item_returned' => ['item_returned', 'Your return shipment was recorded.'],
                'completed' => ['completed', 'Your request is complete.'],
                default => [null, null],
            };
            $this->appendAuditLog($return, 'status_updated', [
                'from' => $oldStatus,
                'to' => $newStatus,
                'notification' => $event && $oldStatus !== $newStatus ? ReturnNotificationService::send($return, $event, "Update on {$return->return_number}", $body) : null,
            ]);

            return response()->json([
                'success' => true,
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    /**
     * Process return approval and refund
     */
    public function approve(Request $request, $return)
    {
        $isReturnAuthorization = $request->boolean('is_return_authorization', false) || $request->get('type') === 'return_authorization';

        return $this->guarded($return, fn (EcommerceReturn $return) => $isReturnAuthorization
            ? $this->authorizeReturn($request, $return)
            : $this->processRefund($request, $return));
    }

    /**
     * Return approval never processes the refund or sets deductions; it only authorizes merchandise return.
     */
    protected function authorizeReturn(Request $request, EcommerceReturn $return)
    {
        ReturnRefundService::assertOpen($return);
        if (ReturnRefundService::isDirect($return)) {
            throw new ReturnRefundException('A direct refund claim has no item to return.', 'not_a_return');
        }
        if (! in_array(ReturnRefundService::status($return), ReturnRefundService::REVIEW_STATUSES, true) || $return->received_at) {
            throw new ReturnRefundException('This return has already been approved.', 'already_approved');
        }

        $request->validate([
            'rma_number' => 'nullable|string|max:100',
            'return_method' => 'nullable|string|max:150',
            'who_pays_shipping' => 'nullable|in:customer,mecarvi',
            'admin_note' => 'nullable|string|max:1000',
            'return_window_days' => 'nullable|integer|min:1|max:365',
            'instructions' => 'nullable|string|max:3000',
            'return_address' => 'nullable|string|max:1000',
            'files' => 'nullable|array|max:1',
            'estimated_fees' => 'nullable|array',
            'estimated_fees.*' => 'numeric|min:0|max:1000000',
            'label_carrier' => 'nullable|string|max:100',
            'label_tracking_number' => 'nullable|string|max:100',
            'label_shipping_speed' => 'nullable|string|max:100',
            // One decision per requested item, in the order of return_items.
            'item_decisions' => 'nullable|array',
            'item_decisions.*' => 'in:approved,declined',
        ]);
        $settings = ReturnSettingsService::get();

        // Items the admin declined stay on the request but are not returned or refunded.
        $returnItems = array_values((array) ($return->return_items ?: []));
        $decisions = array_values((array) $request->input('item_decisions', []));
        $declinedNames = [];
        if ($decisions !== []) {
            if (count($decisions) !== count($returnItems)) {
                throw new ReturnRefundException('Choose Approve or Decline for every item.', 'item_decisions_incomplete');
            }
            if (! in_array('approved', $decisions, true)) {
                throw new ReturnRefundException('Approve at least one item, or decline the whole request instead.', 'nothing_approved');
            }
            foreach ($returnItems as $i => $it) {
                $returnItems[$i] = array_merge((array) $it, ['decision' => $decisions[$i]]);
                if ($decisions[$i] === 'declined') {
                    $declinedNames[] = $it['productName'] ?? $it['product_name'] ?? $it['name'] ?? 'Item';
                }
            }
        }
        $rmaNumber = $request->get('rma_number') ?: ($return->rma_number ?: ($settings['rmaPrefix'] . now()->format('Y') . '-' . str_pad($return->id, 5, '0', STR_PAD_LEFT)));
        if (EcommerceReturn::where('rma_number', $rmaNumber)->where('id', '!=', $return->id)->exists()) {
            throw new ReturnRefundException("The RMA number {$rmaNumber} is already used.", 'rma_used');
        }
        $returnMethod = $request->get('return_method', $return->return_method ?: 'Ship to Mecarvi');
        $whoPaysShipping = $request->get('who_pays_shipping', $return->who_pays_shipping ?: ($settings['returnShippingResponsibility'] === 'Customer' ? 'customer' : 'mecarvi'));
        $adminNote = $request->get('admin_note', $return->admin_note);
        $returnWindowDays = max(1, (int) ($request->get('return_window_days') ?: $settings['customerReturnDeadlineDays']));

        $updateData = [
            'status' => 'approved',
            'return_status' => 'Approved',
            'return_status_detail' => 'Return authorized. Customer sent RMA and shipping instructions.',
            'rma_number' => $rmaNumber,
            'return_method' => $returnMethod,
            'who_pays_shipping' => $whoPaysShipping,
            'admin_note' => $adminNote,
            'approved_at' => now(),
            'approved_by' => optional(auth()->user())->name ?: 'Admin',
            'return_address' => $request->get('return_address') ?: ReturnSettingsService::address(),
            'return_window_days' => $returnWindowDays,
            'return_window_deadline' => now()->addDays($returnWindowDays),
        ];
        if ($decisions !== []) {
            $updateData['return_items'] = $returnItems;
        }

        // The label the customer prints, and the fees announced now; the real fees are decided after inspection.
        $label = \App\Services\ReplacementEvidenceService::store($request, 1, 'return_labels');
        if ($label) {
            $updateData['return_shipping_label_urls'] = array_merge((array) ($return->return_shipping_label_urls ?: []), $label);
        }
        $fees = array_intersect_key((array) $request->input('estimated_fees', []), array_flip(['restockingFee', 'returnShippingCost', 'otherFee', 'refundableTax']));
        if (array_sum($fees) > 0) {
            $updateData['adjustments'] = array_merge((array) ($return->adjustments ?: []), ['estimated_fees' => array_map(fn ($v) => round((float) $v, 2), $fees)]);
        }
        // Carrier and tracking number of the prepaid label, shown to the customer when Mecarvi pays.
        if ($whoPaysShipping === 'mecarvi' && ($request->filled('label_carrier') || $request->filled('label_tracking_number') || $request->filled('label_shipping_speed'))) {
            $updateData['adjustments'] = array_merge($updateData['adjustments'] ?? (array) ($return->adjustments ?: []), ['return_label' => [
                'carrier' => trim((string) $request->get('label_carrier')) ?: null,
                'tracking_number' => trim((string) $request->get('label_tracking_number')) ?: null,
                'shipping_speed' => trim((string) $request->get('label_shipping_speed')) ?: null,
            ]]);
        }
        // The return notes the customer sees on the request.
        if ($request->filled('instructions')) {
            $updateData['adjustments'] = array_merge($updateData['adjustments'] ?? (array) ($return->adjustments ?: []), ['return_notes' => trim((string) $request->get('instructions'))]);
        }

        $return->update($updateData);
        $this->appendAuditLog($return, 'return_authorized', [
            'rma_number' => $rmaNumber,
            'return_method' => $returnMethod,
            'who_pays_shipping' => $whoPaysShipping,
            'return_window_days' => $returnWindowDays,
            'estimated_fees' => $fees,
            'declined_items' => $declinedNames,
            'shipping_label' => $label[0] ?? null,
            'notification' => ReturnNotificationService::send(
                $return,
                'approved',
                "Return {$return->return_number} approved",
                "Your return was approved. RMA number: {$rmaNumber}. Return method: {$returnMethod}. Return shipping is paid by "
                    . ($whoPaysShipping === 'mecarvi' ? 'Mecarvi' : 'you') . ". Please return the item by {$return->return_window_deadline->format('M d, Y')} to:\n{$return->return_address}"
                    . ($declinedNames ? "\n\nNot approved for return: " . implode(', ', $declinedNames) . '. Please keep these items.' : '')
                    . ($request->filled('instructions') ? "\n\n" . $request->get('instructions') : '')
            ),
        ]);
        $this->appendSystemLog($return, 'approval_notification_sent');
        if ($label || ($whoPaysShipping === 'mecarvi' && $request->filled('label_tracking_number'))) {
            $this->appendSystemLog($return, 'return_label_issued', ['tracking_number' => $request->get('label_tracking_number')]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Return request authorized successfully.',
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Pay out a direct claim, or a return whose item has been received and inspected.
     */
    protected function processRefund(Request $request, EcommerceReturn $return)
    {
        $request->validate([
            'approved_amount' => 'nullable|numeric|min:0.01',
            'refund_amount' => 'nullable|numeric',
            'refund_method' => 'nullable|string|max:100',
            'manual_payout_confirmed' => 'nullable|boolean',
            'manual_payout_reference' => 'nullable|string|max:150',
        ]);

        ReturnRefundService::assertOpen($return);
        ReturnRefundService::assertReceivedAndInspected($return);

        $actor = auth()->user();
        $refundMethod = (string) ($request->get('refund_method') ?: $return->refund_method ?: 'Original Payment Method');
        $methodType = ReturnRefundService::methodType($refundMethod, $return->order);
        $adminNote = $request->get('admin_note', $return->admin_note);

        if ($methodType === 'replacement') {
            return $this->resolveWithReplacement($request, $return, $adminNote);
        }

        $adjustments = ReturnRefundService::mergeAdjustments($return, $request->get('adjustments'));
        $max = ReturnRefundService::maxRefund($return, $adjustments);
        $approvedAmount = $request->filled('approved_amount')
            ? round((float) $request->approved_amount, 2)
            : ($request->filled('refund_amount') ? round((float) $request->refund_amount, 2) : $max);

        $settings = ReturnSettingsService::get();
        $threshold = (float) $settings['highValueRefundThreshold'];
        if ($threshold > 0 && $approvedAmount >= $threshold && ! $actor?->isSuperAdmin()) {
            throw new ReturnRefundException('A refund of $' . number_format($approvedAmount, 2) . ' needs senior admin approval.', 'senior_approval_required', 403);
        }
        if (! $settings['allowPartialRefunds'] && ! ReturnRefundService::isDirect($return) && $approvedAmount < $max - 0.009) {
            throw new ReturnRefundException('Partial refunds are turned off in the return settings.', 'partial_disabled');
        }

        // A payout already went out on an earlier try that did not finish: complete it, never pay again.
        $paid = $adjustments['refund_payout'] ?? null;
        if ($paid) {
            $approvedAmount = (float) $paid['amount'];
            $refundMethod = $paid['method'];
        } else {
            if ($max <= 0 || $approvedAmount <= 0) {
                throw new ReturnRefundException('There is nothing left to refund for this request.', 'nothing_to_refund');
            }
            if ($approvedAmount > $max + 0.009) {
                throw new ReturnRefundException('The refund cannot be more than $' . number_format($max, 2) . ' for this request.', 'amount_too_high');
            }
        }

        // Gift cards and vouchers never mix with the wallet: the share of this refund that was paid with a
        // gift card / voucher goes back to that gift card / voucher. Only the rest uses $refundMethod.
        $split = $paid['split'] ?? ($return->order
            ? \App\Services\OrderTenderRefundService::split($return->order, $approvedAmount)
            : ['gift_card' => 0.0, 'voucher' => 0.0, 'other' => $approvedAmount]);
        $methodAmount = (float) $split['other'];

        // Send the money first. If this fails nothing else changes and the request stays open.
        if (! $paid) {
            $payout = ReturnRefundService::payout(
                $return,
                $methodType,
                $methodAmount,
                $request->boolean('manual_payout_confirmed'),
                $request->get('manual_payout_reference')
            );
            $paid = [
                'amount' => $approvedAmount,
                'method' => $refundMethod,
                'split' => $split,
                'status' => $payout['status'],
                'reference' => $payout['reference'],
                'at' => now()->toIso8601String(),
            ];
            $adjustments['refund_payout'] = $paid;
            $before = (array) ($return->adjustments ?: []);
            foreach (['restockingFee', 'originalShippingCost', 'returnShippingCost', 'otherFee'] as $feeKey) {
                if ((float) ($before[$feeKey] ?? 0) !== (float) ($adjustments[$feeKey] ?? 0)) {
                    $adjustments['audit_log'][] = ['action' => 'fee_adjusted', 'actor_id' => $actor?->id, 'actor_name' => $actor?->name ?: 'Admin', 'timestamp' => now()->toIso8601String(), ...\App\Support\ReturnAuditContext::fields(null, 'Admin'), 'details' => ['fee' => $feeKey, 'from' => (float) ($before[$feeKey] ?? 0), 'to' => (float) ($adjustments[$feeKey] ?? 0)]];
                }
            }
            if ($return->refund_method && strcasecmp((string) $return->refund_method, $refundMethod) !== 0) {
                $adjustments['audit_log'][] = ['action' => 'refund_method_changed', 'actor_id' => $actor?->id, 'actor_name' => $actor?->name ?: 'Admin', 'timestamp' => now()->toIso8601String(), ...\App\Support\ReturnAuditContext::fields(null, 'Admin'), 'details' => ['from' => $return->refund_method, 'to' => $refundMethod]];
            }
            unset($adjustments['payout_unknown']);
            $return->update(['adjustments' => $adjustments]);
        }

        // Gift card / voucher share back to where it came from.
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
        $breakdown = [
            'gift_card' => $tenderBack['gift_card'],
            'voucher' => $tenderBack['voucher'],
            'refund_vouchers' => $refundVouchers,
            'refund_method' => $refundMethod,
            'refund_method_amount' => $methodAmount,
        ];
        $adjustments['refund_breakdown'] = $breakdown + [
            'gateway_refund_id' => $paid['reference'],
            'payout_status' => $paid['status'],
        ];

        $return->update([
            'status' => 'refunded',
            'return_status' => 'Refunded',
            'return_status_detail' => ReturnRefundService::isDirect($return)
                ? 'Refund claim approved. Refund issued.'
                : 'Items received and inspected. Refund processed.',
            'approved_at' => $return->approved_at ?: now(),
            'approved_by' => $actor?->name ?: 'Admin',
            'refund_amount' => $approvedAmount,
            'approved_amount' => $approvedAmount,
            'items_subtotal' => ReturnRefundService::isDirect($return) ? $return->items_subtotal : ReturnRefundService::requestedAmount($return),
            'refund_method' => $refundMethod,
            'adjustments' => $adjustments,
            'admin_note' => $adminNote,
            'refunded_at' => now(),
        ]);

        // The refund of a cancelled order is now sent: the order says so too.
        if ($return->claim_type === 'order_cancellation' && $return->order) {
            $cancelled = $return->order->fresh();
            $back = $approvedAmount + (float) (((array) $cancelled->metadata)['wallet_restored_amount'] ?? 0);
            $cancelled->update([
                'payment_status' => $back >= (float) $cancelled->total_amount - 0.009 ? 'refunded' : 'partially_refunded',
                'metadata' => array_merge((array) $cancelled->metadata, ['refund_status' => 'Refunded']),
            ]);
            $return->unsetRelation('order');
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

        // The refund email has its own template; the panel is always told.
        $refundNotice = ReturnNotificationService::send($return, 'refunded', "Refund issued for {$return->return_number}", 'We refunded $' . number_format($approvedAmount, 2) . " ({$refundMethod}).", false);
        try {
                $email = optional($return->user)->email ?: optional($return->order)->customer_email;
                if ($email) {
                    $service = app(\App\Services\EmailNotificationService::class);
                    $payload = [
                        'customer_name' => $return->customer_name ?: optional($return->user)->name ?: 'Customer',
                        'customer_email' => $email,
                        'order_number' => $return->order_number,
                        'return_number' => $return->return_number,
                        'amount' => '$' . number_format($approvedAmount, 2),
                        'refund_method' => ucwords(str_replace('_', ' ', $refundMethod)),
                        'refund_date' => now()->format('M j, Y'),
                    ];
                    $service->sendEvent('order_refunded', $payload, $email, null, true, ['about' => $return->order, 'once' => 'return-' . $return->id]);
                }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending return refund emails: ' . $e->getMessage());
        }

        $this->appendAuditLog($return, 'refund_approved', [
            'approved_amount' => $approvedAmount,
            'refund_method' => $refundMethod,
            'payout_status' => $paid['status'],
            'payout_reference' => $paid['reference'],
            'deductions' => ReturnRefundService::isDirect($return) ? 0 : ReturnRefundService::deductions($adjustments),
            'notification' => $refundNotice,
        ]);
        $this->appendSystemLog($return, 'return_completed', ['approved_amount' => $approvedAmount]);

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
            'refund_breakdown' => $breakdown,
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Resolve an inspected return with a replacement order. No money is refunded.
     */
    protected function resolveWithReplacement(Request $request, EcommerceReturn $return, ?string $adminNote)
    {
        if (ReturnRefundService::isDirect($return)) {
            throw new ReturnRefundException('A direct refund claim cannot be resolved with a replacement.', 'not_a_return');
        }
        if (ReturnRefundService::payoutStarted($return)) {
            throw new ReturnRefundException('A payout was already started for this request. Finish the refund instead.', 'payout_started');
        }

        if (! ReturnSettingsService::get()['allowReplacements']) {
            throw new ReturnRefundException('Replacements are turned off in the return settings.', 'replacement_disabled');
        }
        $replacement = ReturnRefundService::createReplacement($return, auth()->user(), $adminNote);
        $orderNumber = $replacement->replacementOrder?->order_number;
        $this->appendAuditLog($return, 'replacement_created', [
            'request_number' => $replacement->request_number,
            'replacement_order_number' => $orderNumber,
        ]);
        $this->appendSystemLog($return, 'return_completed', ['replacement_order_number' => $orderNumber]);

        if ($request->boolean('notify_customer', true)) {
            app(\App\Services\ReplacementNotificationService::class)->notifyCustomer(
                $replacement,
                $replacement->status,
                "Replacement {$replacement->request_number} Approved",
                "Your replacement order {$orderNumber} has been created with a \$0.00 balance."
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Replacement order {$orderNumber} created. No money was refunded.",
            'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
        ]);
    }

    /**
     * Decline return/refund request
     */
    public function decline(Request $request, $return)
    {
        $request->validate([
            'reason' => 'nullable|string|max:255',
            'decline_reason' => 'nullable|string|max:255',
            'admin_note' => 'nullable|string|max:1000',
            'decline_details' => 'nullable|string|max:1000',
            'next_steps' => 'nullable|string|max:1000',
            'inspection_evidence' => 'nullable|array|max:20',
            'inspection_evidence.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            ReturnRefundService::assertOpen($return);
            if (ReturnRefundService::payoutStarted($return)) {
                throw new ReturnRefundException('A payout was already started for this request. Finish the refund first.', 'payout_started');
            }

            $reason = trim((string) ($request->reason ?: $request->decline_reason));
            if ($reason === '') {
                throw new ReturnRefundException('A decline reason is mandatory.', 'reason_required');
            }
            if (filled($return->inspection_condition) && trim((string) $request->decline_details) === '') {
                throw new ReturnRefundException('Please explain why the returned item was not accepted.', 'details_required');
            }
            $evidence = is_array($return->inspection_evidence) ? $return->inspection_evidence : [];
            if ($request->hasFile('inspection_evidence')) {
                $files = is_array($request->file('inspection_evidence'))
                    ? $request->file('inspection_evidence')
                    : [$request->file('inspection_evidence')];
                foreach ($files as $file) {
                    if ($file && $file->isValid()) {
                        $path = $file->store('returns/inspection', 'public');
                        $evidence[] = asset('storage/' . $path);
                    }
                }
            }

            $return->update([
                'status' => 'declined',
                'return_status' => 'Declined',
                'return_status_detail' => $reason,
                'admin_note' => $request->filled('admin_note') ? $request->admin_note : $return->admin_note,
                'cancellation_reason' => $reason,
                'decline_reason' => $reason,
                'decline_details' => $request->decline_details,
                'inspection_evidence' => $evidence,
                'cancelled_at' => now(),
            ] + ($request->filled('next_steps') ? ['adjustments' => array_merge((array) ($return->adjustments ?: []), ['decline_next_steps' => trim((string) $request->next_steps)])] : []));

            $this->appendAuditLog($return, 'request_declined', [
                'reason' => $reason,
                'details' => $request->decline_details,
                'notification' => ReturnNotificationService::send($return, 'declined', "Request {$return->return_number} declined", trim("Your request was declined. Reason: {$reason}. " . $request->decline_details . ($request->filled('next_steps') ? "\n\nWhat you can do: " . trim((string) $request->next_steps) : '')), $request->boolean('notify_customer', true)),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Refund request declined successfully',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    /**
     * Answer the customer's request to cancel an approved return (Order Return Cancellation Request popup).
     * Accept cancels the return; decline keeps it approved. The note is sent to the customer.
     */
    protected function decideCancellation(Request $request, $return, string $decision)
    {
        $request->validate([
            'note' => ($decision === 'decline' ? 'required' : 'nullable') . '|string|max:2000',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request, $decision) {
            $adjustments = (array) ($return->adjustments ?: []);
            $pending = (array) ($adjustments['cancellation_request'] ?? []);
            if (($pending['status'] ?? null) !== 'pending') {
                throw new ReturnRefundException('There is no open cancellation request on this return.', 'no_cancellation_request');
            }
            ReturnRefundService::assertOpen($return);

            $note = trim((string) $request->get('note'));
            $adjustments['cancellation_request'] = array_merge($pending, [
                'status' => $decision === 'accept' ? 'accepted' : 'declined',
                'decided_at' => now()->toIso8601String(),
                'decided_by' => optional(auth()->user())->name ?: 'Admin',
                'admin_message' => $note ?: null,
            ]);

            $update = ['adjustments' => $adjustments];
            if ($decision === 'accept') {
                if ($return->received_at || ReturnRefundService::payoutStarted($return)) {
                    throw new ReturnRefundException('The items were already received, so the return can no longer be cancelled.', 'already_received');
                }
                $update += [
                    'status' => 'cancelled',
                    'return_status' => 'Cancelled',
                    'return_status_detail' => 'Cancelled at the customer\'s request.',
                    'cancellation_reason' => $pending['reason'] ?? 'Cancelled by customer',
                    'cancellation_details' => $pending['details'] ?? null,
                    'cancelled_at' => now(),
                ];
            } else {
                $update['return_status_detail'] = 'Cancellation request declined. The return is still approved.';
            }
            $return->update($update);

            $this->appendAuditLog($return, $decision === 'accept' ? 'cancellation_accepted' : 'cancellation_declined', [
                'reason' => $pending['reason'] ?? null,
                'note' => $note ?: null,
                'notification' => ReturnNotificationService::send(
                    $return,
                    $decision === 'accept' ? 'cancelled' : 'cancellation_declined',
                    $decision === 'accept'
                        ? "Return {$return->return_number} cancelled"
                        : "Cancellation of return {$return->return_number} declined",
                    ($decision === 'accept'
                        ? 'Your return was cancelled as you asked. You can keep the items.'
                        : 'Your request to cancel this return was declined. The return is still approved; please send the items back as instructed.')
                        . ($note !== '' ? "\n\n{$note}" : '')
                ),
            ]);

            return response()->json([
                'success' => true,
                'message' => $decision === 'accept' ? 'Return cancelled.' : 'Cancellation request declined.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    public function acceptCancellation(Request $request, $return)
    {
        return $this->decideCancellation($request, $return, 'accept');
    }

    public function declineCancellation(Request $request, $return)
    {
        return $this->decideCancellation($request, $return, 'decline');
    }

    /**
     * Get aggregate statistics for return & refund requests
     */
    public function stats()
    {
        $amountExpr = 'COALESCE(NULLIF(approved_amount, 0), refund_amount, 0)';

        $totalOrdersCount = EcommerceReturn::count();

        $lifetimeRefundTotal = (float) EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ReturnRefundService::PAID_STATUSES)
            ->sum(\DB::raw($amountExpr));

        $pendingQuery = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['pending', 'return_requested']);
        $pendingCount = (clone $pendingQuery)->count();
        $pendingAmount = (float) $pendingQuery->sum(\DB::raw($amountExpr));

        $approvedQuery = EcommerceReturn::whereRaw('LOWER(status) = ?', ['approved']);
        $approvedCount = (clone $approvedQuery)->count();
        $approvedAmount = (float) $approvedQuery->sum(\DB::raw($amountExpr));

        $declinedQuery = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['declined', 'rejected', 'cancelled']);
        $declinedCount = (clone $declinedQuery)->count();
        $declinedAmount = (float) $declinedQuery->sum(\DB::raw($amountExpr));

        $processingCount = EcommerceReturn::whereIn(\DB::raw('LOWER(status)'), ['processing', 'under_review', 'investigation', 'more_details_requested'])->count();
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

        $old = $return->admin_note;
        $return->update(['admin_note' => $request->note]);
        $this->appendAuditLog($return, 'admin_note_updated', ['from' => $old, 'to' => $request->note]);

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
        $request->validate([
            'message' => 'required_without:admin_note|nullable|string|max:1000',
            'admin_note' => 'nullable|string|max:1000',
            'requested_info' => 'nullable|array|max:20',
            'requested_info.*' => 'string|max:255',
        ]);

        return $this->guarded($return, function (EcommerceReturn $return) use ($request) {
            ReturnRefundService::assertOpen($return);
            if (ReturnRefundService::payoutStarted($return)) {
                throw new ReturnRefundException('A payout was already started for this request. Finish the refund first.', 'payout_started');
            }

            if (! in_array(ReturnRefundService::status($return), array_merge(ReturnRefundService::REVIEW_STATUSES, ['investigation']), true)) {
                throw new ReturnRefundException('This request was already decided.', 'already_decided');
            }
            $message = (string) ($request->get('message') ?: $request->get('admin_note'));
            $requestedInfo = $request->get('requested_info') ?: [$message];

            $return->update([
                'status' => 'more_details_requested',
                'return_status' => 'More Details Requested',
                'return_status_detail' => $message,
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

            $this->appendAuditLog($return, 'more_info_requested', [
                'message' => $message,
                'notification' => ReturnNotificationService::send($return, 'more_info', "More information needed for {$return->return_number}", $message, false),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Requested more details from customer successfully.',
                'data' => $this->transformReturn($return->fresh(['order.items.product', 'user'])),
            ]);
        });
    }

    public function getSettings()
    {
        return response()->json(['success' => true, 'data' => ReturnSettingsService::get()]);
    }

    public function saveSettings(Request $request)
    {
        $saved = ReturnSettingsService::save($request->validate(ReturnSettingsService::rules()));

        return response()->json(['success' => true, 'message' => 'Return and refund settings updated successfully.', 'data' => $saved]);
    }
}
