<?php

namespace App\Services;

use App\Models\DeliveryTime;
use App\Models\EcommerceOrder;
use App\Models\ShippingMethod;
use App\Support\OrderStatus;
use Illuminate\Support\Carbon;

/**
 * Everything the "Order Confirmed" page shows that is not a plain order column:
 * labels, the delivery estimate, payment details, item spec lines and what the customer may still change.
 */
class OrderConfirmationPresenter
{
    public static function extras(EcommerceOrder $order): array
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $payload = is_array($meta['checkout_payload'] ?? null) ? $meta['checkout_payload'] : [];
        $status = OrderStatus::normalize($order->status);
        $editable = ! $order->is_replacement && in_array($status, OrderStatus::BEFORE_PRODUCTION, true);
        $delivery = self::deliveryEstimate($order, $meta, $payload);

        return [
            'status_label' => OrderStatus::label($order->status),
            'payment_status_label' => OrderStatus::paymentLabel($order->payment_status),
            'tax_rate' => isset($meta['tax_rate']) ? round((float) $meta['tax_rate'], 4) : null,
            'gift_packaging_amount' => round((float) ($meta['packaging_amount'] ?? $payload['packaging_amount'] ?? 0), 2),
            'turnaround_amount' => round((float) ($meta['turnaround_amount'] ?? $payload['turnaround_amount'] ?? 0), 2),
            'items_count' => (int) $order->items->sum('quantity'),
            'estimated_delivery_at' => $delivery['date'],
            'delivery_window_label' => $delivery['window'],
            'delivery_method_label' => self::deliveryMethodLabel($order, $payload),
            'payment' => self::payment($order, $meta),
            'can_cancel' => $editable,
            'can_change_address' => $editable && self::shippingType($order, $payload) !== 'pickup',
            'items' => $order->items->map(fn ($item) => array_merge($item->toArray(), [
                'image_url' => self::itemImage($item),
                'option_lines' => self::optionLines($item),
            ]))->values()->all(),
        ];
    }

    /** "Sep 28, 2026" + "(2–3 Business Days)". Real data only: null when nothing says when it arrives. */
    private static function deliveryEstimate(EcommerceOrder $order, array $meta, array $payload): array
    {
        if (self::shippingType($order, $payload) === 'pickup' && ! empty($payload['pickup_date'])) {
            try {
                return ['date' => Carbon::parse($payload['pickup_date'])->toIso8601String(), 'window' => 'Store Pick Up'];
            } catch (\Throwable) {
            }
        }

        $windowText = $meta['delivery_window'] ?? $payload['delivery_estimate'] ?? null;
        $range = self::parseDays($windowText) ?? self::parseDays($order->shipping_method);
        if (! $range && filled($order->shipping_method)) {
            $days = DeliveryTime::where('label', $order->shipping_method)->value('estimated_days')
                ?? ShippingMethod::where('name', $order->shipping_method)->value('estimated_days');
            $range = self::parseDays($days);
        }

        $window = $range ? self::windowLabel($range) : null;
        if ($order->estimated_delivery_at) {
            return ['date' => $order->estimated_delivery_at->toIso8601String(), 'window' => $window];
        }
        if (! $range) {
            return ['date' => null, 'window' => null];
        }

        $start = Carbon::parse($order->created_at ?? now());
        $date = $range['unit'] === 'hours' ? $start->copy()->addHours($range['max']) : $start->copy()->addWeekdays($range['max']);

        return ['date' => $date->toIso8601String(), 'window' => $window];
    }

    /** "2-3 business days" → [min 2, max 3, unit days]. */
    public static function parseDays($text): ?array
    {
        if (! is_string($text) && ! is_numeric($text)) {
            return null;
        }
        if (! preg_match('/(\d+)\s*(?:(?:-|–|—|to)\s*(\d+))?\s*(business\s*days?|days?|hours?|hrs?)?/iu', (string) $text, $m)) {
            return null;
        }
        $unitWord = strtolower($m[3] ?? '');
        if ($unitWord === '' && ! is_numeric($text)) {
            return null; // a bare number inside a name ("Shipping 2") is not a delivery time
        }
        $min = (int) $m[1];
        $max = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : $min;

        return ['min' => min($min, $max), 'max' => max($min, $max), 'unit' => str_starts_with($unitWord, 'h') ? 'hours' : 'days'];
    }

    private static function windowLabel(array $r): string
    {
        $span = $r['min'] === $r['max'] ? (string) $r['max'] : "{$r['min']}–{$r['max']}";
        if ($r['unit'] === 'hours') {
            return "{$span} Hours";
        }

        return $span . ($r['max'] === 1 ? ' Business Day' : ' Business Days');
    }

    private static function shippingType(EcommerceOrder $order, array $payload): string
    {
        $type = strtolower((string) ($order->shipping_type ?? $payload['shipping_type'] ?? ''));
        if ($type === '' && str_contains(strtolower((string) $order->shipping_method), 'pick')) {
            $type = 'pickup';
        }

        return $type ?: 'delivery';
    }

    private static function deliveryMethodLabel(EcommerceOrder $order, array $payload): string
    {
        $type = self::shippingType($order, $payload);
        if ($type === 'pickup') {
            return 'Store Pick Up';
        }
        $method = trim((string) $order->shipping_method);
        // Strip a "(2-3 Business Days)" suffix: the window is shown next to the date.
        $method = trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $method));

        return $method !== '' ? $method : ($type === 'shipping' ? 'Carrier Shipping' : 'Direct Delivery');
    }

    private static function payment(EcommerceOrder $order, array $meta): array
    {
        $method = strtolower((string) ($order->payment_method ?: ($meta['payment_type'] ?? '')));
        $last4 = $meta['card_last_four'] ?? $order->card_last_four ?? null;
        $brand = $meta['card_brand'] ?? null;
        if (! $brand || in_array(strtolower($brand), ['stripe', 'card'], true)) {
            $brand = 'Card';
        }

        [$badge, $label] = match (true) {
            $method === 'wallet' => ['WALLET', 'Mecarvi Wallet'],
            $method === 'paypal' => ['PAYPAL', 'PayPal'],
            in_array($method, ['stripe', 'card', 'credit_card', 'debit_card'], true) => [strtoupper($brand), $last4 ? "{$brand} ending in {$last4}" : "{$brand} Payment"],
            in_array($method, ['gift_card', 'giftcard'], true) => ['GIFT CARD', 'Mecarvi Gift Card'],
            $method === 'voucher' => ['VOUCHER', 'Mecarvi Voucher'],
            default => [strtoupper(str_replace('_', ' ', $method ?: 'other')), ucwords(str_replace('_', ' ', $method ?: 'Other'))],
        };

        $paid = strtolower((string) $order->payment_status) === 'paid';
        $paidAt = null;
        if ($paid) {
            $paidAt = $meta['charged_at']
                ?? optional($order->transactions()->where('type', 'payment')->first()?->created_at)->toIso8601String()
                ?? optional($order->created_at)->toIso8601String();
        }

        return [
            'method' => $method,
            'badge' => $badge,
            'label' => $label,
            'paid' => $paid,
            'paid_at' => $paidAt,
            'amount_paid' => $paid ? round((float) $order->total_amount, 2) : 0.0,
            // Customer-facing reference; the processor's own id stays server-side (OrderPaymentReference).
            'transaction_id' => $order->order_number ? 'tx_' . strtolower(str_replace(['-', ' ', '#'], '', $order->order_number)) : null,
        ];
    }

    private static function itemImage($item): ?string
    {
        $opts = is_array($item->product_options) ? $item->product_options : [];
        foreach ([$opts['product_image'] ?? null, $opts['image'] ?? null] as $img) {
            if (is_string($img) && $img !== '' && ! str_starts_with($img, 'data:')) {
                return $img;
            }
        }
        $product = $item->product;
        if (! $product) {
            return null;
        }
        $images = $product->images;
        if (is_string($images)) {
            $images = json_decode($images, true);
        }
        if (is_array($images) && ! empty($images)) {
            $first = reset($images);
            $first = is_array($first) ? ($first['url'] ?? $first['path'] ?? null) : $first;
            if (is_string($first) && $first !== '') {
                return $first;
            }
        }

        return $product->thumbnail ?? $product->image ?? null;
    }

    /** ["Product: T-Shirt | Color: Black | Size: L", "Placement: Left Chest", "Design: Standard Embroidery"]. */
    public static function optionLines($item): array
    {
        $o = is_array($item->product_options) ? $item->product_options : (json_decode((string) $item->product_options, true) ?: []);
        $text = function ($v) use (&$text): string {
            if (is_array($v)) {
                if (array_is_list($v)) {
                    return implode(', ', array_filter(array_map($text, $v)));
                }
                return (string) ($v['name'] ?? $v['label'] ?? $v['value'] ?? $v['color_name'] ?? '');
            }
            $s = trim((string) $v);

            return (str_starts_with($s, 'http') || str_starts_with($s, 'data:') || strlen($s) > 80) ? '' : $s;
        };

        $colors = [];
        $sizes = [];
        foreach ((array) ($o['color_breakdown'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $picked = array_keys(array_filter((array) ($row['sizes'] ?? []), fn ($q) => (int) $q > 0));
            if ($picked || empty($row['sizes'])) {
                $colors[] = $text($row['color'] ?? '');
                $sizes = array_merge($sizes, $picked);
            }
        }
        $color = $text($o['catalog_color'] ?? $o['color'] ?? null) ?: implode(', ', array_unique(array_filter($colors)));
        $size = $text($o['catalog_size'] ?? $o['size'] ?? null) ?: implode(', ', array_unique($sizes));

        if ($color === '' && is_string($o['variant'] ?? null)) {
            $color = trim(explode('|', $o['variant'])[0]);
        }

        $type = $item->product?->category?->name ?? null;
        $first = array_filter([
            $type ? "Product: {$type}" : null,
            $color !== '' ? "Color: {$color}" : null,
            $size !== '' ? "Size: {$size}" : null,
        ]);

        $lines = [];
        if ($first) {
            $lines[] = implode(' | ', $first);
        }
        $placement = $text($o['placements'] ?? null) ?: $text($o['placement'] ?? null);
        if ($placement !== '') {
            $lines[] = "Placement: {$placement}";
        }
        $design = $text($o['embroidery_type'] ?? null) ?: $text($o['design'] ?? null) ?: $text($o['digitizing_option'] ?? null);
        if ($design !== '') {
            $lines[] = "Design: {$design}";
        }

        return $lines;
    }
}
