<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Exceptions\OrderRuleException;
use App\Services\EmailNotificationService;
use App\Services\OrderStatusChangeService;
use App\Services\OrderStatusService;
use App\Services\ReplacementOrderService;
use App\Support\CentralAccountNumber;
use App\Support\OrderStatus;
use Illuminate\Http\Request;

class AdminOrderController extends Controller
{
    private const DETAIL = ['user', 'items.product', 'proofs.comments', 'verifications', 'statusEvents.user', 'transactions'];

    /**
     * Display all orders (admin only)
     */
    public function index(Request $request)
    {
        try {
            $query = EcommerceOrder::with(['user', 'items.product', 'proofs', 'verifications', 'statusEvents']);

            if ($request->has('status') && $request->status && $request->status !== 'all') {
                $query->whereIn('status', self::statusGroup(strtolower(trim((string) $request->status))));
            }

            if ($request->has('search') && $request->search) {
                $search = trim((string) $request->search);
                $query->where(function ($q) use ($search) {
                    // Capital letters make no difference, and "#ORD-..." finds the order too.
                    $like = '%' . mb_strtolower(ltrim($search, '#')) . '%';
                    foreach (['order_number', 'customer_name', 'customer_email', 'customer_phone', 'shipping_address', 'company_name', 'tracking_number'] as $column) {
                        $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                    }
                    $q->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]))
                      ->orWhereHas('items', fn ($i) => $i->whereRaw('LOWER(product_name) LIKE ?', [$like])->orWhereRaw('LOWER(product_sku) LIKE ?', [$like]));
                });
            }

            if ($request->filled('payment') && $request->payment !== 'all') {
                self::filterPayment($query, strtolower((string) $request->payment));
            }
            if ($request->filled('fulfillment') && $request->fulfillment !== 'all') {
                $query->whereRaw('LOWER(shipping_method) LIKE ?', ['%' . strtolower((string) $request->fulfillment) . '%']);
            }

            if ($request->has('date_from') && $request->date_from) {
                $query->whereDate('created_at', '>=', $request->date_from);
            }

            if ($request->has('date_to') && $request->date_to) {
                $query->whereDate('created_at', '<=', $request->date_to);
            }

            $orders = $query->orderBy('created_at', 'desc')
                ->paginate(min((int) $request->get('per_page', 20), 100));
            $orders->getCollection()->transform(fn (EcommerceOrder $order) => $this->orderPayload($order));

            return response()->json([
                'success' => true,
                'data' => $orders,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch orders.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** The payment filter of the list: a card brand, PayPal, or everything else. */
    private static function filterPayment($query, string $wanted): void
    {
        $brands = ['visa' => ['visa'], 'mastercard' => ['master'], 'amex' => ['amex', 'american'], 'paypal' => ['paypal']];
        $text = "LOWER(COALESCE(payment_method, '') || ' ' || COALESCE(metadata->>'card_brand', ''))";
        foreach ($wanted === 'other' ? array_merge(...array_values($brands)) : [] as $word) {
            $query->whereRaw("{$text} NOT LIKE ?", ["%{$word}%"]);
        }
        if ($wanted !== 'other') {
            $query->where(function ($q) use ($brands, $text, $wanted) {
                foreach ($brands[$wanted] ?? [$wanted] as $word) {
                    $q->orWhereRaw("{$text} LIKE ?", ["%{$word}%"]);
                }
            });
        }
    }

    /**
     * Resolve order by ID or order_number (with optional # prefix)
     */
    private function resolveOrder($id): ?EcommerceOrder
    {
        $raw = trim((string) $id);
        $clean = ltrim($raw, '#');

        $query = EcommerceOrder::query();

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

        return $query->first();
    }

    /**
     * Get order details
     */
    public function show($id)
    {
        try {
            $order = $this->resolveOrder($id);
            if (! $order) {
                return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
            }
            $order->load(['user', 'items.product', 'proofs.comments', 'verifications', 'statusEvents.user', 'transactions']);
            return response()->json(['success' => true, 'data' => ['order' => $this->orderPayload($order)]]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
    }

    /**
     * Change the status of an order. What each status needs (details, tracking, delivery confirmation,
     * cancellation and refund, hold or release) is checked in OrderStatusChangeService.
     */
    public function updateStatus(Request $request, $id)
    {
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $request->validate(['status' => ['required', 'string', 'max:60']]);
        if (! array_key_exists(OrderStatus::normalize($request->status), OrderStatus::LABELS)) {
            return response()->json(['success' => false, 'message' => 'Unknown order status.', 'errors' => ['status' => ['Unknown order status.']]], 422);
        }

        // Kept for the replacement guard: the same status with a new payment status.
        if ($request->filled('payment_status') && OrderStatus::normalize($request->status) === OrderStatus::normalize($order->status)) {
            return $this->changePaymentStatus($request, $order);
        }

        $result = app(OrderStatusChangeService::class)->change($order, $request, $request->user());

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data' => ['order' => $this->orderPayload($result['order']->fresh(self::DETAIL))],
        ]);
    }

    private function changePaymentStatus(Request $request, EcommerceOrder $order)
    {
        $data = $request->validate(['payment_status' => 'required|in:unpaid,paid,failed,refunded,partially_refunded,voided']);
        if ($order->is_replacement) {
            throw new OrderRuleException('The payment status of a complimentary replacement order cannot be changed.');
        }
        ReplacementOrderService::assertOriginalMayClose($order, (string) $order->status, $data['payment_status']);
        $order->update(['payment_status' => $data['payment_status']]);
        if (in_array($data['payment_status'], ['refunded', 'voided'], true)) {
            app(OrderStatusChangeService::class)->releaseResources($order, 'payment ' . $data['payment_status'] . ' by admin', $request->user());
        }

        return response()->json(['success' => true, 'message' => 'Payment status updated.', 'data' => ['order' => $this->orderPayload($order->fresh(self::DETAIL))]]);
    }

    /** Update Payment Status: an admin records a payment status by hand, with the details why. */
    public function updatePaymentStatus(Request $request, $id)
    {
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $data = $request->validate([
            'payment_status' => ['required', \Illuminate\Validation\Rule::in(array_keys(OrderStatus::PAYMENT_LABELS))],
            'note' => 'required|string|max:2000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'expected_status' => 'nullable|string|max:60',
        ], ['note.required' => 'Enter the status details.']);
        if ($order->is_replacement) {
            throw new OrderRuleException('The payment status of a complimentary replacement order cannot be changed.');
        }
        $from = strtolower((string) $order->payment_status);
        if (! empty($data['expected_status']) && strtolower($data['expected_status']) !== $from) {
            throw new OrderRuleException('The payment status was changed to ' . OrderStatus::paymentLabel($from) . ' while you were editing. Please review it again.', 409);
        }
        if ($from === $data['payment_status']) {
            throw new OrderRuleException('The payment status is already ' . OrderStatus::paymentLabel($from) . '.');
        }
        ReplacementOrderService::assertOriginalMayClose($order, (string) $order->status, $data['payment_status']);

        $file = $request->hasFile('attachment') ? OrderStatusService::storeFile($order, $request->file('attachment'), 'payment') : null;
        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $from, $data, $request, $file) {
            EcommerceOrder::$quietPaymentLog = true;
            try {
                $order->update(['payment_status' => $data['payment_status']]);
            } finally {
                EcommerceOrder::$quietPaymentLog = false;
            }
            $order->statusEvents()->create([
                'user_id' => $request->user()?->id,
                'status' => 'payment_' . $data['payment_status'],
                'previous_status' => 'payment_' . ($from ?: 'unpaid'),
                'label' => 'Payment Status: ' . OrderStatus::paymentLabel($data['payment_status']),
                'note' => trim($data['note']),
                'attachment_path' => $file['path'] ?? null,
                'attachment_name' => $file['name'] ?? null,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Payment status updated to ' . OrderStatus::paymentLabel($data['payment_status']) . '.',
            'data' => ['order' => $this->orderPayload($order->fresh(self::DETAIL))],
        ]);
    }

    /** Update After-Sales Status: kept apart from the order status. "none" clears it. */
    public function updateAfterSalesStatus(Request $request, $id)
    {
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $data = $request->validate([
            'after_sales_status' => ['required', \Illuminate\Validation\Rule::in(array_merge(array_keys(OrderStatus::AFTER_SALES_LABELS), ['none']))],
            'note' => 'required|string|max:2000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'expected_status' => 'nullable|string|max:60',
        ], ['note.required' => 'Enter the status details.']);
        $to = $data['after_sales_status'] === 'none' ? null : $data['after_sales_status'];
        $from = $order->after_sales_status;
        if (array_key_exists('expected_status', $data) && $data['expected_status'] !== null && ($data['expected_status'] ?: null) !== $from && ! ($data['expected_status'] === 'none' && $from === null)) {
            throw new OrderRuleException('The after-sales status was changed while you were editing. Please review it again.', 409);
        }
        if ($from === $to) {
            throw new OrderRuleException('The after-sales status is already ' . (OrderStatus::afterSalesLabel($to) ?? 'empty') . '.');
        }
        $file = $request->hasFile('attachment') ? OrderStatusService::storeFile($order, $request->file('attachment'), 'aftersales') : null;
        $order->setAfterSales($to, trim($data['note']), $request->user(), $file);
        // The request itself, and a request that ends without the order being cancelled (= denied).
        $email = $to === 'cancellation_requested' ? 'order_cancellation_requested'
            : ($from === 'cancellation_requested' && $to !== 'cancelled' && OrderStatus::normalize($order->status) !== OrderStatus::CANCELLED ? 'order_cancellation_rejected' : null);
        if ($email) {
            app(EmailNotificationService::class)->sendOrderEvent($email, $order->fresh(['items', 'pickupLocation']), ['reason' => trim($data['note']), 'cancellation_reason' => trim($data['note'])]);
        }

        return response()->json([
            'success' => true,
            'message' => 'After-sales status updated to ' . (OrderStatus::afterSalesLabel($to) ?? 'No After-Sales Issue') . '.',
            'data' => ['order' => $this->orderPayload($order->fresh(self::DETAIL))],
        ]);
    }

    /** The Tracking Details form on an order that has shipped. It may also move the order on to Out for Delivery. */
    public function updateTracking(Request $request, $id)
    {
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $data = $request->validate(OrderStatusChangeService::trackingRules() + ['status' => 'nullable|string|max:60']);
        OrderStatusChangeService::assertTrackingChannels($data);
        $current = OrderStatus::normalize($order->status);
        if (! in_array($current, [...OrderStatus::HANDED_OVER, OrderStatus::RETURNED_TO_SENDER, OrderStatus::RETURN_RECEIVED], true)) {
            return response()->json(['success' => false, 'message' => 'Tracking can be added once the order is shipped.'], 422);
        }
        $actor = $request->user();
        $changed = $order->tracking_carrier !== $data['tracking_carrier'] || $order->tracking_number !== $data['tracking_number'];
        $update = OrderStatusChangeService::trackingUpdate($order, $data, OrderStatusChangeService::audit($request, $actor), $current);
        if (! empty($data['shipped_at'])) {
            $update['shipped_at'] = $data['shipped_at'];
        }
        $dateBefore = $order->estimated_delivery_at?->copy();
        $order->update($update);
        $order->logActivity('tracking_updated', 'Tracking Updated', 'Carrier: ' . $data['tracking_carrier'] . '. Tracking number: ' . $data['tracking_number'] . '.');
        if ($order->is_replacement && $order->replacementRequest) {
            $order->replacementRequest->update(['replacement_tracking_carrier' => $data['tracking_carrier'], 'replacement_tracking_number' => $data['tracking_number']]);
            $order->replacementRequest->recordAudit('tracking_updated', null, ['carrier' => $data['tracking_carrier'], 'tracking_number' => $data['tracking_number']], $actor);
        }
        if ($changed && ! empty($data['notify_customer']) && ! in_array($current, [OrderStatus::DELIVERED, OrderStatus::COMPLETED], true)) {
            app(EmailNotificationService::class)->sendOrderEvent('order_shipped', $order->fresh(['items', 'pickupLocation']), [], $data['notify_channels'], false);
            $order->logActivity('customer_notified', 'Customer Notified', 'The new tracking number was sent by ' . implode(' and ', array_map(fn ($c) => $c === 'sms' ? 'SMS' : 'Email', $data['notify_channels'])) . '.', true);
        }

        if (! $changed && ! empty($data['notify_customer']) && $dateBefore && $order->estimated_delivery_at && $order->estimated_delivery_at->copy()->startOfDay()->gt($dateBefore)
            && ! in_array($current, [OrderStatus::DELIVERED, OrderStatus::COMPLETED], true)) {
            app(EmailNotificationService::class)->sendOrderEvent('order_delivery_delayed', $order->fresh(['items', 'pickupLocation']), ['original_estimate_at' => $dateBefore], $data['notify_channels']);
        }

        $to = OrderStatus::normalize($data['status'] ?? $current);
        if ($to !== $current) {
            if ($to !== OrderStatus::OUT_FOR_DELIVERY) {
                return response()->json(['success' => false, 'message' => 'Use Update Status for ' . OrderStatus::label($to) . '.'], 422);
            }
            $request->merge(['status' => $to, 'note' => 'Package out for delivery with ' . $data['tracking_carrier'] . ' (' . $data['tracking_number'] . ').']);
            $result = app(OrderStatusChangeService::class)->change($order->fresh(), $request, $actor);
            $order = $result['order'];
        }

        return response()->json([
            'success' => true,
            'message' => 'Tracking saved.',
            'data' => ['order' => $this->orderPayload($order->fresh(self::DETAIL))],
        ]);
    }

    /** A staff note, or a reply to one, with an optional file. Staff only. */
    public function addNote(Request $request, $id)
    {
        $data = $request->validate([
            'note' => 'required|string|max:1000',
            'parent_id' => 'nullable|integer',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = $order->notes()->whereKey($data['parent_id'])->whereNull('parent_id')->first();
            if (! $parent) {
                return response()->json(['success' => false, 'message' => 'That note was not found on this order.'], 422);
            }
        }
        $user = $request->user();
        $file = $request->hasFile('attachment') ? OrderStatusService::storeFile($order, $request->file('attachment'), 'note') : null;
        $order->notes()->create([
            'parent_id' => $parent?->id,
            'user_id' => $user?->id,
            'author_name' => $user?->name ?: ($user?->email ?: 'Staff'),
            'author_role' => \App\Models\EcommerceOrderStatusEvent::roleOf($user),
            'body' => trim($data['note']),
            'attachment_path' => $file['path'] ?? null,
            'attachment_name' => $file['name'] ?? null,
            'attachment_size' => $file['size'] ?? null,
        ]);
        $order->logActivity($parent ? 'note_reply_added' : 'note_added', $parent ? 'Note Reply Added' : 'Note Added', trim($data['note']), true);

        return response()->json([
            'success' => true,
            'message' => $parent ? 'Reply added.' : 'Note added.',
            'data' => ['order' => $this->orderPayload($order->fresh(self::DETAIL))],
        ]);
    }

    /** Actions that happen in the browser (downloading or printing the invoice, ...) for the activity log. */
    public function logActivity(Request $request, $id)
    {
        $actions = [
            'invoice_downloaded' => 'Invoice Downloaded',
            'invoice_printed' => 'Invoice Printed',
            'receipt_downloaded' => 'Receipt Downloaded',
            'packing_slip_printed' => 'Packing Slip Printed',
            'order_printed' => 'Order Printed',
            'order_exported' => 'Order Exported',
            'tracking_link_opened' => 'Tracking Link Opened',
            'artwork_downloaded' => 'Artwork Downloaded',
            'customer_contacted' => 'Customer Contacted',
        ];
        $data = $request->validate([
            'action' => ['required', \Illuminate\Validation\Rule::in(array_keys($actions))],
            'details' => 'nullable|string|max:500',
        ]);
        $order = $this->resolveOrder($id);
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $order->logActivity($data['action'], $actions[$data['action']], $data['details'] ?? null, true);

        return response()->json(['success' => true]);
    }

    /** Private files of the status history (attachments, proof of delivery, note files): signed links only. */
    public function file(Request $request, EcommerceOrder $order, string $file)
    {
        return OrderStatusService::fileResponse($order, $file);
    }

    /** Orders are never deleted: their history must stay. Cancel the order instead. */
    public function destroy($id)
    {
        return response()->json(['success' => false, 'message' => 'Orders cannot be deleted, so their history is kept. Cancel the order instead.'], 403);
    }

    /**
     * Get orders summary stats
     */
    public function stats()
    {
        try {
            $total = EcommerceOrder::count();
            $count = fn (string $group) => EcommerceOrder::whereIn('status', self::statusGroup($group))->count();
            $pending = $count('pending');
            $processing = $count('processing');
            $shipped = $count('shipped');
            $delivered = $count('delivered');
            $cancelled = $count('cancelled');
            $revenue = (float) EcommerceOrder::whereIn('status', self::statusGroup('delivered'))->where('payment_status', 'paid')->sum('total_amount');

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => $total,
                    'pending' => $pending,
                    'processing' => $processing,
                    'shipped' => $shipped,
                    'delivered' => $delivered,
                    'completed' => $delivered,
                    'cancelled' => $cancelled,
                    'revenue' => round($revenue, 2),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to get stats.'], 500);
        }
    }

    /** The list tabs: each groups several statuses; an exact status filters on itself. */
    private static function statusGroup(string $group): array
    {
        return match ($group) {
            'pending' => ['pending', 'payment_pending'],
            'processing' => array_merge(
                array_values(array_diff(OrderStatus::BEFORE_PRODUCTION, ['pending', 'payment_pending'])),
                OrderStatus::PRODUCTION,
                [OrderStatus::PREPARING, OrderStatus::READY_FOR_PICKUP, OrderStatus::ON_HOLD, 'on_hold_awaiting_return']
            ),
            'shipped' => [OrderStatus::SHIPPED, OrderStatus::IN_TRANSIT, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERY_EXCEPTION, OrderStatus::RETURNED_TO_SENDER, OrderStatus::RETURN_RECEIVED, OrderStatus::PARTIALLY_FULFILLED],
            'delivered', 'completed' => [OrderStatus::DELIVERED, OrderStatus::PICKED_UP, OrderStatus::COMPLETED],
            'cancelled' => ['cancelled', 'refunded', 'voided', 'void'],
            default => [OrderStatus::normalize($group)],
        };
    }

    /** "Macon, GA" of an address saved as text or as JSON. */
    private static function location(mixed $address): string
    {
        $raw = is_array($address) ? $address : json_decode((string) $address, true);
        if (is_array($raw)) {
            return implode(', ', array_filter([$raw['city'] ?? null, $raw['state'] ?? null], 'filled')) ?: (string) ($raw['city_state_zip'] ?? '');
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $address))));
        foreach (array_reverse($lines) as $line) {
            if (preg_match('/^(.+?),\s*([A-Za-z .]+?)\s+[\w-]*\d[\w -]*$/', $line, $m)) {
                return $m[1] . ', ' . $m[2];
            }
        }

        return '';
    }

    private function orderPayload(EcommerceOrder $order): array
    {
        $order->loadMissing(['user', 'items.product', 'proofs.comments', 'verifications', 'statusEvents.user', 'transactions']);
        $subtotal = (float) ($order->subtotal ?: $order->items->sum('total_price'));
        $meta = is_array($order->metadata) ? $order->metadata : [];

        $items = $order->items->map(function ($item) {
            $prod = $item->product;
            $opts = is_array($item->product_options) ? $item->product_options : [];
            $img = $opts['image_url'] ?? ($opts['product_image'] ?? ($opts['image'] ?? null));
            if (!$img && $prod) {
                if ($prod->primary_image_url) {
                    $img = $prod->primary_image_url;
                } elseif ($prod->image_url) {
                    $img = $prod->image_url;
                } elseif (is_array($prod->images) && count($prod->images) > 0) {
                    $firstImg = $prod->images[0];
                    $img = is_string($firstImg) ? (str_starts_with($firstImg, 'http') || str_starts_with($firstImg, '/') ? $firstImg : '/storage/' . $firstImg) : null;
                }
            }
            if ($img && !str_starts_with($img, 'http://') && !str_starts_with($img, 'https://')) {
                if (str_starts_with($img, 'storage/') || str_starts_with($img, '/storage/')) {
                    $img = asset(ltrim($img, '/'));
                } elseif (str_starts_with($img, 'products/') || str_starts_with($img, '/products/')) {
                    $img = asset('storage/' . ltrim($img, '/'));
                }
            }

            $name = $item->product_name ?: ($prod?->name ?? 'Embroidered Apparel');
            $type = 'hoodie';
            $nameLower = strtolower($name);
            if (str_contains($nameLower, 'polo')) $type = 'polo';
            elseif (str_contains($nameLower, 'tee') || str_contains($nameLower, 't-shirt') || str_contains($nameLower, 'shirt')) $type = 'tshirt';
            elseif (str_contains($nameLower, 'cap') || str_contains($nameLower, 'hat')) $type = 'cap';
            elseif (str_contains($nameLower, 'tote') || str_contains($nameLower, 'bag')) $type = 'bag';
            elseif (str_contains($nameLower, 'jacket') || str_contains($nameLower, 'hoodie')) $type = 'hoodie';
            elseif (str_contains($nameLower, 'tumbler') || str_contains($nameLower, 'bottle')) $type = 'tumbler';

            return [
                'id' => $item->id,
                'name' => $name,
                'product_name' => $name,
                'type' => $type,
                'product_id' => $item->product_id,
                'product_sku' => $item->product_sku ?: $prod?->sku,
                'quantity' => (int) ($item->quantity ?: 1),
                'qty' => (int) ($item->quantity ?: 1),
                'unit_price' => (float) $item->unit_price,
                'price' => (float) $item->unit_price,
                'total_price' => (float) $item->total_price,
                'product_options' => $opts,
                'color' => $opts['color'] ?? null,
                'size' => $opts['size'] ?? null,
                'image' => $img,
                'product' => $prod ? [
                    'id' => $prod->id,
                    'name' => $prod->name,
                    'sku' => $prod->sku,
                    'images' => $prod->images,
                ] : null,
            ];
        });

        // Extract last 4 of card from payment method or meta
        $cardLast4 = null;
        if ($last4 = $meta['card_last4'] ?? $meta['card_last_four'] ?? null) {
            $cardLast4 = (string) $last4;
        } elseif ($order->payment_method && preg_match('/\b(\d{4})\b/', $order->payment_method, $matches)) {
            $cardLast4 = $matches[1];
        }

        $customerName = $order->customer_name ?: ($order->user?->name ?: 'Guest Customer');
        $customerEmail = $order->customer_email ?: ($order->user?->email ?: '');
        $customerPhone = $order->customer_phone ?: ($order->user?->phone ?: '');

        $discountAmount = (float) ($order->discount_amount ?? 0);
        $taxAmount = (float) ($order->tax_amount ?? 0);
        $extraProtectionAmount = (float) ($meta['extra_protection_amount'] ?? ($order->transactions->firstWhere('type', 'extra_protection')?->amount ?? 0));
        $packageInsuranceAmount = (float) ($meta['package_insurance_amount'] ?? $meta['insurance_amount'] ?? ($order->transactions->firstWhere('type', 'insurance')?->amount ?? 0));
        $taxableBase = max(0.01, $subtotal - $discountAmount);
        $taxRate = isset($meta['tax_rate'])
            ? (float) $meta['tax_rate']
            : ($subtotal > 0 && $taxAmount > 0 ? round(($taxAmount / $taxableBase) * 100, 4) : 0);

        // The payment processor's own reference, or nothing: never a made-up number.
        $transactionId = \App\Services\OrderPaymentReference::get($order) ?: null;

        $accountType = $order->user?->account_type
            ?? ($order->user?->role ? ucwords(str_replace('_', ' ', (string) $order->user->role)) : 'Customer');
        $isBusiness = stripos((string) $accountType, 'business') !== false || !empty($order->company_name);
        $accountNumber = CentralAccountNumber::resolve(
            $order->user?->account_number ?? CentralAccountNumber::forEmail($order->customer_email),
            $order->user,
            $isBusiness
        ) ?? 'GUEST';

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_type' => $meta['order_type'] ?? ($order->is_replacement ? 'Replacement Order' : 'Standard Order'),
            'user_id' => $order->user_id,
            'user' => $order->user,
            'account_number' => $accountNumber,
            'account_type' => $accountType,
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'customer_phone' => $customerPhone,
            'customer_location' => self::location($order->shipping_address),
            'company_name' => $order->company_name,
            'status' => strtolower($order->status),
            'payment_status' => $order->payment_status ?: 'unpaid',
            'payment_method' => $order->payment_method ?: null,
            'card_last4' => $cardLast4,
            'transaction_id' => $transactionId,
            'shipping_method' => $order->shipping_method,
            'fulfillment_method' => $order->shipping_method,
            'fulfillment_time' => is_string($meta['delivery_window'] ?? null) ? $meta['delivery_window'] : null, // what the customer chose at checkout
            'currency' => $order->currency ?? 'USD',
            'subtotal' => round($subtotal, 2),
            'shipping_amount' => (float) ($order->shipping_amount ?? 0),
            'shipping_cost' => (float) ($order->shipping_amount ?? 0),
            'turnaround_amount' => isset($meta['turnaround_amount']) ? (float) $meta['turnaround_amount'] : 0,
            'discount_amount' => $discountAmount,
            'tax_amount' => $taxAmount,
            'tax_rate' => $taxRate,
            'tip_amount' => (float) ($order->tip_amount ?? 0),
            'donation_amount' => (float) ($order->donation_amount ?? 0),
            'extra_protection_amount' => $extraProtectionAmount,
            'package_insurance_amount' => $packageInsuranceAmount,
            'selected_charity' => $order->selected_charity ?? null,
            'total_amount' => (float) $order->total_amount,
            'transactions' => $order->transactions ? $order->transactions->map(fn ($t) => [
                'id' => $t->id,
                'type' => $t->type,
                'label' => $t->label,
                'amount' => (float) $t->amount,
                'refunded_amount' => (float) $t->refunded_amount,
                'status' => $t->status,
                'charity_name' => $t->charity_name,
                'shipment_group' => $t->shipment_group,
                'meta' => $t->meta,
            ])->values() : [],
            'shipping_address' => $order->shipping_address,
            'billing_address' => $order->billing_address,
            'tracking_carrier' => $order->tracking_carrier,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url,
            'estimated_delivery_at' => optional($order->estimated_delivery_at)->toIso8601String(),
            'shipped_at' => optional($order->shipped_at)->toIso8601String(),
            'delivered_at' => optional($order->delivered_at)->toIso8601String(),
            'notes' => $order->notes,
            'admin_notes' => $order->notes()->whereNull('parent_id')->latest('id')->get()->map(fn ($n) => OrderStatusService::notePayload($order, $n))->values(),
            'metadata' => $order->metadata,
            'packaging_option' => isset($meta['packaging_option']) ? $meta['packaging_option'] : 'Standard Packaging',
            'packaging_mode' => isset($meta['packaging_mode']) ? $meta['packaging_mode'] : 'together',
            'packaging_style' => isset($meta['packaging_style']) ? $meta['packaging_style'] : 'standard',
            'packaging_amount' => isset($meta['packaging_amount']) ? (float) $meta['packaging_amount'] : 0,
            'add_thank_you_card' => !empty($meta['add_thank_you_card']),
            'add_extra_protection' => !empty($meta['add_extra_protection']),
            'add_package_insurance' => !empty($meta['add_package_insurance']),
            'gift_details' => isset($meta['gift_details']) ? $meta['gift_details'] : null,
            'recipient_name' => $meta['recipient_name'] ?? ($meta['gift_details']['recipient_name'] ?? null),
            'gift_message' => $meta['gift_message'] ?? ($meta['gift_details']['special_message'] ?? ($meta['gift_details']['message'] ?? null)),
            'card_orientation' => $meta['card_orientation'] ?? ($meta['gift_details']['card_orientation'] ?? 'horizontal'),
            'additional_instructions' => $meta['additional_instructions'] ?? ($meta['gift_details']['additional_instructions'] ?? null),
            // order_date has no time and would show as the day before in the US.
            'order_date' => optional($order->created_at ?: $order->order_date)->toIso8601String(),
            'created_at' => optional($order->created_at)->toIso8601String(),
            'updated_at' => optional($order->updated_at)->toIso8601String(),
            'items' => $items,
            'item_count' => (int) ($items->sum('quantity') ?: 1),
            'products_preview' => $items->take(3)->values(),
            'more_products_count' => max(0, $items->count() - 3),
            'proofs' => $order->proofs ? $order->proofs->map(fn ($p) => [
                'id' => $p->id,
                'order_id' => $p->order_id,
                'proof_type' => $p->proof_type,
                'title' => $p->title,
                'file_path' => $p->file_path,
                'preview_file_path' => $p->preview_file_path,
                'file_url' => $p->file_url,
                'preview_url' => $p->preview_url,
                'status' => $p->status,
                'approved_at' => optional($p->approved_at)->toIso8601String(),
                'rejected_at' => optional($p->rejected_at)->toIso8601String(),
                'reviewed_at' => optional($p->reviewed_at)->toIso8601String(),
                'rejection_reason' => $p->rejection_reason,
                'metadata' => $p->metadata,
                'comments' => $p->comments,
                'created_at' => optional($p->created_at)->toIso8601String(),
                'updated_at' => optional($p->updated_at)->toIso8601String(),
            ])->values() : [],
            'verifications' => $order->verifications ? $order->verifications->map(fn ($v) => \App\Services\OrderVerificationService::adminPayload($v->setRelation('order', null)))->values() : [],
            'status_events' => $order->statusEvents ? $order->statusEvents->map(fn ($ev) => OrderStatusService::eventPayload($order, $ev))->values() : [],
        ] + OrderStatusService::adminExtras($order);
    }
}
