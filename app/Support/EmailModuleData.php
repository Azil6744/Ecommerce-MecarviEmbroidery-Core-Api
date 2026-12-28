<?php

namespace App\Support;

use App\Models;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Services\AffiliatePayoutService;
use App\Services\SupportTicketService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * The values of the designed gift card, voucher, loyalty, ticket, contract, affiliate and Vault emails,
 * read from the records themselves. What is not known is left out: the design then drops that line.
 * "wording" replaces a starting sentence that would not be true in this case.
 */
final class EmailModuleData
{
    private static function day($value = null): ?string
    {
        return CustomerEmailTriggers::day($value ?? now());
    }

    private static function money($value, ?string $currency = null): string
    {
        return CustomerEmailTriggers::money($value, $currency);
    }

    private static function signed($value, ?string $currency = null): string
    {
        return ((float) $value > 0 ? '+' : '') . self::money($value, $currency);
    }

    /** "Jan 2, 2027 · 11:20 AM EST" */
    private static function moment($at = null): string
    {
        return str_replace('•', '·', EmailDesignData::moment($at));
    }

    /** Days between today and a date, in the time zone of the emails. */
    private static function daysTo($date): int
    {
        return (int) Carbon::today(EmailDesignData::ZONE)->diffInDays(Carbon::parse(Carbon::parse($date)->toDateString(), EmailDesignData::ZONE), false);
    }

    /** A reason a customer can read; notes the system writes for itself are left out. */
    public static function reason(?string $text): ?string
    {
        $text = trim(strip_tags((string) $text));
        if ($text === '' || preg_match('/from the gift card panel\.?$/i', $text)) {
            return null;
        }
        if (preg_match('/^[a-z0-9]+([_-][a-z0-9]+)+$/', $text)) {
            $text = str_replace(['_', '-'], ' ', $text);
        }
        $text = preg_replace(['/^Restored redeemed points(?: due to|:)\s*/i', '/^Points reversed:\s*/i', '/^Voided by admin:\s*/i'], '', $text);

        return Str::ucfirst($text);
    }

    /** The discount of a coupon that a customer can use today; null when there is none with this code. */
    public static function coupon(string $code, array $data = []): ?array
    {
        $c = trim($code) === '' ? null : Models\EcommerceCoupon::whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->first();
        $value = (float) $c?->discount_value;
        if (! $c || ! in_array($c->discount_type, ['percentage', 'percent', 'fixed'], true) || ! $c->is_active || $value <= 0 || $c->starts_at?->isFuture() || $c->expires_at?->isPast() || ($c->usage_limit !== null && $c->used_count >= $c->usage_limit)) {
            return null;
        }
        $percent = in_array(strtolower((string) $c->discount_type), ['percent', 'percentage'], true);

        return ['coupon_discount' => $percent ? rtrim(rtrim(number_format($value, 2), '0'), '.') . '%' : (string) preg_replace('/\.00$/', '', self::money($value, $data['currency'] ?? null))];
    }

    /* ------------------------------------------------------------------ gift cards */

    /** @param  bool  $buyer  the purchase itself is only shown to the person who paid for it */
    public static function giftCard(?Models\EcommerceGiftCard $c, ?Models\EcommerceGiftCardOrder $order = null, bool $buyer = false): array
    {
        $order ??= $c?->order_id ? Models\EcommerceGiftCardOrder::find($c->order_id) : null;
        $value = $c ? $c->initial_balance : $order?->giftcard_amount;
        $sender = trim((string) ($c?->sender_name ?: $order?->buyer_name));
        $panel = rtrim((string) (config('services.user_panel.url') ?: url('/')), '/');

        return array_filter([
            'currency' => $c?->currency ?: 'USD',
            'card_amount' => self::money($value, $c?->currency),
            'amount' => self::money($value, $c?->currency),
            'sender_name' => $sender,
            'sender_first_name' => $sender !== '' ? EmailDesignData::firstName($sender) : null,
            'recipient_name' => $c?->recipient_name ?: $order?->recipient_name,
            'recipient_email' => $c?->recipient_email ?: $order?->recipient_email,
            'gift_card_number' => $c ? CustomerEmailTriggers::mask($c->code) : null,
            'remaining_balance' => $c ? self::money($c->current_balance, $c->currency) : null,
            'expiry_date' => CustomerEmailTriggers::day($c?->expires_at),
            'gift_card_order_url' => $panel . '/gift-cards',
        ] + ($buyer ? [
            'order_number' => $order?->order_number,
            'purchased_date' => CustomerEmailTriggers::day($order?->paid_at ?: $c?->purchased_at),
            'payment_method' => self::giftPayment($order),
            'transaction_id' => $order?->transaction_id,
            'delivery_method' => strtolower((string) ($c?->delivery_type ?: $order?->delivery_method)) === 'physical' ? 'Physical card' : 'Email',
        ] : []), fn ($v) => filled($v));
    }

