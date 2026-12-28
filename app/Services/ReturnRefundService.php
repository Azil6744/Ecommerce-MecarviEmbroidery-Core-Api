<?php

namespace App\Services;

use App\Exceptions\ReturnRefundException;
use App\Models\EcommerceGiftCard;
use App\Models\EcommerceGiftCardTransaction;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Rules and payout for return / direct refunds.
 *
 * A return refund needs the item received and inspected first, nothing is ever paid twice, and a
 * request is only "refunded" once the money has really gone out (or an admin confirms they sent it).
 */
class ReturnRefundService
{
    public const DIRECT = 'direct_refund';

    public const CLAIM_TYPES = [
        'package_not_received', 'marked_delivered_not_received', 'canceled_order_refund_not_received',
        'order_never_fulfilled', 'duplicate_charge', 'incorrect_amount_charged', 'overpayment',
        'shipping_service_charge_dispute', 'other_refund_issue',
    ];

    /** The customer paid on top of the order total, so these don't use up what is refundable on the order. */
    public const OVERCHARGE_CLAIMS = ['duplicate_charge', 'incorrect_amount_charged', 'overpayment'];

    public const PAID_STATUSES = ['refunded', 'completed'];
    public const CLOSED_STATUSES = ['refunded', 'completed', 'declined', 'rejected', 'cancelled'];
    public const REVIEW_STATUSES = ['pending', 'return_requested', 'under_review', 'processing', 'more_details_requested'];

    /** Keys inside `adjustments` that belong to the system and must survive a form submit. */
    private const SYSTEM_KEYS = ['audit_log', 'refund_breakdown', 'refund_payout', 'payout_unknown', 'refund_partial', 'refund_attempts', 'replacement', 'estimated_fees', 'return_label', 'return_notes', 'decline_next_steps', 'cancellation_request'];

    public static function isDirect(EcommerceReturn $return): bool
    {
        return $return->refund_origin === self::DIRECT;
    }

    public static function status(EcommerceReturn $return): string
    {
        return strtolower((string) $return->status);
    }

    public static function isClosed(EcommerceReturn $return): bool
    {
        return $return->refunded_at !== null || in_array(self::status($return), self::CLOSED_STATUSES, true);
    }

    /** Money has left (or may have left), so the request must be finished rather than declined / edited. */
    public static function payoutStarted(EcommerceReturn $return): bool
    {
        $adj = (array) ($return->adjustments ?: []);

        return ! empty($adj['refund_payout']) || ! empty($adj['refund_partial']) || ! empty($adj['payout_unknown']);
    }

    public static function assertOpen(EcommerceReturn $return): void
    {
        if ($return->refunded_at !== null || in_array(self::status($return), self::PAID_STATUSES, true)) {
            throw new ReturnRefundException('This request has already been refunded or completed.', 'already_refunded');
        }
        if (self::isClosed($return)) {
            throw new ReturnRefundException('This request is already ' . self::status($return) . '.', 'request_closed');
        }
    }

    public static function assertReceivedAndInspected(EcommerceReturn $return): void
    {
        if (self::isDirect($return)) {
            return;
        }
        if (! $return->received_at) {
            throw new ReturnRefundException('Log the returned item as received before processing this refund.', 'not_received');
        }
        if (! filled($return->inspection_condition)) {
            throw new ReturnRefundException('Record the inspection result before processing this refund.', 'not_inspected');
        }
    }

    /** Form adjustments merged over the saved ones; system entries (audit log, payouts) always kept. */
    public static function mergeAdjustments(EcommerceReturn $return, mixed $input): array
    {
        $saved = (array) ($return->adjustments ?: []);
        $input = is_array($input) ? array_diff_key($input, array_flip(self::SYSTEM_KEYS)) : [];

        return array_merge($saved, $input);
    }

    public static function deductions(array $adjustments): float
    {
        $sum = 0.0;
        foreach (['restockingFee', 'originalShippingCost', 'returnShippingCost', 'otherFee'] as $key) {
            $sum += abs((float) ($adjustments[$key] ?? 0));
        }

        return round($sum, 2);
    }

