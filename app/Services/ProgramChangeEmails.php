<?php

namespace App\Services;

use App\Models\CustomerPointsBalance;
use App\Models\EcommerceAffiliate;
use App\Models\EcommerceMembership;
use App\Models\EcommerceSubscriptionPlan;
use App\Models\EmailBroadcast;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "Plan / program changes" emails: a change of pricing, benefits, eligibility or terms is announced to
 * every member it affects. Changes saved shortly after each other go out together, WAIT_MINUTES after
 * the last one; the members are emailed in small groups by the every-minute schedule.
 */
class ProgramChangeEmails
{
    public const WAIT_MINUTES = 10;

    private const PER_RUN = 50;

    private const LIVE = ['active', 'trialing', 'payment_pending', 'past_due', 'grace_period', 'pending_upgrade', 'pending_downgrade', 'pending_cancellation', 'paused'];

    /** Settings members care about; everything else (display, fraud checks, notifications) is internal. */
    private const LOYALTY = [
        'enabled' => 'Program active', 'program_name' => 'Program name', 'allow_retail_customers' => 'Open to customers', 'allow_business_customers' => 'Open to businesses',
        'points_per_dollar' => 'Points per $1', 'min_order_amount' => 'Minimum order to earn points', 'max_points_per_order' => 'Most points per order',
        'max_earn_per_day' => 'Most points earned per day', 'max_earn_per_month' => 'Most points earned per month',
        'activities' => 'Points for activities', 'redemption_enabled' => 'Using points', 'points_to_dollar_ratio' => 'Value of one point ($)',
        'minimum_redeem_points' => 'Fewest points to use', 'max_redeem_points_per_order' => 'Most points per order to use', 'max_redeem_percent' => 'Share of an order points can pay (%)',
        'max_redeem_amount' => 'Largest discount with points ($)', 'min_order_for_redemption' => 'Minimum order to use points', 'max_redeem_per_day' => 'Most points used per day',
        'max_redeem_per_month' => 'Most points used per month', 'allow_with_coupons' => 'Use points with coupons', 'allow_with_gift_cards' => 'Use points with gift cards',
        'enable_expiration' => 'Points expire', 'expiry_value' => 'Points expire after', 'expiry_unit' => 'Expiration period',
        'terms_and_conditions' => 'Terms and conditions', 'tiers' => 'Customer tiers', 'business_tiers' => 'Business tiers',
    ];

    private const AFFILIATE = [
        'program_active' => 'Program active', 'registration_type' => 'Who can join', 'require_tax_info' => 'Tax information required', 'require_payout_method' => 'Payout method required',
        'referral_attribution' => 'How referrals are counted', 'cookie_duration' => 'Days a referral link stays valid', 'commission_eligible' => 'When a commission is earned',
        'holding_period' => 'Holding period (days)', 'cancelled_orders_action' => 'Cancelled orders', 'partially_refunded_action' => 'Partly refunded orders',
        'earn_order' => 'Commission on orders', 'referral_commission_percentage' => 'Order commission (%)', 'earn_sign_referrer' => 'Reward for a sign-up', 'referral_reward_referrer' => 'Sign-up reward ($)',
        'referral_reward_referee' => 'Reward for the person you refer ($)', 'earn_membership' => 'Commission on memberships', 'earn_membership_value' => 'Membership commission',
        'earn_gift_card' => 'Commission on gift cards', 'earn_gift_card_value' => 'Gift card commission', 'recurring_commissions' => 'Recurring commissions', 'recurring_duration_days' => 'Recurring commission period (days)',
        'max_commission' => 'Commission limit', 'max_commission_amount' => 'Largest commission ($)', 'payout_methods' => 'Payout methods', 'require_min_payout' => 'Minimum payout',
        'min_payout_amount' => 'Minimum payout ($)', 'payout_schedule' => 'Payout schedule', 'payout_day' => 'Payout day',
    ];

    private const PLAN = [
        'price' => 'Price', 'billing_cycle' => 'Billing', 'billing_interval_count' => 'Billing period', 'setup_fee' => 'Setup fee', 'annual_discount' => 'Annual discount', 'members_limit' => 'Members included',
        'features' => 'Benefits', 'benefit_config' => 'Benefits', 'covered_sites' => 'Sites included', 'cancellation_rules' => 'Cancellation rules', 'upgrade_rules' => 'Upgrade rules', 'downgrade_rules' => 'Downgrade rules',
        'terms' => 'Terms', 'renewal_disclosure' => 'Renewal terms', 'refund_policy' => 'Refund policy', 'cancellation_policy' => 'Cancellation policy',
    ];

    /* ------------------------------------------------------------------ what changed */

