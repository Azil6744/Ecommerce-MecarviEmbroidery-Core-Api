<?php

namespace App\Services;

use App\Exceptions\ReplacementException;
use App\Models\EcommerceDispute;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReplacementException;
use App\Models\EcommerceReplacementItem;
use App\Models\EcommerceReturn;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Every rule that decides whether an item may be replaced lives here, so the customer form, the approval
 * and the returns module all apply the same ones. Hard rules throw; limits add a review flag, which sends
 * the request to a senior admin.
 */
class ReplacementEligibilityService
{
    /** Money-only claims: the goods themselves were not compensated. */
    public const MONEY_ONLY_CLAIMS = [
        'duplicate_charge', 'incorrect_amount_charged', 'overpayment', 'shipping_service_charge_dispute',
    ];

    private const CLOSED_RETURNS = ['rejected', 'cancelled', 'declined'];

    private const CLOSED_DISPUTES = ['resolved', 'closed', 'rejected', 'declined', 'cancelled', 'withdrawn'];

    /** Order-level rules. Returns the senior exception that was needed, if any. */
    public function assertOrderEligible(EcommerceOrder $order, array $settings, array &$flags): ?EcommerceReplacementException
    {
        if ($order->is_replacement || strtolower((string) $order->payment_status) === 'complimentary') {
            throw new ReplacementException('A replacement or complimentary item cannot be replaced again.');
        }
        if (! in_array(strtolower((string) ($order->order_status ?: $order->status)), ['completed', 'delivered', 'picked_up'], true)) {
            throw new ReplacementException('A replacement can be requested once the order is marked as completed.');
        }
        if (in_array(strtolower((string) $order->payment_status), ['refunded', 'voided', 'failed', 'payment_failed', 'chargeback'], true)) {
            throw new ReplacementException('This order has been refunded or its payment was reversed, so it is not eligible for replacement.');
        }

        $deliveredAt = $order->delivered_at
            ?? $order->statusEvents()->whereIn('status', ['delivered', 'completed'])->oldest()->first()?->created_at;
        if (! $deliveredAt) {
            $flags['no_delivery_date'] = 'The delivery date is not recorded, so the eligibility period could not be checked.';

            return null;
        }

        $days = max(1, (int) $settings['eligibility_window_days']);
        if ($deliveredAt->copy()->addDays($days)->isFuture()) {
            return null;
        }
        $exception = EcommerceReplacementException::activeFor($order->id);
        if (! $exception) {
            throw new ReplacementException("The {$days}-day replacement eligibility window for this order has expired.");
        }
        $flags['late_exception'] = "Submitted after the {$days}-day eligibility period under an authorized exception: {$exception->reason}";

        return $exception;
    }

    /**
     * Item-level rules for one requested quantity.
     *
     * @return array{root: EcommerceOrderItem, unit_price: float}
     */
    public function assertItemEligible(EcommerceOrder $order, EcommerceOrderItem $item, int $qty, array $settings, array &$flags, ?int $ignoreReplacementId = null): array
    {
        $root = $this->rootItem($item);
        $name = $item->product_name;

        $related = EcommerceReplacementItem::with('replacement')
            ->where('root_order_item_id', $root->id)
            ->when($ignoreReplacementId, fn ($q) => $q->where('replacement_id', '!=', $ignoreReplacementId))
            ->get()
            ->filter(fn ($i) => $i->replacement && ! in_array($i->replacement->status, EcommerceReplacement::REJECTED_STATUSES, true));

        if ($related->contains(fn ($i) => in_array($i->replacement->status, EcommerceReplacement::DECIDABLE_STATUSES, true))) {
            throw new ReplacementException("An open replacement request already exists for {$name}.");
        }

        $compensated = $this->compensatedQty($order, $item);
        // A product gets either a return or a replacement, never both.
        if ($compensated > 0) {
            throw new ReplacementException("{$name} already has a return request, so a replacement cannot also be requested.");
        }
        $inProgress = (int) $related
            ->filter(fn ($i) => in_array($i->replacement->status, EcommerceReplacement::IN_PROGRESS_STATUSES, true)
                && (int) $i->original_order_item_id === (int) $item->id)
            ->sum('approved_qty');

        $eligible = max(0, (int) $item->quantity - $compensated - $inProgress);
        if ($eligible === 0 && $compensated > 0) {
            throw new ReplacementException("{$name} has already been refunded, returned or otherwise compensated, so it is not eligible for replacement.");
        }
        if ($eligible === 0) {
            throw new ReplacementException("A replacement for {$name} is already being provided.");
        }
        if ($qty > $eligible) {
            throw new ReplacementException("Requested replacement quantity ({$qty}) for {$name} exceeds the eligible purchased quantity ({$eligible}).");
        }

        $previous = $related->filter(fn ($i) => (int) $i->approved_qty > 0)->pluck('replacement_id')->unique()->count();
        if ($previous > 0 || $order->is_replacement) {
            $flags['previously_replaced'] = "{$name} has already been replaced before.";
        }
        $max = max(1, (int) $settings['max_replacements_per_item']);
        if ($previous >= $max) {
            $flags['item_limit'] = "{$name} has reached the limit of {$max} replacement(s) per purchased item.";
        }

        return ['root' => $root, 'unit_price' => (float) $root->unit_price];
    }