    /** What the request is for: the returned items (at order prices), or the amount claimed. */
    public static function requestedAmount(EcommerceReturn $return): float
    {
        if (self::isDirect($return)) {
            return round((float) $return->refund_amount, 2);
        }

        $prices = $return->order ? $return->order->items->keyBy('id') : collect();
        $sum = 0.0;
        foreach ((array) ($return->return_items ?: []) as $it) {
            // Items declined when the return was approved are not part of it.
            if (($it['decision'] ?? null) === 'declined') {
                continue;
            }
            $orig = $prices->get((int) ($it['order_item_id'] ?? 0));
            $price = $orig ? (float) $orig->unit_price : (float) ($it['unitPrice'] ?? $it['unit_price'] ?? $it['price'] ?? 0);
            // After inspection only the accepted quantity is refundable.
            $sum += $price * (int) ($it['accepted_qty'] ?? $it['quantity'] ?? $it['qty'] ?? 1);
        }

        if (collect((array) ($return->return_items ?: []))->contains(fn ($it) => array_key_exists('accepted_qty', (array) $it))) {
            return round($sum, 2);
        }

        return round($sum > 0 ? $sum : (float) ($return->items_subtotal ?: $return->refund_amount ?: 0), 2);
    }

    /** Everything paid for the order: card / wallet plus gift cards and vouchers. */
    public static function orderPaid(EcommerceOrder $order): float
    {
        $gift = -1 * (float) EcommerceGiftCardTransaction::where('order_id', $order->id)
            ->where('transaction_type', 'Redemption')->sum('amount');
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $voucher = array_sum(array_map(fn ($v) => (float) ($v['amount'] ?? 0), (array) ($meta['vouchers_applied'] ?? [])));

        return round((float) $order->total_amount + max(0, $gift) + $voucher, 2);
    }

    /** Most that may still be refunded for this request. */
    public static function maxRefund(EcommerceReturn $return, array $adjustments = []): float
    {
        $max = self::requestedAmount($return);
        if (! self::isDirect($return)) {
            $max -= self::deductions($adjustments);
        }

        $order = $return->order;
        if ($order) {
            $paid = self::orderPaid($order);
            $already = in_array($return->claim_type, self::OVERCHARGE_CLAIMS, true) ? 0.0
                : (float) EcommerceReturn::where('order_id', $order->id)
                    ->where('id', '!=', $return->id)
                    ->whereIn(DB::raw('LOWER(status)'), self::PAID_STATUSES)
                    ->where(fn ($q) => $q->whereNull('claim_type')->orWhereNotIn('claim_type', self::OVERCHARGE_CLAIMS))
                    ->sum(DB::raw('COALESCE(approved_amount, refund_amount, 0)'));
            // A cancelled order that was already paid back has nothing left to refund.
            $meta = is_array($order->metadata) ? $order->metadata : [];
            if (isset($meta['wallet_restored_amount'])) {
                $already += (float) $meta['wallet_restored_amount'];
            } elseif (($meta['refund_status'] ?? '') === 'Refunded to Wallet') {
                $already += (float) ($meta['refund_amount'] ?? 0);
            }
            // Goods that were replaced are already compensated. (Returns cannot contain them: see the customer form.)
            if (self::isDirect($return) && ! in_array($return->claim_type, ReplacementEligibilityService::MONEY_ONLY_CLAIMS, true)) {
                if (ReplacementEligibilityService::fullyReplaced($order)) {
                    throw new ReturnRefundException('The items on this order are covered by a replacement, so they cannot be refunded as well.', 'already_replaced');
                }
                $already += ReplacementEligibilityService::replacedValue($order);
            }
            $max = min($max, $paid - $already);
        }

        return round(max(0, $max), 2);
    }

