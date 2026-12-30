<?php

namespace App\Support;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderVerification;
use App\Services\OrderConfirmationPresenter;
use App\Services\OrderStatusChangeService;
use Carbon\Carbon;

/** The values of the verification, "on hold" and "hold released" emails, read from the order and its verification. */
final class EmailHoldData
{
    private const MATERIALS_IN = 'Materials / inventory received.';

    /** What each document must show; the admin only picks its name. Same words as the admin's request popup. */
    private const DOCUMENTS = [
        '/payment card|credit card|debit card/i' => 'Photo of the card showing only the last 4 digits and the cardholder name.',
        '/selfie/i' => 'Clear photo of your face next to your government photo ID.',
        '/photo id|government|passport|license/i' => 'Driver’s license, passport, or national identity card.',
        '/proof of payment|bank confirmation/i' => 'Screenshot of your online bank showing the transaction.',
        '/billing statement|utility bill/i' => 'Document showing your name and billing address (last 90 days).',
        '/bank statement/i' => 'Recent monthly statement showing the cardholder account.',
    ];

    /** "Dec 31, 2026" and "11:59 PM ET" on two lines. */
    public static function moment($at, bool $long = false): string
    {
        if (blank($at)) {
            return '';
        }
        $at = Carbon::parse($at)->copy()->setTimezone(EmailDesignData::ZONE);

        return $at->format($long ? 'l, M j, Y' : 'M j, Y') . "\n" . $at->format('g:i A') . ' ET';
    }

    /* ------------------------------------------------------------------ verification */

    public static function verification(string $event, EcommerceOrderVerification $v, array $given = []): array
    {
        $order = $v->order?->fresh();
        $meta = (array) ($order?->metadata ?? []);
        $status = strtolower((string) $order?->status);
        $asked = array_values(array_filter((array) ($given['requested_documents'] ?? [])));
        $note = trim((string) ($given['review_note'] ?? ''));

        return [
            'order_date' => $order ? EmailOrderData::day($order->order_date ?: $order->created_at) : '',
            'requested_date' => EmailOrderData::day($v->created_at),
            'deadline_date' => self::moment($v->deadline_at, $event === 'order_verification_reminder'),
            'verification_status' => match ($event) {
                'order_verification_more_info' => 'Awaiting information',
                'order_verification_approved' => 'Approved',
                'order_verification_declined' => 'Declined',
                'order_verification_expired' => 'Expired',
                default => 'Awaiting verification',
            },
            'verified_at' => self::moment($v->verified_at),
            'requested_information' => array_map(fn ($name) => ['name' => $name, 'about' => self::about((string) $name)], $asked),
            'review_note' => $note,
            'order_status' => $order ? ucfirst(strtolower(str_replace('-', ' ', OrderStatus::label($status)))) : '',
            'order_cancelled_at' => $status === OrderStatus::CANCELLED ? self::moment($meta['cancelled_at'] ?? null) : '',
            'on_hold_since' => $order && $status === OrderStatus::ON_HOLD ? EmailOrderData::day(self::heldSince($order) ?: $v->created_at) : '',
            // The declined email is only true about a cancellation when there was one.
            'wording' => $event === 'order_verification_declined' && $status !== OrderStatus::CANCELLED ? [
                'If payment was collected, you’ll receive a separate refund notification once the refund is issued. If no payment was collected, no refund is required.' => 'Contact our support team if you have questions about your order.',
            ] : null,
        ];
    }

    private static function about(string $name): string
    {
        foreach (self::DOCUMENTS as $like => $text) {
            if (preg_match($like, $name)) {
                return $text;
            }
        }

        return '';
    }

    private static function heldSince(EcommerceOrder $order)
    {
        return EmailOrderData::since($order, OrderStatus::ON_HOLD, 'pending_verification');
    }

    /* ------------------------------------------------------------------ hold */

