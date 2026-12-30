<?php

namespace App\Support;

use App\Models\EcommerceOrder;
use App\Models\SiteSetting;
use App\Models\StorePickupLocation;
use App\Services\OrderConfirmationPresenter;
use App\Services\OrderStatusChangeService;
use Carbon\Carbon;

/**
 * The values of the pickup, production, shipping and delivery emails, read from the order itself.
 * What is not known is left out: the design then drops that line.
 */
final class EmailOrderData
{
    /** Days an order waits at the counter when the store has no hold time of its own. */
    public const HOLD_DAYS = 7;

    /** @param array $given what the action knows and the order does not (reason, dates before the change, ...) */
    public static function values(string $event, EcommerceOrder $order, array $given = []): array
    {
        $values = match ($event) {
            'order_ready_for_pickup', 'order_pickup_reminder', 'order_pickup_overdue', 'order_picked_up' => self::pickup($event, $order),
            'order_in_production', 'order_production_completed', 'order_delayed' => self::production($event, $order, $given),
            'order_shipped', 'order_out_for_delivery', 'order_delivered', 'order_delivery_failed', 'order_returning_to_sender',
            'order_returned_to_sender', 'order_delivery_delayed' => self::shipping($event, $order, $given),
            'order_on_hold' => EmailHoldData::hold($order),
            'order_hold_released' => EmailHoldData::released($order),
            default => null,
        };
        if ($values === null) {
            return [];
        }

        return array_filter($values, fn ($v) => $v !== null) + ['currency' => self::currency(), 'order_date' => self::day($order->order_date ?: $order->created_at)];
    }

    /** The currency every payment of the shop is taken in. The orders table has its own default, which is not it. */
    public static function currency(): string
    {
        return strtoupper((string) (env('CASHIER_CURRENCY') ?: 'USD'));
    }

    /* ------------------------------------------------------------------ dates */

    /** A moment in the time zone of the emails; a day without a time stays that day. */
    private static function local($at): Carbon
    {
        $at = Carbon::parse($at)->copy();

        return $at->format('H:i:s') === '00:00:00' ? $at : $at->setTimezone(EmailDesignData::ZONE);
    }

    public static function day($at, bool $long = false): ?string
    {
        return blank($at) ? null : self::local($at)->format($long ? 'l, M j, Y' : 'M j, Y');
    }

    /** "Jan 5, 2027 at 2:35 PM ET" */
    public static function at($at, bool $long = false): ?string
    {
        return blank($at) ? null : Carbon::parse($at)->copy()->setTimezone(EmailDesignData::ZONE)->format(($long ? 'l, ' : '') . 'M j, Y \a\t g:i A') . ' ET';
    }

    /** When the order last got one of these statuses. */
    public static function since(EcommerceOrder $order, string ...$statuses)
    {
        return $order->statusEvents()->reorder()->whereIn('status', $statuses)->max('created_at');
    }

    /* ------------------------------------------------------------------ pickup */

    public static function readySince(EcommerceOrder $order): Carbon
    {
        return Carbon::parse(self::since($order, OrderStatus::READY_FOR_PICKUP) ?: $order->updated_at)->setTimezone(EmailDesignData::ZONE);
    }

    /** The last day to pick the order up: the hold time of the store, or a week. */
    public static function pickupDeadline(EcommerceOrder $order): Carbon
    {
        return self::readySince($order)->startOfDay()->addDays(self::holdDays($order->pickupLocation));
    }

    public static function holdDays(?StorePickupLocation $store): int
    {
        if (! preg_match('/(\d+)\s*(hour|hr|day|week|month)?/i', (string) $store?->order_hold_duration, $m) || (int) $m[1] < 1) {
            return self::HOLD_DAYS;
        }

        return match (strtolower($m[2] ?? '')) {
            'hour', 'hr' => max(1, (int) ceil($m[1] / 24)),
            'week' => 7 * (int) $m[1],
            'month' => 30 * (int) $m[1],
            default => (int) $m[1],
        };
    }

    private static function days(int $n): string
    {
        return $n . ($n === 1 ? ' day' : ' days');
    }

