<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\Admin\AdminContractController;
use App\Models;
use App\Models\User;
use App\Services\DisputeCaseService;
use App\Services\DownloadSettingsService;
use App\Services\EmailNotificationService;
use App\Services\ReturnNotificationService;
use App\Services\VaultEmails;
use App\Services\VoucherService;
use App\Support\CustomerEmailTriggers as Emails;
use App\Support\EmailOrderData;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Emails that depend on a date instead of an action: reminders before a deadline and notices after it.
 * Runs every hour. Each email has its own key, so it goes out once per record and deadline. Only dates
 * inside a short window count, so old records are never written to when this is switched on.
 */
class SendEmailReminders extends Command
{
    protected $signature = 'emails:send-reminders';

    protected $description = 'Send reminder, deadline and expiration emails to customers.';

    /** Days before the deadline. */
    private const BEFORE = ['proof' => 1, 'return' => 3, 'gift_card' => 14, 'credit' => 7, 'invoice' => 3, 'estimate' => 3, 'contract' => 30];

    private const PICKUP_REMINDER_DAYS = 3; // before the pickup deadline
    private const PICKUP_OVERDUE_DAYS = 3; // after it
    private const REVIEW_AFTER_DAYS = 7;
    private const NO_ANSWER_DAYS = 3;
    private const CONTRACT_SIGN_DAYS = 5;

    /** How far back a passed deadline is still announced. */
    private const LATE_DAYS = 7;

