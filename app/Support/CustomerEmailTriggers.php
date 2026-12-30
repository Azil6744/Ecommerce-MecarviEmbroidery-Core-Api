<?php

namespace App\Support;

use App\Models;
use App\Models\User;
use App\Services\EmailNotificationService as Mailer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Sends the customer emails of the modules whose records can be changed from many places
 * (admin pages, customer panels, checkout, nightly jobs): the email follows the record itself,
 * so it goes out once wherever the change was made. Orders, returns, replacements, memberships,
 * wallet and loyalty send from their own services.
 */
final class CustomerEmailTriggers
{
    /** Demo data and automated tests change the same records without telling anybody. */
    public static bool $enabled = true;

    public static function register(): void
    {
        $argv = implode(' ', array_slice((array) ($_SERVER['argv'] ?? []), 1, 3));
        if (app()->runningUnitTests() || (app()->runningInConsole() && preg_match('/\bdb:seed\b|\bmigrate|--seed/', $argv))) {
            self::$enabled = false;
        }

        self::on(Models\SiteSetting::class, 'updated', 'settingsSaved');
        self::on(Models\EcommerceTicket::class, 'created', 'ticketCreated');
        self::on(Models\EcommerceTicket::class, 'updated', 'ticketUpdated');
        self::on(Models\EcommerceTicketReply::class, 'created', 'ticketReply');
        self::on(Models\EcommerceDisputeMessage::class, 'created', 'disputeMessage');
        self::on(Models\EcommerceVoucher::class, 'created', 'voucherCreated');
        self::on(Models\EcommerceVoucher::class, 'updated', 'voucherUpdated');
        self::on(Models\EcommerceVoucherLog::class, 'created', 'voucherLog');
        self::on(Models\EcommerceGiftCard::class, 'updated', 'giftCardUpdated');
        self::on(Models\EcommerceGiftCardTransaction::class, 'created', 'giftCardTransaction');
        self::on(Models\EcommerceGiftCardOrder::class, 'updated', 'giftCardOrderUpdated');
        self::on(Models\EcommerceAffiliate::class, 'created', 'affiliateCreated');
        self::on(Models\EcommerceAffiliate::class, 'updated', 'affiliateUpdated');
        self::on(Models\EcommerceAffiliate::class, 'deleted', 'affiliateDeleted');
        self::on(Models\EcommerceReferralCommission::class, 'created', 'commissionCreated');
        self::on(Models\EcommerceReferralCommission::class, 'updated', 'commissionUpdated');
        self::on(Models\EcommerceAffiliatePayout::class, 'created', 'payoutCreated');
        self::on(Models\EcommerceAffiliatePayout::class, 'updated', 'payoutUpdated');
        self::on(Models\ProductReport::class, 'updated', 'reportUpdated');
        self::on(Models\EcommerceProductQuestionReply::class, 'created', 'questionReply');
        self::on(Models\EcommerceProductQuestionReply::class, 'updated', 'questionReply');
        self::on(Models\EcommerceCustomerFile::class, 'created', 'fileCreated');
        self::on(Models\EcommerceCustomerFile::class, 'updated', 'fileUpdated');
        self::on(Models\SalesDocument::class, 'created', 'salesDocument');
        self::on(Models\SalesDocument::class, 'updated', 'salesDocument');
        self::on(Models\SalesDocument::class, 'deleted', 'salesDocumentDeleted');
        self::on(Models\Contract::class, 'updated', 'contractUpdated');
        self::on(Models\ContractAmendment::class, 'created', 'contractAmendment');
        self::on(Models\OrderIntake::class, 'created', 'intakeSaved');
        self::on(Models\OrderIntake::class, 'updated', 'intakeSaved');
        self::on(Models\EcommerceAddress::class, 'created', 'addressAdded');
        self::on(Models\EcommerceAddress::class, 'updated', 'addressUpdated');
        self::on(Models\EcommerceAddress::class, 'deleted', 'addressDeleted');
        self::on(Models\EcommercePaymentMethod::class, 'created', 'cardAdded');
        self::on(Models\EcommercePaymentMethod::class, 'updated', 'cardUpdated');
        self::on(Models\EcommercePaymentMethod::class, 'deleted', 'cardDeleted');
    }

    private static function on(string $model, string $event, string $method): void
    {
        $model::$event(function (Model $record) use ($method) {
            if (! self::$enabled) {
                return;
            }
            try {
                self::$method($record);
            } catch (\Throwable $e) {
                // An email problem never blocks the change itself.
                \Illuminate\Support\Facades\Log::error("Email trigger [{$method}] failed: " . $e->getMessage());
            }
        });
    }

    /* ------------------------------------------------------------------ helpers */

    public static function money($value, ?string $currency = null): string
    {
        $symbol = ['EUR' => '€', 'GBP' => '£'][strtoupper((string) $currency)] ?? '$';

        return ((float) $value < 0 ? '-' : '') . $symbol . number_format(abs((float) $value), 2);
    }

