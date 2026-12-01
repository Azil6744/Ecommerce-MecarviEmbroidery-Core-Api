<?php

namespace App\Services;

use App\Models\EcommerceOrder;

/**
 * The payment processor's id of the money taken for an order (Stripe pi_/ch_, PayPal sale id).
 * Only the server writes it, after the processor confirmed the payment; refunds are made against it.
 */
class OrderPaymentReference
{
    /** Does not save the order: the caller saves it together with the payment status. */
    public static function set(EcommerceOrder $order, string $processor, string $reference, float $amount): void
    {
        $reference = trim($reference);
        if ($reference === '') {
            return;
        }
        $order->metadata = array_merge(is_array($order->metadata) ? $order->metadata : [], [
            'charge_id' => $reference,
            'payment_processor' => $processor,
            'charged_amount' => round($amount, 2),
            'charged_at' => now()->toIso8601String(),
        ]);
        if ($order->exists) {
            $order->transactions()->whereNull('gateway_reference')->update(['gateway_reference' => $reference]);
        }
    }

    public static function get(EcommerceOrder $order): string
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        // One by one: an empty string must not hide a reference saved elsewhere.
        foreach ([$order->payment_intent_id, $meta['charge_id'] ?? null, $meta['transaction_id'] ?? null] as $ref) {
            if (filled($ref)) {
                return trim((string) $ref);
            }
        }

        return trim((string) $order->transactions()->whereNotNull('gateway_reference')->value('gateway_reference'));
    }

    /** Order metadata without the payment ids, for customers. */
    public static function hide(array $metadata): array
    {
        return array_diff_key($metadata, array_flip(['charge_id', 'transaction_id', 'payment_processor', 'charged_amount', 'charged_at']));
    }
}