    public static function settingsSaved(SiteSetting $s): void
    {
        foreach (['loyalty_settings' => ['loyalty_program_changes', self::LOYALTY], 'affiliate_settings' => ['affiliate_program_changes', self::AFFILIATE]] as $column => [$event, $labels]) {
            // Settings that were never saved before ran on the defaults.
            $defaults = $column === 'loyalty_settings' ? LoyaltyService::defaults()
                : array_filter(array_map(fn ($c) => $s->getOriginal($c), array_combine($c = ['referral_commission_percentage', 'referral_reward_referrer', 'referral_reward_referee'], $c)), fn ($v) => $v !== null);
            if ($s->wasChanged($column) && ($changes = self::changes($labels, self::list($s->getOriginal($column)) + $defaults, self::list($s->{$column})))) {
                // The same changes as rows for the table of the designed email.
                $rows = self::rows($labels, self::list($s->getOriginal($column)) + $defaults, self::list($s->{$column}));
                self::announce($event, null, $changes, ['changes_rows' => $rows] + ($column === 'loyalty_settings' ? ['program_benefits' => \App\Support\EmailModuleData::loyaltyBenefits(self::list($s->{$column}) + $defaults)] : []));
            }
        }
    }

    public static function planUpdated(EcommerceSubscriptionPlan $plan, array $before): void
    {
        // The look of the plan card is not a change for its members.
        $look = array_flip(['theme', 'banner_image', 'icon', 'color', 'badge', 'image']);
        $after = $plan->only(array_keys(self::PLAN));
        $after['benefit_config'] = array_diff_key(self::list($after['benefit_config']), $look);
        $before['benefit_config'] = array_diff_key(self::list($before['benefit_config'] ?? []), $look);
        if ($changes = self::changes(self::PLAN, $before, $after)) {
            self::announce('membership_plan_changes', 'plan-' . $plan->id, $changes, ['membership_plan' => $plan->name] + (isset($changes['Price']) ? [
                'old_price' => \App\Support\CustomerEmailTriggers::money($before['price']), 'new_price' => \App\Support\CustomerEmailTriggers::money($after['price']),
            ] : []));
        }
    }

    private static function list($value): array
    {
        return is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
    }

