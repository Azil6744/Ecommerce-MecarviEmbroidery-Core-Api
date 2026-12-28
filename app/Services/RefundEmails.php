<?php

namespace App\Services;

use App\Models\EcommerceGiftCard;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\EcommerceVoucher;
use App\Support\EmailModuleData;
use App\Support\EmailOrderData;
use Illuminate\Support\Facades\Log;

/**
 * The refund emails. They name only the payment methods that really got money back: an order paid by card
 * shows the card, an order paid with a card and Mecarvi Cash shows both.
 */
class RefundEmails
{
    /** Everything of this refund was sent. */
    public static function issued(EcommerceReturn $return): void
    {
        self::guard(function () use ($return) {
            $adj = (array) ($return->adjustments ?: []);
            $payout = $adj['refund_payout'] ?? $adj['refund_partial'] ?? null;
            if (! $payout || ! $return->order) {
                return;
            }
            $parts = self::parts($return, $payout, true);
            self::send('order_refunded', $return->order, $parts['rows'], [
                'refund_reference' => self::number($return->return_number),
                'refund_date' => EmailOrderData::day($return->refunded_at ?: now()),
                'reason' => self::reason($return->reason),
                'original' => $parts['original'],
            ], $return->user?->email, 'return-' . $return->id);
        });
    }

    /** The payment processor refused its part. $method and $amount are what the admin tried to send. */
    public static function failed(EcommerceReturn $return, $method = null, $amount = null): void
    {
        self::guard(function () use ($return, $method, $amount) {
            $order = $return->order;
            if (! $order) {
                return;
            }
            $adj = (array) ($return->adjustments ?: []);
            $partial = $adj['refund_partial'] ?? null;
            $method = is_string($method) && $method !== '' ? $method : (string) ($partial['method'] ?? $return->refund_method ?: 'original');
            $type = ReturnRefundService::methodType($method, $order);
            $total = round((float) ($partial['amount'] ?? (is_numeric($amount) ? $amount : ($return->approved_amount ?: $return->refund_amount))), 2);
            $rows = match (true) {
                (bool) $partial => self::parts($return, $partial, false)['rows'],
                $return->claim_type === 'order_cancellation' => self::givenBack($order),
                default => [],
            };
            $sent = round(array_sum(array_column($rows, 'amount')), 2);
            $failed = $partial ? round((float) ($partial['shares'][empty($partial['sent']['gateway']) ? 'gateway' : 'wallet'] ?? 0), 2) : $total;
            if ($failed <= 0) {
                return;
            }
            $part = self::method($order, $type, null);
            self::send('order_refund_failed', $order, $rows, [
                'refund_reference' => self::number($return->return_number),
                'failed_date' => EmailOrderData::day(now()),
                'failed_amount' => self::money($failed),
                'failed_method' => $part['name'],
                'refund_status' => 'Failed',
                'refund_total' => self::money(max($total, $failed + $sent)),
                'reason' => match ($part['key']) {
                    'card' => 'The payment processor could not complete the card refund.',
                    'paypal' => 'PayPal could not complete the refund.',
                    'cash' => 'The refund could not be added to your Mecarvi Cash balance.',
                    'gift_card' => 'The gift card for your refund could not be created.',
                    'bank' => 'The bank transfer could not be completed.',
                    default => 'The payment provider could not complete the refund.',
                },
                'wording' => $rows ? [] : [
                    'Part of your Mecarvi order refund failed' => 'Your Mecarvi order refund failed',
                    'We were unable to complete part of your order refund.' => 'We were unable to complete your order refund.',
                ],
            ], $return->user?->email, 'return-' . $return->id . '-' . now()->toDateString());
        });
    }

    /** A cancelled order whose money went back at once, without a refund request (gift card, voucher, Mecarvi Cash). */
    public static function cancelled(EcommerceOrder $order): void
    {
        self::guard(function () use ($order) {
            $rows = self::givenBack($order);
            if (! $rows) {
                return;
            }
            $meta = (array) $order->metadata;
            if (empty($meta['refund_reference'])) {
                $meta['refund_reference'] = self::newNumber();
                $order->update(['metadata' => $meta]);
            }
            self::send('order_refunded', $order, $rows, [
                'refund_reference' => self::number($meta['refund_reference']),
                'refund_date' => EmailOrderData::day(now()),
                'reason' => self::reason('Order cancelled: ' . ($meta['cancellation_reason'] ?? '')),
                'original' => true,
            ], $order->user?->email, 'cancelled-' . $order->id);
        });
    }

