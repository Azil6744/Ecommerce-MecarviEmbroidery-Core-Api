<?php

namespace App\Support;

use App\Models\EcommerceOrder;
use App\Services\OrderPaymentReference;
use Illuminate\Http\Request;

/**
 * Who may open an order: its owner, a super admin, or the guest who placed it. A guest has no account,
 * so checkout hands out a key for that one order, which the website keeps and sends back in a header.
 */
final class OrderAccess
{
    public const HEADER = 'X-Order-Key';

    /** Metadata only staff may see. */
    private const STAFF_METADATA = [
        'admin_notes', 'internal_notes', 'payment_intent_id', 'quality_control', 'qc_history', 'cancellation', 'cancelled_by',
        'hold', 'holds', 'hold_reason', 'status_before_hold', 'shipment', 'tracking_history', 'delivery_confirmation',
        'checkout_payload', 'coupon', 'deal',
    ];

    public static function key(EcommerceOrder $order): string
    {
        return hash_hmac('sha256', 'order-access|' . $order->id . '|' . $order->order_number, (string) config('app.key'));
    }

    public static function allows(Request $request, EcommerceOrder $order): bool
    {
        $user = $request->user();
        if ($user) {
            if ((method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) || ($order->user_id && (int) $order->user_id === (int) $user->id)) {
                return true;
            }
            $email = strtolower(trim((string) $user->email));
            if (! $order->user_id && $email !== '' && $email === strtolower(trim((string) $order->customer_email))) {
                return true;
            }
        }
        $sent = (string) $request->header(self::HEADER);

        return $sent !== '' && hash_equals(self::key($order), $sent);
    }

    /** Someone else's order looks the same as one that does not exist. */
    public static function assert(Request $request, EcommerceOrder $order): void
    {
        abort_unless(self::allows($request, $order), 404, 'Order not found.');
    }

    public static function customerMetadata(mixed $metadata): array
    {
        return array_diff_key(OrderPaymentReference::hide(is_array($metadata) ? $metadata : []), array_flip(self::STAFF_METADATA));
    }
}
