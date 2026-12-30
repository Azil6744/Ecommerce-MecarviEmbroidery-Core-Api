<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Exceptions\ReturnRefundException;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * An admin changes the status of an order. One change at a time per order; each change is checked
 * against the flow, needs its own details (tracking, delivery confirmation, cancellation and refund,
 * hold or release), is written to the history once and is sent to the customer once.
 */
class OrderStatusChangeService
{
    public const CANCEL_REASONS = [
        'Customer Requested Cancellation', 'Payment Issue', 'Fraud / Suspicious Order', 'Duplicate Order',
        'Artwork / Design Issue', 'Out of Stock / Materials Unavailable', 'Unable to Fulfill Order',
        'Pricing Error', 'Shipping / Address Issue', 'Other',
    ];

    public const REFUND_ACTIONS = ['full' => 'Full Refund', 'partial' => 'Partial Refund', 'none' => 'No Refund'];

    public const REFUND_METHODS = [
        'original' => 'Original Payment Method',
        'wallet' => 'Mecarvi Wallet',
        'store_credit' => 'Store Credit (Gift Card)',
        'bank_transfer' => 'Bank Transfer',
    ];

    public const HOLD_REASONS = [
        'Customer Requested Hold', 'Awaiting Artwork / Design Changes', 'Payment Issue', 'Verification Required',
        'Address Verification', 'Inventory / Materials Delay', 'Production Issue', 'Quality Issue', 'Other',
    ];

    /** The hold reason that names an item and how many of it are missing. */
    public const STOCK_HOLD = 'Inventory / Materials Delay';

    public const HOLD_NEXT_ACTIONS = [
        'Awaiting Customer Update', 'Awaiting Payment', 'Awaiting Artwork', 'Awaiting Materials',
        'Contact Customer', 'Internal Review', 'Other',
    ];

    public const RELEASE_OUTCOMES = [
        'Hold Released – Proceed with Order', 'Hold Released – Proceed with Changes', 'Hold Released – Revised Timeline',
    ];

    public const RELEASE_REASONS = [
        'Customer provided updated artwork and confirmed to proceed.', 'Payment received.', 'Verification completed.',
        'Address confirmed.', 'Materials / inventory received.', 'Issue resolved internally.',
        'Customer asked to proceed.', 'Other',
    ];

    /** The Quality Control inspection checklist, in the order of the design. */
    public const QC_CHECKLIST = [
        'artwork' => ['Artwork/Design Accuracy', 'Match, Spelling, Placement'],
        'embroidery' => ['Embroidery Quality', 'Stitching, Density, Alignment'],
        'color' => ['Color Accuracy', 'Thread Match & Consistency'],
        'size' => ['Size & Placement', 'Position, Dimensions, Proportions'],
        'material' => ['Material & Finish', 'Fabric, Cleanliness, Trim'],
        'quantity' => ['Quantity Verification', 'Count & Order Accuracy'],
        'packaging' => ['Packaging & Labeling', 'Proper Packaging, Labels, Order Info'],
    ];

    /** QC result => [label, description, final status]. */
    public const QC_RESULTS = [
        'passed' => ['QC Passed', 'Meets all quality standards.', 'Approved'],
        'rework' => ['Needs Rework', 'Corrections required before moving forward.', 'Rework Required'],
        'failed' => ['QC Failed', 'Does not meet quality standards.', 'Rejected'],
    ];

    /** Next actions offered for each QC result. */
    public const QC_NEXT_ACTIONS = [
        'passed' => ['Move to Fulfillment', 'Ready for Pick Up', 'Hold for Final Review'],
        'rework' => ['Return to Production for Rework', 'Re-inspect After Corrections', 'Contact Customer'],
        'failed' => ['Remake Order', 'Contact Customer', 'Place Order On Hold', 'Escalate to Manager'],
    ];

    public const QC_MAX_FILES = 10;

    /** Choices the admin popups show. */
    public static function choices(): array
    {
        return [
            'qc_checklist' => array_map(fn ($v, $k) => ['key' => $k, 'label' => $v[0], 'hint' => $v[1]], self::QC_CHECKLIST, array_keys(self::QC_CHECKLIST)),
            'qc_results' => array_map(fn ($v, $k) => ['value' => $k, 'label' => $v[0], 'description' => $v[1]], self::QC_RESULTS, array_keys(self::QC_RESULTS)),
            'qc_next_actions' => self::QC_NEXT_ACTIONS,
            'cancel_reasons' => self::CANCEL_REASONS,
            'refund_actions' => self::pairs(self::REFUND_ACTIONS),
            'refund_methods' => self::pairs(self::REFUND_METHODS),
            'hold_reasons' => self::HOLD_REASONS,
            'hold_next_actions' => self::HOLD_NEXT_ACTIONS,
            'release_outcomes' => self::RELEASE_OUTCOMES,
            'release_reasons' => self::RELEASE_REASONS,
            'delivered_by' => OrderStatusService::DELIVERED_BY,
        ];
    }

    private static function pairs(array $map): array
    {
        return array_map(fn ($v, $k) => ['value' => $k, 'label' => $v], $map, array_keys($map));
    }

    /** What may still be paid back by cash, card or wallet on a cancelled order (gift cards / vouchers go back by themselves). */
    public static function refundable(EcommerceOrder $order): float
    {
        if (! in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true)) {
            return 0.0;
        }
        $already = (float) EcommerceReturn::where('order_id', $order->id)
            ->whereIn(DB::raw('LOWER(status)'), ['refunded', 'completed', 'processing'])
            ->where(fn ($q) => $q->whereNull('claim_type')->orWhereNotIn('claim_type', ReturnRefundService::OVERCHARGE_CLAIMS))
            ->sum(DB::raw('COALESCE(approved_amount, refund_amount, 0)'));