    /** A random, unused refund number. */
    public static function newNumber(): string
    {
        do {
            $number = '#RFN-' . now()->format('Y') . '-' . sprintf('%05d', random_int(1, 99999));
        } while (EcommerceReturn::where('return_number', $number)->exists() || EcommerceOrder::where('metadata->refund_reference', $number)->exists());

        return $number;
    }

    /* ------------------------------------------------------------------ the parts */

    /** @return array{rows: array<int, array>, original: bool} */
    private static function parts(EcommerceReturn $return, array $payout, bool $complete): array
    {
        $order = $return->order;
        $adj = (array) ($return->adjustments ?: []);
        $split = (array) ($payout['split'] ?? []);
        $other = round((float) ($split['other'] ?? $payout['amount']), 2);
        $type = ReturnRefundService::methodType((string) $payout['method'], $order);
        $shares = (array) ($payout['shares'] ?? []);
        $wallet = round((float) ($shares['wallet'] ?? 0), 2);
        $gateway = $wallet > 0 ? round((float) ($shares['gateway'] ?? 0), 2) : $other;
        $sent = (array) ($payout['sent'] ?? []);
        $reference = $complete ? ($payout['reference'] ?? null) : ($sent['gateway']['reference'] ?? null);

        $rows = [];
        if ($gateway > 0 && ($complete || ! empty($sent['gateway']))) {
            $rows[] = self::method($order, $type, $reference) + ['amount' => $gateway];
        }
        if ($wallet > 0 && ($complete || ! empty($sent['wallet']))) {
            $rows[] = ['key' => 'cash', 'name' => 'Mecarvi Cash', 'amount' => $wallet];
        }
        $back = (array) (($payout['tenders'] ?? null) ?: ($complete ? ($adj['refund_breakdown'] ?? []) : []));
        $rows = array_merge($rows, self::tenders($order, (float) ($back['gift_card'] ?? 0), $back['vouchers'] ?? $back['refund_vouchers'] ?? []));
        // The other parts of a cancelled order went back when it was cancelled.
        if ($return->claim_type === 'order_cancellation') {
            $rows = array_merge($rows, self::givenBack($order));
        }

        return ['rows' => $rows, 'original' => $type === 'original' || ($type === 'wallet' && ReturnRefundService::methodType('original', $order) === 'wallet')];
    }

    /** What a cancelled order gave back by itself: see OrderStatusChangeService::releaseResources(). */
    private static function givenBack(EcommerceOrder $order): array
    {
        $meta = (array) ($order->fresh()?->metadata ?? $order->metadata);
        $back = (array) ($meta['cancel_refund_parts'] ?? []);
        $cash = round((float) ($meta['wallet_restored_amount'] ?? 0), 2);

        return array_merge(
            $cash > 0 ? [['key' => 'cash', 'name' => 'Mecarvi Cash', 'amount' => $cash]] : [],
            self::tenders($order, (float) ($back['gift_card'] ?? 0), (array) ($back['vouchers'] ?? []))
        );
    }

    /** Gift cards got their balance back; the voucher part comes as a new voucher. */
    private static function tenders(EcommerceOrder $order, float $gift, array $vouchers): array
    {
        $rows = [];
        if ($gift > 0) {
            $codes = EcommerceGiftCard::whereIn('id', \App\Models\EcommerceGiftCardTransaction::where('order_id', $order->id)
                ->where('transaction_type', OrderTenderRefundService::GIFT_CARD_REFUND_TYPE)->pluck('giftcard_id'))->pluck('code');
            $rows[] = ['key' => 'gift_card', 'name' => $codes->count() === 1 ? 'Gift card ending in ' . self::ending($codes[0]) : 'Gift cards', 'amount' => round($gift, 2)];
        }
        $worth = round(array_sum(array_map(fn ($v) => (float) ($v['amount'] ?? 0), $vouchers)), 2);
        if ($worth > 0) {
            $expires = count($vouchers) === 1 ? EcommerceVoucher::where('code', $vouchers[0]['code'])->value('expires_at') : null;
            $rows[] = ['key' => 'voucher', 'name' => count($vouchers) === 1 ? 'Voucher ending in ' . self::ending($vouchers[0]['code']) : 'Vouchers', 'amount' => $worth,
                'note' => 'Available now' . ($expires ? ' • Valid through ' . EmailOrderData::day($expires) : '')];
        }

        return $rows;
    }

