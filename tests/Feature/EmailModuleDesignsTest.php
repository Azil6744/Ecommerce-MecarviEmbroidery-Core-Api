<?php

namespace Tests\Feature;

use App\Models;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Services\AffiliatePayoutService;
use App\Services\EmailNotificationService;
use App\Services\SupportTicketService;
use App\Support\CustomerEmailTriggers;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The designed gift card, voucher, loyalty, ticket, contract, affiliate and store credit emails carry the values of the real records. */
class EmailModuleDesignsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! str_ends_with((string) config('database.connections.' . config('database.default') . '.database'), '_testing')) {
            $this->markTestSkipped('Runs only on a testing database.');
        }
        config(['mail.default' => 'array', 'services.website.url' => 'https://shop.example.test', 'services.central_auth.url' => '']);
        app(EmailNotificationService::class)->ensureDefaultTemplates();
        CustomerEmailTriggers::$enabled = true;
    }

    protected function tearDown(): void
    {
        CustomerEmailTriggers::$enabled = false;
        parent::tearDown();
    }

    private function user(string $name = 'Marcus Thomas', array $more = []): User
    {
        return User::create($more + ['name' => $name, 'email' => 'mods-' . Str::lower(Str::random(9)) . '@example.test', 'password' => 'Secret-123456']);
    }

    /** The last email to this address: [subject, text]. */
    private function mail(string $to, string $subject): string
    {
        $all = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->filter(fn ($e) => $e->getTo()[0]->getAddress() === $to)->values();
        $found = $all->last(fn ($e) => $e->getSubject() === $subject);
        $this->assertNotNull($found, "No \"{$subject}\". Sent: " . $all->map(fn ($e) => $e->getSubject())->implode(' / '));
        $html = $found->getHtmlBody();
        $this->assertStringNotContainsString('{{', $html);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace(['/<style.*?<\/style>/s', '/<(br|\/td|\/tr|\/div|\/p|\/h1)[^>]*>/'], [' ', ' '], $html)))));
        if ($file = getenv('MAIL_TEXTS')) {
            file_put_contents($file, "## {$subject}\n{$text}\n\n", FILE_APPEND);
        }

        return $text;
    }

    private function has(string $text, array $parts, array $not = []): void
    {
        foreach ($parts as $part) {
            $this->assertStringContainsString($part, $text);
        }
        foreach ($not as $part) {
            $this->assertStringNotContainsString($part, $text);
        }
    }

    private function sentTimes(string $to, string $subject): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->filter(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress() === $to && $m->getOriginalMessage()->getSubject() === $subject)->count();
    }

    public function test_gift_cards(): void
    {
        $buyer = $this->user();
        $to = 'gift-' . Str::lower(Str::random(9)) . '@example.test';
        $order = Models\EcommerceGiftCardOrder::create(['order_number' => 'GCO-' . Str::upper(Str::random(8)), 'customer_id' => $buyer->id, 'buyer_name' => 'Marcus Thomas', 'buyer_email' => $buyer->email, 'recipient_name' => 'Jordan Lee', 'recipient_email' => $to,
            'personal_message' => 'Happy birthday!', 'giftcard_amount' => 100, 'payment_status' => 'pending', 'order_status' => 'Pending', 'delivery_method' => 'Email']);
        $order->update(['payment_status' => 'paid', 'payment_method' => 'stripe', 'card_brand' => 'visa', 'card_last4' => '0186', 'transaction_id' => 'test_77', 'paid_at' => now()]);
        $bought = 'Your Mecarvi gift card purchase is confirmed';
        $this->has($this->mail($buyer->email, $bought), ['Hi Marcus,', '$100.00', $order->order_number, 'Visa •••• 0186', 'Jordan Lee', $to, 'Processing', 'notify you when']);

        $card = \App\Services\GiftCardIssueService::issue($order->fresh(), null, null, false);
        $this->assertSame(1, $this->sentTimes($buyer->email, $bought));
        $this->has($this->mail($to, 'You’ve received a Mecarvi gift card from Marcus!'), ['Hi Jordan,', 'Marcus Thomas has sent you a $100.00', 'A personal message from Marcus', 'Happy birthday!', $card->code], [$order->order_number, 'Visa']);
        $this->has($this->mail($buyer->email, 'Your Mecarvi gift card has been delivered'), ['test_77', 'Visa •••• 0186', 'delivered to Jordan Lee'], [$card->code]);

        $sale = Models\EcommerceOrder::create(['order_date' => now(), 'order_number' => 'ORD-' . Str::upper(Str::random(8)), 'customer_name' => 'Jordan Lee', 'customer_email' => $to, 'status' => 'pending', 'total_amount' => 40, 'subtotal' => 40]);
        $card->update(['current_balance' => 60, 'status' => 'partially used']);
        $card->transactions()->create(['transaction_type' => 'Redemption', 'amount' => -40, 'order_id' => $sale->id, 'notes' => 'x']);
        $this->has($this->mail($to, 'Your Mecarvi gift card redemption is confirmed'), [$sale->order_number, '$40.00', '$60.00', '•••• ' . substr($card->code, -4), 'available for future purchases'], ['Visa', $order->order_number]);
        $card->update(['current_balance' => 75]);
        $tx = $card->transactions()->create(['transaction_type' => 'Manual Adjustment', 'amount' => 15, 'notes' => 'Correction']);
        $this->has($this->mail($to, 'Your Mecarvi gift card balance has been adjusted'), ['$60.00', '+$15.00', '$75.00', 'Correction', sprintf('ADJ-%s-%05d', date('Y'), $tx->id)]);
        $card->update(['status' => 'disabled', 'disabled_reason' => 'Unusual activity']);
        $this->has($this->mail($to, 'Your Mecarvi gift card has been suspended'), ['Unusual activity', '$75.00', 'Suspended']);
        $card->update(['status' => 'active', 'disabled_reason' => null]);
        $this->has($this->mail($to, 'Your Mecarvi gift card has been reactivated'), ['$75.00', 'Active']);
        $card->update(['expires_at' => now()->addDays(5)]);
        CustomerEmailTriggers::giftCard('gift_card_expiring', $card);
        $this->has($this->mail($to, 'Reminder: Your Mecarvi gift card expires soon'), [' days', '$75.00']);
        $card->update(['status' => 'expired', 'expires_at' => now()->subDay()]);
        $this->has($this->mail($to, 'Your Mecarvi gift card has expired'), ['$75.00', 'Expired']);
        $card->update(['status' => 'voided', 'current_balance' => 0, 'disabled_reason' => 'Voided from the gift card panel.']);
        $this->has($this->mail($to, 'Your Mecarvi gift card has been cancelled'), ['$75.00', 'Cancelled'], ['Reason', 'panel.']);
        $order->fresh()->update(['payment_status' => 'refunded', 'refund_reference' => 're_9', 'refund_amount' => 75, 'refunded_at' => now(), 'declined_reason' => 'Requested by the buyer']);
        $this->has($this->mail($buyer->email, 'Your Mecarvi gift card refund has been issued'), ['re_9', '$75.00', 'Visa •••• 0186', 'Requested by the buyer', 'original payment method']);
    }

    public function test_vouchers(): void
    {
        $user = $this->user();
        $v = Models\EcommerceVoucher::create(['code' => 'MCV-' . Str::upper(Str::random(8)), 'user_id' => $user->id, 'holder_type' => 'customer', 'holder_name' => 'Marcus Thomas', 'holder_email' => $user->email, 'amount' => 25, 'balance' => 25, 'status' => 'active', 'usage_type' => 'multi', 'issued_at' => now(), 'expires_at' => now()->addDays(30), 'currency' => 'USD']);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher has been issued'), ['$25.00', 'USD', $v->code]);
        $v->update(['balance' => 10]);
        Models\EcommerceVoucherLog::create(['voucher_id' => $v->id, 'log_type' => 'activity', 'action' => 'Redeemed', 'details' => 'x', 'order_number' => 'ORD-1', 'amount_used' => 15, 'performed_by' => 'System']);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher redemption is confirmed'), ['ORD-1', '$15.00', '$10.00', 'available for future']);
        $v->update(['expires_at' => now()->addDays(60)]);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher expiration date has been extended'), [now()->addDays(30)->format('M j, Y'), now()->addDays(60)->format('M j, Y')]);
        $v->update(['status' => 'suspended', 'void_reason' => 'Review']);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher has been suspended'), ['Review', '$10.00']);
        $v->update(['status' => 'active']);
        $this->mail($user->email, 'Your Mecarvi voucher has been reactivated');
        CustomerEmailTriggers::voucher('voucher_expiring', $v);
        $this->has($this->mail($user->email, 'Reminder: Your Mecarvi voucher expires soon'), [' days']);
        $new = $v->replicate()->fill(['code' => 'MCV-' . Str::upper(Str::random(8)), 'amount' => 15, 'balance' => 15, 'refunded_from_voucher_id' => $v->id]);
        $new->save();
        $this->has($this->mail($user->email, 'Your Mecarvi voucher has been reissued'), [$new->code, 'still use the balance'], ['no longer valid']);
        $new->update(['balance' => 0, 'status' => 'redeemed']);
        Models\EcommerceVoucherLog::create(['voucher_id' => $new->id, 'log_type' => 'activity', 'action' => 'Redeemed', 'details' => 'x', 'order_number' => 'ORD-2', 'amount_used' => 15, 'performed_by' => 'System']);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher redemption is confirmed'), ['ORD-2', '$0.00'], ['available for future']);
        $v->update(['status' => 'voided', 'void_reason' => 'issued_in_error']);
        $this->has($this->mail($user->email, 'Your Mecarvi voucher has been cancelled'), ['Issued in error', '$10.00']);
    }

    public function test_loyalty(): void
    {
        $user = $this->user();
        $order = Models\EcommerceOrder::create(['order_date' => now(), 'order_number' => 'ORD-' . Str::upper(Str::random(8)), 'user_id' => $user->id, 'customer_name' => 'Marcus Thomas', 'customer_email' => $user->email, 'status' => 'pending', 'total_amount' => 123.39, 'subtotal' => 123.39]);
        $send = fn (string $event, array $data) => \App\Services\LoyaltyNotifier::send($user, $event, $data);
        $send('loyalty_points_earned', ['points_earned' => 1860, 'order_number' => $order->order_number, 'points_balance' => 6299]);
        $this->has($this->mail($user->email, 'You’ve earned Mecarvi loyalty points'), ['+1,860', '6,299', $order->order_number, '$123.39', 'from your recent order']);
        \App\Services\LoyaltyService::awardBonus($user->id, 'daily_checkin', 25, 'Daily Check-in Bonus', 'daily_checkin', 'x');
        $this->has($this->mail($user->email, 'You’ve earned Mecarvi loyalty points'), ['You’ve earned loyalty points: Daily Check-in Bonus.', '+25'], ['Order', 'recent order']);
        \App\Services\LoyaltyService::adjustPoints($user->id, 2000, 'manual_added', 'Correction', null);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty points have been adjusted'), ['+2,000', '2,025', 'Correction', 'Previous points balance 25 points']);
        $send('loyalty_point_redemption', ['points_redeemed' => 1000, 'order_number' => $order->order_number, 'loyalty_discount' => '$10.00', 'points_balance' => 1025]);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty points have been redeemed'), ['1,000', '$10.00', '1,025']);
        $send('loyalty_points_reversed', ['points' => '-860', 'reason' => 'order refunded', 'order_number' => $order->order_number, 'points_balance' => 165]);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty points have been reversed'), ['860', 'Order refunded', 'have been taken back'], ['returned']);
        $order->updateQuietly(['status' => 'cancelled']);
        $send('loyalty_points_reversed', ['points' => '+1000', 'reason' => 'Restored redeemed points due to order cancellation', 'order_number' => $order->order_number, 'points_balance' => 1165]);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty points have been reversed'), ['+1,000', 'Order cancellation', 'have been returned'], ['Restored']);
        \App\Models\EcommerceLoyaltyTransaction::where('user_id', $user->id)->where('remaining_points', '>', 0)->update(['expiration_date' => now()->addDays(3)]);
        \App\Services\LoyaltyService::sendExpiryReminders();
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty points are expiring soon'), ['3 days', now()->addDays(3)->format('M j, Y'), '2,025']);
        $balance = Models\CustomerPointsBalance::where('user_id', $user->id)->first();
        $balance->forceFill(['is_locked' => true, 'locked_reason' => 'Review'])->save();
        \App\Services\LoyaltyService::notifyLock($user, $balance);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty account has been disabled'), ['2,025', 'Review']);

        $s = Models\SiteSetting::first();
        $loyalty = (is_array($s->loyalty_settings) ? $s->loyalty_settings : (json_decode((string) $s->loyalty_settings, true) ?: [])) + \App\Services\LoyaltyService::defaults();
        Models\SiteSetting::withoutEvents(fn () => $s->update(['loyalty_settings' => ['points_per_dollar' => '1'] + $loyalty, 'affiliate_settings' => ['referral_commission_percentage' => 10] + AffiliateCommissionService::settings()]));
        Models\EmailBroadcast::query()->delete();
        $s->update(['loyalty_settings' => ['points_per_dollar' => '3'] + $loyalty]);
        $s->update(['affiliate_settings' => ['referral_commission_percentage' => 12.5] + AffiliateCommissionService::settings()]);
        $rows = Models\EmailBroadcast::pluck('payload', 'event_key');
        $this->assertSame('3', $rows['loyalty_program_changes']['changes_rows']['Points per $1'][2]);
        $this->assertStringContainsString('Earn 3 points', $rows['loyalty_program_changes']['program_benefits']);
        $this->assertSame('12.5%', $rows['affiliate_program_changes']['changes_rows']['Order commission (%)'][2]);
        Models\EmailBroadcast::query()->update(['send_after' => now()->subMinute()]);
        $balance->forceFill(['is_locked' => false])->save();
        Models\EcommerceAffiliate::withoutEvents(fn () => Models\EcommerceAffiliate::create(['user_id' => $user->id, 'affiliate_code' => 'M' . Str::upper(Str::random(8)), 'status' => 'Active']));
        while (\App\Services\ProgramChangeEmails::process()) {
        }
        $this->has($this->mail($user->email, 'Important updates to the Mecarvi Loyalty Program'), ['Points per $1', 'Earn 3 points']);
        $this->has($this->mail($user->email, 'Important changes to your Mecarvi Affiliate Program'), ['Order commission', '12.5%']);
    }

    public function test_support_tickets(): void
    {
        $user = $this->user();
        $staff = $this->user('Anna Thomas', ['role' => 'super_admin']);
        $service = app(SupportTicketService::class);
        $t = Models\EcommerceTicket::create(['ticket_number' => 'SUP-' . Str::upper(Str::random(8)), 'user_id' => $user->id, 'customer_name' => 'Marcus Thomas', 'contact_email' => $user->email, 'subject' => 'Artwork upload', 'category' => 'artwork_design', 'priority' => 'medium', 'status' => 'open', 'message' => 'It fails.']);
        $this->has($this->mail($user->email, 'Your Mecarvi support ticket has been created'), ['Artwork upload', $t->ticket_number, 'Normal', 'It fails.', 'Open', 'Artwork Design']);
        $service->staffReply($t, $staff, "Please send us:\n- Artwork file: the file you use\n- Error screenshot");
        $this->has($this->mail($user->email, 'New response to your Mecarvi support ticket'), ['Anna Thomas', 'Mecarvi Support', 'Artwork file']);
        $data = \App\Support\EmailModuleData::ticket('ticket_info_required', $t);
        $this->assertSame(["Please send us:", "Artwork file | the file you use\nError screenshot", 'Anna Thomas'], [$data['request_intro'], $data['requested_items'], $data['requested_by']]);
        EmailNotificationService::queue('ticket_response_reminder', fn () => \App\Support\EmailModuleData::ticket('ticket_response_reminder', $t) + CustomerEmailTriggers::ticketData($t), $user->email, ['about' => $t]);
        $this->has($this->mail($user->email, 'Reminder: Your Mecarvi support ticket is awaiting your response'), ['Error screenshot', 'Anna Thomas'], ['deadline', 'automatically']);
        EmailNotificationService::queue('ticket_info_required', fn () => $data + CustomerEmailTriggers::ticketData($t), $user->email, ['about' => $t]);
        $this->has($this->mail($user->email, 'Additional information needed for your Mecarvi support ticket'), ['Artwork file'], ['deadline', 'automatically']);
        $service->changeStatus($t->fresh(), 'resolved', $staff);
        $this->has($this->mail($user->email, 'Your Mecarvi support ticket has been resolved'), ['Resolved', 'Resolved by: Anna Thomas · Mecarvi Support', 'marked this ticket as resolved'], ['Artwork file']);
        $service->customerReply($t->fresh(), $user, 'It still fails.');
        $this->has($this->mail($user->email, 'Your Mecarvi support ticket has been reopened'), ['Marcus Thomas · Customer', 'It still fails.', 'Reopened']);
        $this->travel(5)->minutes();
        $service->changeStatus($t->fresh(), 'closed', $staff);
        $this->has($this->mail($user->email, 'Your Mecarvi support ticket has been closed'), ['Closed', 'Closed by: Anna Thomas'], ['Reason']);
        EmailNotificationService::queue('ticket_escalated', fn () => \App\Support\EmailModuleData::ticket('ticket_escalated', $t) + CustomerEmailTriggers::ticketData($t), $user->email, ['about' => $t]);
        $this->has($this->mail($user->email, 'Your Mecarvi support ticket has been escalated'), ['Senior support team', 'Within 48 hours', 'Escalated']);
    }

    public function test_contracts(): void
    {
        $user = $this->user();
        $admin = $this->user('Anna Thomas', ['role' => 'super_admin']);
        $this->actingAs($admin);
        $c = Models\Contract::create(['number' => 'CTR-T-' . Str::random(6), 'contract_type' => 'Service', 'title' => 'Embroidery Agreement', 'status' => 'pending', 'value' => 500, 'payment_terms' => 'Net 30', 'start_date' => now()->addDays(10), 'end_date' => now()->addYear(), 'version' => 'v1.0', 'currency' => 'USD',
            'provider' => ['company' => 'Mecarvi Embroidery', 'contact' => 'Anna Thomas'], 'client' => ['company' => 'Thomas LLC', 'contact' => 'Marcus Thomas', 'email' => $user->email]]);
        CustomerEmailTriggers::contract('contract_ready', $c);
        $this->has($this->mail($user->email, 'Your Mecarvi contract is ready for signature'), ['Embroidery Agreement', 'Version 1', 'Awaiting signature'], ['deadline', 'date shown above']);
        CustomerEmailTriggers::contract('contract_reminder', $c);
        $this->has($this->mail($user->email, 'Reminder: Your Mecarvi contract is awaiting signature'), ['DAYS UNTIL THE CONTRACT STARTS', 'Awaiting signature'], ['deadline', 'due soon']);
        $before = $c->replicate();
        $c->end_date = now()->addMonths(18);
        $c->scope_of_work = 'More shirts';
        CustomerEmailTriggers::contract('contract_revised', $c, ['updated_fields' => \App\Support\EmailModuleData::contractChanges(['end_date' => 'end date', 'scope_of_work' => 'scope of work'], $before, $c)]);
        $this->has($this->mail($user->email, 'Your revised Mecarvi contract is ready for signature'), [now()->addYear()->format('M j, Y') . ' → ' . now()->addMonths(18)->format('M j, Y'), 'Scope of work']);
        $c->amendments()->create(['number' => 'AMD-001', 'title' => 'More garments', 'description' => 'From 50 to 75.', 'effective_date' => now(), 'value_change' => 120, 'status' => 'pending', 'created_by_name' => 'Anna Thomas']);
        $this->has($this->mail($user->email, 'Your Mecarvi contract modification request has been received'), ['AMD-001', 'More garments', '+$120.00', 'Pending review'], ['We’ve received your request']);
        $sign = fn ($name) => ['signature' => 'data:x', 'name' => $name, 'date' => '2026-12-27'];
        $c->update(['signatures' => ['client' => $sign('Marcus Thomas'), 'provider' => $sign('Anna Thomas')], 'status' => 'active']);
        $this->has($this->mail($user->email, 'Your Mecarvi contract has been fully executed'), ['Marcus Thomas', 'Anna Thomas', 'Signed: Dec 27, 2026']);
        CustomerEmailTriggers::contract('contract_expiring', $c);
        $this->has($this->mail($user->email, 'Reminder: Your Mecarvi contract expires soon'), ['days remaining']);
        CustomerEmailTriggers::$contractReason = 'Mutual consent';
        $c->update(['status' => 'cancelled']);
        CustomerEmailTriggers::$contractReason = null;
        $this->has($this->mail($user->email, 'Your Mecarvi contract has been terminated'), ['Mutual consent', 'Terminated']);
        $c->update(['status' => 'pending']);
        $c->update(['status' => 'cancelled']);
        $this->has($this->mail($user->email, 'Your Mecarvi contract has been cancelled'), ['Cancelled'], ['Reason']);
        $c->update(['status' => 'active', 'end_date' => now()->subDay()]);
        $c->update(['status' => 'expired']);
        $this->has($this->mail($user->email, 'Your Mecarvi contract term has ended'), ['Term ended']);
    }

    public function test_affiliates(): void
    {
        $user = $this->user();
        $friend = $this->user('Jordan Lee');
        $a = Models\EcommerceAffiliate::create(['user_id' => $user->id, 'affiliate_code' => 'M' . Str::upper(Str::random(8)), 'status' => 'Active', 'total_earnings' => 0, 'payout_method' => 'bank_transfer', 'payout_details' => json_encode(['bankName' => 'First Bank', 'bankDetail' => '000123454567', 'detail' => 'First Bank - 000123454567'])]);
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate account is active'), [$a->affiliate_code, 'shop.example.test/ref/' . $a->affiliate_code, '%', 'Minimum payout']);
        $order = Models\EcommerceOrder::create(['order_date' => now(), 'order_number' => 'ORD-' . Str::upper(Str::random(8)), 'user_id' => $friend->id, 'customer_name' => 'Jordan Lee', 'customer_email' => $friend->email, 'status' => 'pending', 'total_amount' => 250, 'subtotal' => 250]);
        $make = fn (array $v) => Models\EcommerceReferralCommission::create($v + ['referrer_id' => $user->id, 'referred_id' => $friend->id, 'source_type' => 'order', 'source_ref' => Str::random(9), 'order_amount' => 250, 'commission_percentage' => 10, 'commission_amount' => 25, 'status' => 'pending']);
        $c = $make(['order_id' => $order->id]);
        AffiliateCommissionService::approve($c, null, true);
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate commission has been approved'), ['$25.00', '10% of $250.00 USD', $order->order_number, 'COM-' . $c->id, 'Order purchase', 'Approved']);
        $denied = $make([]);
        AffiliateCommissionService::decline($denied, null, 'Not eligible');
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate commission has been denied'), ['Not eligible', 'COM-' . $denied->id, 'Purchase date']);
        CustomerEmailTriggers::$commissionReason = 'Returned items';
        AffiliateCommissionService::reverse($c->fresh(), 10, 'x');
        CustomerEmailTriggers::$commissionReason = null;
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate commission has been reversed'), ['10.00', 'Partial', 'Returned items', 'of $25.00 USD earned', '$15.00']);
        $make(['source_type' => 'signup', 'commission_percentage' => 0, 'order_amount' => 0, 'commission_amount' => 5, 'status' => 'completed']);
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate commission has been approved'), ['Customer sign-up', '$5.00', 'Fixed reward']);

        $a->fresh()->update(['total_earnings' => 400]);
        $p = AffiliatePayoutService::create($user, $a->fresh(), 150, 'bank_transfer', 'First Bank - 000123454567');
        if ($p->status === 'pending') {
            $this->has($this->mail($user->email, 'Your Mecarvi affiliate payout request has been received'), ['$150.00', $p->payout_number, 'First Bank', '4567', 'Pending review'], ['000123454567']);
            $p = AffiliatePayoutService::approve($p, null);
        }
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate payout request has been approved'), ['$150.00', '$0.00', '3–5 business days', '4567'], ['000123454567']);
        AffiliatePayoutService::markPaid($p, null, 'TXN-9');
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate payout has been issued'), ['TXN-9', '$150.00', 'Issued'], ['000123454567']);
        $p = AffiliatePayoutService::create($user, $a->fresh(), 50, 'paypal', 'marcus@example.test');
        $approved = $p->status === 'approved';
        AffiliatePayoutService::reject($p, null, 'Wrong details');
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate payout request has been ' . ($approved ? 'cancelled' : 'denied')), ['Wrong details', 'ma•••@example.test', 'PayPal'], ['marcus@example.test']);

        $this->actingAs($this->user('Admin', ['role' => 'super_admin']));
        $a->fresh()->update(['status' => 'Inactive']);
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate account has been suspended'), ['Suspended', $a->affiliate_code], ['Reason']);
        $a->fresh()->update(['status' => 'Active']);
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate account has been reactivated'), ['Active', '/ref/']);
        $a->fresh()->delete();
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate account has been terminated'), ['Terminated']);
    }

    public function test_commissions_decided_together_share_one_email(): void
    {
        $user = $this->user();
        $c = (new Models\EcommerceReferralCommission)->forceFill(['id' => 71, 'referrer_id' => $user->id, 'source_type' => 'signup', 'commission_amount' => 5, 'commission_percentage' => 0, 'order_amount' => 0, 'created_at' => now()]);
        $d = (new Models\EcommerceReferralCommission)->forceFill(['id' => 72, 'referrer_id' => $user->id, 'source_type' => 'order', 'commission_amount' => 25, 'commission_percentage' => 10, 'order_amount' => 250, 'created_at' => now()]);
        $data = \App\Support\EmailModuleData::commissions('affiliate_commission_denied', [[$c, null, 'Known customer'], [$d, null, 'Order cancelled']]);
        $this->assertSame(['$30.00', '2', null, 'Known customer', 'Order cancelled'], [$data['commission_total'], $data['activities_count'], $data['reason'], $data['signup_reason'], $data['order_reason']]);
    }

    /** @dataProvider modules */
    public function test_admin_edits_reach_every_email(string $group): void
    {
        $controller = app(\App\Http\Controllers\Api\Admin\EmailNotificationController::class);
        $fields = ['subject', 'heading', 'body_text', 'button_text', 'button_url', 'footer_text'];
        $rows = Models\EmailTemplate::whereIn('event_key', array_diff(EmailNotificationService::templateKeys(), \App\Support\EmailCatalog::SMS))->where('event_key', 'like', $group . '%')->get();
        $this->addToAssertionCount(1);
        foreach ($rows as $row) {
            $name = $row->event_key . ' ' . $row->audience;
            $before = $row->getAttributes();
            $edit = ['subject' => 'My subject', 'heading' => 'My heading', 'body_text' => $row->body_text . "\n\nA new line from the admin.", 'button_text' => 'My button', 'button_url' => $row->button_url ?: 'https://shop.example.test', 'footer_text' => 'My footer'];
            $this->assertSame(200, $controller->updateTemplate(\Illuminate\Http\Request::create('/', 'PUT', $edit), $row->fresh())->status());
            app(EmailNotificationService::class)->sendTest('edit@example.test', ['event_key' => $row->event_key, 'audience' => $row->audience]);
            $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
            $this->assertSame('My subject', $mail->getSubject(), $name);
            foreach (['My heading', 'A new line from the admin.', 'My button', 'My footer'] as $part) {
                $this->assertStringContainsString($part, $mail->getHtmlBody(), "{$name}: {$part}");
            }
            $controller->restoreTemplate($row->fresh());
            $start = EmailNotificationService::defaultContent($row->event_key, $row->audience ?: 'customer');
            foreach (array_intersect($fields, array_keys($start)) as $field) {
                $this->assertSame($start[$field], $row->fresh()->{$field}, "{$name}: {$field}");
            }
            Models\EmailTemplate::where('id', $row->id)->update(array_diff_key($before, ['id' => 1]));
        }
    }

    public static function modules(): array
    {
        // Every template of Admin > Email Notifications belongs to exactly one first letter.
        return array_combine(range('a', 'z'), array_map(fn ($c) => [$c], range('a', 'z')));
    }

    public function test_estimates_and_invoice_reminders(): void
    {
        $user = $this->user();
        $make = function (string $type, array $details) use ($user) {
            $d = new Models\SalesDocument(['type' => $type, 'number' => strtoupper(substr($type, 0, 3)) . '-T' . Str::random(6), 'status' => $type === 'invoice' ? 'unpaid' : 'pending', 'user_id' => $user->id, 'currency' => 'USD', 'total' => 107,
                'customer' => ['customer_name' => 'Marcus Thomas', 'email' => $user->email], 'items' => [['name' => 'Polo shirt', 'qty' => 5, 'unit_price' => 20, 'line_total' => 100]], 'totals' => ['subtotal' => 100, 'tax' => 7, 'total' => 107],
                'details' => Models\SalesDocument::withActivity($details, 'created', 'created', null, $user)]);
            $d->save();

            return $d;
        };
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $e = $make('estimate', ['estimate_date' => $day(0), 'payment_due_date' => $day(2), 'valid_until' => $day(2), 'payment_terms' => '50% Deposit']);
        $this->has($this->mail($user->email, 'Your Mecarvi estimate is ready'), [$e->number, '$107.00', 'Polo shirt', '$53.50'], ['Discount']);
        $e->update(['total' => 128.4, 'totals' => ['subtotal' => 120, 'tax' => 8.4, 'total' => 128.4], 'details' => Models\SalesDocument::withActivity($e->details, 'edited', 'edited', null, $user)]);
        $this->has($this->mail($user->email, 'Your revised Mecarvi estimate is ready'), ['$107.00', '$128.40']);
        $i = $make('invoice', ['invoice_date' => $day(-9), 'valid_until' => $day(2), 'payment_terms' => 'Net 14']);
        Models\SalesDocument::whereIn('id', [$e->id, $i->id])->update(['created_at' => now()->subDays(9)]);
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->has($this->mail($user->email, 'Your Mecarvi estimate expires soon'), ['2 days', '$128.40', $e->number]);
        $this->has($this->mail($user->email, 'Reminder: your Mecarvi invoice payment is due soon'), ['2 days', '$107.00', $i->number]);
        foreach ([$e, $i] as $d) {
            $x = $d->fresh();
            Models\SalesDocument::withoutEvents(fn () => $x->update(['details' => ['payment_due_date' => $day(-3), 'valid_until' => $day(-3)] + $x->details]));
        }
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->has($this->mail($user->email, 'Your Mecarvi estimate has expired'), [$e->number]);
        $this->has($this->mail($user->email, 'Your Mecarvi invoice payment is overdue'), ['3 days', '$107.00', $i->number]);
        $this->assertSame(1, $this->sentTimes($user->email, 'Your Mecarvi invoice payment is overdue'));
        $e->fresh()->delete();
        $this->has($this->mail($user->email, 'Your Mecarvi estimate has been voided'), [$e->number, '$128.40']);
        $c = $make('credit_memo', ['reason' => 'Billing correction', 'credit_date' => $day(0)]);
        $c->delete();
        $this->has($this->mail($user->email, 'Your Mecarvi credit memo has been voided'), [$c->number, '$107.00']);
    }

    public function test_memberships(): void
    {
        $user = $this->user();
        $m = Models\EcommerceMembership::create(['user_id' => $user->id, 'plan_name' => 'Gold', 'status' => 'Active', 'price' => 19.99, 'billing_cycle' => 'Monthly', 'next_billing_date' => now()->addDays(20)->toDateString()]);
        $say = fn (string $event, array $data = []) => \App\Services\MembershipNotifier::notify($user, $event, $data + ['plan_name' => 'Gold', 'amount' => 19.99]);
        $say('subscription_confirmed', ['date' => now()->addDays(20)->toDateString()]);
        $this->has($this->mail($user->email, 'Your Mecarvi membership is active'), ['Gold', '$19.99', 'Monthly', 'MEM-']);
        $say('payment_failed', ['failure_reason' => 'Card declined']);
        $this->has($this->mail($user->email, 'Your Mecarvi membership renewal payment failed'), ['Gold', '$19.99', 'Card declined']);
        $say('downgrade', ['from_plan' => 'Gold', 'to_plan' => 'Silver']);
        $this->has($this->mail($user->email, 'Your Mecarvi membership has been downgraded'), ['Gold', 'Silver']);
        $say('banned', ['reason' => 'Payment dispute']);
        $this->has($this->mail($user->email, 'Your Mecarvi membership has been suspended'), ['Gold', 'Payment dispute']);
        $say('expired', ['date' => now()->subDay()->toDateString()]);
        $this->has($this->mail($user->email, 'Your Mecarvi membership has expired'), ['Gold', now()->subDay()->format('M j, Y')]);
        $mail = app(EmailNotificationService::class);
        $mail->sendEvent('customer_membership_cancelled', ['customer_name' => $user->name, 'membership_plan' => 'Gold', 'cancellation_date' => 'Jan 5, 2027', 'effective_date' => 'Jan 5, 2027', 'access_until' => 'Jan 5, 2027', 'reason' => 'Too expensive', 'cancellation_timing' => 'period_end', 'refund_amount' => null], $user->email);
        $this->has($this->mail($user->email, 'Your Mecarvi membership cancellation'), ['Gold', 'Jan 5, 2027']);
        $mail->sendEvent('customer_membership_renewal_reminder', ['customer_name' => $user->name, 'membership_plan' => 'Gold', 'renewal_date' => now()->addDays(3)->format('M j, Y'), 'next_billing_date' => now()->addDays(3)->format('M j, Y'), 'renewal_amount' => '$19.99', 'amount_due' => '$19.99'], $user->email);
        $this->has($this->mail($user->email, 'Your Mecarvi membership renews soon'), ['Gold', '$19.99', now()->addDays(3)->format('M j, Y')]);

        $plan = Models\EcommerceSubscriptionPlan::query()->first();
        if ($plan) {
            Models\EmailBroadcast::query()->delete();
            Models\EcommerceMembership::whereKey($m->id)->update(['plan_id' => $plan->id]);
            $before = $plan->getAttributes();
            $plan->price = (float) $plan->price + 5;
            \App\Services\ProgramChangeEmails::planUpdated($plan, $before);
            Models\EmailBroadcast::query()->update(['send_after' => now()->subMinute()]);
            while (\App\Services\ProgramChangeEmails::process()) {
            }
            $this->has($this->mail($user->email, 'Important update to your Mecarvi membership plan'), [$plan->name, '$' . number_format((float) $before['price'], 2), '$' . number_format($plan->price, 2)]);
        }
    }

    public function test_account_changes(): void
    {
        $user = $this->user('Marcus Thomas', ['phone' => '+14045550142']);
        $request = \Illuminate\Http\Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.42', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36']);
        $change = function (array $new) use ($user, $request) {
            $before = $user->only(['email', 'phone', 'business_name', 'name', 'dob']);
            $user->forceFill($new)->save();
            \App\Services\AccountEmails::profileChanged($user, $before, $request);
        };
        $where = ['Windows computer', 'Chrome', '192.0.2.42'];
        $change(['name' => 'Marcus Johnson']);
        $this->has($this->mail($user->email, 'Your Mecarvi customer name has been updated'), ['Marcus Thomas', 'Marcus Johnson', ...$where]);
        $change(['dob' => '1990-07-18']);
        $this->has($this->mail($user->email, 'Your birthday has been added to your Mecarvi account'), ['July 18'], ['1990']);
        $old = $user->email;
        $change(['email' => 'new-' . $old]);
        foreach ([$old, $user->email] as $to) {
            $this->has($this->mail($to, 'Your Mecarvi email address has been updated'), [$old, $user->email, ...$where]);
        }
        $change(['role' => 'business', 'business_name' => 'Thomas LLC']);
        $change(['business_name' => 'Thomas Creative LLC']);
        $this->has($this->mail($user->email, 'Your Mecarvi business name has been updated'), ['Thomas LLC', 'Thomas Creative LLC', ...$where]);
        $change(['name' => 'Jordan Lee']);
        $this->has($this->mail($user->email, \App\Services\LoyaltyService::isBusinessUser($user) ? 'Your Mecarvi business contact person has been updated' : 'Your Mecarvi customer name has been updated'), ['Marcus Johnson', 'Jordan Lee']);
        // The sign-in service reports every sign-in; only a device not seen before is told.
        config(['services.internal_notifications.secret' => 'test-secret']);
        $signIn = fn (string $agent) => $this->postJson('/api/v1/internal/login-events', ['email' => $user->email, 'success' => true, 'ip' => '192.0.2.42', 'user_agent' => $agent], ['X-Internal-Notification-Secret' => 'test-secret'])->assertOk();
        $phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
        $signIn($phone);
        $signIn($phone);
        $this->assertSame(0, $this->sentTimes($user->email, 'New sign-in to your Mecarvi account'));
        $signIn($request->userAgent());
        $signIn($request->userAgent());
        $this->assertSame(1, $this->sentTimes($user->email, 'New sign-in to your Mecarvi account'));
        $this->has($this->mail($user->email, 'New sign-in to your Mecarvi account'), $where);
        $this->actingAs($user);
        $a = Models\EcommerceAddress::create(['user_id' => $user->id, 'type' => 'shipping', 'first_name' => 'Marcus', 'last_name' => 'Thomas', 'country' => 'United States', 'state' => 'GA', 'city' => 'Atlanta', 'postal_code' => '30303', 'address_line_1' => '100 Sample Avenue']);
        $a->delete();
        $this->has($this->mail($user->email, 'An address has been deleted from your Mecarvi account'), ['100 Sample Avenue']);
        $c = Models\EcommercePaymentMethod::create(['user_id' => $user->id, 'provider' => 'stripe', 'provider_payment_method_id' => 'pm_' . Str::random(8), 'brand' => 'visa', 'last4' => '0186', 'exp_month' => 8, 'exp_year' => 2027]);
        $c->delete();
        $this->has($this->mail($user->email, 'A payment method was removed from your Mecarvi account'), ['Visa ending in 0186']);
    }

    public function test_the_remaining_reward_emails(): void
    {
        $user = $this->user();
        $v = Models\EcommerceVoucher::create(['code' => 'MCV-' . Str::upper(Str::random(8)), 'user_id' => $user->id, 'holder_type' => 'customer', 'holder_name' => 'Marcus Thomas', 'holder_email' => $user->email, 'amount' => 25, 'balance' => 10, 'status' => 'active', 'usage_type' => 'multi', 'issued_at' => now(), 'expires_at' => now()->subDays(2), 'currency' => 'USD']);
        \App\Services\VoucherService::syncExpired();
        $this->has($this->mail($user->email, 'Your Mecarvi voucher has expired'), [$v->code, '$10.00']);

        \App\Services\LoyaltyService::adjustPoints($user->id, 40, 'manual_added', 'Correction', null);
        \App\Services\LoyaltyService::setLock($user->id, true, 'Review');
        \App\Services\LoyaltyService::setLock($user->id, false);
        $this->has($this->mail($user->email, 'Your Mecarvi loyalty account has been re-enabled'), ['40']);
        Models\EcommerceLoyaltyTransaction::where('user_id', $user->id)->where('remaining_points', '>', 0)->update(['expiration_date' => now()->subDay()]);
        \App\Services\LoyaltyService::expireOldPoints();
        $this->has($this->mail($user->email, 'Some of your Mecarvi loyalty points have expired'), ['40', 'You can earn new points'], ['remaining points are available']);
        $tiers = collect(\App\Services\LoyaltyService::getSettings()['tiers'] ?? \App\Services\LoyaltyService::defaultTiers())->sortBy('min_points')->values();
        $need = (int) $tiers[1]['min_points'];
        \App\Services\LoyaltyService::adjustPoints($user->id, $need, 'manual_added', 'Correction', null);
        $this->has($this->mail($user->email, \App\Support\EmailDesigns::content('loyalty_tier_upgraded', 'customer')['subject']), [$tiers[1]['name']]);
        (new \ReflectionMethod(\App\Services\LoyaltyService::class, 'checkTierDowngrade'))->invoke(null, $user, $need, 0); // as after a refunded order
        $this->has($this->mail($user->email, \App\Support\EmailDesigns::content('loyalty_tier_downgraded', 'customer')['subject']), [$tiers[0]['name'], $tiers[1]['name']]);

        $a = Models\EcommerceAffiliate::create(['user_id' => $user->id, 'affiliate_code' => 'M' . Str::upper(Str::random(8)), 'status' => 'Active', 'total_earnings' => 400, 'payout_method' => 'bank_transfer', 'payout_details' => json_encode(['bankName' => 'First Bank', 'bankDetail' => '000123454567'])]);
        $p = AffiliatePayoutService::create($user, $a->fresh(), 150, 'bank_transfer', 'First Bank - 000123454567');
        $p = $p->status === 'approved' ? $p : AffiliatePayoutService::approve($p, null);
        AffiliatePayoutService::reject($p, null, 'Requested by the affiliate');
        $this->has($this->mail($user->email, 'Your Mecarvi affiliate payout request has been cancelled'), ['$150.00', 'Requested by the affiliate', '4567'], ['000123454567']);
    }

    public function test_delivery_failed_and_payout_details_missing(): void
    {
        $buyer = $this->user();
        $order = Models\EcommerceGiftCardOrder::create(['order_number' => 'GCO-' . Str::upper(Str::random(8)), 'customer_id' => $buyer->id, 'buyer_name' => 'Marcus Thomas', 'buyer_email' => $buyer->email, 'recipient_name' => 'Jordan Lee', 'recipient_email' => 'gone-' . Str::random(6) . '@example.test',
            'giftcard_amount' => 100, 'payment_status' => 'pending', 'order_status' => 'Pending', 'delivery_method' => 'Email']);
        $order->update(['payment_status' => 'paid', 'payment_method' => 'stripe', 'card_brand' => 'visa', 'card_last4' => '0186', 'paid_at' => now()]);
        $card = \App\Services\GiftCardIssueService::issue($order->fresh(), null, null, false);
        $card->update(['status' => 'Issued — Delivery Failed']);
        $this->has($this->mail($buyer->email, \App\Support\EmailDesigns::content('gift_card_delivery_failed', 'customer')['subject']), ['Jordan Lee', $order->recipient_email, $order->order_number], [$card->code]);

        $a = Models\EcommerceAffiliate::create(['user_id' => $buyer->id, 'affiliate_code' => 'M' . Str::upper(Str::random(8)), 'status' => 'Active', 'total_earnings' => 400]);
        $admin = $this->user('Anna Thomas', ['role' => 'super_admin']);
        $request = \Illuminate\Http\Request::create('/', 'POST', ['method' => 'paypal']);
        $request->setUserResolver(fn () => $admin);
        $this->assertSame(200, app(\App\Http\Controllers\Api\Ecommerce\EcommerceAffiliatePayoutController::class)->notifyAddPayoutMethod($request, $a->id)->status());
        $this->has($this->mail($buyer->email, \App\Support\EmailDesigns::content('affiliate_payout_info_required', 'customer')['subject']), ['PayPal', 'Not provided', $a->affiliate_code]);
    }

    public function test_store_credit(): void
    {
        $user = $this->user();
        \App\Services\VaultEmails::credit('store_credit_issued', $user, 50, 'Courtesy credit', 'SC-ISS-T1', 125, ['expiry_date' => null]);
        $this->has($this->mail($user->email, 'Store Credit has been issued to your Mecarvi Vault'), ['+$50.00', '$125.00', 'SC-ISS-T1', 'Courtesy credit', 'does not expire'], ['before the expiration date']);
        \App\Services\VaultEmails::credit('store_credit_reversed', $user, 125, 'Store credit voided', 'SC-REV-T1', 0, ['reason' => 'Account closed']);
        $this->has($this->mail($user->email, 'Your Store Credit transaction has been reversed'), ['125.00', '$0.00', 'SC-REV-T1', 'Account closed'], ['Original transaction']);
    }
}