    /** Account-level limits. Also marks the account when it crosses the abuse threshold. */
    public function accountFlags(User $user, EcommerceOrder $order, array $settings): array
    {
        $flags = [];
        $since = fn (int $days) => collect([now()->subDays(max(1, $days)), $user->abuse_flag_cleared_at ? \Illuminate\Support\Carbon::parse($user->abuse_flag_cleared_at) : null])
            ->filter()->max();

        $limitDays = (int) $settings['max_requests_period_days'];
        $max = (int) $settings['max_requests_per_account'];
        $recent = EcommerceReplacement::where('user_id', $user->id)
            ->where('status', '!=', EcommerceReplacement::STATUS_WITHDRAWN)
            ->where('created_at', '>=', now()->subDays(max(1, $limitDays)))
            ->count();
        if ($max > 0 && $recent >= $max) {
            $flags['account_limit'] = "The account has made {$recent} replacement request(s) in {$limitDays} days (limit {$max}).";
        }

        $abuseSince = $since((int) $settings['abuse_flag_period_days']);
        $activity = EcommerceReplacement::where('user_id', $user->id)->where('status', '!=', EcommerceReplacement::STATUS_WITHDRAWN)->where('created_at', '>=', $abuseSince)->count()
            + EcommerceReturn::where('user_id', $user->id)->where('created_at', '>=', $abuseSince)->count()
            + EcommerceDispute::where('user_id', $user->id)->where('created_at', '>=', $abuseSince)->count();
        if ($activity >= max(1, (int) $settings['abuse_flag_threshold_count'])) {
            $flags['excessive_activity'] = "{$activity} replacements, refunds and disputes in {$settings['abuse_flag_period_days']} days.";
            if (! $user->is_flagged_for_abuse) {
                User::where('id', $user->id)->update([
                    'is_flagged_for_abuse' => true,
                    'abuse_flag_reason' => 'Excessive replacement, refund or dispute activity.',
                    'abuse_flagged_at' => now(),
                ]);
            }
        }
        if ($user->is_flagged_for_abuse) {
            $flags['flagged_account'] = 'The account is flagged: ' . ($user->abuse_flag_reason ?: 'suspicious activity') . '.';
        }

        $openDispute = EcommerceDispute::where('order_number', $order->order_number)
            ->whereNotIn(\DB::raw('LOWER(status)'), self::CLOSED_DISPUTES)->exists();
        if ($openDispute) {
            $flags['open_dispute'] = 'There is an open dispute on this order.';
        }

        return $flags;
    }

    /** Quantity of the item already refunded, being refunded or being returned. */
    public function compensatedQty(EcommerceOrder $order, EcommerceOrderItem $item): int
    {
        $qty = 0;
        foreach ($this->activeReturns($order) as $return) {
            foreach ((array) ($return->return_items ?? []) as $it) {
                if ((int) ($it['order_item_id'] ?? $it['id'] ?? 0) === (int) $item->id) {
                    $qty += (int) ($it['quantity'] ?? $it['qty'] ?? 1);
                }
            }
        }

        return min($qty, (int) $item->quantity);
    }

    /** Quantity of the item that a replacement was requested or given for. Returns and refunds must not cover it too. */
    public static function replacementQty(int $orderItemId): int
    {
        return (int) EcommerceReplacementItem::with('replacement')
            ->where('original_order_item_id', $orderItemId)
            ->get()
            ->filter(fn ($i) => $i->replacement && ! in_array($i->replacement->status, EcommerceReplacement::REJECTED_STATUSES, true))
            ->sum(fn ($i) => in_array($i->replacement->status, EcommerceReplacement::DECIDABLE_STATUSES, true) ? $i->requested_qty : $i->approved_qty);
    }

    /** A replacement for this order was approved and not withdrawn, so the whole order cannot be refunded any more. */
    public static function hasApprovedReplacement(int $orderId): bool
    {
        return EcommerceReplacement::where('order_id', $orderId)
            ->whereIn('status', array_merge(EcommerceReplacement::IN_PROGRESS_STATUSES, [EcommerceReplacement::STATUS_COMPLETED]))
            ->exists();
    }

    /** Value of the goods on this order that were replaced, or asked to be replaced. A refund claim must not cover them too. */
    public static function replacedValue(EcommerceOrder $order): float
    {
        $value = 0.0;
        foreach ($order->items()->get() as $item) {
            $value += min((int) $item->quantity, self::replacementQty($item->id)) * (float) $item->unit_price;
        }

        return round($value, 2);
    }

    /** Every item on the order is covered by a replacement. */
    public static function fullyReplaced(EcommerceOrder $order): bool
    {
        $items = $order->items()->get();

        return $items->isNotEmpty() && $items->every(fn ($item) => self::replacementQty($item->id) >= (int) $item->quantity);
    }

    /** The item first paid for, following a chain of replacement orders back to the original purchase. */
    public function rootItem(EcommerceOrderItem $item): EcommerceOrderItem
    {
        for ($i = 0; $i < 20; $i++) {
            $parentId = (int) (((array) ($item->product_options ?? []))['original_order_item_id'] ?? 0);
            $parent = $parentId ? EcommerceOrderItem::find($parentId) : null;
            // Only a real replacement order may point at another item; product options come from checkout.
            if (! $parent || ! EcommerceOrder::where('id', $item->order_id)->where('is_replacement', true)->exists()) {
                break;
            }
            $item = $parent;
        }

        return $item;
    }

    private function activeReturns(EcommerceOrder $order): Collection
    {
        return EcommerceReturn::where('order_id', $order->id)
            ->whereNotIn(\DB::raw('LOWER(status)'), self::CLOSED_RETURNS)
            ->get()
            // A completed return that ended in a replacement is already counted through its replacement request.
            ->reject(fn ($r) => strtolower((string) $r->status) === 'completed'
                && in_array(strtolower((string) $r->resolution), ['replacement', 'different_product'], true))
            ->reject(fn ($r) => $r->refund_origin === 'direct_refund'
                && in_array((string) $r->claim_type, self::MONEY_ONLY_CLAIMS, true));
    }
}