    /** wallet | gift_card | bank_transfer | replacement | original */
    public static function methodType(string $method, ?EcommerceOrder $order = null): string
    {
        $m = strtolower(trim(str_replace('_', ' ', $method)));
        if (str_contains($m, 'replacement')) {
            return 'replacement';
        }
        if (str_contains($m, 'wallet')) {
            return 'wallet';
        }
        if (str_contains($m, 'gift') || str_contains($m, 'store credit') || str_contains($m, 'voucher')) {
            return 'gift_card';
        }
        if (str_contains($m, 'bank')) {
            return 'bank_transfer';
        }
        // "Original payment method" on an order paid from the Mecarvi wallet goes back to the wallet.
        // (Wallet + card orders are split: see shares().)
        $meta = $order && is_array($order->metadata) ? $order->metadata : [];
        if ($order && empty($meta['wallet_secondary_method']) && str_contains(strtolower((string) $order->payment_method), 'wallet')) {
            return 'wallet';
        }

        return 'original';
    }

    /** Mecarvi Cash Settings -> Refund Settings. */
    public static function assertWalletAllowed(EcommerceReturn $return, float $amount): void
    {
        $cash = MecarviCashService::settings();
        if (empty($cash['enabled']) || empty($cash['allow_refunds_to_wallet'])) {
            throw new ReturnRefundException('Refunds to wallet are turned off in Mecarvi Cash Settings. Choose another refund method.', 'wallet_disabled');
        }
        $orderTotal = (float) optional($return->order)->total_amount; // already net of gift cards / vouchers
        if (empty($cash['allow_partial_refunds']) && $orderTotal > 0 && $amount < $orderTotal - 0.009) {
            throw new ReturnRefundException('Partial refunds to wallet are turned off in Mecarvi Cash Settings. Refund the full order amount or choose another refund method.', 'wallet_partial_disabled');
        }
        if (! $return->user) {
            throw new ReturnRefundException('This customer has no account wallet. Choose another refund method.', 'wallet_missing');
        }
        if (MecarviCashService::account($return->user)->status !== 'active') {
            throw new ReturnRefundException("This customer's wallet is disabled. Enable it or choose another refund method.", 'wallet_disabled');
        }
    }

    /** The payment method the money outside the wallet, gift cards and vouchers was paid with. */
    public static function gatewayMethod(?EcommerceOrder $order): string
    {
        $meta = $order && is_array($order->metadata) ? $order->metadata : [];

        return strtolower(trim((string) (($meta['wallet_secondary_method'] ?? null) ?: $order?->payment_method)));
    }

    /**
     * An order paid partly with Mecarvi Cash and partly with a card or PayPal: how much of $amount goes back
     * to each, in proportion to what is still left on each. Null when the order was paid in one way.
     *
     * @return array{wallet: float, gateway: float}|null
     */
    public static function shares(EcommerceOrder $order, float $amount, ?int $exceptReturn = null): ?array
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $wallet = (float) ($meta['wallet_amount'] ?? 0);
        $gateway = (float) ($meta['wallet_secondary_amount'] ?? 0);
        if (empty($meta['wallet_secondary_method']) || $wallet <= 0 || $gateway <= 0) {
            return null;
        }
        $wallet -= (float) \App\Models\EcommerceWalletTransaction::where('user_id', $order->user_id)->where('balance_type', '!=', 'store_credit')
            ->whereIn('reference_id', [$order->order_number . '-WREST', (string) $order->id])->where('amount', '>', 0)->sum('amount');
        foreach (EcommerceReturn::where('order_id', $order->id)->when($exceptReturn, fn ($q) => $q->where('id', '!=', $exceptReturn))->get(['id', 'adjustments']) as $other) {
            $adj = (array) ($other->adjustments ?: []);
            $gateway -= (float) ($adj['refund_payout']['shares']['gateway'] ?? (empty($adj['refund_partial']['sent']['gateway']) ? 0 : $adj['refund_partial']['shares']['gateway']));
        }
        $wallet = max(0, round($wallet, 2));
        $gateway = max(0, round($gateway, 2));
        $share = $wallet + $gateway > 0 ? min($wallet, round($amount * $wallet / ($wallet + $gateway), 2)) : 0.0;