    /** @return array<string, string> label => sentence */
    private static function changes(array $labels, array $before, array $after): array
    {
        $out = [];
        foreach ($labels as $key => $label) {
            // A setting saved for the first time with its default is not a change we can describe.
            if (! array_key_exists($key, $before) || ! array_key_exists($key, $after)) {
                continue;
            }
            [$old, $new] = [$before[$key], $after[$key]];
            if (is_numeric($old) && is_numeric($new) ? (float) $old === (float) $new : $old == $new) {
                continue;
            }
            $simple = fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : (is_scalar($v) ? trim((string) (is_numeric($v) ? (float) $v : $v)) : null);
            [$from, $to] = [$simple($old), $simple($new)];
            $out[$label] = $from !== null && $to !== null && strlen($from . $to) < 90 && $to !== ''
                ? "{$label}: {$to}" . ($from !== '' ? " (was {$from})" : '')
                : "{$label}: updated";
        }

        return $out;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> label => [label, previous, new] */
    private static function rows(array $labels, array $before, array $after): array
    {
        $rows = [];
        foreach (self::changes($labels, $before, $after) as $label => $sentence) {
            $key = array_search($label, $labels, true);
            $name = trim(preg_replace('/ \((\$|%|days)\)$/', '', $label));
            $show = function ($v) use ($label) {
                if (is_bool($v) || in_array($v, ['true', 'false'], true)) {
                    return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No';
                }
                if (! is_scalar($v) || trim((string) $v) === '') {
                    return null;
                }
                if (is_numeric($v)) {
                    $n = rtrim(rtrim(number_format((float) $v, 4), '0'), '.');

                    return match (true) {
                        str_ends_with($label, '($)') => (float) $v < .1 && (float) $v > 0 ? '$' . $n : '$' . number_format((float) $v, 2) . ' USD',
                        str_ends_with($label, '(%)') => $n . '%',
                        str_ends_with($label, '(days)') => $n . ((float) $v === 1.0 ? ' day' : ' days'),
                        default => $n,
                    };
                }

                return strlen((string) $v) < 60 ? str_replace(['|', "\n"], ['/', ' '], (string) $v) : null;
            };
            [$from, $to] = [$show($before[$key]), $show($after[$key])];
            $rows[$label] = $from !== null && $to !== null ? [$name, $from, $to] : [$name, '—', 'Updated'];
        }

        return $rows;
    }

    /** Announcements saved before the table existed: "Label: new (was old)". */
    private static function oldRows(array $changes): array
    {
        $rows = [];
        foreach ($changes as $label => $sentence) {
            $rows[] = preg_match('/^' . preg_quote($label, '/') . ': (.*?)(?: \(was (.*)\))?$/s', $sentence, $m) ? [$label, $m[2] ?? '—', $m[1]] : [$label, '—', 'Updated'];
        }

        return $rows;
    }

    private static function announce(string $event, ?string $subject, array $changes, array $data = []): void
    {
        $waiting = EmailBroadcast::where('event_key', $event)->where('subject_key', $subject)->where('status', 'pending')->where('last_recipient_id', 0)->first();
        if (isset($waiting->payload['old_price'])) {
            $data = ['old_price' => $waiting->payload['old_price']] + $data + ['new_price' => $waiting->payload['new_price'] ?? null];
        }
        if (isset($data['changes_rows'])) {
            $data['changes_rows'] = $data['changes_rows'] + ($waiting->payload['changes_rows'] ?? []);
            foreach ($waiting->payload['changes_rows'] ?? [] as $label => $row) {
                // Changed twice before the email went out: the members knew the first value.
                $data['changes_rows'][$label][1] = $row[1];
            }
        }
        $payload = $data + ['effective_date' => now()->format('M j, Y'), 'changes_list' => array_merge($waiting->payload['changes_list'] ?? [], $changes)];
        $values = ['payload' => $payload, 'send_after' => now()->addMinutes(self::WAIT_MINUTES)];
        $waiting ? $waiting->update($values) : EmailBroadcast::create($values + ['event_key' => $event, 'subject_key' => $subject, 'status' => 'pending']);
    }

    /* ------------------------------------------------------------------ sending */

    /** Next group of members of every announcement that is due. Returns the number of emails. */
    public static function process(): int
    {
        $sent = 0;
        foreach (EmailBroadcast::where('status', 'pending')->where('send_after', '<=', now())->orderBy('id')->get() as $b) {
            $members = self::members($b);
            if ($members === null) {
                continue; // the membership service did not answer: next minute again
            }
            foreach ($members as $id => [$email, $name]) {
                app(EmailNotificationService::class)->sendEvent($b->event_key, [
                    'customer_name' => $name,
                    // The new price has its own place in the membership email.
                    'changes' => implode("\n", array_diff_key($b->payload['changes_list'] ?? [], isset($b->payload['new_price']) ? ['Price' => 1] : [])),
                    'changes_table' => implode("\n", array_map(fn ($r) => implode(' | ', $r), $b->payload['changes_rows'] ?? self::oldRows($b->payload['changes_list'] ?? []))) ?: null,
                    'wording' => ['Please review the changes below before they take effect.' => 'Please review the changes below.'],
                    'membership_row_id' => $b->event_key === 'membership_plan_changes' ? $id : null,
                ] + array_diff_key($b->payload, ['changes_list' => 1, 'changes_rows' => 1]), $email, null, false, ['once' => 'broadcast-' . $b->id]);
                $b->update(['last_recipient_id' => $id, 'sent_count' => $b->sent_count + 1]);
                $sent++;
            }
            if (count($members) < self::PER_RUN) {
                $b->update(['status' => 'finished', 'finished_at' => now()]);
            }
        }

        return $sent;
    }

    /** @return array<int, array{0: string, 1: ?string}>|null */
    private static function members(EmailBroadcast $b): ?array
    {
        $after = (int) $b->last_recipient_id;
        $people = fn ($rows, string $column) => $rows->mapWithKeys(fn ($r) => [$r->id => User::find($r->{$column})])
            ->map(fn ($u) => [(string) $u?->email, $u?->name])->all();

        if ($b->event_key === 'loyalty_program_changes') {
            return $people(CustomerPointsBalance::where('id', '>', $after)->where('is_locked', false)->orderBy('id')->limit(self::PER_RUN)->get(), 'user_id');
        }
        if ($b->event_key === 'affiliate_program_changes') {
            return $people(EcommerceAffiliate::where('id', '>', $after)->whereRaw('LOWER(status) = ?', ['active'])->orderBy('id')->limit(self::PER_RUN)->get(), 'user_id');
        }

        // Members of a plan live in Central; the local copy is used where Central is not set up.
        $planId = (int) Str::after((string) $b->subject_key, 'plan-');
        $url = rtrim((string) config('services.central_auth.url'), '/');
        if ($url === '') {
            return $people(EcommerceMembership::where('id', '>', $after)->where('plan_id', $planId)->whereRaw('LOWER(status) = ?', ['active'])->orderBy('id')->limit(self::PER_RUN)->get(), 'user_id');
        }
        try {
            $response = Http::acceptJson()->timeout(15)->withHeaders(['X-Internal-Notification-Secret' => (string) config('services.internal_notifications.secret')])
                ->get($url . '/v1/internal/admin/memberships');
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        return collect((array) $response->json('data'))
            ->filter(fn ($r) => (int) ($r['plan_id'] ?? 0) === $planId && (int) $r['id'] > $after && in_array(strtolower((string) ($r['status'] ?? '')), self::LIVE, true))
            ->sortBy('id')->take(self::PER_RUN)
            ->mapWithKeys(fn ($r) => [(int) $r['id'] => [(string) ($r['user']['email'] ?? ''), $r['user']['name'] ?? null]])->all();
    }
}