    public static function hold(EcommerceOrder $order): array
    {
        $hold = (array) (((array) $order->metadata)['hold'] ?? []);
        $reason = trim((string) ($hold['reason'] ?? ''));
        $item = self::item($order, $hold);
        $missing = (int) ($hold['affected_item']['unavailable'] ?? 0);
        $until = EmailOrderData::day($hold['resolution_date'] ?? null) ?? '';
        $action = trim((string) ($hold['customer_action'] ?? ''));
        $words = $item ? [] : [
            'Your order is temporarily on hold because an item is currently out of stock.' => [
                'Customer Requested Hold' => 'Your order is on hold, as you requested.',
                'Awaiting Artwork / Design Changes' => 'Your order is temporarily on hold because we are waiting for your artwork or design changes.',
                'Payment Issue' => 'Your order is temporarily on hold because of a payment issue.',
                'Verification Required' => 'Your order is temporarily on hold because it needs to be verified.',
                'Address Verification' => 'Your order is temporarily on hold because we need to confirm the address.',
                OrderStatusChangeService::STOCK_HOLD => 'Your order is temporarily on hold because an item or material is delayed.',
                'Production Issue' => 'Your order is temporarily on hold because of a production issue.',
                'Quality Issue' => 'Your order is temporarily on hold because of a quality issue.',
            ][$reason] ?? 'Your order is temporarily on hold.',
        ] + ($reason === OrderStatusChangeService::STOCK_HOLD ? [] : [
            'We’ll resume processing once the item is available and notify you of any revised completion estimate.' => 'We’ll resume processing once this is resolved and notify you of any revised completion estimate.',
            'No action is required if you prefer to wait.' => 'No action is required from you at this time.',
            'Prefer not to wait? ' => 'Questions about your order? ',
            ' to discuss available alternatives or cancellation options.' => '.',
        ]);
        if ($action !== '') {
            $words = ["\nNo action is required if you prefer to wait." => ''] + $words;
        }

        return [
            'on_hold_since' => self::moment($hold['audit']['at'] ?? self::heldSince($order) ?? now()),
            'unavailable_quantity' => $item && $missing > 0 ? self::units($missing, (int) $hold['affected_item']['ordered']) : '',
            'restock_date' => $item ? $until : '',
            'hold_type' => $item ? '' : $reason,
            'hold_details' => $item ? '' : trim((string) ($hold['details'] ?? '')),
            'hold_until' => $item ? '' : $until,
            'customer_action' => $action,
            'wording' => $words ?: null,
        ] + $item;
    }

    public static function released(EcommerceOrder $order): array
    {
        $hold = (array) (((array) $order->metadata)['hold'] ?? []);
        $release = (array) ($hold['release'] ?? []);
        $reason = trim((string) ($release['reason'] ?? ''));
        // The item is only "back in stock" when that is why the order goes on.
        $item = $reason === self::MATERIALS_IN ? self::item($order, $hold) : [];
        $ordered = (int) ($hold['affected_item']['ordered'] ?? 0);
        $method = OrderStatus::fulfillmentMethod($order);

        return [
            'hold_released_at' => self::moment($release['audit']['at'] ?? now()),
            'available_quantity' => $item && $ordered > 0 ? self::units($ordered, $ordered) : '',
            'revised_estimate' => EmailOrderData::day($release['revised_delivery_date'] ?? null) ?? '',
            // The date an admin enters is the date the customer gets the order.
            'wording' => ['Updated estimated completion' => $method === 'pickup' ? 'Updated estimated pickup' : 'Updated estimated delivery'] + ($item ? [] : [
                'The item that was holding your order is back in stock, and your order can now proceed.' => [
                    'Customer provided updated artwork and confirmed to proceed.' => 'We received your updated artwork, and your order can now proceed.',
                    'Payment received.' => 'We received your payment, and your order can now proceed.',
                    'Verification completed.' => 'Your order has been verified and can now proceed.',
                    'Address confirmed.' => 'Your address is confirmed, and your order can now proceed.',
                    self::MATERIALS_IN => 'The materials for your order have arrived, and your order can now proceed.',
                    'Issue resolved internally.' => 'The issue that was holding your order is resolved, and your order can now proceed.',
                    'Customer asked to proceed.' => 'As you asked, your order can now proceed.',
                ][$reason] ?? 'Your order is no longer on hold and can now proceed.',
            ]),
        ] + $item;
    }

    private static function units(int $part, int $all): string
    {
        return "{$part} of {$all} " . ($all === 1 ? 'unit' : 'units');
    }

    /** Name, options and photo of the order line that was waiting; empty when none was named. */
    private static function item(EcommerceOrder $order, array $hold): array
    {
        $item = empty($hold['affected_item']['id']) ? null : $order->items->firstWhere('id', (int) $hold['affected_item']['id']);

        return $item ? [
            'item_name' => $item->product_name,
            'item_options' => self::options($item),
            'item_image' => self::photo($item),
        ] : [];
    }

    /** "Black • L" */
    public static function options($orderItem): string
    {
        $first = OrderConfirmationPresenter::optionLines($orderItem)[0] ?? '';
        preg_match('/(?:^|\| )Color: ([^|]+)/', $first, $color);
        preg_match('/(?:^|\| )Size: ([^|]+)/', $first, $size);

        return implode(' • ', array_filter([trim($color[1] ?? ''), trim($size[1] ?? '')]));
    }

    public static function photo($orderItem): string
    {
        $options = (array) $orderItem->product_options;
        foreach ([$options['product_image'] ?? null, $options['image'] ?? null, $options['image_url'] ?? null, OrderConfirmationPresenter::itemImage($orderItem)] as $photo) {
            if (is_string($photo) && ($small = EmailPhotos::thumb($photo, 360, 360)) !== '') {
                return $small;
            }
        }

        return '';
    }
}