    private static function giftPayment(?Models\EcommerceGiftCardOrder $o): ?string
    {
        return match (true) {
            ! $o || blank($o->payment_method) => null,
            strtolower($o->payment_method) === 'wallet' => 'Mecarvi Wallet',
            filled($o->card_last4) => $o->card_brand ? Str::ucfirst($o->card_brand) . ' •••• ' . $o->card_last4 : 'Card XXXX' . $o->card_last4,
            strtolower($o->payment_method) === 'paypal' => 'PayPal',
            strtolower($o->payment_method) === 'stripe' => 'Card',
            default => ucwords(str_replace('_', ' ', $o->payment_method)),
        };
    }

    /** The purchase email: sent when the order is paid, or with the card when both happen at once. */
    public static function giftPurchase(?Models\EcommerceGiftCard $c, ?Models\EcommerceGiftCardOrder $o): array
    {
        $physical = strtolower((string) ($c?->delivery_type ?: $o?->delivery_method)) === 'physical';
        $sendOn = $c?->scheduled_for ?: ($physical ? null : $o?->delivery_date);
        $done = $c && strtolower((string) $c->status) === 'delivered';
        $self = strcasecmp((string) $o?->buyer_email, (string) ($c?->recipient_email ?: $o?->recipient_email)) === 0;
        $last = 'We’ll notify you when your gift card has been delivered.';

        return [
            'delivery_status' => match (true) {
                $done => 'Delivered',
                $sendOn && Carbon::parse($sendOn)->isFuture() => 'Scheduled for ' . self::day($sendOn),
                default => 'Processing',
            },
            'delivery_date' => self::day($sendOn),
            'wording' => ($physical ? ['Your digital gift card purchase is confirmed.' => 'Your gift card purchase is confirmed.'] : [])
                + ($done ? [$last => 'Your gift card has been delivered.'] : ($physical ? [$last => 'Your gift card will be shipped to the recipient.'] : ($self ? [$last => 'We’ll email you the gift card when it is ready.'] : []))),
        ] + self::giftCard($c, $o, true);
    }

    /** The card itself, for the person who receives it. */
    public static function giftReceived(array $data): array
    {
        if (filled($data['sender_name'] ?? null)) {
            return $data;
        }

        return ['sender_name' => null, 'sender_first_name' => null, 'wording' => [
            'You’ve received a Mecarvi gift card from {{sender_first_name}}!' => 'You’ve received a Mecarvi gift card!',
            '{{sender_name}} has sent you a {{card_amount}}' => 'You have received a {{card_amount}}',
            'A personal message from {{sender_first_name}}' => 'A personal message',
        ]] + $data;
    }

    /** Extra lines of the emails about one gift card. */
    public static function giftEvent(string $event, Models\EcommerceGiftCard $c, array $extra): array
    {
        $today = self::day();
        $balance = (float) $c->current_balance;
        $extra += match ($event) {
            'gift_card_delivered' => ['delivered_date' => $today],
            'gift_card_delivery_failed' => ['attempted_date' => $today, 'failure_reason' => filled($c->recipient_email) ? 'The email to ' . $c->recipient_email . ' could not be sent.' : 'No email address was given for the recipient.'],
            'gift_card_redeemed' => ['redeemed_date' => $today, 'wording' => $balance > 0 ? [] : ['Your remaining balance is available for future purchases.' => 'The full balance of this gift card has been used.']],
            'gift_card_balance_adjusted' => ['adjusted_date' => $today],
            'gift_card_expiring' => ['days_left' => EmailDesignData::days(max(0, self::daysTo($c->expires_at)))],
            'gift_card_suspended' => ['suspended_date' => $today],
            'gift_card_reactivated' => ['reactivated_date' => $today, 'wording' => $balance > 0 ? [] : ['You can now use your remaining gift card balance at checkout.' => 'This gift card has no balance left.']],
            'gift_card_voided' => ['cancelled_date' => $today],
            default => [],
        };
        if (array_key_exists('reason', $extra)) {
            $extra['reason'] = self::reason($extra['reason']);
        }

        return $extra;
    }

    public static function giftRefund(Models\EcommerceGiftCardOrder $o): array
    {
        $c = Models\EcommerceGiftCard::where('order_id', $o->id)->first();
        $wallet = strtolower((string) $o->payment_method) === 'wallet';

        return [
            'refund_amount' => self::money($o->refund_amount ?: $o->giftcard_amount),
            'refund_method' => self::giftPayment($o),
            'refund_date' => self::day($o->refunded_at),
            'refund_reference' => $o->refund_reference,
            'reason' => self::reason($o->declined_reason ?: $c?->disabled_reason),
            'wording' => $wallet ? ['The refund has been issued to your original payment method.' => 'The refund has been added to your Mecarvi Wallet.'] : [],
        ] + self::giftCard($c, $o, true);
    }

    /* ------------------------------------------------------------------ vouchers */