        return round(max(0, (float) $order->total_amount - $already), 2);
    }

    /** @return array{order: EcommerceOrder, message: string} */
    public function change(EcommerceOrder $order, Request $request, User $actor): array
    {
        $to = OrderStatus::normalize((string) $request->input('status'));
        $lock = Cache::lock('order-status-change-' . $order->id, 60);
        if (! $lock->get()) {
            throw new OrderRuleException('Someone else is changing this order right now. Please try again in a moment.', 409);
        }

        try {
            $order = $order->fresh(['items', 'proofs']);
            $expected = $request->input('expected_status');
            if ($expected !== null && $expected !== '' && OrderStatus::normalize($expected) !== OrderStatus::normalize($order->status)) {
                throw new OrderRuleException('This order was changed to ' . OrderStatus::label($order->status) . ' while you were editing. Please review it again.', 409);
            }
            OrderStatusService::assertAllowed($order, $to);
            $resuming = OrderStatus::normalize($order->status) === OrderStatus::ON_HOLD && $to !== OrderStatus::CANCELLED;

            $data = $this->validate($order, $to, $resuming, $request);
            $audit = self::audit($request, $actor);
            $from = strtolower((string) $order->status);

            return match (true) {
                $to === OrderStatus::CANCELLED => $this->cancel($order, $from, $data, $audit, $request, $actor),
                $to === OrderStatus::ON_HOLD => $this->hold($order, $from, $data, $audit, $request, $actor),
                $resuming => $this->release($order, $from, $to, $data, $audit, $request, $actor),
                $to === OrderStatus::DELIVERED => $this->deliver($order, $from, $data, $audit, $request, $actor),
                $to === OrderStatus::QUALITY_CONTROL => $this->inspect($order, $from, $data, $audit, $request, $actor),
                default => $this->move($order, $from, $to, $data, $request, $actor),
            };
        } finally {
            $lock->release();
        }
    }

    private function validate(EcommerceOrder $order, string $to, bool $resuming, Request $request): array
    {
        $file = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'];
        $channels = ['notify_email' => ['nullable', 'boolean'], 'notify_sms' => ['nullable', 'boolean']];

        if ($to === OrderStatus::CANCELLED) {
            $refundable = self::refundable($order);
            $data = $request->validate($channels + [
                'cancellation_reason' => ['required', Rule::in(self::CANCEL_REASONS)],
                'note' => ['required', 'string', 'max:2000'],
                'refund_action' => ['required', Rule::in(array_keys(self::REFUND_ACTIONS))],
                'refund_method' => ['nullable', 'required_unless:refund_action,none', Rule::in(array_keys(self::REFUND_METHODS))],
                'refund_amount' => ['nullable', 'numeric', 'min:0'],
            ], ['note.required' => 'Enter the cancellation description.']);
            if ($data['refund_action'] !== 'none' && $refundable <= 0) {
                throw new OrderRuleException('Nothing was paid on this order that can be refunded. Choose "No Refund".');
            }
            if ($data['refund_action'] === 'partial') {
                $amount = round((float) ($data['refund_amount'] ?? 0), 2);
                if ($amount <= 0 || $amount >= $refundable) {
                    throw new OrderRuleException('A partial refund must be more than $0.00 and less than $' . number_format($refundable, 2) . '.');
                }
            }
            self::requireChannel($data);
            ReplacementOrderService::assertOriginalMayClose($order, OrderStatus::CANCELLED, (string) $order->payment_status);

            return $data;
        }

        if ($to === OrderStatus::ON_HOLD) {
            $data = $request->validate($channels + [
                'hold_reason' => ['required', Rule::in(self::HOLD_REASONS)],
                'note' => ['required', 'string', 'max:2000'],
                'next_action' => ['required', Rule::in(self::HOLD_NEXT_ACTIONS)],
                'resolution_type' => ['required', Rule::in(['until_further_notice', 'date'])],
                'resolution_date' => ['nullable', 'required_if:resolution_type,date', 'date', 'after_or_equal:today'],
                'customer_action_required' => ['required', 'boolean'],
                'customer_action' => ['nullable', 'required_if:customer_action_required,1,true', 'string', 'max:500'],
                'attachment' => $file,
                // Asked when stock is the reason; shown in the customer's email.
                'affected_item_id' => ['nullable', 'integer'],
                'unavailable_quantity' => ['nullable', 'required_with:affected_item_id', 'integer', 'min:1'],
            ], ['note.required' => 'Enter the hold details.', 'customer_action.required_if' => 'Specify the action required from the customer.', 'unavailable_quantity.required_with' => 'Enter the unavailable quantity.']);
            self::requireChannel($data);
            $data['affected_item'] = $data['hold_reason'] === self::STOCK_HOLD ? self::affectedItem($order, $data) : null;

            return $data;
        }

        if ($resuming) {
            return $request->validate($channels + [
                'release_outcome' => ['required', Rule::in(self::RELEASE_OUTCOMES)],
                'release_reason' => ['required', Rule::in(self::RELEASE_REASONS)],
                'note' => ['required', 'string', 'max:2000'],
                'revised_delivery_date' => ['nullable', 'date', 'after_or_equal:today'],
            ], ['note.required' => 'Enter the resolution details.']);
        }

        if ($to === OrderStatus::DELIVERED) {
            return $request->validate([
                'delivery_date' => ['required', 'date', 'before_or_equal:tomorrow'],
                'delivery_time' => ['required', 'date_format:H:i'],
                'delivered_at' => ['nullable', 'date'],
                'timezone' => ['nullable', 'string', 'max:10'],
                'delivered_by' => ['required', 'string', 'max:120'],
                'tracking_number' => ['nullable', 'string', 'max:120'],
                'signed_by' => ['nullable', 'string', 'max:120'],
                'packages_delivered' => ['nullable', 'integer', 'min:1', 'max:21'],
                'delivery_confirmation' => ['required', Rule::in(['confirmed', 'issue'])],
                'delivery_notes' => ['nullable', 'string', 'max:1000'],
                'proof' => $file,
            ]);
        }

        if ($to === OrderStatus::QUALITY_CONTROL) {
            $checklist = $request->input('checklist');
            if (is_string($checklist)) {
                $request->merge(['checklist' => json_decode($checklist, true) ?: []]);
            }
            $rules = [
                'qc_result' => ['required', Rule::in(array_keys(self::QC_RESULTS))],
                'next_action' => ['required', 'string', 'max:120'],
                'note' => ['required', 'string', 'max:1000'],
                'inspected_by' => ['required', 'string', 'max:120'],
                'inspected_date' => ['required', 'date', 'before_or_equal:tomorrow'],
                'inspected_time' => ['required', 'date_format:H:i'],
                'inspected_at' => ['nullable', 'date'],
                'timezone' => ['nullable', 'string', 'max:10'],
                'checklist' => ['required', 'array'],
                'attachments' => ['nullable', 'array', 'max:' . self::QC_MAX_FILES],
                'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            ];
            foreach (array_keys(self::QC_CHECKLIST) as $key) {
                $rules['checklist.' . $key] = ['required', Rule::in(['pass', 'fail'])];
            }
            $data = $request->validate($rules, [
                'qc_result.required' => 'Select the quality control result.',
                'next_action.required' => 'Select the next action.',
                'note.required' => 'Enter the quality control notes.',
                'inspected_by.required' => 'Enter who inspected the order.',
                'inspected_date.required' => 'Select the inspected date.',
                'inspected_time.required' => 'Select the inspected time.',
                'checklist.*.required' => 'Mark every checklist item as Pass or Fail.',
                'attachments.max' => 'Attach up to ' . self::QC_MAX_FILES . ' files.',
            ]);
            if (! in_array($data['next_action'], self::QC_NEXT_ACTIONS[$data['qc_result']], true)) {
                throw new OrderRuleException('Select a next action that fits the QC result.');
            }
            $failed = array_keys(array_filter($data['checklist'], fn ($v) => $v === 'fail'));
            if ($data['qc_result'] === 'passed' && $failed) {
                throw new OrderRuleException('QC Passed needs every checklist item to pass. Choose Needs Rework or QC Failed.');
            }
            if ($data['qc_result'] !== 'passed' && ! $failed) {
                throw new OrderRuleException('Mark the checklist items that failed for ' . self::QC_RESULTS[$data['qc_result']][0] . '.');
            }

            return $data;
        }

        if (OrderStatusService::needsTracking($order, $to)) {
            $data = $request->validate(self::trackingRules() + ['note' => ['nullable', 'string', 'max:2000']]);
            self::assertTrackingChannels($data);

            return $data;
        }

        return $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'attachment' => $file,
            'estimated_delivery_at' => ['nullable', 'date'],
        ], ['note.required' => 'Enter the status details.']);
    }

    /** The Tracking Details form. */
    public static function trackingRules(): array
    {
        return [
            'tracking_carrier' => ['required', 'string', 'max:120'],
            'tracking_number' => ['required', 'string', 'max:120'],
            'tracking_url' => ['nullable', 'url:http,https', 'max:1000'],
            'estimated_delivery_at' => ['nullable', 'date'],
            'shipment_method' => ['nullable', 'string', 'max:120'],
            'shipped_at' => ['nullable', 'date', 'before_or_equal:tomorrow'],
            'ship_from' => ['required', 'string', 'max:500'],
            'ship_to' => ['required', 'string', 'max:1000'],
            'handover' => ['nullable', Rule::in(['courier_pickup', 'drop_off'])],
            // Every further package of the order; the first one is the tracking number above.
            'more_tracking_numbers' => ['nullable', 'array', 'max:20'],
            'more_tracking_numbers.*' => ['string', 'max:120', 'distinct'],
            'signature_required' => ['nullable', 'boolean'],
            'window_from' => ['nullable', 'required_with:window_to', 'date_format:H:i'],
            'window_to' => ['nullable', 'required_with:window_from', 'date_format:H:i', 'after:window_from'],
            'items_shipped' => ['nullable', 'integer', 'min:1'],
            'notify_customer' => ['nullable', 'boolean'],
            'notify_delivery' => ['nullable', 'boolean'],
            'notify_channels' => ['nullable', 'array'],
            'notify_channels.*' => [Rule::in(['email', 'sms'])],
        ];
    }

    public static function assertTrackingChannels(array $data): void
    {
        if ((! empty($data['notify_customer']) || ! empty($data['notify_delivery'])) && empty($data['notify_channels'])) {
            throw new OrderRuleException('Choose Email or SMS, or turn the tracking notifications off.');
        }
    }

    /** Saves the Tracking Details form on the order (metadata "shipment") and adds it to the tracking history. */
    public static function trackingUpdate(EcommerceOrder $order, array $data, array $audit, string $status): array
    {
        $url = ($data['tracking_url'] ?? null) ?: self::carrierUrl($data['tracking_carrier'], $data['tracking_number']);
        $items = (int) $order->items()->sum('quantity');
        if (! empty($data['items_shipped']) && (int) $data['items_shipped'] > $items) {
            throw new OrderRuleException('This order has ' . $items . ' ' . ($items === 1 ? 'item' : 'items') . '. Enter that number or less in Items Shipped.');
        }
        $before = (array) (((array) ($order->metadata ?? []))['shipment'] ?? []);
        $keep = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : ($before[$key] ?? null);
        $shipment = [
            'more_tracking_numbers' => array_values(array_diff(array_filter(array_map('trim', (array) $keep('more_tracking_numbers'))), [$data['tracking_number']])),
            'signature_required' => $keep('signature_required') === null ? null : (bool) $keep('signature_required'),
            'window_from' => $keep('window_from'),
            'window_to' => $keep('window_to'),
            'items_shipped' => $keep('items_shipped') ? (int) $keep('items_shipped') : null,
            'carrier' => $data['tracking_carrier'],
            'tracking_number' => $data['tracking_number'],
            'tracking_url' => $url,
            'estimated_delivery' => $data['estimated_delivery_at'] ?? null,
            'method' => $data['shipment_method'] ?? null,
            'ship_date' => ! empty($data['shipped_at']) ? substr((string) $data['shipped_at'], 0, 10) : ($order->shipped_at?->toDateString() ?: now()->toDateString()),
            'ship_from' => $data['ship_from'],
            'ship_to' => $data['ship_to'],
            'handover' => $data['handover'] ?? null,
            // null: nothing was chosen (another screen), so the customer is told as usual.
            'notify_customer' => isset($data['notify_customer']) ? (bool) $data['notify_customer'] : null,
            'notify_delivery' => isset($data['notify_delivery']) ? (bool) $data['notify_delivery'] : null,
            'channels' => array_values(array_unique((array) ($data['notify_channels'] ?? []))),
            'status' => $status,
            'audit' => $audit,
        ];
        $meta = (array) ($order->metadata ?? []);
        $meta['shipment'] = $shipment;
        $meta['tracking_history'] = array_values(array_merge((array) ($meta['tracking_history'] ?? []), [$shipment]));

        return [
            'tracking_carrier' => $shipment['carrier'],
            'tracking_number' => $shipment['tracking_number'],
            'tracking_url' => $url,
            'estimated_delivery_at' => $shipment['estimated_delivery'],
            'metadata' => $meta,
        ];
    }

    /** Channels chosen in the Tracking Details form: [] = do not tell the customer, null = nothing chosen (all channels). */
    private static function shipmentChannels(?array $shipment, string $switch): ?array
    {
        if (! is_array($shipment) || ($shipment[$switch] ?? null) === null) {
            return null;
        }

        return $shipment[$switch] ? array_values((array) ($shipment['channels'] ?? [])) : [];
    }

    public static function carrierUrl(string $carrier, string $number): ?string
    {
        $n = urlencode($number);

        return match (true) {
            str_contains(strtolower($carrier), 'ups') => "https://www.ups.com/track?tracknum={$n}",
            str_contains(strtolower($carrier), 'fedex') => "https://www.fedex.com/fedextrack/?trknbr={$n}",
            str_contains(strtolower($carrier), 'usps') => "https://tools.usps.com/go/TrackConfirmAction?tLabels={$n}",
            str_contains(strtolower($carrier), 'dhl') => "https://www.dhl.com/en/express/tracking.html?AWB={$n}",
            default => null,
        };
    }

    private static function requireChannel(array $data): void
    {
        if (empty($data['notify_email']) && empty($data['notify_sms'])) {
            throw new OrderRuleException('Choose how the customer is told: Email, SMS or both.');
        }
    }

    private static function channels(array $data): array
    {
        return array_values(array_filter([! empty($data['notify_email']) ? 'email' : null, ! empty($data['notify_sms']) ? 'sms' : null]));
    }

    /** Who made the change, from where. Shown in the audit section of the popups. */
    public static function audit(Request $request, User $actor): array
    {
        $agent = (string) $request->userAgent();
        $role = $actor->role ?: (method_exists($actor, 'getRoleNames') ? (string) $actor->getRoleNames()->first() : '');

        return [
            'by' => $actor->name ?: $actor->email,
            'by_id' => $actor->id,
            'role' => $role ? ucwords(str_replace('_', ' ', $role)) : 'Staff',
            'at' => now()->toIso8601String(),
            'ip' => $request->ip(),
            'device' => self::device($agent),
            'browser' => self::browser($agent),
        ];
    }

    private static function device(string $agent): string
    {
        $os = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Unknown',
        };
        $mobile = preg_match('/Mobile|iPhone|Android(?!.*Tablet)/', $agent) && ! str_contains($agent, 'iPad');

        return $os === 'Unknown' ? 'Unknown device' : $os . ' ' . ($mobile ? 'Mobile' : (in_array($os, ['iPad'], true) ? 'Tablet' : 'Desktop'));
    }

    private static function browser(string $agent): string
    {
        foreach ([
            'Edg/' => 'Microsoft Edge', 'OPR/' => 'Opera', 'SamsungBrowser/' => 'Samsung Internet',
            'Firefox/' => 'Mozilla Firefox', 'CriOS/' => 'Google Chrome', 'Chrome/' => 'Google Chrome', 'Version/' => 'Safari',
        ] as $token => $name) {
            if (preg_match('#' . preg_quote($token, '#') . '([\d.]+)#', $agent, $m)) {
                return $name . ' v' . $m[1];
            }
        }

        return $agent === '' ? 'Unknown browser' : 'Other browser';
    }

    // ─── The changes ─────────────────────────────────────────────────────────

    private function move(EcommerceOrder $order, string $from, string $to, array $data, Request $request, User $actor): array
    {
        $attachment = $request->hasFile('attachment') ? OrderStatusService::storeFile($order, $request->file('attachment'), 'status') : null;
        $update = ['status' => $to] + array_filter(['estimated_delivery_at' => $data['estimated_delivery_at'] ?? null]);
        $channels = null;
        $tracked = OrderStatusService::needsTracking($order, $to);
        if ($tracked) {
            $update = self::trackingUpdate($order, $data, self::audit($request, $actor), $to) + $update;
            $update['shipped_at'] = ! empty($data['shipped_at']) ? \Illuminate\Support\Carbon::parse($data['shipped_at']) : ($order->shipped_at ?: now());
            $channels = self::shipmentChannels($update['metadata']['shipment'], 'notify_customer');
            $data['note'] = trim(($data['note'] ?? '') ?: 'The order has been shipped via ' . $data['tracking_carrier'] . '. Tracking number: ' . $data['tracking_number'] . '.');
        } elseif (in_array($to, [OrderStatus::SHIPPED, OrderStatus::PARTIALLY_FULFILLED], true) && ! $order->shipped_at) {
            $update['shipped_at'] = now();
        }
        // Later shipping steps follow the choices made in the Tracking Details form.
        if (! $tracked && in_array($to, [OrderStatus::IN_TRANSIT, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERY_EXCEPTION, OrderStatus::RETURNED_TO_SENDER, OrderStatus::RETURN_RECEIVED], true)) {
            $channels = self::shipmentChannels(((array) ($order->metadata ?? []))['shipment'] ?? null, 'notify_customer');
        }
        if (in_array($to, [OrderStatus::PICKED_UP, OrderStatus::COMPLETED], true) && ! $order->delivered_at && OrderStatus::fulfillmentMethod($order) === 'pickup') {
            $update['delivered_at'] = now(); // handed over at the counter
        }

        $dateBefore = $order->estimated_delivery_at?->copy();
        DB::transaction(function () use ($order, $from, $to, $update, $data, $actor, $attachment) {
            $order->update($update);
            $this->releaseLoyalty($order, $from);
            $this->record($order, $from, $to, OrderStatus::label($to), $data['note'], $actor, $attachment);
        });
        if ($channels !== []) {
            $this->notify($order, $to, $data['note'], $channels, null, null, ['return_estimate_at' => $data['estimated_delivery_at'] ?? null]);
            if (in_array($to, [OrderStatus::IN_PRODUCTION, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::IN_TRANSIT], true) && self::isLater($order->estimated_delivery_at, $dateBefore)) {
                $this->notify($order, $to, $data['note'], $channels, null, self::delayEvent($to), ['original_estimate_at' => $dateBefore]);
            }
        }

        return ['order' => $order, 'message' => 'Order status updated to ' . OrderStatus::label($to) . '.'];
    }

    private function deliver(EcommerceOrder $order, string $from, array $data, array $audit, Request $request, User $actor): array
    {
        $proof = $request->hasFile('proof') ? OrderStatusService::storeFile($order, $request->file('proof'), 'delivery') : null;
        $deliveredAt = ! empty($data['delivered_at'])
            ? \Illuminate\Support\Carbon::parse($data['delivered_at'])
            : \Illuminate\Support\Carbon::parse($data['delivery_date'] . ' ' . $data['delivery_time']);
        if ($deliveredAt->isAfter(now()->addMinutes(5))) {
            throw new OrderRuleException('The delivery date and time cannot be in the future.');
        }
        $confirmation = [
            'delivery_date' => $data['delivery_date'],
            'delivery_time' => $data['delivery_time'],
            'timezone' => $data['timezone'] ?? null,
            'delivered_at' => $deliveredAt->toIso8601String(),
            'delivered_by' => $data['delivered_by'],
            'tracking_number' => $data['tracking_number'] ?? $order->tracking_number,
            'signed_by' => ($data['signed_by'] ?? null) ?: null,
            'packages_delivered' => isset($data['packages_delivered']) ? (int) $data['packages_delivered'] : null,
            'confirmation' => $data['delivery_confirmation'],
            'notes' => $data['delivery_notes'] ?? null,
            'proof' => $proof,
            'confirmed_by' => $audit['by'],
            'confirmed_at' => $audit['at'],
            'audit' => $audit,
        ];
        $label = $data['delivery_confirmation'] === 'issue' ? 'Delivered with Issue' : 'Confirmed Delivered';
        $note = trim($label . ' by ' . $data['delivered_by'] . (filled($data['delivery_notes'] ?? null) ? '. ' . $data['delivery_notes'] : ''));

        DB::transaction(function () use ($order, $from, $deliveredAt, $confirmation, $data, $actor, $label, $note, $proof) {
            $order->update(array_filter([
                'status' => OrderStatus::DELIVERED,
                'delivered_at' => $deliveredAt,
                'tracking_number' => $order->tracking_number ?: ($data['tracking_number'] ?? null),
                'metadata' => array_merge((array) ($order->metadata ?? []), ['delivery_confirmation' => $confirmation]),
            ], fn ($v) => $v !== null));
            $this->releaseLoyalty($order, $from);
            $this->record($order, $from, OrderStatus::DELIVERED, 'Delivery confirmed: ' . $label, $note, $actor, $proof);
        });
        // "Send delivery notification on completion" from the Tracking Details form.
        $channels = self::shipmentChannels(((array) ($order->metadata ?? []))['shipment'] ?? null, 'notify_delivery');
        if ($channels !== []) {
            $this->notify($order, OrderStatus::DELIVERED, $data['delivery_notes'] ?? $label, $channels);
        }

        return ['order' => $order, 'message' => 'Delivery confirmed.'];
    }

    /** Quality Control: the inspection is saved on the order; its details stay in the staff-only log. */
    private function inspect(EcommerceOrder $order, string $from, array $data, array $audit, Request $request, User $actor): array
    {
        $inspectedAt = ! empty($data['inspected_at'])
            ? \Illuminate\Support\Carbon::parse($data['inspected_at'])
            : \Illuminate\Support\Carbon::parse($data['inspected_date'] . ' ' . $data['inspected_time']);
        if ($inspectedAt->isAfter(now()->addMinutes(5))) {
            throw new OrderRuleException('The inspected date and time cannot be in the future.');
        }
        $files = [];
        foreach ((array) $request->file('attachments', []) as $file) {
            $files[] = OrderStatusService::storeFile($order, $file, 'qc');
        }
        [$resultLabel, , $finalStatus] = self::QC_RESULTS[$data['qc_result']];
        $checklist = [];
        foreach (self::QC_CHECKLIST as $key => [$label, $hint]) {
            $checklist[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'result' => $data['checklist'][$key]];
        }
        $failed = array_column(array_filter($checklist, fn ($c) => $c['result'] === 'fail'), 'label');
        $qc = [
            'result' => $data['qc_result'],
            'result_label' => $resultLabel,
            'final_status' => $finalStatus,
            'next_action' => $data['next_action'],
            'checklist' => $checklist,
            'notes' => $data['note'],
            'inspected_by' => $data['inspected_by'],
            'inspected_date' => $data['inspected_date'],
            'inspected_time' => $data['inspected_time'],
            'timezone' => $data['timezone'] ?? null,
            'inspected_at' => $inspectedAt->toIso8601String(),
            'production_stage' => OrderStatus::label($from),
            'attachments' => $files,
            'audit' => $audit,
        ];

        DB::transaction(function () use ($order, $from, $actor, &$qc, $resultLabel, $failed) {
            $this->record($order, $from, OrderStatus::QUALITY_CONTROL, OrderStatus::label(OrderStatus::QUALITY_CONTROL), 'Your order is going through our quality control inspection.', $actor);
            $event = $order->logActivity('qc_inspection', 'Quality control: ' . $resultLabel,
                trim('Inspected by ' . $qc['inspected_by'] . '. Next action: ' . $qc['next_action'] . '.'
                    . ($failed ? ' Failed: ' . implode(', ', $failed) . '.' : '') . ' ' . $qc['notes']), true, $actor);
            $qc['reference'] = 'QC-' . now()->format('Y') . '-' . str_pad((string) $event->id, 5, '0', STR_PAD_LEFT);
            $meta = (array) ($order->metadata ?? []);
            $meta['quality_control'] = $qc;
            $meta['qc_history'] = array_values(array_merge((array) ($meta['qc_history'] ?? []), [$qc]));
            $order->update(['status' => OrderStatus::QUALITY_CONTROL, 'metadata' => $meta]);
        });
        if ($from !== OrderStatus::QUALITY_CONTROL) {
            $this->notify($order, OrderStatus::QUALITY_CONTROL, 'Your order is going through our quality control inspection.');
        }

        return ['order' => $order, 'message' => 'Quality control saved: ' . $resultLabel . ' (' . $qc['reference'] . ').'];
    }

    /** The order line that waits for stock, as it was when the order was put on hold. */
    private static function affectedItem(EcommerceOrder $order, array $data): ?array
    {
        if (empty($data['affected_item_id'])) {
            return null;
        }
        $item = $order->items->firstWhere('id', (int) $data['affected_item_id']);
        if (! $item) {
            throw new OrderRuleException('Select an item of this order.');
        }
        $missing = (int) $data['unavailable_quantity'];
        if ($missing > (int) $item->quantity) {
            throw new OrderRuleException('This order has ' . $item->quantity . ' of this item. Enter that number or less as the unavailable quantity.');
        }

        return ['id' => $item->id, 'name' => $item->product_name, 'ordered' => (int) $item->quantity, 'unavailable' => $missing];
    }

    private function hold(EcommerceOrder $order, string $from, array $data, array $audit, Request $request, User $actor): array
    {
        $attachment = $request->hasFile('attachment') ? OrderStatusService::storeFile($order, $request->file('attachment'), 'hold') : null;
        $hold = [
            'reason' => $data['hold_reason'],
            'details' => $data['note'],
            'next_action' => $data['next_action'],
            'resolution_type' => $data['resolution_type'],
            'resolution_date' => $data['resolution_type'] === 'date' ? $data['resolution_date'] : null,
            'customer_action_required' => (bool) $data['customer_action_required'],
            'customer_action' => $data['customer_action_required'] ? ($data['customer_action'] ?? null) : null,
            'affected_item' => $data['affected_item'] ?? null,
            'attachment' => $attachment,
            'notify' => self::channels($data),
            'held_from' => $from,
            'audit' => $audit,
            'release' => null,
        ];

        DB::transaction(function () use ($order, $from, $hold, $actor, $attachment) {
            $meta = (array) ($order->metadata ?? []);
            $meta['status_before_hold'] = $from;
            $meta['hold_reason'] = $hold['reason'] . ': ' . $hold['details'];
            $meta['hold'] = $hold;
            $order->update(['status' => OrderStatus::ON_HOLD, 'metadata' => $meta]);
            $this->record($order, $from, OrderStatus::ON_HOLD, 'Order placed on hold: ' . $hold['reason'], $hold['details'], $actor, $attachment);
        });
        $this->notify($order, OrderStatus::ON_HOLD, $hold['reason'] . '. ' . $hold['details']
            . ($hold['customer_action'] ? ' Action needed from you: ' . $hold['customer_action'] : ''), $hold['notify']);

        return ['order' => $order, 'message' => 'Order placed on hold.'];
    }

    private function release(EcommerceOrder $order, string $from, string $to, array $data, array $audit, Request $request, User $actor): array
    {
        $release = [
            'outcome' => $data['release_outcome'],
            'reason' => $data['release_reason'],
            'details' => $data['note'],
            'revised_delivery_date' => $data['revised_delivery_date'] ?? null,
            'notify' => self::channels($data),
            'resumed_to' => $to,
            'audit' => $audit,
        ];

        DB::transaction(function () use ($order, $from, $to, $release, $actor) {
            $meta = (array) ($order->metadata ?? []);
            unset($meta['status_before_hold'], $meta['hold_reason']);
            $hold = is_array($meta['hold'] ?? null) ? $meta['hold'] : [];
            $hold['release'] = $release;
            $meta['hold'] = $hold;
            $meta['holds'] = array_values(array_merge((array) ($meta['holds'] ?? []), [$hold]));
            $update = ['status' => $to, 'metadata' => $meta];
            if ($release['revised_delivery_date']) {
                $update['estimated_delivery_at'] = $release['revised_delivery_date'];
            }
            $order->update($update);
            $this->record($order, $from, $to, 'Hold released: ' . $release['outcome'], $release['reason'] . ' ' . $release['details'], $actor);
        });
        if ($release['notify']) {
            // One email: it also tells the new date when there is one.
            $this->notify($order, $to, $release['details'] . ($release['revised_delivery_date']
                ? ' New estimated delivery: ' . \Illuminate\Support\Carbon::parse($release['revised_delivery_date'])->format('M d, Y') . '.' : ''), $release['notify'], 'Hold Released – ' . OrderStatus::label($to), 'order_hold_released');
        }

        return ['order' => $order, 'message' => 'Hold released. The order is ' . OrderStatus::label($to) . ' again.'];
    }

    public static function isLater($date, $before): bool
    {
        return $date && $before && \Illuminate\Support\Carbon::parse($date)->startOfDay()->gt($before);
    }

    /** The email for a later date: on its way to the customer, or still with us. */
    private static function delayEvent(string $status): string
    {
        return in_array($status, OrderStatus::HANDED_OVER, true) ? 'order_delivery_delayed' : 'order_delayed';
    }

    private function cancel(EcommerceOrder $order, string $from, array $data, array $audit, Request $request, User $actor): array
    {
        $this->cancellationRequested = $order->after_sales_status === 'cancellation_requested';
        $refundable = self::refundable($order);
        $action = $data['refund_action'];
        $amount = match ($action) {
            'full' => $refundable,
            'partial' => round((float) $data['refund_amount'], 2),
            default => 0.0,
        };
        $method = $action === 'none' ? null : $data['refund_method'];

        // The money goes first: if it cannot be sent and cannot be left for later, nothing is cancelled.
        $refund = $amount > 0 ? $this->refund($order, $amount, $method, $data, $actor) : ['status' => 'none', 'record' => null, 'reference' => null, 'message' => null];

        $cancellation = [
            'reason' => $data['cancellation_reason'],
            'description' => $data['note'],
            'refund_action' => $action,
            'refund_action_label' => self::REFUND_ACTIONS[$action],
            'refund_method' => $method,
            'refund_method_label' => $method ? self::methodLabel($order, $method) : null,
            'refund_amount' => $amount,
            'refund_status' => $refund['status'],
            'refund_sent' => $refund['sent'] ?? null,
            'refund_reference' => $refund['reference'],
            'refund_request' => $refund['record'],
            'notify' => self::channels($data),
            'audit' => $audit,
        ];

        DB::transaction(function () use ($order, $from, $cancellation, $refund, $amount, $actor) {
            $meta = (array) ($order->metadata ?? []);
            unset($meta['status_before_hold'], $meta['hold_reason']);
            $meta['cancellation'] = $cancellation;
            $meta['cancellation_reason'] = $cancellation['reason'];
            $meta['cancellation_details'] = $cancellation['description'];
            $meta['cancelled_at'] = $cancellation['audit']['at'];
            $meta['cancelled_by'] = 'admin';
            $meta['refund_amount'] = $amount;
            $meta['refund_status'] = match ($refund['status']) {
                'refunded' => 'Refunded',
                'pending' => 'Refund Pending',
                default => 'No Refund',
            };
            $update = ['status' => OrderStatus::CANCELLED, 'metadata' => $meta];
            if ($refund['status'] === 'refunded') {
                $update['payment_status'] = $amount >= (float) $order->total_amount - 0.009 ? 'refunded' : 'partially_refunded';
            } elseif (! empty($refund['sent'])) {
                $update['payment_status'] = 'partially_refunded'; // the processor refused the rest
            }
            $order->update($update);
            $this->releaseResources($order, 'order cancelled by admin', $actor);
            $this->record($order, $from, OrderStatus::CANCELLED, 'Order cancelled: ' . $cancellation['reason'],
                $cancellation['description'] . ' Refund: ' . $cancellation['refund_action_label']
                . ($amount > 0 ? ' of $' . number_format($amount, 2) . ' to ' . $cancellation['refund_method_label'] . ($refund['status'] === 'pending' ? ' (pending)' : '') : '') . '.', $actor);
        });

        $this->notify($order, OrderStatus::CANCELLED, $cancellation['reason'] . '. ' . $cancellation['description'], $cancellation['notify']);
        // The refund has its own email. A refund that still waits for our team is told when it is sent.
        $return = $refund['return'] ?? null;
        match (true) {
            $refund['status'] === 'refunded' => RefundEmails::issued($return->fresh(['order', 'user'])),
            ! empty($refund['declined']) => RefundEmails::failed($return->fresh(['order', 'user']), $method, $amount),
            $refund['status'] === 'none' => RefundEmails::cancelled($order->fresh()),
            default => null,
        };

        return ['order' => $order, 'message' => 'Order cancelled.' . ($refund['message'] ? ' ' . $refund['message'] : '')];
    }

    /**
     * The customer cancels before production. The wallet part goes back at once (Mecarvi Cash Settings); what was
     * paid by card or PayPal is put in Refund Requests, where staff send it. An unpaid order has nothing to refund.
     */
    public function customerCancel(EcommerceOrder $order, User $customer, string $reason, ?string $details): EcommerceOrder
    {
        $lock = Cache::lock('order-status-change-' . $order->id, 60);
        if (! $lock->get()) {
            throw new OrderRuleException('This order is being changed right now. Please try again in a moment.', 409);
        }

        try {
            $order = $order->fresh(['items']);
            $from = strtolower((string) $order->status);
            if ($order->is_replacement) {
                throw new OrderRuleException('A replacement order cannot be cancelled here. Please contact us about your replacement request.');
            }
            if (! in_array($from, OrderStatus::BEFORE_PRODUCTION, true)) {
                throw new OrderRuleException('This order can no longer be cancelled from the customer panel.');
            }
            $paid = self::refundable($order);
            $cards = array_sum(OrderTenderRefundService::giftCardRemaining($order)) + array_sum(OrderTenderRefundService::voucherRemaining($order));

            DB::transaction(function () use ($order, $from, $customer, $reason, $details) {
                $meta = (array) ($order->metadata ?? []);
                $meta['cancellation_reason'] = $reason;
                $meta['cancellation_details'] = $details;
                $meta['cancelled_at'] = now()->toIso8601String();
                $meta['cancelled_by'] = 'customer';
                $meta['refund_reference'] = RefundEmails::newNumber(); // one number in every email about this refund
                $order->update(['status' => OrderStatus::CANCELLED, 'metadata' => $meta]);
                $this->releaseResources($order, 'order cancelled by customer', $customer);
                $this->record($order, $from, OrderStatus::CANCELLED, 'Order cancelled: ' . $reason, $details, $customer);
            });
            $order->refresh();

            $wallet = $paid > 0 ? min($paid, MecarviCashService::restoreOrderWalletPayment($order, 'Order cancelled by customer')) : 0.0;
            $due = round($paid - $wallet, 2);
            DB::transaction(function () use ($order, $customer, $reason, $details, $paid, $wallet, $due, $cards) {
                if ($due > 0) {
                    $this->cancellationRefundRequest($order, $due, $reason, $details, $customer);
                }
                $meta = (array) ($order->metadata ?? []);
                $meta['refund_amount'] = $paid > 0 ? $paid : round($cards, 2);
                $meta['refund_status'] = match (true) {
                    $due > 0 => 'Refund Initiated',
                    $wallet > 0 => 'Refunded to Wallet',
                    $cards > 0 => 'Refunded',
                    default => 'No Refund',
                };
                if ($wallet > 0) {
                    $meta['wallet_restored_amount'] = $wallet;
                }
                if ($due <= 0 && ($wallet > 0 || $cards > 0)) {
                    $meta['refund_to'] = $wallet > 0 ? 'Mecarvi Cash wallet' : 'Gift card / voucher used on this order';
                }
                $order->update(['metadata' => $meta] + ($wallet > 0 ? ['payment_status' => $due > 0 ? 'partially_refunded' : 'refunded'] : []));
            });

            return $order;
        } finally {
            $lock->release();
        }
    }

    /**
     * The verification of the order was declined: the order is cancelled at once. What was paid waits in Refund
     * Requests, where staff send it; gift cards and vouchers go back by themselves. The customer gets the
     * "verification declined" email instead of the cancellation email. Call inside the transaction of the decision.
     */
    public function cancelDeclined(EcommerceOrder $order, string $reason, Request $request, User $actor): bool
    {
        $from = strtolower((string) $order->status);
        if ($from !== OrderStatus::ON_HOLD || $order->is_replacement) {
            return false; // already closed, or on its way to the customer
        }
        $title = 'Order verification declined';
        $due = self::refundable($order);
        $audit = self::audit($request, $actor);
        $record = $due > 0 ? $this->cancellationRefundRequest($order, $due, $title, $reason, null, 'The verification of this order was declined, so it was cancelled. The refund is waiting to be sent.') : null;

        $meta = (array) ($order->metadata ?? []);
        unset($meta['status_before_hold'], $meta['hold_reason']);
        $meta['cancellation'] = [
            'reason' => $title,
            'description' => $reason,
            'refund_action' => $due > 0 ? 'full' : 'none',
            'refund_action_label' => self::REFUND_ACTIONS[$due > 0 ? 'full' : 'none'],
            'refund_method' => $due > 0 ? 'original' : null,
            'refund_method_label' => $due > 0 ? self::methodLabel($order, 'original') : null,
            'refund_amount' => $due,
            'refund_status' => $due > 0 ? 'pending' : 'none',
            'refund_sent' => null,
            'refund_reference' => null,
            'refund_request' => $record?->return_number,
            'notify' => ['email'],
            'audit' => $audit,
        ];
        $meta['cancellation_reason'] = $title;
        $meta['cancellation_details'] = $reason;
        $meta['cancelled_at'] = $audit['at'];
        $meta['cancelled_by'] = 'admin';
        $meta['refund_amount'] = $due;
        $meta['refund_status'] = $due > 0 ? 'Refund Pending' : 'No Refund';
        if ($record) {
            $meta['refund_reference'] = $record->return_number; // one number in every email about this refund
        }
        $order->update(['status' => OrderStatus::CANCELLED, 'metadata' => $meta]);
        $this->releaseResources($order, 'order verification declined', $actor);
        $this->record($order, $from, OrderStatus::CANCELLED, 'Order cancelled: ' . $title,
            $reason . ($due > 0 ? ' Refund of $' . number_format($due, 2) . ' is waiting in Refund Requests (' . $record->return_number . ').' : ''), $actor);

        return true;
    }

    private function cancellationRefundRequest(EcommerceOrder $order, float $amount, string $reason, ?string $details, ?User $customer, ?string $detail = null): EcommerceReturn
    {
        return EcommerceReturn::create([
            'return_number' => ((array) $order->metadata)['refund_reference'] ?? RefundEmails::newNumber(),
            'user_id' => $order->user_id ?: $customer?->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name ?: 'Customer',
            'reason' => 'Order cancelled: ' . $reason,
            'status' => 'processing',
            'return_status' => 'Refund Processing',
            'return_status_detail' => $detail ?? 'The customer cancelled this order before production. The refund is waiting to be sent.',
            'refund_origin' => ReturnRefundService::DIRECT,
            'claim_type' => 'order_cancellation',
            'refund_amount' => $amount,
            'items_subtotal' => $amount,
            'estimated_refund_amount' => $amount,
            'refund_method' => self::REFUND_METHODS['original'],
            'currency' => $order->currency ?: 'USD',
            'customer_explanation' => $customer ? $details : null,
            'admin_note' => $customer ? null : $details,
            'requested_at' => now(),
            'return_items' => [],
        ]);
    }

    private static function methodLabel(EcommerceOrder $order, string $method): string
    {
        if ($method === 'original') {
            $paid = trim((string) $order->payment_method);

            return 'Original Payment Method' . ($paid !== '' ? ' (' . ucwords(str_replace('_', ' ', $paid)) . ')' : '');
        }

        return self::REFUND_METHODS[$method];
    }

    /**
     * Sends the refund through the refund-request payout (Stripe / PayPal / wallet / store credit). When
     * it has to be done by hand (bank transfer, a payment with no processor reference, an unclear
     * answer from the processor), the refund request stays open in Refund Requests.
     */
    private function refund(EcommerceOrder $order, float $amount, string $method, array $data, User $actor): array
    {
        $record = EcommerceReturn::create([
            'return_number' => RefundEmails::newNumber(),
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name ?: 'Customer',
            'reason' => 'Order cancelled: ' . $data['cancellation_reason'],
            'status' => 'processing',
            'return_status' => 'Refund Processing',
            'return_status_detail' => 'Refund for an order cancelled by our team.',
            'refund_origin' => ReturnRefundService::DIRECT,
            'claim_type' => 'order_cancellation',
            'refund_amount' => $amount,
            'items_subtotal' => $amount,
            'estimated_refund_amount' => $amount,
            'approved_amount' => $amount,
            'approved_by' => $actor->name ?: 'Admin',
            'approved_at' => now(),
            'refund_method' => self::REFUND_METHODS[$method],
            'currency' => $order->currency ?: 'USD',
            'admin_note' => $data['note'],
            'requested_at' => now(),
            'return_items' => [],
        ]);
        $type = match ($method) {
            'wallet' => 'wallet',
            'store_credit' => 'gift_card',
            'bank_transfer' => 'bank_transfer',
            default => ReturnRefundService::methodType('original', $order),
        };

        try {
            $split = ['gift_card' => 0.0, 'voucher' => 0.0, 'other' => $amount]; // gift cards and vouchers go back in releaseResources()
            $payout = ReturnRefundService::send($record->load('order', 'user'), $type, ['amount' => $amount, 'method' => self::REFUND_METHODS[$method], 'split' => $split], false, null);
        } catch (ReturnRefundException $e) {
            // A part that already went out must never be forgotten: the request then stays open as well.
            $sent = (array) (((array) $record->fresh()->adjustments)['refund_partial'] ?? []);
            if ($e->errorCode === 'manual_payout_required' || $e->declined || ! empty($sent['sent'])) {
                $record->update(['return_status_detail' => 'Refund to be sent by hand: ' . $e->getMessage()]);

                return [
                    'status' => 'pending',
                    'return' => $record,
                    'declined' => $e->declined,
                    'sent' => (empty($sent['sent']['wallet']) ? 0 : (float) $sent['shares']['wallet']) + (empty($sent['sent']['gateway']) ? 0 : (float) $sent['shares']['gateway']),
                    'record' => $record->return_number,
                    'reference' => null,
                    'message' => 'The refund of $' . number_format($amount, 2) . ' could not be sent automatically and is waiting in Refund Requests (' . $record->return_number . ').',
                ];
            }
            $record->forceDelete();
            throw new OrderRuleException('The refund could not be made, so the order was not cancelled: ' . $e->getMessage());
        } catch (\Throwable $e) {
            $record->forceDelete();
            throw $e;
        }

        $record->update([
            'status' => 'refunded',
            'return_status' => 'Refunded',
            'return_status_detail' => 'Refund for an order cancelled by our team was sent.',
            'refunded_at' => now(),
            'adjustments' => array_merge(array_diff_key((array) ($record->fresh()->adjustments ?: []), ['refund_partial' => 1, 'refund_attempts' => 1]), [
                'refund_payout' => ['amount' => $amount, 'method' => self::REFUND_METHODS[$method], 'status' => $payout['status'], 'reference' => $payout['reference'], 'shares' => $payout['shares'], 'at' => now()->toIso8601String(), 'split' => $split],
            ]),
        ]);

        return ['status' => 'refunded', 'return' => $record, 'record' => $record->return_number, 'reference' => $payout['reference'], 'message' => '$' . number_format($amount, 2) . ' was refunded.'];
    }

    /** Stock, donations, gift cards, vouchers and points of a cancelled order go back once. */
    public function releaseResources(EcommerceOrder $order, string $why, ?User $actor): void
    {
        $meta = (array) ($order->metadata ?? []);
        if (empty($meta['stock_restored'])) {
            foreach ($order->items()->get() as $item) {
                $product = $item->product_id ? \App\Models\Product::whereKey($item->product_id)->lockForUpdate()->first() : null;
                if ($product && ! $product->is_digital && strtolower((string) $product->product_type) !== 'quotation' && $product->stock_quantity !== null) {
                    $stock = (int) $product->stock_quantity + max(0, (int) $item->quantity);
                    $attrs = is_array($product->attributes) ? $product->attributes : [];
                    if (array_key_exists('stockQuantity', $attrs)) {
                        $attrs['stockQuantity'] = (string) $stock;
                    }
                    $product->forceFill(['stock_quantity' => $stock, 'attributes' => $attrs])->save();
                }
            }
            $meta['stock_restored'] = true;
            $order->update(['metadata' => $meta]);
        }

        // A donation that was never paid has nothing to give back.
        \App\Models\Donation::where('order_id', $order->order_number)->where('status', 'Pending')->update(['status' => 'Failed']);
        \App\Models\Donation::where('order_id', $order->order_number)->whereNotIn('status', ['Refunded', 'Failed'])->update([
            'status' => 'Refunded',
            'reversed_by' => $actor?->name ?? 'Admin',
            'reversed_at' => now(),
            'refund_reason' => ucfirst($why),
        ]);
        $order->transactions()->update(['status' => 'refunded']);
        $order->refresh();
        $gift = OrderTenderRefundService::restoreGiftCards($order, null, $why, $actor?->id);
        $vouchers = OrderTenderRefundService::issueRefundVouchers($order, null, $why, $actor?->id, $actor?->name ?? 'Admin')['vouchers'];
        $order->refresh();
        if ($gift > 0 || $vouchers) { // for the refund email
            $order->update(['metadata' => array_merge((array) $order->metadata, ['cancel_refund_parts' => ['gift_card' => $gift, 'vouchers' => $vouchers]])]);
        }

        if ($order->user_id) {
            try {
                LoyaltyService::reverseOrderPoints($order, null, ucfirst($why));
                LoyaltyService::restoreRedeemedPoints($order, 'Restored redeemed points: ' . $why);
            } catch (\Throwable $e) {
                Log::warning("Loyalty reversal failed for {$order->order_number}: " . $e->getMessage());
            }
        }
    }

    /** Points become available at the status chosen in the loyalty settings. */
    private function releaseLoyalty(EcommerceOrder $order, string $from): void
    {
        if (! $order->user_id || strtolower((string) $order->payment_status) !== 'paid') {
            return;
        }
        try {
            LoyaltyService::releasePendingPoints($order);
        } catch (\Throwable $e) {
            Log::warning("Loyalty release failed for {$order->order_number}: " . $e->getMessage());
        }
    }

    private function record(EcommerceOrder $order, string $from, string $to, string $label, ?string $note, User $actor, ?array $file = null): void
    {
        $order->statusEvents()->create([
            'user_id' => $actor->id,
            'actor_name' => $actor->name ?: $actor->email,
            'status' => $to,
            'previous_status' => $from,
            'label' => $label,
            'note' => $note,
            'attachment_path' => $file['path'] ?? null,
            'attachment_name' => $file['name'] ?? null,
        ]);
    }

    /** Email and SMS to the customer, once per change. A failure never undoes the change. */
    /** Details of the customer's cancellation request being answered by the current cancellation. */
    private bool $cancellationRequested = false;

    /** The order asked for the customer's artwork (hold reason or next action). */
    private static function awaitsArtwork(EcommerceOrder $order): bool
    {
        $hold = (array) (((array) $order->metadata)['hold'] ?? []);

        return ($hold['reason'] ?? '') === 'Awaiting Artwork / Design Changes' || ($hold['next_action'] ?? '') === 'Awaiting Artwork';
    }

    private function notify(EcommerceOrder $order, string $to, ?string $reason, ?array $channels = null, ?string $statusLabel = null, ?string $emailKey = null, array $values = []): void
    {
        $event = match ($to) {
            OrderStatus::PROCESSING => 'order_processing',
            OrderStatus::CONFIRMED => 'order_confirmed',
            OrderStatus::IN_PRODUCTION => 'order_in_production',
            OrderStatus::PRODUCTION_COMPLETE => 'order_production_completed',
            OrderStatus::PROOF_REQUIRED => 'order_proof_required',
            OrderStatus::SHIPPED => 'order_shipped',
            OrderStatus::OUT_FOR_DELIVERY => 'order_out_for_delivery',
            OrderStatus::DELIVERED => 'order_delivered',
            OrderStatus::READY_FOR_PICKUP => 'order_ready_for_pickup',
            OrderStatus::PICKED_UP => 'order_picked_up',
            OrderStatus::DELIVERY_EXCEPTION => 'order_delivery_failed',
            OrderStatus::RETURNED_TO_SENDER => 'order_returning_to_sender',
            OrderStatus::RETURN_RECEIVED => 'order_returned_to_sender',
            OrderStatus::ON_HOLD => self::awaitsArtwork($order) ? 'order_artwork_required' : 'order_on_hold',
            OrderStatus::CANCELLED => $this->cancellationRequested ? 'order_cancellation_approved' : 'order_cancelled',
            default => 'order_status_changed',
        };
        if ($emailKey || $statusLabel) {
            $event = $emailKey ?: 'order_status_changed';
        }
        try {
            app(EmailNotificationService::class)->sendOrderEvent($event, $order->fresh(['items', 'pickupLocation']), $values + [
                'order_status' => $statusLabel ?: OrderStatus::label($to),
                'reason' => $reason ?: OrderStatus::label($to),
                'status_note' => $reason,
                'hold_reason' => $reason,
                'artwork_notes' => $reason,
                'delay_reason' => $reason,
                'cancellation_reason' => $reason,
                'proof_url' => rtrim((string) (config('services.user_panel.url') ?: url('/')), '/') . '/order-proof',
            ], $channels, true, ['activity' => false]);
            $order->logActivity('customer_notified', 'Customer Notified',
                'The customer was told "' . ($statusLabel ?: OrderStatus::label($to)) . '" by ' . implode(' and ', array_map(fn ($c) => $c === 'sms' ? 'SMS' : 'Email', $channels ?: ['email', 'sms'])) . '.', true);
        } catch (\Throwable $e) {
            Log::error("Order status notification [{$event}] failed for {$order->order_number}: " . $e->getMessage());
        }
    }
}