    public static function day($value): ?string
    {
        if (blank($value)) {
            return null;
        }
        try {
            return Carbon::parse($value)->format('M j, Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    public static function status($value): string
    {
        return strtolower(trim(str_replace(['-', '_'], ' ', (string) $value)));
    }

    public static function mask(?string $code): string
    {
        return filled($code) ? '•••• ' . substr($code, -4) : '';
    }

    /** Old records that are only now marked as expired are not announced. */
    private static function justExpired($date): bool
    {
        return blank($date) || Carbon::parse($date)->gt(now()->subDays(7));
    }

    private static function changedTo(Model $m, string $field = 'status'): ?string
    {
        if (! $m->wasChanged($field)) {
            return null;
        }
        $to = self::status($m->{$field});

        return $to === self::status($m->getOriginal($field)) ? null : $to;
    }

    private static function send(string $event, ?string $email, array|\Closure $data, ?Model $about = null, array $options = []): void
    {
        Mailer::queue($event, $data, $email, $options + ['about' => $about, 'to_admin' => true]);
    }

    private static function settingsSaved(Models\SiteSetting $s): void
    {
        \App\Services\ProgramChangeEmails::settingsSaved($s);
    }

    /* ------------------------------------------------------------------ support tickets */

    public static function ticketData(Models\EcommerceTicket $t): array
    {
        return [
            'customer_name' => $t->customer_name,
            'ticket_number' => $t->ticket_number,
            'ticket_subject' => $t->subject,
            'ticket_category' => ucwords(str_replace('_', ' ', (string) $t->category)),
            'ticket_url' => rtrim((string) (config('services.user_panel.url') ?: url('/')), '/') . '/support-tickets' . ($t->user_id ? '/' . $t->id : ''),
        ];
    }

    public static function ticketEmail(Models\EcommerceTicket $t): ?string
    {
        return $t->contact_email ?: (((array) $t->metadata)['customer_email'] ?? null) ?: ($t->source_page === 'admin_panel' ? null : ($t->user_id ? User::find($t->user_id)?->email : null));
    }

    private static function ticket(string $event, Models\EcommerceTicket $t, array $extra = [], array $options = []): void
    {
        self::send($event, self::ticketEmail($t), fn () => EmailModuleData::ticket($event, $t, $extra) + self::ticketData($t), $t, $options);
    }

    private static function ticketCreated(Models\EcommerceTicket $t): void
    {
        self::ticket('ticket_created', $t, [], ['once' => 'ticket-' . $t->id]);
    }

    private static function ticketUpdated(Models\EcommerceTicket $t): void
    {
        $from = self::status($t->getOriginal('status'));
        match (self::changedTo($t)) {
            // A staff reply also moves the ticket to "waiting": the reply email already says it.
            'waiting customer' => self::ticket('ticket_info_required', $t, [], ['unless_sent' => ['ticket_response']]),
            'resolved' => self::ticket('ticket_resolved', $t),
            'closed' => self::ticket('ticket_closed', $t, [], ['unless_sent' => ['ticket_resolved']]),
            'escalated' => self::ticket('ticket_escalated', $t),
            'open', 'in progress' => in_array($from, ['resolved', 'closed'], true) ? self::ticket('ticket_reopened', $t) : null,
            default => null,
        };
    }

    private static function ticketReply(Models\EcommerceTicketReply $r): void
    {
        if ($r->admin_reply && ($t = Models\EcommerceTicket::find($r->ecommerce_ticket_id))) {
            self::ticket('ticket_response', $t, ['response' => trim(strip_tags((string) $r->message)), 'reply_id' => $r->id], ['once' => 'reply-' . $r->id]);
        }
    }

    /* ------------------------------------------------------------------ disputes */

    private static function disputeMessage(Models\EcommerceDisputeMessage $m): void
    {
        if ($m->is_internal || in_array($m->sender_type, ['customer', 'user', 'system'], true)) {
            return;
        }
        $dispute = Models\EcommerceDispute::find($m->ecommerce_dispute_id);
        if ($dispute) {
            \Illuminate\Support\Facades\DB::afterCommit(fn () => app(\App\Services\DisputeCaseService::class)
                ->notify($dispute, 'dispute_response', null, ['response' => trim(strip_tags((string) $m->body)) ?: 'Our team sent you a file. Open the dispute to see it.'], ['once' => 'message-' . $m->id]));
        }
    }

    /* ------------------------------------------------------------------ vouchers */

    public static function voucherData(Models\EcommerceVoucher $v): array
    {
        $multi = $v->usage_type === 'multi';

        return [
            'customer_name' => $v->contact_person ?: $v->holder_name,
            'business_name' => $v->holder_type === 'business' ? $v->holder_name : null,
            'voucher_code' => $v->code,
            'voucher_amount' => self::money($v->amount, $v->currency),
            'remaining_balance' => self::money($v->balance, $v->currency),
            'usage_type' => $multi ? 'Multiple use' : 'Single use',
            'uses_left' => $multi && $v->max_uses ? (string) max(0, (int) $v->max_uses - (int) $v->use_count) : null,
            'expiry_date' => self::day($v->expires_at),
        ];
    }

    public static function voucherEmail(Models\EcommerceVoucher $v): ?string
    {
        return $v->holder_email ?: ($v->user_id ? User::find($v->user_id)?->email : null);
    }

    public static function voucher(string $event, Models\EcommerceVoucher $v, array $extra = [], array $options = []): void
    {
        self::send($event, self::voucherEmail($v), EmailModuleData::voucherEvent($event, $v, $extra) + self::voucherData($v), $v, $options);
    }

    private static function voucherCreated(Models\EcommerceVoucher $v): void
    {
        if ($v->refunded_from_voucher_id) {
            self::voucher('voucher_reissued', $v, ['previous_voucher' => Models\EcommerceVoucher::whereKey($v->refunded_from_voucher_id)->value('code')], ['once' => 'voucher-' . $v->id]);

            return;
        }
        // "Delivery Method" of the Issue Voucher form: print only means no email.
        $ways = is_array($v->delivery_methods) ? $v->delivery_methods : (json_decode((string) $v->delivery_methods, true) ?: []);
        if (! $ways || array_intersect($ways, ['email', 'account'])) {
            self::voucher('voucher_issued', $v, [], ['once' => 'voucher-' . $v->id]);
        }
    }

    private static function voucherUpdated(Models\EcommerceVoucher $v): void
    {
        $before = $v->getOriginal('expires_at');
        $extended = $v->wasChanged('expires_at') && $before && (! $v->expires_at || Carbon::parse($v->expires_at)->gt(Carbon::parse($before)));
        $from = self::status($v->getOriginal('status'));
        $to = self::changedTo($v);

        if (in_array($to, ['voided', 'cancelled'], true)) {
            self::voucher('voucher_voided', $v, ['reason' => $v->void_reason]);
        } elseif ($to === 'suspended') {
            self::voucher('voucher_suspended', $v, ['reason' => $v->void_reason]);
        } elseif ($to === 'expired') {
            if (! self::justExpired($v->expires_at)) {
                return;
            }
            self::voucher('voucher_expired', $v, ['expired_balance' => self::money($v->balance, $v->currency)]);
        } elseif ($extended && self::status($v->status) === 'active') {
            self::voucher('voucher_extended', $v, ['previous_expiry_date' => self::day($before)] + ($v->expires_at ? [] : ['expiry_date' => 'No expiration']));
        } elseif ($to === 'active' && in_array($from, ['suspended', 'voided', 'expired', 'cancelled'], true)) {
            self::voucher('voucher_reactivated', $v);
        }
    }

    private static function voucherLog(Models\EcommerceVoucherLog $log): void
    {
        $event = ['Redeemed' => 'voucher_redeemed', 'Redemption Reversed' => 'voucher_redemption_reversed'][$log->action] ?? null;
        $voucher = $event ? Models\EcommerceVoucher::find($log->voucher_id) : null;
        if ($voucher) {
            self::voucher($event, $voucher, [
                'redeemed_amount' => self::money($log->amount_used, $voucher->currency),
                'restored_amount' => self::money($log->amount_used, $voucher->currency),
                'order_number' => $log->order_number,
                'reason' => $event === 'voucher_redemption_reversed' ? $log->details : null,
            ], ['once' => 'log-' . $log->id]);
        }
    }

    /* ------------------------------------------------------------------ gift cards */

    public static function giftCardData(Models\EcommerceGiftCard $c): array
    {
        return [
            'customer_name' => $c->recipient_name,
            'gift_card_number' => self::mask($c->code),
            'recipient_name' => $c->recipient_name,
            'recipient_email' => $c->recipient_email,
            'sender_name' => $c->sender_name,
            'amount' => self::money($c->initial_balance, $c->currency),
            'remaining_balance' => self::money($c->current_balance, $c->currency),
            'expiry_date' => self::day($c->expires_at),
        ];
    }

    /** The person who can use the card now. */
    public static function giftCardHolder(Models\EcommerceGiftCard $c): ?string
    {
        return $c->owner_email ?: $c->recipient_email ?: ($c->user_id ? User::find($c->user_id)?->email : null);
    }

    public static function giftCard(string $event, Models\EcommerceGiftCard $c, array $extra = [], array $options = [], ?string $email = null): void
    {
        // The purchase is only shown to the buyer.
        $buyer = in_array($event, ['gift_card_delivered', 'gift_card_delivery_failed'], true);
        self::send($event, $email ?: self::giftCardHolder($c), EmailModuleData::giftEvent($event, $c, $extra) + EmailModuleData::giftCard($c, null, $buyer) + self::giftCardData($c), $c, $options);
    }

    private static function giftCardUpdated(Models\EcommerceGiftCard $c): void
    {
        $to = self::changedTo($c);
        $from = self::status($c->getOriginal('status'));
        $buyer = ['customer_name' => $c->buyer_name];
        $sentToOther = filled($c->buyer_email) && strcasecmp((string) $c->buyer_email, (string) $c->recipient_email) !== 0;

        if ($to === 'delivered' && $sentToOther) {
            self::giftCard('gift_card_delivered', $c, $buyer, ['once' => 'card-' . $c->id], $c->buyer_email);
        } elseif (filled($c->buyer_email) && ($to === 'issued — delivery failed' || ($to === 'active' && $from === 'scheduled'))) {
            self::giftCard('gift_card_delivery_failed', $c, $buyer, [], $c->buyer_email);
        } elseif (in_array($to, ['disabled', 'deactivated', 'suspended'], true)) {
            self::giftCard('gift_card_suspended', $c, ['reason' => $c->disabled_reason]);
        } elseif ($to !== null && in_array($from, ['disabled', 'deactivated', 'suspended'], true) && in_array($to, ['active', 'delivered', 'partially used'], true)) {
            self::giftCard('gift_card_reactivated', $c);
        } elseif (in_array($to, ['voided', 'cancelled'], true)) {
            self::giftCard('gift_card_voided', $c, ['reason' => $c->disabled_reason, 'cancelled_balance' => self::money($c->getOriginal('current_balance'), $c->currency)]);
        } elseif ($to === 'expired' && self::justExpired($c->expires_at)) {
            self::giftCard('gift_card_expired', $c, ['expired_balance' => self::money($c->getOriginal('current_balance'), $c->currency)]);
        }
    }

    private static function giftCardTransaction(Models\EcommerceGiftCardTransaction $tx): void
    {
        $card = Models\EcommerceGiftCard::find($tx->giftcard_id);
        if (! $card) {
            return;
        }
        $order = $tx->order_id ? Models\EcommerceOrder::whereKey($tx->order_id)->value('order_number') : null;
        $once = ['once' => 'tx-' . $tx->id];
        if ($tx->transaction_type === 'Redemption') {
            self::giftCard('gift_card_redeemed', $card, ['redeemed_amount' => self::money(abs((float) $tx->amount), $card->currency), 'order_number' => $order], $once);
        } elseif (! in_array($tx->transaction_type, ['Issue', 'Void', 'Expiration', 'Transfer'], true) && self::status($card->status) !== 'voided') {
            // Manual changes, and money put back after a refund or a reversed payment.
            self::giftCard('gift_card_balance_adjusted', $card, [
                'adjustment_amount' => ((float) $tx->amount > 0 ? '+' : '') . self::money($tx->amount, $card->currency),
                'adjustment_id' => sprintf('ADJ-%s-%05d', now()->format('Y'), $tx->id),
                // The card is changed before its transaction is written.
                'previous_balance' => self::money((float) $card->current_balance - (float) $tx->amount, $card->currency),
                'reason' => $tx->notes,
            ], $once);
        }
    }

    private static function giftCardOrderUpdated(Models\EcommerceGiftCardOrder $o): void
    {
        if (self::changedTo($o, 'payment_status') === 'paid') {
            $card = fn () => Models\EcommerceGiftCard::where('order_id', $o->id)->first();
            self::send('gift_card_purchased', $o->buyer_email, fn () => ['customer_name' => $o->buyer_name, 'business_name' => $o->buyer_business_name] + EmailModuleData::giftPurchase($card(), $o->fresh() ?? $o), $o, ['once' => 'order-' . $o->id]);
        }
        if (self::changedTo($o, 'payment_status') === 'refunded') {
            self::send('gift_card_refunded', $o->buyer_email, [
                'customer_name' => $o->buyer_name,
                'business_name' => $o->buyer_business_name,
                'order_number' => $o->order_number,
            ] + EmailModuleData::giftRefund($o), Models\EcommerceGiftCard::where('order_id', $o->id)->first(), ['once' => 'order-' . $o->id]);
        }
    }

    /* ------------------------------------------------------------------ affiliates */

    private static function affiliate(string $event, ?int $userId, array $data = [], ?Model $about = null, array $options = []): void
    {
        if ($userId && ($user = User::find($userId))) {
            self::send($event, $user->email, $data + ['customer_name' => $user->name], $about, $options);
        }
    }

    private static function affiliateData(Models\EcommerceAffiliate $a): array
    {
        return EmailModuleData::affiliate($a);
    }

    private static function affiliateCreated(Models\EcommerceAffiliate $a): void
    {
        if (self::status($a->status) === 'active') {
            self::affiliate('affiliate_enrolled', $a->user_id, self::affiliateData($a), $a, ['once' => 'affiliate-' . $a->id]);
        }
    }

    private static function affiliateUpdated(Models\EcommerceAffiliate $a): void
    {
        $from = self::status($a->getOriginal('status'));
        match (self::changedTo($a)) {
            'active' => $from === 'pending'
                ? self::affiliate('affiliate_enrolled', $a->user_id, self::affiliateData($a), $a, ['once' => 'affiliate-' . $a->id])
                : self::affiliate('affiliate_reactivated', $a->user_id, self::affiliateData($a), $a),
            'inactive', 'suspended' => $from === 'pending' ? null : self::affiliate('affiliate_suspended', $a->user_id, self::affiliateData($a), $a),
            'banned', 'terminated' => self::affiliate('affiliate_terminated', $a->user_id, self::affiliateData($a), $a),
            default => null,
        };
    }

    private static function affiliateDeleted(Models\EcommerceAffiliate $a): void
    {
        if (! in_array(self::status($a->status), ['banned', 'terminated', 'pending'], true)) {
            self::affiliate('affiliate_terminated', $a->user_id, ['account_status' => 'Terminated'] + self::affiliateData($a), $a);
        }
    }

    /** A sign-up reward is approved the moment it is earned; rewards found again later for old sign-ups are not announced. */
    private static function commissionCreated(Models\EcommerceReferralCommission $c): void
    {
        if (self::status($c->status) === 'completed' && $c->created_at && $c->created_at->gt(now()->subDays(2))) {
            self::commission('affiliate_commission_approved', $c);
        }
    }

    private static function commissionUpdated(Models\EcommerceReferralCommission $c): void
    {
        $from = self::status($c->getOriginal('status'));
        $to = self::changedTo($c);
        $back = round((float) $c->refunded_amount - (float) $c->getOriginal('refunded_amount'), 2);

        if ($from === 'pending' && in_array($to, ['approved', 'completed'], true)) {
            self::commission('affiliate_commission_approved', $c);
        } elseif (in_array($to, ['declined', 'denied'], true) || ($from === 'pending' && $to === 'void')) {
            // A pending commission that is dropped was never approved, so there is nothing to take back.
            self::commission('affiliate_commission_denied', $c, null, $c->decline_reason);
        } elseif ($back > 0 || in_array($to, ['reversed', 'partially reversed', 'void'], true)) {
            self::commission('affiliate_commission_reversed', $c, $back > 0 ? $back : null, self::$commissionReason ?: $c->decline_reason);
        }
    }

    /** @var array<string, array<int, array>> decided in this request: event and affiliate => commissions */
    private static array $commissions = [];

    /** Commissions of one affiliate that are decided together go out in one email. */
    private static function commission(string $event, Models\EcommerceReferralCommission $c, ?float $taken = null, ?string $reason = null): void
    {
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($event, $c, $taken, $reason) {
            $key = $event . '|' . $c->referrer_id;
            $first = empty(self::$commissions[$key]);
            self::$commissions[$key][] = [$c, $taken, $reason];
            $send = function () use ($key, $event) {
                $items = self::$commissions[$key] ?? [];
                unset(self::$commissions[$key]);
                try {
                    $user = $items ? User::find($items[0][0]->referrer_id) : null;
                    if ($user) {
                        $once = 'commission-' . implode('-', array_map(fn ($i) => $i[0]->id . ($i[1] ? '/' . $i[0]->refunded_amount : ''), $items));
                        Mailer::queue($event, EmailModuleData::commissions($event, $items) + ['customer_name' => $user->name], $user->email, ['about' => $items[0][0], 'to_admin' => true, 'once' => $once]);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Email trigger [{$event}] failed: " . $e->getMessage());
                }
            };
            if (app()->runningInConsole()) {
                $send();
            } elseif ($first) {
                app()->terminating($send);
            }
        });
    }

    /** Reason typed by the admin while a commission is being reversed (it is not kept on the commission). */
    public static ?string $commissionReason = null;

    public static function payoutData(Models\EcommerceAffiliatePayout $p): array
    {
        $method = strtolower((string) $p->method);

        return [
            'payout_id' => $p->payout_number,
            'amount' => self::money($p->amount),
            'payout_method' => match (true) {
                str_contains($method, 'paypal') => 'PayPal',
                str_contains($method, 'cash') => 'Cash App',
                str_contains($method, 'bank') => 'Bank Transfer',
                default => ucwords(str_replace('_', ' ', $method)),
            },
            'scheduled_date' => self::day($p->scheduled_for),
            'reference_number' => $p->reference_id,
            'reason' => $p->reject_reason,
        ];
    }

    private static function payoutCreated(Models\EcommerceAffiliatePayout $p): void
    {
        $event = match (true) {
            $p->status === 'paid' => 'affiliate_payout_issued',
            $p->source === 'admin' => null, // the team pays it out next; the affiliate is told when it is sent
            $p->status === 'approved' => 'affiliate_payout_approved',
            default => 'affiliate_payout_requested',
        };
        if ($event) {
            self::affiliate($event, $p->user_id, EmailModuleData::payout($event, $p) + self::payoutData($p), $p, ['once' => 'payout-' . $p->id]);
        }
    }

    private static function payoutUpdated(Models\EcommerceAffiliatePayout $p): void
    {
        $event = match (self::changedTo($p)) {
            'approved' => 'affiliate_payout_approved',
            'paid' => 'affiliate_payout_issued',
            'rejected' => self::status($p->getOriginal('status')) === 'approved' ? 'affiliate_payout_cancelled' : 'affiliate_payout_denied',
            'cancelled' => 'affiliate_payout_cancelled',
            'failed' => 'affiliate_payout_failed',
            default => null,
        };
        if ($event) {
            self::affiliate($event, $p->user_id, EmailModuleData::payout($event, $p) + self::payoutData($p), $p, ['once' => 'payout-' . $p->id]);
        }
    }

    /* ------------------------------------------------------------------ product reports and questions */

    private static function reportUpdated(Models\ProductReport $r): void
    {
        $feedback = is_array($r->admin_feedback) ? $r->admin_feedback : (json_decode((string) $r->admin_feedback, true) ?: []);
        $data = [
            'customer_name' => $r->customer_name,
            'report_number' => $r->report_code,
            'product_name' => $r->product_name,
            'order_number' => $r->order_number,
            'report_category' => $r->category ?: $r->issue_type ?: $r->issue,
            'resolution' => $feedback['resolution'] ?? null,
        ];
        $email = $r->customer_email ?: ($r->user_id ? User::find($r->user_id)?->email : null);
        $history = is_array($r->status_history) ? $r->status_history : [];
        $lastNote = trim((string) (explode(': ', (string) (end($history)['description'] ?? ''), 2)[1] ?? ''));

        $event = match (self::changedTo($r)) {
            'resolved' => 'product_report_resolved',
            'dismissed', 'declined', 'denied' => 'product_report_denied',
            'closed' => 'product_report_closed',
            default => null,
        };
        if ($event) {
            self::send($event, $email, $data + ['reason' => $lastNote ?: ($feedback['message'] ?? null)], $r);

            return;
        }
        $replies = (array) ($feedback['history'] ?? []);
        $reply = end($replies) ?: $feedback;
        $before = $r->getOriginal('admin_feedback');
        $before = is_array($before) ? $before : (json_decode((string) $before, true) ?: []);
        if (filled($reply['message'] ?? null) && count($feedback['history'] ?? []) > count($before['history'] ?? [])) {
            self::send('product_report_response', $email, $data + ['response' => trim(strip_tags($reply['message']))], $r, ['once' => "report-{$r->id}-" . ($reply['id'] ?? md5($reply['message']))]);
        }
    }

    private static function questionReply(Models\EcommerceProductQuestionReply $reply): void
    {
        $approved = Models\EcommerceProductQuestion::MODERATION_APPROVED;
        // Answers from other customers are shown (and emailed) once they are approved.
        if ($reply->moderation_status !== $approved || (! $reply->wasRecentlyCreated && ! $reply->wasChanged('moderation_status'))) {
            return;
        }
        $question = Models\EcommerceProductQuestion::with('product')->find($reply->product_question_id);
        $email = $question?->customer_email ?: ($question?->user_id ? User::find($question->user_id)?->email : null);
        if (! $question || ! $email) {
            return;
        }
        $staff = in_array(strtolower((string) $reply->role), ['admin', 'staff'], true);
        if (! $staff && ($reply->user_id && ($reply->user_id === $question->user_id || strcasecmp((string) User::find($reply->user_id)?->email, $email) === 0))) {
            return; // never about the customer's own answer
        }
        $product = $question->product;
        $brand = collect((array) $product?->attributes)->first(fn ($v, $k) => filled($v) && in_array(strtolower((string) (is_array($v) ? ($v['name'] ?? '') : $k)), ['brand', 'brand_name'], true));
        $brand = is_array($brand) ? ($brand['value'] ?? $brand['options'][0] ?? null) : $brand;
        // Every answer since the last email about this question.
        $last = Models\EmailNotificationLog::where('event_key', 'customer_product_question')->where('related_type', 'EcommerceProductQuestion')
            ->where('related_id', $question->id)->where('status', 'sent')->latest('id')->value('created_at');
        $answers = Models\EcommerceProductQuestionReply::where('product_question_id', $question->id)->where('moderation_status', $approved)
            ->where(fn ($q) => $q->where('id', $reply->id)->when($last, fn ($q) => $q->orWhere('updated_at', '>', $last), fn ($q) => $q->orWhereNotNull('id')))
            ->when($question->user_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $question->user_id)->orWhere('id', $reply->id)))
            ->orderBy('id')->limit(10)->get()
            ->map(fn ($r) => self::answer($r))->all();
        self::send('customer_product_question', $email, [
            'customer_name' => $question->customer_name,
            'product_name' => $product?->name ?: 'a product',
            'product_image' => $product?->image_url,
            'product_brand' => is_string($brand) ? $brand : null,
            'question' => $question->question,
            'question_date' => self::day($question->created_at),
            'responses' => $answers,
        ] + self::answer($reply) + (count($answers) > 1 ? [] : ['wording' => [
            'New responses to your question' => 'New response to your question',
            'New responses have been posted to your product question.' => 'A new response has been posted to your product question.',
        ]]), $question, ['once' => 'reply-' . $reply->id]);
    }

    private static function answer(Models\EcommerceProductQuestionReply $r): array
    {
        $staff = in_array(strtolower((string) $r->role), ['admin', 'staff'], true);
        // Other customers are shown with their first name and one letter: "Jordan L."
        $name = preg_split('/\s+/', trim((string) $r->name)) ?: [''];

        return [
            'responder_name' => $staff ? 'Mecarvi Embroidery' : (trim($name[0] . (count($name) > 1 ? ' ' . mb_strtoupper(mb_substr(end($name), 0, 1)) . '.' : '')) ?: 'Customer'),
            'responder_role' => $staff ? 'Staff' : 'Customer',
            'answer_date' => self::day($r->created_at),
            'answer' => trim(html_entity_decode(strip_tags((string) $r->content))),
        ];
    }

    /* ------------------------------------------------------------------ downloads */

    public static function fileExpiry(Models\EcommerceCustomerFile $f): ?Carbon
    {
        $days = (int) (\App\Services\DownloadSettingsService::get()['download_expiry'] ?? 0);

        return $f->expires_at ? Carbon::parse($f->expires_at) : ($days > 0 && $f->created_at ? $f->created_at->copy()->addDays($days) : null);
    }

    public static function file(string $event, Models\EcommerceCustomerFile $f, array $options = []): void
    {
        $user = User::find($f->user_id);
        if (! $user) {
            return;
        }
        preg_match('/\b(ORD-[\w-]+)\b/i', $f->description . ' ' . $f->notes . ' ' . $f->file_name, $order);
        self::send($event, $user->email, [
            'customer_name' => $user->name,
            'file_name' => $f->file_name,
            'order_number' => $order[1] ?? null,
            'expiry_date' => self::day(self::fileExpiry($f)),
        ], $f, $options);
    }

    private static function fileCreated(Models\EcommerceCustomerFile $f): void
    {
        if (! in_array(self::status($f->status), ['inactive', 'deactivated'], true) && (\App\Services\DownloadSettingsService::get()['notify_new_files'] ?? true)) {
            self::file('download_ready', $f, ['once' => 'file-' . $f->id]);
        }
    }

    private static function fileUpdated(Models\EcommerceCustomerFile $f): void
    {
        if ($f->wasChanged('file_path') && ! in_array(self::status($f->status), ['inactive', 'deactivated'], true)) {
            self::file('download_updated', $f, ['once' => 'file-' . $f->id . '-' . md5((string) $f->file_path)]);
        }
    }

    /* ------------------------------------------------------------------ invoices, estimates, credit memos */

    public static function documentData(Models\SalesDocument $d): array
    {
        $details = (array) $d->details;
        $used = round(array_sum(array_column((array) ($details['usage'] ?? []), 'amount')), 2);
        $paid = $d->status === 'paid' || $d->status === 'cancelled';
        $totals = (array) $d->totals;
        $more = fn (string $key) => abs((float) ($totals[$key] ?? 0)) > 0 ? self::money($totals[$key], $d->currency) : null;
        $email = ($d->customer['email'] ?? null) ?: null;
        $url = DocumentLinks::sales($d);
        // "50% Deposit": the payment terms say how much is due before the work starts.
        $deposit = preg_match('/(\d+(?:\.\d+)?)\s*%\s*(?:upfront|up front|advance|deposit|down)/i', (string) ($details['payment_terms'] ?? ''), $m) && $m[1] < 100
            ? round((float) $d->total * $m[1] / 100, 2) : null;

        return [
            'customer_name' => $d->customer['customer_name'] ?? null,
            'business_name' => ($d->customer['business_name'] ?? null) ?: null,
            'document_number' => $d->number,
            'amount' => self::money($d->total, $d->currency),
            'issue_date' => self::day($details['estimate_date'] ?? $details['credit_date'] ?? $d->created_at),
            'invoice_date' => self::day($details['invoice_date'] ?? $d->created_at),
            'due_date' => self::day($details['valid_until'] ?? $details['payment_due_date'] ?? null),
            'expiry_date' => self::day($d->type === 'estimate' ? ($details['payment_due_date'] ?? $details['valid_until'] ?? null) : ($details['expiration_date'] ?? null)),
            'outstanding_balance' => self::money($paid ? 0 : $d->total, $d->currency),
            'remaining_balance' => self::money(max(0, (float) $d->total - $used), $d->currency),
            'invoice_number' => $details['invoice_number'] ?? null,
            'reason' => $d->type === 'credit_memo' ? ($details['reason'] ?? null) : null,
            'document_url' => $url,
            'pdf_url' => $url . '?download=1',
            'pay_url' => $url, // there is no online payment of invoices yet: the button opens the invoice
            'currency' => strtoupper((string) ($d->currency ?: 'USD')),
            'account_number' => ($d->customer['account_number'] ?? null) ?: CentralAccountNumber::forEmail($email),
            'bill_to' => ($d->customer['business_name'] ?? null) ?: ($d->customer['customer_name'] ?? null),
            'description' => self::about($d),
            'subtotal' => self::money($totals['subtotal'] ?? $totals['item_subtotal'] ?? $d->total, $d->currency),
            'discount' => $more('discount') ? '−' . ltrim($more('discount'), '-') : null,
            'shipping' => $more('shipping'),
            'other_charges' => $more('extra_charges'),
            'tax' => self::money($totals['tax'] ?? 0, $d->currency),
            'invoice_total' => self::money($d->total, $d->currency),
            'amount_due' => self::money($paid ? 0 : $d->total, $d->currency),
            'payments_received' => self::money($d->status === 'paid' ? $d->total : 0, $d->currency),
            'payment_terms' => $details['payment_terms'] ?? null,
            'deposit_amount' => $deposit ? self::money($deposit, $d->currency) : null,
            'remaining_after_deposit' => $deposit ? self::money((float) $d->total - $deposit, $d->currency) : null,
            'customer_notes' => self::short(strip_tags((string) $d->message)),
            'revised_date' => self::day(now()),
        ];
    }

    private static function short(?string $text, int $length = 220): ?string
    {
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode((string) $text)));