    public function handle(): int
    {
        // storeCredit() is not in this list yet: store credit cannot be spent at checkout and its balance is
        // not removed on the expiry date, so "use it before ..." would not be true. Add it once both work.
        foreach (['verifications', 'proofs', 'pickups', 'returns', 'reviews', 'giftCards', 'vouchers', 'downloads', 'documents', 'contracts', 'tickets', 'disputes'] as $part) {
            try {
                $this->{$part}();
            } catch (\Throwable $e) {
                // One module never stops the others.
                Log::error("Email reminders [{$part}] failed: " . $e->getMessage());
                $this->error("{$part}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function mail(): EmailNotificationService
    {
        return app(EmailNotificationService::class);
    }

    private static function soon(Builder $q, string $column, int $days): Builder
    {
        return $q->whereNotNull($column)->where($column, '>', now())->where($column, '<=', now()->addDays($days));
    }

    private static function passed(Builder $q, string $column): Builder
    {
        return $q->whereNotNull($column)->where($column, '<=', now())->where($column, '>', now()->subDays(self::LATE_DAYS));
    }

    private function verifications(): void
    {
        self::soon(Models\EcommerceOrderVerification::whereIn('status', ['pending', 'action_required', 'pending_documents']), 'deadline_at', 1)->get()
            // Not right after the request itself.
            ->filter(fn ($v) => $v->created_at->lt(now()->subHours(12)))
            ->each(fn ($v) => $this->mail()->sendVerificationEvent('order_verification_reminder', $v, [], ['once' => "verification-{$v->id}-{$v->deadline_at->toDateString()}"]));
    }

    private function proofs(): void
    {
        $waiting = fn () => Models\EcommerceOrderProof::whereIn('status', ['awaiting_approval', 'pending', 'sent'])
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', ['cancelled', 'completed', 'refunded']));
        $send = fn (string $event) => function ($p) use ($event) {
            // Only the newest proof of an order can still be approved.
            if (! Models\EcommerceOrderProof::where('order_id', $p->order_id)->where('id', '>', $p->id)->where('status', '!=', 'draft')->exists()) {
                $this->mail()->sendProofEvent($event, $p, [], ['once' => "proof-{$p->id}-{$p->expires_at->toDateString()}"]);
            }
        };
        self::soon($waiting(), 'expires_at', self::BEFORE['proof'])->get()->filter(fn ($p) => $p->created_at->lt(now()->subHours(12)))->each($send('order_proof_reminder'));
        self::passed($waiting(), 'expires_at')->get()->each($send('order_proof_expired'));
    }

    private function pickups(): void
    {
        Models\EcommerceOrder::with(['items', 'pickupLocation'])->where('status', 'ready_for_pickup')->get()->each(function ($o) {
            $ready = EmailOrderData::readySince($o);
            $left = (int) Carbon::today($ready->getTimezone())->diffInDays(EmailOrderData::pickupDeadline($o), false);
            $event = match (true) {
                $left <= -self::PICKUP_OVERDUE_DAYS && $left > -self::PICKUP_OVERDUE_DAYS - self::LATE_DAYS => 'order_pickup_overdue',
                // Not on the day the customer was told that the order is ready.
                $left >= 0 && $left <= self::PICKUP_REMINDER_DAYS && $ready->lt(now()->subHours(20)) => 'order_pickup_reminder',
                default => null,
            };
            if ($event) {
                $this->mail()->sendOrderEvent($event, $o, [], null, true, ['once' => "order-{$o->id}-" . $ready->toDateString()]);
            }
        });
    }

    private function returns(): void
    {
        // Approved, and nothing was sent back yet.
        $open = fn () => Models\EcommerceReturn::with(['user', 'order'])->where('status', 'approved')->whereNull('received_at')
            ->where(fn ($q) => $q->whereNull('return_tracking_number')->orWhere('return_tracking_number', ''));
        self::soon($open(), 'return_window_deadline', self::BEFORE['return'])->get()->each(fn ($r) => $this->once("return-soon-{$r->id}",
            fn () => ReturnNotificationService::send($r, 'deadline_reminder', "Send back {$r->return_number} soon", 'Please send the items back by ' . Emails::day($r->return_window_deadline) . '.')));
        self::passed($open(), 'return_window_deadline')->get()->each(fn ($r) => $this->once("return-late-{$r->id}",
            fn () => ReturnNotificationService::send($r, 'deadline_expired', "The deadline for {$r->return_number} has passed", 'We did not receive your return in time. Please contact us if you already sent it.')));
    }

    private function reviews(): void
    {
        Models\EcommerceOrder::with('items')->whereIn('status', ['delivered', 'picked_up', 'completed'])->where(fn ($q) => $q->where('is_replacement', false)->orWhereNull('is_replacement'))
            ->whereNotNull('delivered_at')->where('delivered_at', '<=', now()->subDays(self::REVIEW_AFTER_DAYS))->where('delivered_at', '>', now()->subDays(self::REVIEW_AFTER_DAYS + self::LATE_DAYS))
            ->whereNull('after_sales_status')->get()
            ->filter(fn ($o) => ! Models\EcommerceReview::where('order_number', $o->order_number)->exists())
            ->each(fn ($o) => $this->mail()->sendOrderEvent('order_review_request', $o, [], ['email'], true, ['once' => "order-{$o->id}"]));
    }

    private function giftCards(): void
    {
        self::soon(Models\EcommerceGiftCard::whereRaw('LOWER(status) IN (?, ?, ?, ?)', ['active', 'delivered', 'partially used', 'partially_used'])->where('current_balance', '>', 0), 'expires_at', self::BEFORE['gift_card'])
            ->get()->each(fn ($c) => Emails::giftCard('gift_card_expiring', $c, [], ['once' => "card-{$c->id}-" . Carbon::parse($c->expires_at)->toDateString()]));
    }

    private function vouchers(): void
    {
        VoucherService::syncExpired();
        VoucherService::sendExpiryReminders();
    }

    private function storeCredit(): void
    {
        $rows = fn () => Models\EcommerceWalletTransaction::where('balance_type', 'store_credit')->where('category', 'credit_issued')->where('amount', '>', 0);
        self::soon($rows(), 'expires_at', self::BEFORE['credit'])->get()->each(fn ($t) => $this->credit('store_credit_expiring', $t));
    }

    private function credit(string $event, Models\EcommerceWalletTransaction $t): void
    {
        $user = User::find($t->user_id);
        $balance = (float) Models\EcommerceWalletAccount::where('user_id', $t->user_id)->value('store_credit_balance');
        if ($user && $balance > 0) {
            VaultEmails::credit($event, $user, min($balance, (float) $t->amount), (string) $t->description, $t->reference_id, $balance, ['expiry_date' => Emails::day($t->expires_at)]);
        }
    }

    private function downloads(): void
    {
        $s = DownloadSettingsService::get();
        $days = (int) ($s['notify_expiring_days'] ?? 3);
        Models\EcommerceCustomerFile::where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Inactive', 'Deactivated']))->chunkById(200, function ($files) use ($s, $days) {
            foreach ($files as $f) {
                $end = Emails::fileExpiry($f);
                $once = ['once' => "file-{$f->id}-" . $end?->toDateString()];
                if ($end && $end->isFuture() && $end->lte(now()->addDays($days)) && ! empty($s['notify_expiring'])) {
                    Emails::file('download_expiring', $f, $once);
                } elseif ($end && $end->isPast() && $end->gt(now()->subDays(self::LATE_DAYS))) {
                    Emails::file('download_expired', $f, $once);
                }
            }
        });
    }

    private function documents(): void
    {
        $today = Carbon::today();
        Models\SalesDocument::whereIn('type', ['invoice', 'estimate'])->whereIn('status', ['unpaid', 'pending'])->chunkById(200, function ($docs) use ($today) {
            foreach ($docs as $d) {
                $details = (array) $d->details;
                $raw = $d->type === 'invoice' ? ($details['valid_until'] ?? $details['payment_due_date'] ?? null) : ($details['payment_due_date'] ?? $details['valid_until'] ?? null);
                if (blank($raw)) {
                    continue;
                }
                $end = Carbon::parse($raw)->startOfDay();
                $left = (int) $today->diffInDays($end, false);
                $event = match (true) {
                    $left >= 0 && $left <= self::BEFORE[$d->type] => $d->type === 'invoice' ? 'invoice_due_reminder' : 'estimate_expiring',
                    $left < 0 && $left >= -self::LATE_DAYS => $d->type === 'invoice' ? 'invoice_overdue' : 'estimate_expired',
                    default => null,
                };
                // Nothing on the day the document itself was sent.
                if ($event && $d->created_at->lt($today)) {
                    $days = $left < 0 ? ['days_overdue' => \App\Support\EmailDesignData::days(-$left)] : ['days_left' => \App\Support\EmailDesignData::days($left)];
                    if ($left === 0) {
                        $days['wording'] = ['Due in {{days_left}}' => 'Due today', 'Time remaining: ' => 'Time left: '];
                    }
                    Emails::document($event, $d, $days, ['once' => "{$d->type}-{$d->id}-{$end->toDateString()}"]);
                }
            }
        });
    }

    private function contracts(): void
    {
        app(AdminContractController::class)->syncExpiry();
        $key = fn ($c, $date) => ['once' => "contract-{$c->id}-" . Carbon::parse($date)->toDateString()];
        Models\Contract::where('status', 'active')->whereNotNull('end_date')->whereDate('end_date', '>=', Carbon::today())->whereDate('end_date', '<=', Carbon::today()->addDays(self::BEFORE['contract']))
            ->get()->each(fn ($c) => Emails::contract('contract_expiring', $c, [], $key($c, $c->end_date)));

        // Contracts the client was asked to sign and has not signed.
        Models\Contract::where('status', 'pending')->get()->each(function ($c) use ($key) {
            $asked = Models\EmailNotificationLog::whereIn('event_key', ['contract_ready', 'contract_revised'])->where('related_type', 'Contract')->where('related_id', $c->id)->where('status', 'sent')->max('created_at');
            if ($asked && blank($c->signatures['client']['signature'] ?? null) && Carbon::parse($asked)->lte(now()->subDays(self::CONTRACT_SIGN_DAYS))) {
                Emails::contract('contract_reminder', $c, [], $key($c, $asked));
            }
        });
    }

    private function tickets(): void
    {
        Models\EcommerceTicket::where('status', 'waiting_customer')->get()->each(function ($t) {
            $asked = $this->unanswered(Models\EcommerceTicketReply::where('ecommerce_ticket_id', $t->id)->latest('id')->first(), fn ($r) => (bool) $r->admin_reply, $t->last_staff_reply_at ?: $t->updated_at);
            if ($asked) {
                EmailNotificationService::queue('ticket_response_reminder', fn () => \App\Support\EmailModuleData::ticket('ticket_response_reminder', $t) + Emails::ticketData($t), Emails::ticketEmail($t), ['about' => $t, 'once' => "ticket-{$t->id}-{$asked->toDateString()}"]);
                app(\App\Services\SupportTicketService::class)->notifyPanel($t, 'ticket_response_reminder', $asked->toDateString());
            }
        });
    }

    private function disputes(): void
    {
        Models\EcommerceDispute::where('status', 'Awaiting Customer Response')->get()->each(function ($d) {
            $asked = $this->unanswered(Models\EcommerceDisputeMessage::where('ecommerce_dispute_id', $d->id)->where('is_internal', false)->latest('id')->first(), fn ($m) => $m->sender_type !== 'customer', $d->updated_at);
            if ($asked) {
                app(DisputeCaseService::class)->notify($d, 'dispute_response_reminder', null, [], ['once' => "dispute-{$d->id}-{$asked->toDateString()}"]);
            }
        });
    }

    /** When we asked, if the customer has not answered for NO_ANSWER_DAYS (and it was not long ago). */
    private function unanswered($last, \Closure $fromTeam, $fallback): ?Carbon
    {
        if ($last && ! $fromTeam($last)) {
            return null;
        }
        $asked = Carbon::parse($last?->created_at ?: $fallback);

        return $asked->lte(now()->subDays(self::NO_ANSWER_DAYS)) && $asked->gt(now()->subDays(self::NO_ANSWER_DAYS + self::LATE_DAYS)) ? $asked : null;
    }

    /** For notices that are also shown in the customer panel: one per key. */
    private function once(string $key, \Closure $send): void
    {
        if (\Illuminate\Support\Facades\Cache::add('email-reminder:' . $key, 1, now()->addDays(60))) {
            $send();
        }
    }
}