    private static function pickup(string $event, EcommerceOrder $order): array
    {
        $ready = self::readySince($order);
        $deadline = self::pickupDeadline($order);
        $left = (int) Carbon::today(EmailDesignData::ZONE)->diffInDays($deadline, false);
        $items = (int) $order->items->sum('quantity');

        return [
            'ready_since' => $ready->format('M j, Y'),
            'pickup_deadline' => $deadline->format('M j, Y'),
            'pickup_deadline_day' => $deadline->format('l, M j, Y'),
            'days_left' => $left > 0 ? self::days($left) : 'Last day',
            'days_overdue' => $left < 0 ? self::days(-$left) : null,
            'pickup_hours' => self::hours($order->pickupLocation),
            'wording' => $event === 'order_pickup_reminder' && $left <= 0 ? ['{{days_left}} remaining' => '{{days_left}}'] : null,
        ] + ($event === 'order_picked_up' ? [
            'pickup_status' => 'Picked up',
            'picked_up_at' => self::at(self::since($order, OrderStatus::PICKED_UP) ?: now()),
            'items_collected' => $items > 0 ? "{$items} of {$items}" : null,
        ] : ['pickup_status' => 'Ready for pickup']);
    }

    /** The opening hours of the store: "Mon–Fri: 9 AM–6 PM\nSat: 10 AM–3 PM\nSun: Closed". */
    public static function hours(?StorePickupLocation $store): string
    {
        $schedule = $store?->weekly_schedule;
        $schedule = is_string($schedule) ? json_decode($schedule, true) : $schedule;
        $clock = fn ($time) => str_replace(':00', '', Carbon::parse($time)->format('g:i A'));
        $groups = [];
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day) {
            $d = (array) (((array) $schedule)[$day] ?? []);
            try {
                $text = match (true) {
                    ! $d => null,
                    strtolower((string) ($d['status'] ?? 'open')) === 'closed' => 'Closed',
                    filled($d['open'] ?? null) && filled($d['close'] ?? null) => $clock($d['open']) . '–' . $clock($d['close']),
                    default => null,
                };
            } catch (\Throwable) {
                $text = null;
            }
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['text'] === $text) {
                $groups[$last]['to'] = substr($day, 0, 3);
            } else {
                $groups[] = ['from' => substr($day, 0, 3), 'to' => null, 'text' => $text];
            }
        }

        return implode("\n", array_map(fn ($g) => $g['from'] . ($g['to'] ? '–' . $g['to'] : '') . ': ' . $g['text'], array_filter($groups, fn ($g) => $g['text'] !== null)));
    }

    /* ------------------------------------------------------------------ production */

    private static function production(string $event, EcommerceOrder $order, array $given): array
    {
        $method = OrderStatus::fulfillmentMethod($order);
        $started = self::since($order, OrderStatus::IN_PRODUCTION) ?: now();

        return match ($event) {
            'order_in_production' => [
                'production_status' => 'In production',
                'production_started' => self::day($started),
                'production_estimate' => self::productionEstimate($order, $started)?->format('M j, Y'),
            ],
            'order_production_completed' => [
                'production_status' => 'Production completed',
                'production_completed' => self::day(self::since($order, OrderStatus::PRODUCTION_COMPLETE) ?: now()),
                'fulfillment_method' => OrderStatus::methodLabel($method),
                'next_stage' => ['pickup' => 'Preparing for pickup', 'local_delivery' => 'Preparing for delivery'][$method] ?? 'Preparing for shipment',
                'wording' => $method === 'pickup' ? ['We’ll notify you once your order has shipped.' => 'We’ll notify you once your order is ready for pickup.'] : null,
            ],
            default => [
                'production_status' => 'Production delayed',
                'original_estimate' => self::day($given['original_estimate_at'] ?? null),
                'revised_estimate' => self::day($given['revised_estimate_at'] ?? $order->estimated_delivery_at),
                'delay_reason' => EmailModuleData::reason($given['delay_reason'] ?? null) ?? '',
                'delay_affects' => 'Entire order',
                // The date an admin changes is the date the customer gets the order, not the end of production.
                'wording' => $method === 'pickup' ? ['Your estimated completion date has been updated.' => 'Your estimated pickup date has been updated.', 'estimated completion:' => 'estimated pickup:', 'Production schedule' => 'Order schedule']
                    : ['Your estimated completion date has been updated.' => 'Your estimated delivery date has been updated.', 'estimated completion:' => 'estimated delivery:', 'Production schedule' => 'Order schedule'],
            ],
        };
    }

    /** The end of production, from the turnaround the customer chose; null when none was chosen. */
    private static function productionEstimate(EcommerceOrder $order, $started): ?Carbon
    {
        $meta = (array) ($order->metadata ?? []);
        $id = (string) ($meta['turnaround_time_id'] ?? '');
        $name = strtolower(trim((string) ($meta['turnaround_time'] ?? '')));
        if ($id === '' && $name === '') {
            return null;
        }
        $list = json_decode((string) SiteSetting::query()->value('turnaround_settings'), true);
        $list = collect(is_array($list) ? $list : []);
        $row = ($name !== '' ? $list->first(fn ($t) => strtolower(trim((string) ($t['name'] ?? ''))) === $name) : null)
            ?? ($id !== '' ? $list->first(fn ($t) => (string) ($t['id'] ?? '') === $id) : null);
        $time = OrderConfirmationPresenter::parseDays($row ? trim(($row['production_time_value'] ?? '') . ' ' . (($row['production_time_unit'] ?? '') ?: 'Business Days')) : $name);
        if (! $time) {
            return null;
        }
        $start = self::local($started);

        return $time['unit'] === 'hours' ? $start->addHours($time['max']) : $start->addWeekdays($time['max']);
    }

    /* ------------------------------------------------------------------ shipping and delivery */

    private static function shipping(string $event, EcommerceOrder $order, array $given): array
    {
        $meta = (array) ($order->metadata ?? []);
        $shipment = (array) ($meta['shipment'] ?? []);
        $proof = (array) ($meta['delivery_confirmation'] ?? []);
        $packages = self::packages($order, $shipment);
        $total = max(count($packages), (int) ($proof['packages_delivered'] ?? 0));
        $done = $event === 'order_delivered' && ! empty($proof['packages_delivered']) ? (int) $proof['packages_delivered'] : $total;
        $items = (int) $order->items->sum('quantity');
        $reason = EmailModuleData::reason($given['reason'] ?? null) ?? '';
        $now = $given['happened_at'] ?? now();
        $clock = fn ($t) => str_replace(':00', '', Carbon::parse($t)->format('g:i A'));
        $wording = $total === 1 ? ['packages out for delivery' => 'package out for delivery', 'packages returning' => 'package returning', 'packages affected' => 'package affected'] : [];
        if ($total === 0) {
            $wording += [' • {{packages_count}} packages out for delivery' => '', ' • {{packages_count}} packages returning' => '', ' • {{packages_count}} packages affected' => ''];
        }

        $values = [
            'packages' => $packages,
            'packages_count' => $total > 0 ? "{$done} of {$total}" : '',
            'carrier_service' => self::carrier($order, $shipment),
            'shipping_address' => self::address(($shipment['ship_to'] ?? null) ?: $order->shipping_address),
            'signature_required' => ! empty($shipment['signature_required']) ? 'Yes' : '',
        ];

        $values += match ($event) {
            'order_shipped' => [
                'shipped_date' => self::day($order->shipped_at ?: now()),
                'estimated_delivery' => self::day($order->estimated_delivery_at) ?? '',
                'items_shipped' => ! empty($shipment['items_shipped']) && $items > 0 ? "{$shipment['items_shipped']} of {$items}" : '',
            ],
            'order_out_for_delivery' => [
                'out_since' => self::at(self::since($order, OrderStatus::OUT_FOR_DELIVERY) ?: $now),
                'expected_day' => Carbon::now(EmailDesignData::ZONE)->format('l, M j, Y'),
                'delivery_window' => ! empty($shipment['window_from']) && ! empty($shipment['window_to']) ? $clock($shipment['window_from']) . '–' . $clock($shipment['window_to']) . ' ET' : '',
            ],
            'order_delivered' => [
                'delivered_at' => self::local($order->delivered_at ?: $now)->format('l, M j, Y') . "\n" . Carbon::parse($order->delivered_at ?: $now)->setTimezone(EmailDesignData::ZONE)->format('g:i A') . ' ET',
                'signed_by' => (string) ($proof['signed_by'] ?? ''),
            ],
            'order_delivery_failed' => [
                'attempted_at' => self::at(self::since($order, OrderStatus::DELIVERY_EXCEPTION) ?: $now),
                'reason' => $reason,
                'next_attempt' => self::upcoming($order->estimated_delivery_at),
            ],
            'order_returning_to_sender' => [
                'return_started_at' => self::at(self::since($order, OrderStatus::RETURNED_TO_SENDER) ?: $now),
                'return_estimate' => self::upcoming($given['return_estimate_at'] ?? null),
                'reason' => $reason,
            ],
            'order_returned_to_sender' => [
                'return_started' => self::day(self::since($order, OrderStatus::RETURNED_TO_SENDER)) ?? '',
                'received_day' => self::at(self::since($order, OrderStatus::RETURN_RECEIVED) ?: $now, true),
            ],
            'order_delivery_delayed' => [
                'original_estimate' => self::day($given['original_estimate_at'] ?? null, true) ?? '',
                'revised_estimate' => self::day($given['revised_estimate_at'] ?? $order->estimated_delivery_at, true) ?? '',
                'updated_at' => self::at($now),
                'delay_reason' => EmailModuleData::reason($given['delay_reason'] ?? null) ?? '',
            ],
        };
        if ($event === 'order_delivery_failed' && $values['signature_required'] === '') {
            $wording['Please ensure someone is available to sign for delivery. '] = '';
        }

        return $values + ['wording' => $wording ?: null];
    }

    private static function upcoming($date): string
    {
        return $date && self::local($date)->toDateString() > Carbon::now(EmailDesignData::ZONE)->toDateString() ? self::day($date, true) : '';
    }

    /** One row for every tracking number. */
    private static function packages(EcommerceOrder $order, array $shipment): array
    {
        $carrier = (string) ($order->tracking_carrier ?: ($shipment['carrier'] ?? ''));
        $numbers = array_values(array_unique(array_filter(array_merge([(string) $order->tracking_number], (array) ($shipment['more_tracking_numbers'] ?? [])))));

        return array_map(fn ($number, $i) => [
            'package_number' => (string) ($i + 1),
            'package_total' => (string) count($numbers),
            'tracking_number' => $number,
            'package_url' => ($i === 0 ? $order->tracking_url : null) ?: (OrderStatusChangeService::carrierUrl($carrier, $number) ?: ''),
        ], $numbers, array_keys($numbers));
    }

    private static function carrier(EcommerceOrder $order, array $shipment): string
    {
        $carrier = trim((string) $order->tracking_carrier);
        $method = trim((string) ($shipment['method'] ?? ''));

        return $method !== '' && $carrier !== '' && stripos($method, $carrier) !== false ? $method : trim("{$carrier} {$method}");
    }

    /** Name, street, city and country, each on its own line; addresses are stored as text or as fields. */
    public static function address($raw): string
    {
        $a = is_string($raw) && str_starts_with(trim($raw), '{') ? json_decode($raw, true) : $raw;
        if (is_array($a)) {
            $text = fn (...$keys) => trim((string) (collect($keys)->map(fn ($k) => $a[$k] ?? null)->first(fn ($v) => is_scalar($v) && filled($v)) ?? ''));
            $city = trim(implode(', ', array_filter([$text('city'), trim($text('state') . ' ' . $text('zip', 'zip_code', 'postal_code'))])));

            return implode("\n", array_unique(array_filter([
                $text('name', 'full_name') ?: trim($text('first_name') . ' ' . $text('last_name')),
                $text('company'),
                $text('street', 'address_line_1', 'address', 'line1'),
                $text('suite', 'address_line_2', 'apartment', 'line2'),
                $city ?: $text('city_state_zip'),
                $text('country'),
            ])));
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $raw))));

        return implode("\n", array_filter($lines, fn ($l) => ! preg_match('/^(phone:?|tel:?)?\s*[+(]?[\d][\d\s().+-]{6,}$/i', $l)));
    }
}