    public static function voucherEvent(string $event, Models\EcommerceVoucher $v, array $extra): array
    {
        $today = self::day();
        $usable = self::usable($v);
        $extra += ['currency' => $v->currency ?: 'USD'] + match ($event) {
            'voucher_redeemed' => ['redeemed_date' => $today, 'wording' => $usable ? [] : ['Your remaining voucher balance is available for future purchases.' => 'This voucher has been used and can no longer be applied to an order.']],
            'voucher_redemption_reversed' => ['reversed_date' => $today],
            'voucher_expiring' => ['days_left' => EmailDesignData::days(max(0, self::daysTo($v->expires_at)))],
            'voucher_suspended' => ['suspended_date' => $today],
            'voucher_voided' => ['cancelled_date' => $today],
            'voucher_reactivated' => ['reactivated_date' => $today],
            'voucher_extended' => ['wording' => $v->expires_at ? [] : ['Your voucher remains valid until the new expiration date.' => 'Your voucher no longer expires.']],
            'voucher_reissued' => ['wording' => ($old = Models\EcommerceVoucher::find($v->refunded_from_voucher_id)) && self::usable($old)
                ? ['Your previous voucher code is no longer valid.' => 'You can still use the balance left on your previous voucher.'] : []],
            default => [],
        };
        if (array_key_exists('reason', $extra)) {
            $extra['reason'] = self::reason($extra['reason']);
        }

        return $extra;
    }

    private static function usable(Models\EcommerceVoucher $v): bool
    {
        return CustomerEmailTriggers::status($v->status) === 'active' && (float) $v->balance > 0 && ($v->usage_type === 'multi' || (! $v->last_used_at && (float) $v->balance >= (float) $v->amount));
    }

    /* ------------------------------------------------------------------ loyalty */

    /** Every loyalty email passes here: numbers, the order behind the points and sentences that fit. */
    public static function loyalty(string $event, array $data): array
    {
        $raw = $data;
        foreach (['points_balance', 'points_earned', 'points_redeemed', 'points', 'points_change', 'points_expiring', 'points_expired'] as $key) {
            if (is_numeric($raw[$key] ?? null)) {
                $data[$key] = (str_starts_with((string) $raw[$key], '+') ? '+' : '') . number_format((float) $raw[$key]);
            }
        }
        $data += ['currency' => 'USD'];
        if (array_key_exists('reason', $data)) {
            $data['reason'] = self::reason($data['reason']);
        }
        $number = ltrim((string) ($raw['order_number'] ?? ''), '#');
        if (preg_match('/Order #(\S+)$/i', $number, $m)) {
            $number = $m[1];
        }
        $order = $number !== '' ? Models\EcommerceOrder::where('order_number', $number)->first() : null;
        $gift = ! $order && $number !== '' ? Models\EcommerceGiftCardOrder::where('order_number', $number)->first() : null;
        $words = [];
        if ($order || $gift) {
            $data['order_number'] = $number;
            $data['order_date'] ??= self::day(($order?->order_date ?: $order?->created_at) ?: ($gift->paid_at ?: $gift->created_at));
            $data['order_total'] ??= self::money($order ? $order->total_amount : $gift->giftcard_amount);
        } elseif ($event === 'loyalty_points_earned') {
            // Points for something else than an order: "order_number" then holds the name of the activity.
            $data['order_number'] = null;
            $words['You’ve earned loyalty points from your recent order.'] = preg_match('/[a-z]/i', $number) ? 'You’ve earned loyalty points: ' . rtrim($number, '. ') . '.' : 'You’ve earned loyalty points.';
        }
        if ($event === 'loyalty_points_reversed') {
            $cancelled = $order && in_array(strtolower((string) $order->status), ['cancelled', 'canceled'], true);
            if ((float) ($raw['points'] ?? 0) < 0) {
                $words['The loyalty points redeemed on your cancelled order have been returned to your loyalty account.'] = 'The loyalty points earned on your ' . ($cancelled ? 'cancelled ' : '') . 'order have been taken back.';
                $words['The returned points are available to redeem on future eligible purchases.'] = 'Your updated points balance is shown above.';
            } elseif (! $cancelled) {
                $words['redeemed on your cancelled order'] = 'redeemed on your order';
            }
        }
        if ($event === 'loyalty_points_adjusted' && is_numeric($raw['points_balance'] ?? null) && is_numeric($raw['points_change'] ?? null)) {
            $data['previous_points_balance'] ??= number_format((float) $raw['points_balance'] - (float) $raw['points_change']);
        }
        if (is_numeric($raw['points_balance'] ?? null) && (float) $raw['points_balance'] <= 0) {
            foreach (['future purchases', 'eligible future purchases'] as $end) {
                $words["Your remaining points are available for {$end}."] = 'You can earn new points on eligible future purchases.';
            }
        }
        if ($event === 'loyalty_program_changes') {
            $words['Here’s what will change and the benefits available under the updated program.'] = 'Here’s what has changed and the benefits available under the updated program.';
            $words['Review the updated program terms before the changes take effect.'] = 'Review the updated program terms in your loyalty account.';
        }
        if ($event === 'loyalty_tier_upgraded' && blank($data['tier_benefits'] ?? null)) {
            $words[' and unlocked new benefits'] = '';
        }

        return ['wording' => $words + (array) ($data['wording'] ?? [])] + $data;
    }