        return ['wallet' => $share, 'gateway' => round($amount - $share, 2)];
    }

    /**
     * Sends the part of a refund that is not a gift card or voucher: all of it by $type or, for an order paid
     * with Mecarvi Cash and a card, each part back to where it was paid from.
     *
     * Every part that went out is saved at once in adjustments "refund_partial", so a second try only sends
     * what is still missing. When the processor declines its part, the other parts are still sent
     * ($restoreTenders gives back gift cards and vouchers) and the decline is thrown at the end.
     *
     * @param  array{amount: float, method: string, split: array}  $refund
     * @return array{status: string, reference: ?string, shares: ?array, tenders: ?array}
     */
    public static function send(EcommerceReturn $return, string $type, array $refund, bool $manualConfirmed, ?string $manualReference, ?\Closure $restoreTenders = null): array
    {
        $amount = round((float) $refund['split']['other'], 2);
        $partial = ((array) ($return->adjustments ?: []))['refund_partial'] ?? null;
        $shares = $partial ? $partial['shares'] : ($type === 'original' && $return->order ? self::shares($return->order, $amount, $return->id) : null);
        if (! $shares || $shares['wallet'] <= 0) {
            $shares = ['wallet' => 0.0, 'gateway' => $amount];
        }
        $partial ??= $refund + ['shares' => $shares, 'sent' => [], 'tenders' => null];
        $save = function () use ($return, &$partial) {
            $return->update(['adjustments' => array_merge((array) ($return->adjustments ?: []), ['refund_partial' => $partial])]);
        };
        if ($shares['wallet'] > 0 && empty($partial['sent']['wallet'])) {
            self::assertWalletAllowed($return, $amount); // before any money moves
        }

        $declined = null;
        if (empty($partial['sent']['gateway'])) {
            try {
                $partial['sent']['gateway'] = self::payout($return, $type, $shares['gateway'], $manualConfirmed, $manualReference) + ['type' => $type];
            } catch (ReturnRefundException $e) {
                if (! $e->declined) {
                    throw $e;
                }
                $declined = $e;
                $return->update(['adjustments' => array_merge((array) ($return->adjustments ?: []), ['refund_attempts' => (int) (((array) $return->adjustments)['refund_attempts'] ?? 0) + 1])]);
                $others = $shares['wallet'] > 0 || $refund['split']['gift_card'] > 0 || $refund['split']['voucher'] > 0;
                if (! $others) {
                    throw $e; // nothing else to send: the request stays as it was
                }
            }
            if ($shares['wallet'] > 0 || $declined) {
                $save();
            }
        }
        if ($shares['wallet'] > 0 && empty($partial['sent']['wallet'])) {
            $partial['sent']['wallet'] = self::payWallet($return, $shares['wallet'], $amount);
            $save();
        }
        if ($declined) {
            if ($partial['tenders'] === null && $restoreTenders) {
                $partial['tenders'] = $restoreTenders();
                $save();
            }
            throw $declined;
        }

        return $partial['sent']['gateway'] + ['shares' => $shares['wallet'] > 0 ? $shares : null, 'tenders' => $partial['tenders']];
    }

    /**
     * Send $amount to the customer. Throws when the money did not go out.
     *
     * @return array{status: string, reference: ?string}
     */
    public static function payout(EcommerceReturn $return, string $type, float $amount, bool $manualConfirmed, ?string $manualReference): array
    {
        if ($amount <= 0) {
            return ['status' => 'not_needed', 'reference' => null];
        }

        $unknown = ((array) ($return->adjustments ?: []))['payout_unknown'] ?? null;

        // Sent by hand (bank transfer, or in the payment processor's dashboard).
        if ($manualConfirmed && ($unknown || in_array($type, ['original', 'bank_transfer'], true))) {
            return ['status' => 'manual_confirmed', 'reference' => $manualReference ?: null];
        }
        if ($unknown) {
            throw new ReturnRefundException('An earlier payout attempt for this refund may have gone through. Check the payment processor, send the refund there if it did not, then confirm it was sent.', 'manual_payout_required');
        }

        return match ($type) {
            'wallet' => self::payWallet($return, $amount),
            'gift_card' => self::payGiftCard($return, $amount),
            'bank_transfer' => throw new ReturnRefundException('Send the bank transfer of $' . number_format($amount, 2) . ' first, then confirm it was sent.', 'manual_payout_required'),
            default => self::payGateway($return, $amount),
        };
    }

    private static function payWallet(EcommerceReturn $return, float $amount, ?float $ofTotal = null): array
    {
        self::assertWalletAllowed($return, $ofTotal ?? $amount);
        $ok = WalletService::adjustWallet(
            $return->user_id,
            $amount,
            'Refund credit',
            'Refund for ' . (self::isDirect($return) ? 'claim ' . $return->return_number . ' on' : 'returned') . ' order #' . $return->order_number,
            (string) $return->order_id,
            true,
            ['reason' => $return->reason, 'refund_reference' => $return->return_number]
        );
        if (! $ok) {
            throw new ReturnRefundException('The wallet could not be credited. Nothing was refunded; please try again.', 'payout_failed', 502);
        }

        return ['status' => 'wallet_credited', 'reference' => null];
    }

    private static function payGiftCard(EcommerceReturn $return, float $amount): array
    {
        $email = optional($return->user)->email ?: optional($return->order)->customer_email;
        if (! $email) {
            throw new ReturnRefundException('The customer has no email address for store credit. Choose another refund method.', 'payout_failed');
        }
        try {
            $card = DB::transaction(fn () => EcommerceGiftCard::create([
                'user_id' => $return->user_id,
                'order_id' => $return->order_id,
                'code' => 'GC-REF-' . strtoupper(Str::random(8)),
                'recipient_name' => $return->customer_name ?: 'Valued Customer',
                'recipient_email' => $email,
                'sender_name' => config('app.name', 'Mecarvi Embroidery'),
                'initial_balance' => $amount,
                'current_balance' => $amount,
                'status' => 'active',
                'issue_type' => 'Manual',
                'currency' => 'USD',
                'message' => 'Refund credit for ' . $return->return_number,
                'purchased_at' => now(),
            ]));
        } catch (\Throwable $e) {
            Log::error('Refund store credit failed for ' . $return->return_number . ': ' . $e->getMessage());
            throw new ReturnRefundException('The store credit could not be created. Nothing was refunded; please try again.', 'payout_failed', 502);
        }

        return ['status' => 'store_credit_issued', 'reference' => $card->code];
    }

    private static function payGateway(EcommerceReturn $return, float $amount): array
    {
        $manual = fn (string $why, bool $declined = false) => new ReturnRefundException($why . ' Send the $' . number_format($amount, 2) . ' refund manually, then confirm it was sent, or choose another refund method.', 'manual_payout_required', 422, $declined);

        $order = $return->order;
        if (! $order) {
            throw $manual('The original order was not found, so the payment cannot be refunded automatically.');
        }
        $order->loadMissing('transactions');
        $ref = OrderPaymentReference::get($order);

        if ($ref === '' || str_starts_with($ref, 'test_') || str_starts_with($ref, 'PAYPAL-TEST-')) {
            throw $manual('The original payment has no processor reference that can be refunded automatically.');
        }

        if (str_contains(self::gatewayMethod($order), 'paypal')) {
            if (! app(PayPalMembershipPaymentService::class)->canRefund()) {
                throw $manual('PayPal is not configured.');
            }
            try {
                $ok = app(PayPalMembershipPaymentService::class)->refund($ref, $amount);
            } catch (\Throwable $e) {
                self::markUnknown($return, 'paypal', $e->getMessage());
                throw $manual('PayPal did not answer, so it is not known whether the refund went through. Check PayPal first.');
            }
            if (! $ok) {
                throw $manual('PayPal declined the refund.', true);
            }

            return ['status' => 'gateway_refunded', 'reference' => 'paypal_refund_' . $ref];
        }

        if (! str_starts_with($ref, 'pi_') && ! str_starts_with($ref, 'ch_')) {
            throw $manual('This payment method cannot be refunded automatically.');
        }
        $secret = StripeKeys::secret();
        if ($secret === '') {
            throw $manual('Stripe is not configured.');
        }

        $attempt = (int) (((array) ($return->adjustments ?: []))['refund_attempts'] ?? 0); // a declined try may be repeated
        try {
            $resp = Http::asForm()
                ->withToken($secret)
                ->withHeaders(['Idempotency-Key' => 'return_refund_' . $return->id . '_' . (int) round($amount * 100) . ($attempt ? '_' . $attempt : '')])
                ->timeout(20)
                ->post('https://api.stripe.com/v1/refunds', [
                    str_starts_with($ref, 'pi_') ? 'payment_intent' : 'charge' => $ref,
                    'amount' => (int) round($amount * 100),
                    'reason' => 'requested_by_customer',
                    'metadata[return_id]' => (string) $return->id,
                    'metadata[return_number]' => (string) $return->return_number,
                ]);
        } catch (\Throwable $e) {
            self::markUnknown($return, 'stripe', $e->getMessage());
            throw $manual('Stripe did not answer, so it is not known whether the refund went through. Check Stripe first.');
        }

        if ($resp->successful() && in_array($resp->json('status'), ['succeeded', 'pending'], true)) {
            return ['status' => 'gateway_refunded', 'reference' => (string) $resp->json('id')];
        }
        if ($resp->serverError() || $resp->status() === 409) {
            self::markUnknown($return, 'stripe', 'HTTP ' . $resp->status());
            throw $manual('Stripe had an error, so it is not known whether the refund went through. Check Stripe first.');
        }

        Log::warning('Stripe refund failed for ' . $return->return_number, ['error' => $resp->json('error.message')]);
        // A wrong key, too many requests or money that was already sent back is for the team, not a refused refund.
        $declined = $resp->successful() ? in_array($resp->json('status'), ['failed', 'canceled'], true)
            : in_array($resp->status(), [400, 402, 404], true) && $resp->json('error.code') !== 'charge_already_refunded';
        throw $manual('Stripe declined the refund' . ($resp->json('error.message') ? ': ' . $resp->json('error.message') : '.'), $declined);
    }

    private static function markUnknown(EcommerceReturn $return, string $gateway, string $error): void
    {
        Log::error("Refund payout outcome unknown ({$gateway}) for {$return->return_number}: {$error}");
        $return->update(['adjustments' => array_merge((array) ($return->adjustments ?: []), [
            'payout_unknown' => ['gateway' => $gateway, 'at' => now()->toIso8601String()],
        ])]);
    }

    /** Resolve an inspected return with a $0.00 replacement order instead of money. */
    public static function createReplacement(EcommerceReturn $return, ?User $actor, ?string $adminNote): EcommerceReplacement
    {
        $order = $return->order;
        if (! $order || ! $return->user_id) {
            throw new ReturnRefundException('A replacement needs the original order and a customer account. Choose a refund method instead.', 'replacement_not_possible');
        }

        $byId = $order->items->keyBy('id');
        $rows = [];
        $value = 0.0;
        foreach ((array) ($return->return_items ?: []) as $it) {
            $orig = $byId->get((int) ($it['order_item_id'] ?? 0));
            if (! $orig || ($it['decision'] ?? null) === 'declined') {
                continue;
            }
            $qty = min((int) $orig->quantity, (int) ($it['accepted_qty'] ?? $it['quantity'] ?? $it['qty'] ?? 1));
            if ($qty <= 0) {
                continue;
            }
            $value += $qty * (float) $orig->unit_price;
            $rows[] = [
                'original_order_item_id' => $orig->id,
                'product_id' => $orig->product_id,
                'product_name' => $orig->product_name,
                'sku' => $orig->product_sku,
                'specifications' => $orig->product_options,
                'requested_qty' => $qty,
                'approved_qty' => $qty,
                'replacement_product_id' => $orig->product_id,
                'replacement_product_name' => $orig->product_name,
                'replacement_sku' => $orig->product_sku,
                'replacement_specs' => $orig->product_options,
                'unit_price' => (float) $orig->unit_price,
                'reason' => Str::limit((string) ($it['reason'] ?? $return->reason ?? 'Return'), 250, ''),
                'status' => 'approved',
            ];
        }
        if (! $rows) {
            throw new ReturnRefundException('The returned items could not be matched to the order, so a replacement cannot be created.', 'replacement_not_possible');
        }

        $settings = ReplacementSettingsService::get();
        $limit = (float) ($settings['high_value_threshold'] ?? 250);
        $senior = $actor && method_exists($actor, 'isSuperAdmin') && $actor->isSuperAdmin();
        if ($limit > 0 && $value >= $limit && ! $senior) {
            throw new ReturnRefundException('Senior admin approval is required for a replacement of this value.', 'senior_approval_required', 403);
        }
        foreach ($rows as $row) {
            if (! $senior && ReplacementEligibilityService::replacementQty($row['original_order_item_id']) > 0) {
                throw new ReturnRefundException('Senior admin approval is required: ' . $row['product_name'] . ' was already replaced before.', 'senior_approval_required', 403);
            }
        }
        $address = \App\Support\ReplacementAddress::fromOrder($order);

        $replacement = DB::transaction(function () use ($return, $order, $rows, $value, $address, $actor, $adminNote) {
            $rep = EcommerceReplacement::create([
                'request_number' => EcommerceReplacement::generateRequestNumber(),
                'user_id' => $return->user_id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => EcommerceReplacement::STATUS_APPROVED,
                'replacement_type' => 'same_product',
                'reason' => Str::limit((string) ($return->reason ?: 'Return'), 250, ''),
                'description' => 'Replacement for inspected return ' . $return->return_number . '.',
                'evidence_urls' => $return->evidence_urls,
                'shipping_address' => $address,
                'original_shipping_address' => $address,
                'shipping_address_verified' => true,
                // No shipping fee is agreed on this route, so the replacement ships at no charge.
                'shipping_cost_responsibility' => 'company',
                'fulfillment_method' => $order->pickup_location_id ? 'pickup' : 'shipping',
                'require_return' => true,
                'return_received_at' => $return->received_at,
                'estimated_value' => round($value, 2),
                'approved_by' => $actor?->id,
                'approved_at' => now(),
                'admin_notes' => $adminNote,
            ]);
            foreach ($rows as $row) {
                $rep->items()->create($row);
            }
            $rep->recordAudit('approved', null, ['source' => 'return', 'return_number' => $return->return_number], $actor);
            $replacementOrder = app(ReplacementOrderService::class)->createFromReplacement($rep->fresh(), $actor);

            $return->update([
                'status' => 'completed',
                'return_status' => 'Completed',
                'return_status_detail' => "Resolved with replacement order {$replacementOrder->order_number}. No money was refunded.",
                'resolution' => 'replacement',
                'refund_method' => 'Replacement',
                'refund_amount' => 0,
                'approved_amount' => 0,
                'approved_by' => $actor?->name ?: 'Admin',
                'admin_note' => $adminNote,
                'adjustments' => array_merge((array) ($return->adjustments ?: []), [
                    'replacement' => [
                        'request_number' => $rep->request_number,
                        'order_number' => $replacementOrder->order_number,
                        'created_at' => now()->toIso8601String(),
                    ],
                ]),
            ]);

            return $rep;
        });

        return $replacement->fresh(['replacementOrder', 'user', 'order']);
    }
}