        return $text === '' ? null : \Illuminate\Support\Str::limit($text, $length, '…');
    }

    /** What the document is for: its own description, or else the names of its items. */
    private static function about(Models\SalesDocument $d): ?string
    {
        $details = (array) $d->details;
        $items = collect((array) $d->items)->pluck('name')->filter()->unique();

        return self::short(strip_tags((string) (($details['description'] ?? null) ?: ($details['scope_of_work'] ?? ''))))
            ?: self::short($items->take(3)->implode(', ') . ($items->count() > 3 ? ' and ' . ($items->count() - 3) . ' more' : ''));
    }

    /** "Label: before → after" for everything the customer can see that is different in the new version. */
    private static function documentChanges(Models\SalesDocument $d): string
    {
        $was = fn (string $key) => is_array($v = $d->getOriginal($key)) ? $v : (json_decode((string) $v, true) ?: []);
        [$oldTotals, $oldDetails, $totals, $details] = [$was('totals'), $was('details'), (array) $d->totals, (array) $d->details];
        $money = fn ($v) => self::money($v, $d->currency);
        $lines = [];
        $compare = function (string $label, $old, $new) use (&$lines) {
            if ((string) $old !== (string) $new) {
                $lines[] = "{$label}: " . (filled($old) ? $old : 'None') . ' → ' . (filled($new) ? $new : 'None');
            }
        };
        $quantities = fn (array $items) => collect($items)->groupBy(fn ($i) => trim(str_replace([':', '|', '→'], ' ', (string) ($i['name'] ?? 'Item'))))->map(fn ($g) => (float) $g->sum(fn ($i) => (float) ($i['qty'] ?? 1)));
        [$before, $after] = [$quantities($was('items')), $quantities((array) $d->items)];
        foreach ($before->keys()->merge($after->keys())->unique() as $name) {
            $compare(self::short($name, 40) . ' quantity', $before[$name] ?? 0, $after[$name] ?? 0);
        }
        foreach (['subtotal' => 'Subtotal', 'discount' => 'Discount', 'shipping' => 'Shipping', 'extra_charges' => 'Other charges', 'tax' => 'Tax'] as $key => $label) {
            $compare($label, $money($oldTotals[$key] ?? 0), $money($totals[$key] ?? 0));
        }
        $compare(ucfirst($d->type) . ' total', $money($d->getOriginal('total')), $money($d->total));
        $dates = $d->type === 'invoice' ? ['valid_until', 'payment_due_date'] : ['payment_due_date', 'valid_until'];
        $end = fn (array $x) => self::day($x[$dates[0]] ?? $x[$dates[1]] ?? null);
        $compare($d->type === 'invoice' ? 'Due date' : 'Valid until', $end($oldDetails), $end($details));
        $compare('Payment terms', $oldDetails['payment_terms'] ?? null, $details['payment_terms'] ?? null);

        return implode("\n", $lines);
    }

    public static function document(string $event, Models\SalesDocument $d, array $extra = [], array $options = []): void
    {
        $email = ($d->customer['email'] ?? null) ?: ($d->user_id ? User::find($d->user_id)?->email : null);
        // The PDF is attached, so the customer keeps a copy.
        self::send($event, $email, $extra + self::documentData($d), $d, $options + ['pdf' => ['sales', $d->id]]);
    }

    /** Every change of a document adds a line to its activity log; that line says what happened. */
    private static function salesDocument(Models\SalesDocument $d): void
    {
        $activity = array_values((array) (((array) $d->details)['activity'] ?? []));
        $before = $d->getOriginal('details');
        $before = is_array($before) ? $before : (json_decode((string) $before, true) ?: []);
        if (! $activity || (! $d->wasRecentlyCreated && count($activity) <= count($before['activity'] ?? []))) {
            return;
        }
        $action = (string) (end($activity)['action'] ?? '');
        $note = end($activity)['note'] ?? null;
        $kind = $d->type;
        $key = ['once' => "{$kind}-{$d->id}-" . count($activity)];
        $details = (array) $d->details;

        if ($action === 'created') {
            // An invoice made from an estimate is finished (and sent) with its first save.
            if (empty($details['source_estimate_number'])) {
                self::document($kind . '_issued', $d, [], $key);
            }
        } elseif ($action === 'edited' && $kind !== 'credit_memo') {
            $issued = Models\EmailNotificationLog::where('event_key', $kind . '_issued')->where('related_type', 'SalesDocument')->where('related_id', $d->id)->exists();
            $converted = ! empty($details['source_estimate_number']) && ! $issued;
            self::document($converted ? $kind . '_issued' : $kind . '_revised', $d, $converted ? [] : ['updated_fields' => self::documentChanges($d)], $key);
        } elseif ($kind === 'invoice') {
            $from = $d->getOriginal('status');
            // Marking an invoice unpaid removes its payment, so the reversed one is read from before the change.
            $payment = (array) ($details['payment'] ?? $before['payment'] ?? []);
            match ($action) {
                'status_paid' => self::document('invoice_payment_received', $d, [
                    'payment_amount' => self::money($d->total, $d->currency),
                    'payment_date' => self::day($payment['paid_date'] ?? now()),
                    'payment_method' => $payment['method'] ?? null,
                    'transaction_id' => $payment['reference'] ?? null,
                    'payment_status' => 'Paid in full',
                ], $key),
                'status_unpaid' => $from === 'paid' ? self::document('invoice_payment_reversed', $d, [
                    'payment_amount' => self::money($d->total, $d->currency),
                    'reason' => $note,
                    'payment_method' => $payment['method'] ?? null,
                    'original_payment_date' => self::day($payment['paid_date'] ?? null),
                    'original_payment_amount' => self::money($d->total, $d->currency),
                    'original_transaction_id' => $payment['reference'] ?? null,
                    'reversed_on' => EmailDesignData::moment(),
                ], $key) : null,
                'status_cancelled' => self::document('invoice_cancelled', $d, [
                    'reason' => $details['cancelled']['reason'] ?? null,
                    'void_reason' => $details['cancelled']['reason'] ?? null,
                    'voided_date' => self::day(now()),
                ], $key),
                default => null,
            };
        } elseif ($kind === 'credit_memo') {
            $usage = (array) ($details['usage'] ?? []);
            $applied = end($usage);
            if ($applied && in_array($action, ['credit_applied', 'status_partially_used', 'status_fully_redeemed'], true)) {
                self::document('credit_memo_applied', $d, ['applied_amount' => self::money($applied['amount'] ?? 0, $d->currency), 'date' => self::day($applied['date'] ?? now()),
                    'applied_date' => self::day($applied['date'] ?? now()),
                    'applied_invoice' => ($applied['reference'] ?? null) ?: ($details['invoice_number'] ?? null),
                ], $key);
            }
        }
    }

    private static function salesDocumentDeleted(Models\SalesDocument $d): void
    {
        // Deleting a document the customer already received cancels it. A paid or cancelled one is only tidied away.
        $told = Models\EmailNotificationLog::where('related_type', 'SalesDocument')->where('related_id', $d->id)->where('status', 'sent')->exists();
        if ($told && ! in_array($d->status, ['paid', 'cancelled'], true)) {
            self::send($d->type . '_cancelled', ($d->customer['email'] ?? null), ['document_url' => null, 'pdf_url' => null, 'pay_url' => null, 'voided_date' => self::day(now())] + self::documentData($d), null, ['once' => "{$d->type}-{$d->id}-deleted"]);
        }
    }

    /* ------------------------------------------------------------------ contracts */

    public static function contract(string $event, Models\Contract $c, array|\Closure $extra = [], array $options = []): void
    {
        self::send($event, $c->client['email'] ?? null, fn () => EmailModuleData::contract($event, $c, value($extra)) + [
            'customer_name' => $c->client['contact'] ?? null,
            'business_name' => $c->client['company'] ?? null,
            'contract_number' => $c->number,
            'contract_name' => $c->title ?: $c->contract_type,
            'start_date' => self::day($c->start_date),
            'end_date' => self::day($c->end_date),
            'document_url' => DocumentLinks::contract($c),
        ], $c, $options + ['pdf' => ['contract', $c->id]]);
    }

    private static function contractUpdated(Models\Contract $c): void
    {
        $from = self::status($c->getOriginal('status'));
        $signed = filled($c->signatures['client']['signature'] ?? null) && filled($c->signatures['provider']['signature'] ?? null);
        match (self::changedTo($c)) {
            'active' => $signed && $from === 'pending' ? self::contract('contract_signed', $c) : null,
            'expired' => self::contract('contract_expired', $c),
            'cancelled' => self::contract($from === 'active' ? 'contract_terminated' : 'contract_cancelled', $c, ['reason' => EmailModuleData::reason(self::$contractReason)]),
            default => null,
        };
    }

    /** The note typed by the admin with a new status (it is only written in the history afterwards). */
    public static ?string $contractReason = null;

    private static function contractAmendment(Models\ContractAmendment $a): void
    {
        $contract = Models\Contract::find($a->contract_id);
        if ($contract) {
            self::contract('contract_modification_requested', $contract, fn () => ['changes' => trim($a->title . '. ' . $a->description)] + EmailModuleData::amendment($a->fresh() ?? $a, $contract), ['once' => 'amendment-' . $a->id]);
        }
    }

    /* ------------------------------------------------------------------ reviews */

    /** Called by the review itself, after its points and coupon were given. */
    public static function reviewApproved(Models\EcommerceReview $r): void
    {
        $email = $r->customer_email ?: ($r->user_id ? User::find($r->user_id)?->email : null);
        if (self::$enabled && $email) {
            self::send('review_submitted', $email, fn () => EmailReviewData::values($r), $r, ['once' => 'review-' . $r->id]);
        }
    }

    /* ------------------------------------------------------------------ order intake */

    private static function intakeSaved(Models\OrderIntake $i): void
    {
        foreach (['drop_off' => ['receivedQty', 'items_received', 'received_by'], 'pick_up' => ['pickedUpQty', 'items_picked_up', 'handed_over_by']] as $part => [$quantity, $total, $staff]) {
            $info = (array) $i->{$part};
            $old = $i->wasRecentlyCreated ? [] : $i->getOriginal($part);
            $old = is_array($old) ? $old : (json_decode((string) $old, true) ?: []);
            // The customer's signature confirms the hand-over: that is the moment of the receipt.
            if (blank($info['customerSignature'] ?? null) || filled($old['customerSignature'] ?? null)) {
                continue;
            }
            $items = collect((array) $i->items)->filter(fn ($it) => (int) ($it[$quantity] ?? 0) > 0);
            self::send('intake_' . $part, $i->customer['email'] ?? null, [
                'customer_name' => $i->customer['name'] ?? null,
                'business_name' => ($i->customer['businessName'] ?? null) ?: null,
                'order_number' => $i->order_number,
                'order_type' => $i->order_type,
                'date' => trim((self::day($info['date'] ?? null) ?: now()->format('M j, Y')) . ' ' . ($info['time'] ?? '')),
                $staff => $info['byStaff'] ?? null,
                $total => (string) (($info['totalItems'] ?? null) ?: $items->sum(fn ($it) => (int) $it[$quantity])),
                'item_list' => $items->map(fn ($it) => (int) $it[$quantity] . ' × ' . ($it['title'] ?? $it['name'] ?? $it['description'] ?? $it['itemName'] ?? $it['type'] ?? 'item'))->implode(', '),
                'planned_pickup_date' => $i->pick_up_date === '—' ? null : $i->pick_up_date,
            ] + EmailIntakeData::values($i, $part), $i, ['once' => "intake-{$i->id}"]);
        }
    }

    /* ------------------------------------------------------------------ addresses and payment methods */

    private static function address(Models\EcommerceAddress $a, string $action): void
    {
        if ($user = User::find($a->user_id)) {
            [$new, $old] = [EmailDesignData::address($a->getAttributes()), EmailDesignData::address($a->getRawOriginal())];
            if ($action === 'updated' && $new === $old) {
                return; // only the name or phone number of the address changed
            }
            self::send('account_address_' . $action, $user->email, [
                'customer_name' => $user->name,
                'address' => $new,
                'old_address' => $action === 'updated' ? $old : null,
            ] + self::visitor($user), $a);
        }
    }

    /** Device and address of the visitor, only when the account owner made the change (never the admin's). */
    private static function visitor(User $user): array
    {
        $by = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->user();

        return $by && (int) $by->id === (int) $user->id ? \App\Services\AccountEmails::context(request()->ip(), request()->userAgent()) : [];
    }

    private static function addressAdded(Models\EcommerceAddress $a): void
    {
        self::address($a, 'added');
    }

    private static function addressUpdated(Models\EcommerceAddress $a): void
    {
        if (array_diff(array_keys($a->getChanges()), ['is_default', 'updated_at'])) {
            self::address($a, 'updated');
        }
    }

    private static function addressDeleted(Models\EcommerceAddress $a): void
    {
        self::address($a, 'deleted');
    }

    private static function card(string $event, Models\EcommercePaymentMethod $p): void
    {
        if ($user = User::find($p->user_id)) {
            self::send($event, $user->email, [
                'customer_name' => $user->name,
                'payment_method' => self::cardName($p->brand, $p->last4),
                'card_brand' => $p->brand,
                'card_last4' => $p->last4 ? substr((string) $p->last4, -4) : null,
                'card_expiry' => self::cardExpiry($p->exp_month, $p->exp_year),
                'updated_fields' => $event === 'account_payment_method_updated' ? self::cardChanges($p) : null,
            ] + self::visitor($user), $p);
        }
    }

    private static function cardExpiry($month, $year): ?string
    {
        return $month && $year ? sprintf('%02d/%d', $month, $year < 100 ? 2000 + $year : $year) : null;
    }

    private static function cardChanges(Models\EcommercePaymentMethod $p): string
    {
        $zip = function ($id) {
            $a = $id ? Models\EcommerceAddress::find($id) : null;
            $code = trim((string) ($a?->postal_code ?: $a?->zip_code));

            return $code === '' ? null : mb_substr($code, 0, 3) . '••';
        };
        $rows = [
            'Card' => [self::cardName($p->getOriginal('brand'), $p->getOriginal('last4')), self::cardName($p->brand, $p->last4)],
            'Expiration date' => [self::cardExpiry($p->getOriginal('exp_month'), $p->getOriginal('exp_year')), self::cardExpiry($p->exp_month, $p->exp_year)],
            'Name on card' => [$p->getOriginal('cardholder_name'), $p->cardholder_name],
            'Billing ZIP code' => $p->wasChanged('billing_address_id') ? [$zip($p->getOriginal('billing_address_id')), $zip($p->billing_address_id)] : [null, null],
        ];

        return implode("\n", array_map(fn ($label, $v) => "{$label}: " . ($v[0] ?: 'None') . ' → ' . ($v[1] ?: 'None'), array_keys($c = array_filter($rows, fn ($v) => (string) $v[0] !== (string) $v[1])), $c));
    }

    public static function cardName(?string $brand, ?string $last4): string
    {
        return trim(ucfirst((string) ($brand ?: 'Card')) . ' ' . ($last4 ? 'ending in ' . substr($last4, -4) : ''));
    }

    private static function cardAdded(Models\EcommercePaymentMethod $p): void
    {
        self::card('account_payment_method_added', $p);
    }

    private static function cardUpdated(Models\EcommercePaymentMethod $p): void
    {
        if (array_intersect(array_keys($p->getChanges()), ['brand', 'last4', 'exp_month', 'exp_year', 'cardholder_name', 'billing_address_id'])) {
            self::card('account_payment_method_updated', $p);
        }
    }

    private static function cardDeleted(Models\EcommercePaymentMethod $p): void
    {
        self::card('account_payment_method_deleted', $p);
    }
}