    /** What the program offers now, for the "changes" email. */
    public static function loyaltyBenefits(array $s): ?string
    {
        $on = fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN);
        $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
        if (! $on($s['enabled'] ?? true)) {
            return null;
        }
        $lines = [];
        if ((float) ($s['points_per_dollar'] ?? 0) > 0) {
            $lines[] = 'Earn ' . $n($s['points_per_dollar']) . ((float) $s['points_per_dollar'] === 1.0 ? ' point' : ' points') . ' for every $1 on eligible purchases';
        }
        if ($on($s['redemption_enabled'] ?? true) && (float) ($s['points_to_dollar_ratio'] ?? 0) > 0) {
            $least = (int) ($s['minimum_redeem_points'] ?? 0);
            $lines[] = $least > 0 ? 'Redeem from ' . number_format($least) . ' points, worth ' . self::money($least * (float) $s['points_to_dollar_ratio']) : 'Redeem your points on eligible purchases';
        }

        return implode("\n", $lines) ?: null;
    }

    /* ------------------------------------------------------------------ support tickets */

    private const TEAM = 'Mecarvi Support';

    /** Read after everything is saved: files and history lines are added after the ticket itself. */
    public static function ticket(string $event, Models\EcommerceTicket $t, array $extra = []): array
    {
        $t = $t->fresh() ?? $t;
        $status = SupportTicketService::status($t->status) ?: 'open';
        $data = [
            'ticket_status' => ['ticket_escalated' => 'Escalated', 'ticket_reopened' => 'Reopened'][$event] ?? ['open' => 'Open', 'in_progress' => 'In progress', 'waiting_customer' => 'Awaiting response', 'resolved' => 'Resolved', 'closed' => 'Closed'][$status],
            'ticket_priority' => SupportTicketService::label(SupportTicketService::priority($t->priority) ?: 'normal'),
            'created_at' => $event === 'ticket_created' ? str_replace(' • ', "\n", EmailDesignData::moment($t->created_at)) : self::day($t->created_at),
        ];
        $replies = fn (bool $staff) => Models\EcommerceTicketReply::where('ecommerce_ticket_id', $t->id)->where('admin_reply', $staff)->latest('id');
        $file = fn (?int $reply) => Models\EcommerceTicketAttachment::where('ecommerce_ticket_id', $t->id)->when($reply, fn ($q) => $q->where('ecommerce_ticket_reply_id', $reply), fn ($q) => $q->whereNull('ecommerce_ticket_reply_id'))->pluck('original_name')->implode(', ') ?: null;
        $staff = fn (?int $id) => $id ? User::find($id)?->name : null;
        // Who made the last change, from the history of the ticket.
        $log = fn (string $like, array $types) => Models\EcommerceTicketActivity::where('ecommerce_ticket_id', $t->id)->whereIn('type', $types)->where(fn ($q) => $q->where('title', 'ilike', $like)->orWhere('description', 'ilike', $like))->latest('id')->first();
        $byCustomer = fn ($line) => $line && (($t->user_id && (int) $line->user_id === (int) $t->user_id) || str_starts_with((string) $line->description, 'Customer '));

        if ($event === 'ticket_created') {
            $data += ['created_role' => $t->source_page === 'admin_panel' ? null : 'Customer', 'ticket_message' => self::plain($t->message), 'attachment_name' => $file(null)];
        }
        if ($event === 'ticket_response') {
            $reply = isset($extra['reply_id']) ? Models\EcommerceTicketReply::find($extra['reply_id']) : $replies(true)->first();
            $data += ['responded_at' => self::moment($reply?->created_at), 'responder_name' => $staff($reply?->user_id) ?: self::TEAM, 'responder_role' => $staff($reply?->user_id) ? self::TEAM : null, 'attachment_name' => $reply ? $file($reply->id) : null];
        }
        if ($event === 'ticket_resolved') {
            $line = $log('%resolved%', ['status_changed', 'staff_reply']);
            $reply = $replies(true)->first();
            $customer = $byCustomer($line);
            // Our last answer is the solution unless it asked for something or the customer wrote after it.
            if ($reply && (preg_match('/\bplease (send|provide|upload|share|attach|confirm|reply)\b/i', (string) $reply->message) || $replies(false)->where('id', '>', $reply->id)->exists())) {
                $reply = null;
            }
            $name = $customer ? $t->customer_name : ($staff($line?->user_id) ?: $staff($reply?->user_id));
            $data += [
                'resolved_date' => self::moment($t->closed_at),
                'resolution' => $customer ? 'You marked this ticket as resolved.' : (self::plain($reply?->message) ?: 'Our support team marked this ticket as resolved.'),
                'resolved_by' => $name ?: self::TEAM, 'resolved_role' => $name ? ($customer ? 'Customer' : self::TEAM) : null,
                'attachment_name' => $reply && ! $customer ? $file($reply->id) : null,
                'wording' => $customer ? ['We’ve resolved your support ticket. Here’s what was done to help.' => 'Your support ticket has been marked as resolved.'] : ($name ? [] : ['Resolved by: {{resolved_by}} · {{resolved_role}}' => 'Resolved by: {{resolved_by}}']),
            ];
        }
        if ($event === 'ticket_closed') {
            $line = $log('%closed%', ['closed', 'status_changed']);
            $customer = $byCustomer($line);
            $data += ['closed_date' => self::moment($t->closed_at), 'closed_by' => $customer ? ($t->customer_name ?: 'Customer') : ($staff($line?->user_id) ?: self::TEAM), 'reason' => $customer ? 'The ticket was closed from your account.' : null];
        }
        if ($event === 'ticket_reopened') {
            $line = $log('%open%', ['status_changed', 'customer_reply', 'staff_reply']);
            $answer = $replies(false)->first();
            $fresh = $answer && $answer->created_at->gte(now()->subMinutes(5)) ? self::plain($answer->message) : null;
            $customer = $byCustomer($line) || $fresh;
            $name = $customer ? $t->customer_name : $staff($line?->user_id);
            $data += ['reopened_date' => self::moment(), 'reopened_by' => $name ? $name . ' · ' . ($customer ? 'Customer' : self::TEAM) : ($customer ? 'Customer' : self::TEAM), 'reason' => $fresh];
        }
        if ($event === 'ticket_escalated') {
            $at = ((array) $t->metadata)['escalated_at'] ?? null;
            [$day, $time] = explode(' • ', EmailDesignData::moment($at));
            $data += ['escalated_day' => $day, 'escalated_time' => $time, 'escalated_to' => 'Senior support team', 'estimated_response' => 'Within 48 hours'];
        }
        if (in_array($event, ['ticket_info_required', 'ticket_response_reminder'], true)) {
            $reply = $replies(true)->first();
            $asked = $reply?->created_at ?: ($t->last_staff_reply_at ?: $t->updated_at);
            [$intro, $items] = self::asked($reply?->message);
            $name = $staff($reply?->user_id);
            $waiting = max(0, -self::daysTo(Carbon::parse($asked)->setTimezone(EmailDesignData::ZONE)));
            $data += [
                'request_intro' => $intro ?: (! $items ? 'Please open your ticket and send us the details we need.' : null),
                // The reminder has no line for an introduction.
                'requested_items' => $items ?: ($event === 'ticket_response_reminder' ? ($intro ?: 'Please open your ticket and send us the details we need.') : null),
                'requested_by' => $name ?: self::TEAM, 'requested_role' => $name ? self::TEAM : null, 'requested_date' => self::moment($asked),
                'days_waiting' => $waiting . ($waiting === 1 ? ' day' : ' days'),
                'wording' => ['If we don’t receive your response by the deadline, this ticket will be automatically closed.' => '']
                    + ($name ? [] : ['Requested by {{requested_by}} · {{requested_role}}' => 'Requested by {{requested_by}}', 'Requested by: {{requested_by}} · {{requested_role}}' => 'Requested by: {{requested_by}}']),
            ];
        }

        return array_diff_key($extra, ['reply_id' => 1]) + $data;
    }

    private static function plain(?string $html): string
    {
        return trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/div)[^>]*>/i', "\n", (string) $html)), ENT_QUOTES));
    }

    /** Splits "Please send: - Artwork file: the file … - Screenshot: …" into the sentence and the list. */
    private static function asked(?string $message): array
    {
        $intro = $items = [];
        foreach (preg_split('/\R+/', self::plain($message)) as $line) {
            $line = trim($line);
            if (preg_match('/^(?:[-*•]|\d+[.)])\s+(.+)$/u', $line, $m)) {
                $parts = preg_split('/\s*(?::|–|—)\s+/u', $m[1], 2);
                $items[] = str_replace('|', '/', $parts[0]) . (isset($parts[1]) ? ' | ' . str_replace('|', '/', $parts[1]) : '');
            } elseif ($line !== '' && ! $items) {
                $intro[] = $line;
            }
        }

        return [implode("\n", $intro), implode("\n", $items)];
    }

    /* ------------------------------------------------------------------ contracts */

    public static function contract(string $event, Models\Contract $c, array $extra = []): array
    {
        $signed = array_filter(array_map(fn ($s) => $s['date'] ?? null, array_intersect_key((array) $c->signatures, ['client' => 1, 'provider' => 1])));
        $version = preg_match('/^v?(\d+)(\.\d+)?$/i', trim((string) $c->version), $m) ? $m[1] . (($m[2] ?? '.0') === '.0' ? '' : $m[2]) : trim((string) $c->version);
        $today = self::day();
        $data = [
            'contract_version' => $version !== '' ? 'Version ' . $version : null,
            'version_number' => $version,
            'issue_date' => self::day($c->created_at),
            'prepared_for' => ($c->client['contact'] ?? null) ?: ($c->client['company'] ?? null),
            'contract_status' => [
                'contract_ready' => 'Awaiting signature', 'contract_reminder' => 'Awaiting signature', 'contract_revised' => 'Awaiting signature', 'contract_expired' => 'Term ended',
                'contract_cancelled' => 'Cancelled', 'contract_terminated' => 'Terminated',
            ][$event] ?? Str::ucfirst((string) $c->status),
        ];
        $unsigned = blank($c->signatures['client']['signature'] ?? null);
        $data += match ($event) {
            'contract_ready' => ['wording' => ['Review the agreement and complete your signature by the date shown above.' => 'Please review the agreement and complete your signature.']],
            'contract_reminder' => self::waiting($c) + ['wording' => [
                'Your signature is due soon' => 'Your signature is needed',
                'Please review and sign it by the deadline.' => 'Please review and sign it.',
                'Complete your signature before the deadline.' => 'Please complete your signature.',
            ]],
            'contract_revised' => ['revised_date' => $today] + ($unsigned && $c->status === 'pending' ? [] : ['contract_status' => Str::ucfirst((string) $c->status)]),
            'contract_signed' => ['executed_date' => self::day($signed ? max(array_map(fn ($d) => Carbon::parse($d)->toDateString(), $signed)) : null), 'signatories' => self::signatories($c), 'pdf_url' => DocumentLinks::contract($c) . '?download=1'],
            'contract_cancelled' => ['cancelled_date' => $today],
            'contract_expiring' => ['days_left' => EmailDesignData::days(max(0, self::daysTo($c->end_date)))],
            'contract_terminated' => ['terminated_date' => $today, 'notice_date' => $today],
            default => [],
        };
        if ($event === 'contract_expiring' && self::daysTo($c->end_date) <= 0) {
            $data['wording'] = ['{{days_left}} remaining' => '{{days_left}}'];
        }
        // A changed contract that is already in effect has nothing left to sign.
        if ($event === 'contract_revised' && isset($data['contract_status']) && $c->status !== 'pending') {
            $data['wording'] = [
                'Your revised Mecarvi contract is ready for signature' => 'Your Mecarvi contract has been revised', 'Revised contract ready | for signature' => 'Revised contract',
                'Your contract has been revised and is ready for review and electronic signature.' => 'Your contract has been revised. Please review the updated agreement.', 'Review & sign revised contract' => 'Review revised contract',
            ];
        }

        return $extra + $data;
    }

    /** Contracts have no signature deadline: until the contract starts, or how long it has been waiting. */
    private static function waiting(Models\Contract $c): array
    {
        $left = $c->start_date ? self::daysTo($c->start_date) : 0;
        if ($left > 0) {
            return ['days_label' => 'Days until the contract starts', 'days_count' => str_pad((string) $left, 2, '0', STR_PAD_LEFT)];
        }
        $asked = Models\EmailNotificationLog::whereIn('event_key', ['contract_ready', 'contract_revised'])->where('related_type', 'Contract')->where('related_id', $c->id)->where('status', 'sent')->max('created_at') ?: $c->created_at;

        return ['days_label' => 'Days awaiting signature', 'days_count' => str_pad((string) max(1, -self::daysTo($asked)), 2, '0', STR_PAD_LEFT)];
    }

    private static function signatories(Models\Contract $c): string
    {
        $rows = [];
        foreach (['client' => 'Customer', 'provider' => $c->provider['company'] ?? 'Mecarvi Embroidery'] as $side => $role) {
            $s = (array) ($c->signatures[$side] ?? []);
            $name = trim((string) (($s['name'] ?? null) ?: ($c->{$side}['contact'] ?? '')));
            if ($name !== '') {
                $rows[] = implode(' | ', array_filter([str_replace('|', '/', $name), str_replace('|', '/', $role), filled($s['date'] ?? null) ? 'Signed: ' . self::day($s['date']) : null]));
            }
        }

        return implode("\n", $rows);
    }

    /** "Service scope: updated", "End date: Jan 9, 2027 → Jan 12, 2027" */
    public static function contractChanges(array $labels, Models\Contract $before, Models\Contract $after): string
    {
        $lines = [];
        foreach ($labels as $field => $label) {
            [$old, $new] = [$before->{$field}, $after->{$field}];
            if ($old instanceof \DateTimeInterface || $new instanceof \DateTimeInterface) {
                [$old, $new] = [CustomerEmailTriggers::day($old), CustomerEmailTriggers::day($new)];
            } elseif ($field === 'value') {
                [$old, $new] = [self::money($old, $before->currency), self::money($new, $after->currency)];
            }
            $short = is_scalar($old) && is_scalar($new) && ! is_bool($old) && $old !== '' && $new !== '' && strlen($old . $new) < 70 && ! str_contains($old . $new, "\n");
            $lines[Str::ucfirst($label)] = Str::ucfirst($label) . ': ' . ($short ? "{$old} → {$new}" : 'Updated') . '.';
        }

        return implode("\n", $lines);
    }

    public static function amendment(Models\ContractAmendment $a, Models\Contract $c): array
    {
        $safe = fn ($v) => trim(preg_replace('/\s+/', ' ', str_replace('|', '/', strip_tags((string) $v))));
        $rows = array_filter([
            $safe($a->title) !== '' || $safe($a->description) !== '' ? ($safe($a->title) ?: 'Requested change') . ' | ' . ($safe($a->description) ?: 'Requested') : null,
            (float) $a->value_change ? 'Contract value | ' . self::signed($a->value_change, $c->currency) : null,
            $a->new_end_date ? 'New end date | ' . self::day($a->new_end_date) : null,
            $a->effective_date ? 'Effective date | ' . self::day($a->effective_date) : null,
        ]);
        $effective = $a->status === 'effective';

        return [
            'request_number' => $a->number,
            'requested_by' => $a->created_by_name,
            'requested_date' => str_replace(' • ', "\n", EmailDesignData::moment($a->created_at)),
            'modifications' => implode("\n", $rows),
            'request_status' => $effective ? 'Effective' : 'Pending review',
            'request_note' => $effective ? 'The changes are part of your contract.' : 'Requested changes are not yet confirmed.',
            // Changes are entered by our team, for the client or for us.
            'wording' => ['We’ve received your request to modify the contract. Our team will review the requested changes and notify you of the next steps.' => $effective
                ? 'A modification of your contract has been recorded. Please review the changes below.'
                : 'A modification of your contract has been requested. Our team will review the requested changes and notify you of the next steps.'],
        ];
    }

    /* ------------------------------------------------------------------ affiliates */

    public static function affiliate(Models\EcommerceAffiliate $a): array
    {
        $s = AffiliateCommissionService::settings();
        $today = self::day();
        $site = rtrim((string) config('services.website.url'), '/');

        return [
            'currency' => 'USD',
            'affiliate_code' => $a->affiliate_code,
            'affiliate_id' => $a->affiliate_code,
            'account_status' => ['inactive' => 'Suspended', 'banned' => 'Terminated'][$status = CustomerEmailTriggers::status($a->status)] ?? Str::ucfirst($status),
            'enrolled_date' => $today, 'suspended_date' => $today, 'reactivated_date' => $today, 'terminated_date' => $today,
            'referral_link' => $site . '/ref/' . $a->affiliate_code,
            'referral_text' => preg_replace('~^https?://(www\.)?~', '', $site) . '/ref/' . $a->affiliate_code,
            'minimum_payout' => AffiliateCommissionService::flag($s, 'require_min_payout') ? self::money($s['min_payout_amount']) : null,
        ] + self::rates($s);
    }

    /** The rates of the program today; a rate that is switched off is not shown. */
    private static function rates(array $s): array
    {
        $percent = stripos((string) ($s['earn_order_rate_type'] ?? ''), 'percent') !== false;

        return [
            'commission_rate' => AffiliateCommissionService::flag($s, 'earn_order') ? ($percent ? self::percent($s['referral_commission_percentage']) : self::money($s['referral_commission_percentage'])) : null,
            'signup_reward' => AffiliateCommissionService::flag($s, 'earn_sign_referrer') && (float) $s['referral_reward_referrer'] > 0 ? self::money($s['referral_reward_referrer']) : null,
        ];
    }

    private static function percent($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.') . '%';
    }

    /**
     * One email for the commissions of one affiliate that were decided together.
     *
     * @param  array<int, array{0: Models\EcommerceReferralCommission, 1: ?float, 2: ?string}>  $items  commission, amount taken back, reason
     */
    public static function commissions(string $event, array $items): array
    {
        $back = $event === 'affiliate_commission_reversed';
        $settings = AffiliateCommissionService::settings();
        $total = 0.0;
        $rows = $reasons = $all = $rates = [];
        foreach ($items as [$c, $taken, $reason]) {
            $signup = $c->source_type === AffiliateCommissionService::SOURCE_SIGNUP;
            $amount = (float) ($back ? -($taken ?: $c->commission_amount) : $c->commission_amount);
            $total += $amount;
            $order = $c->order_id ? Models\EcommerceOrder::find($c->order_id) : null;
            $base = self::money($c->order_amount) . ' USD';
            $rate = (float) $c->commission_percentage;
            $full = abs(abs($amount) - (float) $c->commission_amount) < 0.01;
            $capped = $rate > 0 && abs(round((float) $c->order_amount * $rate / 100, 2) - (float) $c->commission_amount) > 0.01;
            $rows[] = array_filter([
                'activity' => $signup ? 'Customer sign-up' : (['membership' => 'Membership purchase', 'gift_card' => 'Gift card purchase'][$c->source_type] ?? 'Order purchase'),
                'signup_date' => $signup ? self::day($c->created_at) : null,
                'order_number' => $order?->order_number,
                'order_date' => $order ? self::day($order->order_date ?: $order->created_at) : null,
                'purchase_date' => ! $signup && ! $order ? self::day($c->created_at) : null,
                'commission_id' => 'COM-' . $c->id,
                'activity_amount' => self::money($amount),
                'activity_basis' => ! $full ? 'of ' . self::money($c->commission_amount) . ' USD earned' : ($rate > 0 ? self::percent($rate) . ' of ' . $base . ($capped ? ' (limit applied)' : '') : 'Fixed reward'),
                'reversal_id' => $back ? 'REV-' . $c->id : null,
                'reversal_type' => $back ? ($full ? 'Full' : 'Partial') : null,
            ]);
            if ($c->source_type === 'order' && $rate > 0) {
                $rates[] = self::percent($rate);
            }
            if ($reason = self::reason($reason)) {
                $reasons[$signup ? 'signup_reason' : 'order_reason'][] = $reason;
                $all[] = $reason;
            }
        }
        $all = array_unique($all);
        $affiliate = Models\EcommerceAffiliate::where('user_id', $items[0][0]->referrer_id)->first();
        $name = ['affiliate_commission_approved' => 'approved', 'affiliate_commission_denied' => 'denied', 'affiliate_commission_reversed' => 'reversed'][$event];

        return [
            'currency' => 'USD',
            'commission_reference' => implode(', ', array_column($rows, 'commission_id')),
            'commission_amount' => self::money(abs($total)),
            'reversed_amount' => self::money(abs($total)),
            'order_number' => implode(', ', array_filter(array_column($rows, 'order_number'))) ?: null,
            'commission_total' => self::money($total),
            'commission_status' => Str::ucfirst($name),
            'decided_date' => self::day(),
            'approved_date' => $back ? self::day($items[0][0]->approved_at) : null,
            'activities_count' => (string) count($rows),
            'activities' => $rows,
            'available_balance' => $affiliate ? self::money(AffiliatePayoutService::availableBalance($affiliate)) : null,
            // One reason for all of them, or one for each kind of activity.
            'reason' => count($all) === 1 ? reset($all) : null,
            'signup_reason' => count($all) > 1 ? implode(' ', array_unique($reasons['signup_reason'] ?? [])) ?: null : null,
            'order_reason' => count($all) > 1 ? implode(' ', array_unique($reasons['order_reason'] ?? [])) ?: null : null,
            'wording' => count($rows) > 1 ? [] : [
                'Your commissions for the following qualifying referral activities have been approved.' => 'Your commission for the following qualifying referral activity has been approved.',
                'Your commissions for the following referral activities have been denied.' => 'Your commission for the following referral activity has been denied.',
                'Previously approved commissions for the following referral activities have been reversed.' => 'A previously approved commission for the following referral activity has been reversed.',
                'Approved referral activities' => 'Approved referral activity', 'Denied referral activities' => 'Denied referral activity', 'Reversed referral activities' => 'Reversed referral activity',
            ],
        ] + (count(array_unique($rates)) === 1 ? ['commission_rate' => $rates[0]] : []) + self::rates($settings);
    }

    public static function payout(string $event, Models\EcommerceAffiliatePayout $p): array
    {
        $method = CustomerEmailTriggers::payoutData($p)['payout_method'];
        $affiliate = $p->affiliate_id ? Models\EcommerceAffiliate::find($p->affiliate_id) : null;
        $saved = $affiliate && AffiliatePayoutService::normalizeMethod($affiliate->payout_method) === AffiliatePayoutService::normalizeMethod($p->method) ? $affiliate->payout_details : null;
        $own = $event === 'affiliate_payout_cancelled' || $event === 'affiliate_payout_denied';

        return [
            'currency' => 'USD',
            'net_amount' => self::money($p->amount),
            // Payouts are sent in full: the system takes no fee.
            'processing_fee' => self::money(0), 'fee_taken' => self::money(0),
            'payout_status' => ['affiliate_payout_requested' => 'Pending review', 'affiliate_payout_approved' => 'Approved', 'affiliate_payout_denied' => 'Denied', 'affiliate_payout_cancelled' => 'Cancelled', 'affiliate_payout_issued' => 'Issued', 'affiliate_payout_failed' => 'Failed'][$event] ?? Str::ucfirst((string) $p->status),
            'requested_date' => self::day($p->created_at),
            'decided_date' => self::day(match ($event) {
                'affiliate_payout_issued' => $p->paid_at,
                'affiliate_payout_approved' => $p->approved_at,
                default => $own ? $p->rejected_at : null,
            }),
            'transaction_id' => $p->reference_id,
            'processing_time' => $p->scheduled_for && self::daysTo($p->scheduled_for) > 5 ? 'By ' . self::day($p->scheduled_for) : '3–5 business days',
            'reason' => self::reason($p->reject_reason),
            'wording' => $method === 'Bank Transfer' ? [] : [
                'Funds may take additional time to appear in your bank account, depending on your bank.' => "Funds may take additional time to appear in your {$method} account.",
                'could not be transferred to your bank' => "could not be transferred to your {$method} account",
            ],
        ] + self::account($method, $p->method_detail ?: null, $saved);
    }

    /** Where the money goes. Account numbers are never written out: only the last four digits. */
    public static function account(string $method, ?string $detail, $saved = null): array
    {
        $saved = is_array($saved) ? $saved : (json_decode((string) $saved, true) ?: []);
        $detail = trim((string) ($detail ?: ($saved['detail'] ?? '')));
        if ($method === 'Bank Transfer') {
            $bank = trim((string) ($saved['bankName'] ?? ''));
            if (preg_match('/^(.*[A-Za-z].*?)\s+-\s+(.*)$/', $detail, $m)) {
                [$bank, $detail] = [trim($m[1]), $m[2]];
            }
            $digits = preg_replace('/\D/', '', $detail) ?: preg_replace('/\D/', '', (string) ($saved['bankDetail'] ?? ''));
            $last = strlen($digits) >= 6 ? substr($digits, -4) : null;

            return ['bank_name' => $bank !== '' && ! preg_match('/\d{5,}/', $bank) ? $bank : null, 'account_ending' => $last, 'account_number' => $last ? '•••• ' . $last : null];
        }
        $detail = $detail !== '' ? $detail : trim((string) ($saved[$method === 'PayPal' ? 'payPalEmail' : 'cashAppHandle'] ?? ''));
        if (str_contains($detail, '@')) {
            [$name, $host] = explode('@', $detail, 2) + [1 => ''];
            $detail = $name === '' ? $detail : mb_substr($name, 0, 2) . '•••' . ($host !== '' ? '@' . $host : '');
        } elseif ($detail !== '') {
            $detail = mb_substr($detail, 0, 3) . '•••';
        }

        return ['payout_account' => $detail ?: null, 'account_number' => $detail ?: null];
    }
}