    /** @return array{key: string, name: string} the payment method as the customer knows it */
    private static function method(EcommerceOrder $order, string $type, ?string $reference): array
    {
        if ($type === 'wallet') {
            return ['key' => 'cash', 'name' => 'Mecarvi Cash'];
        }
        if ($type === 'gift_card') {
            return ['key' => 'gift_card', 'name' => $reference ? 'New gift card ending in ' . self::ending($reference) : 'New gift card', 'new' => true];
        }
        if ($type === 'bank_transfer') {
            return ['key' => 'bank', 'name' => 'Bank transfer'];
        }
        $meta = (array) ($order->metadata ?? []);
        $method = ReturnRefundService::gatewayMethod($order);
        if (str_contains($method, 'paypal')) {
            return ['key' => 'paypal', 'name' => 'PayPal'];
        }
        if (preg_match('/card|stripe|visa|master|amex|discover/', $method)) {
            $last4 = (string) ($meta['card_last_four'] ?? $meta['card_last4'] ?? '');
            $last4 = preg_match('/^\d{4}$/', $last4) ? $last4 : (preg_match('/(\d{4})\D*$/', $method, $m) ? $m[1] : '');
            $brand = strtolower((string) ($meta['card_brand'] ?? ''));
            $brand = ['visa' => 'Visa', 'mastercard' => 'Mastercard', 'amex' => 'American Express', 'american express' => 'American Express', 'discover' => 'Discover', 'jcb' => 'JCB', 'diners' => 'Diners Club', 'unionpay' => 'UnionPay'][$brand] ?? 'Card';

            return ['key' => 'card', 'name' => $last4 !== '' ? "{$brand} ending in {$last4}" : ($brand === 'Card' ? 'Your card' : $brand)];
        }

        return ['key' => 'other', 'name' => ['cashapp' => 'Cash App', 'cash app' => 'Cash App', '' => 'Original payment method'][$method] ?? ucwords(str_replace('_', ' ', $method))];
    }

    /* ------------------------------------------------------------------ sending */

    private static function send(string $event, EcommerceOrder $order, array $rows, array $values, ?string $email, string $once): void
    {
        if ($event === 'order_refunded' && ! $rows) {
            return;
        }
        $total = round(array_sum(array_column($rows, 'amount')), 2);
        $values += ['refund_total' => self::money($total), 'wording' => []];
        if ($event === 'order_refunded') {
            $values['refund_type'] = $total >= ReturnRefundService::orderPaid($order) - 0.009 ? 'Full refund' : 'Partial refund';
            $values['wording'] += match (true) {
                empty($values['original']) => ['Your order refund has been issued to your original payment methods.' => 'Your order refund has been issued.'],
                count($rows) === 1 => ['to your original payment methods.' => 'to your original payment method.'],
                default => [],
            };
        }
        unset($values['original']);
        foreach ($rows as $row) {
            [$name, $amount] = ['card' => ['card_name', 'card_refund'], 'paypal' => [null, 'paypal_refund'], 'bank' => [null, 'bank_refund'], 'cash' => [null, 'cash_refund'],
                'gift_card' => ['gift_card_name', 'gift_card_refund'], 'voucher' => ['voucher_name', 'voucher_refund'], 'other' => ['other_method', 'other_refund']][$row['key']];
            // The same method twice (a new gift card and the one that was used) is one line.
            $sum[$amount] = ($sum[$amount] ?? 0) + $row['amount'];
            if ($name) {
                $values[$name] = isset($values[$name]) && $values[$name] !== $row['name'] ? 'Gift cards' : $row['name'];
            }
            $values[$amount] = self::money($sum[$amount]);
            if (isset($row['note'])) {
                $values['voucher_note'] = $row['note'];
            }
            if (! empty($row['new'])) {
                $values['wording']['Restored to your gift card'] = 'Sent to you as a new gift card';
            }
            if ($row['key'] === 'voucher') {
                $values['wording']['Restored to your voucher'] = 'Restored as a new voucher';
            }
        }
        $order->loadMissing(['items', 'pickupLocation']);
        $data = array_merge(app(EmailNotificationService::class)->orderData($order), ['currency' => EmailOrderData::currency(), 'order_date' => EmailOrderData::day($order->order_date ?: $order->created_at)], $values);

        EmailNotificationService::queue($event, $data, $email ?: $order->customer_email, ['about' => $order, 'once' => $once]);
    }

    /** An email that cannot be made never stops a refund. */
    private static function guard(\Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::error('Refund email failed: ' . $e->getMessage());
        }
    }

    private static function reason(?string $reason): string
    {
        $reason = trim(rtrim(trim((string) $reason), ':'));

        return EmailModuleData::reason($reason) ?? '';
    }

    private static function money(float $value): string
    {
        return \App\Support\CustomerEmailTriggers::money($value, EmailOrderData::currency());
    }

    private static function number(?string $number): string
    {
        return ltrim((string) $number, '#');
    }

    private static function ending(string $code): string
    {
        return strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', $code), -4));
    }
}
