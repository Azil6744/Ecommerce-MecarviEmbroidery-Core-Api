<?php

namespace Tests\Feature;

use App\Models\EcommerceCoupon;
use App\Models\EcommerceOrder;
use App\Models\EcommerceWalletTransaction;
use App\Models\EmailTemplate;
use App\Models\SiteSetting;
use App\Models\StorePickupLocation;
use App\Models\User;
use App\Services\MecarviCashService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The production, pickup, delivery, Mecarvi Vault and Mecarvi Cash emails, sent by the real actions with the real values. */
class OrderVaultEmailsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response([], 500));
        config(['mail.default' => 'array', 'services.internal_notifications.secret' => 'test-secret']);
        Carbon::setTestNow('2027-01-04 15:00:00'); // Monday, 10:00 AM in New York
        $this->customer = User::factory()->create(['name' => 'Marcus Johnson', 'email' => 'buyer@example.test', 'wallet_balance' => 100]);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'email' => 'boss@example.test']);
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $this->admin->assignRole('super_admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin()
    {
        app('auth')->forgetGuards();
        $token = $this->admin->createToken('t')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function order(string $status, array $more = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($more + [
            'user_id' => $this->customer->id, 'order_number' => 'ORD-2026-203892', 'subtotal' => 95, 'total_amount' => 95, 'payment_status' => 'paid', 'payment_method' => 'card', 'status' => $status,
            'customer_name' => 'Marcus Johnson', 'customer_email' => 'buyer@example.test', 'order_date' => '2026-12-22 15:00:00',
            'shipping_address' => json_encode(['name' => 'Marcus Johnson', 'street' => '456 Sample Street', 'suite' => 'Apt 2', 'city' => 'Brooklyn', 'state' => 'NY', 'zip' => '11201', 'country' => 'United States', 'phone' => '(678) 555-0198']),
        ]);
        $order->items()->create(['product_name' => 'Polo', 'product_sku' => 'P', 'quantity' => 6, 'unit_price' => 15, 'total_price' => 90]);

        return $order;
    }

    private function to(EcommerceOrder $order, string $status, array $data = [])
    {
        return $this->admin()->putJson("/api/ecommerce/admin/orders/{$order->id}/status", $data + ['status' => $status, 'note' => 'Step done.'])->assertOk();
    }

    /** The text of the last email with this subject. */
    private function mail(string $subject): string
    {
        $all = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->filter(fn ($e) => $e->getTo()[0]->getAddress() !== 'boss@example.test')->values();
        $found = $all->last(fn ($e) => $e->getSubject() === $subject);
        $this->assertNotNull($found, "No \"{$subject}\". Sent: " . $all->map(fn ($e) => $e->getSubject())->implode(' / '));
        $this->assertStringNotContainsString('{{', $found->getHtmlBody());
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace(['/<style.*?<\/style>/s', '/<(br|\/td|\/tr|\/div|\/p|\/h1)[^>]*>/'], [' ', ' '], $found->getHtmlBody())))));
        if ($file = getenv('MAIL_TEXTS')) {
            file_put_contents($file, "## {$subject}\n{$text}\n\n", FILE_APPEND);
        }

        return $text;
    }

    private function subjects(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
    }

    private function has(string $text, array $parts, array $not = []): void
    {
        $plain = fn (string $s) => str_replace([':', '−'], ['', '-'], $s); // the designs put names and values apart
        $text = $plain($text);
        foreach ($parts as $p) {
            $this->assertStringContainsString($plain($p), $text);
        }
        foreach ($not as $p) {
            $this->assertStringNotContainsString($plain($p), $text);
        }
    }

    public function test_production_emails(): void
    {
        SiteSetting::firstOrCreate([])->update(['turnaround_settings' => json_encode([['id' => 1, 'name' => 'Standard Production', 'production_time_value' => '3-5', 'production_time_unit' => 'Business Days']])]);
        $order = $this->order('processing', ['metadata' => ['turnaround_time' => 'Standard Production', 'turnaround_time_id' => 1], 'estimated_delivery_at' => '2027-01-14']);
        $this->to($order, 'in_production');
        $this->has($this->mail('Your Mecarvi order is now in production'), ['ORD-2026-203892', 'Order date: Dec 22, 2026', 'In production', 'Production started on: Jan 4, 2027', 'Estimated completion: Jan 11, 2027']);
        Carbon::setTestNow('2027-01-08 15:00:00');
        $this->to($order, 'production_complete');
        $this->has($this->mail('Your Mecarvi order has completed production'), ['Production completed', 'Jan 8, 2027', 'Fulfillment method: Shipping', 'Preparing for shipment', 'once your order has shipped']);

        // No turnaround was chosen: the estimate is left out, nothing is made up.
        $pickup = $this->order('processing', ['order_number' => 'ORD-2026-2', 'shipping_method' => 'Store Pickup']);
        $this->to($pickup, 'in_production');
        $this->has($this->mail('Your Mecarvi order is now in production'), ['ORD-2026-2'], ['Estimated completion']);
        $this->to($pickup, 'production_complete');
        $this->has($this->mail('Your Mecarvi order has completed production'), ['Store Pickup', 'Preparing for pickup', 'once your order is ready for pickup'], ['shipped', 'shipment']);
    }

    public function test_a_later_date_sends_the_delay_email(): void
    {
        $order = $this->order('in_production', ['estimated_delivery_at' => '2027-01-08']);
        $this->to($order, 'on_hold', ['hold_reason' => 'Quality Issue', 'note' => 'Checking.', 'next_action' => 'Internal Review', 'resolution_type' => 'until_further_notice', 'customer_action_required' => false, 'notify_email' => true]);
        $this->to($order, 'in_production', ['release_outcome' => 'Hold Released – Revised Timeline', 'release_reason' => 'Issue resolved internally.', 'note' => 'Additional time is required for quality checks.', 'revised_delivery_date' => '2027-01-15', 'notify_email' => true]);
        $this->has($this->mail('Production delay for your Mecarvi order'), ['Production delayed', 'Original estimated delivery Jan 8, 2027', 'Revised estimated delivery Jan 15, 2027', 'Additional time is required for quality checks.', 'Entire order'], ['New estimated delivery']);
    }

    private function tracking(array $more = []): array
    {
        return $more + ['tracking_carrier' => 'UPS', 'tracking_number' => '1Z0000000000000001', 'shipment_method' => 'UPS Ground', 'ship_from' => 'Store', 'ship_to' => "Marcus Johnson\n456 Sample Street\nBrooklyn, NY 11201\nUnited States\n(678) 555-0198",
            'estimated_delivery_at' => '2027-01-07', 'notify_customer' => true, 'notify_delivery' => true, 'notify_channels' => ['email']];
    }

    public function test_delivery_emails(): void
    {
        $order = $this->order('preparing_for_shipment');
        $this->to($order, 'shipped', $this->tracking(['more_tracking_numbers' => ['1Z0000000000000002'], 'signature_required' => true, 'window_from' => '12:00', 'window_to' => '16:00', 'items_shipped' => 6]));
        $this->has($this->mail('Your Mecarvi order has shipped'), ['Shipped on: Jan 4, 2027', 'Estimated delivery: Jan 7, 2027', 'UPS Ground', 'Package 1 of 2', '1Z0000000000000001', 'Package 2 of 2', '1Z0000000000000002', 'Signature required', 'Brooklyn, NY 11201', '6 of 6'], ['555-0198', 'UPS UPS']);

        Carbon::setTestNow('2027-01-07 13:20:00');
        $this->to($order, 'out_for_delivery');
        $this->has($this->mail('Your Mecarvi order is out for delivery'), ['Jan 7, 2027 at 8:20 AM ET', 'Thursday, Jan 7, 2027', '12 PM–4 PM ET', '2 of 2 packages out for delivery', 'Someone must be available to sign']);

        $order->update(['estimated_delivery_at' => '2027-01-08']);
        Carbon::setTestNow('2027-01-07 19:35:00');
        $this->to($order, 'delivery_exception', ['note' => 'No one was available to sign for delivery.']);
        $this->has($this->mail('Delivery attempt unsuccessful for your Mecarvi order'), ['Jan 7, 2027 at 2:35 PM ET', 'No one was available to sign for delivery.', '2 of 2', 'Friday, Jan 8, 2027', 'Please ensure someone is available to sign']);

        $this->to($order, 'returned_to_sender', ['note' => 'A signature could not be obtained.']);
        $this->has($this->mail('Your Mecarvi order is returning to sender'), ['Return initiated Jan 7, 2027 at 2:35 PM ET', 'A signature could not be obtained.', '2 of 2 packages returning'], ['Estimated return to sender']);
        Carbon::setTestNow('2027-01-15 15:30:00');
        $this->to($order, 'returned_to_sender_received');
        $this->has($this->mail('Your Mecarvi order has been returned to sender'), ['Jan 7, 2027', 'Friday, Jan 15, 2027', '10:30 AM ET', '2 of 2']);
    }

    public function test_one_package_without_signature(): void
    {
        $order = $this->order('preparing_for_shipment');
        $this->to($order, 'shipped', $this->tracking());
        $this->has($this->mail('Your Mecarvi order has shipped'), ['Package 1 of 1'], ['Signature required', 'Items shipped']);
        $this->to($order, 'delivery_exception', ['note' => 'The address could not be found.']);
        $this->has($this->mail('Delivery attempt unsuccessful for your Mecarvi order'), ['The address could not be found.', 'Check the carrier'], ['sign for delivery']);

        // A later date for the same parcel.
        Carbon::setTestNow('2027-01-06 15:15:00');
        $this->admin()->putJson("/api/ecommerce/admin/orders/{$order->id}/tracking", $this->tracking(['estimated_delivery_at' => '2027-01-11']))->assertOk();
        $this->has($this->mail('Your Mecarvi order delivery has been delayed'), ['Thursday, Jan 7, 2027', 'Monday, Jan 11, 2027', 'Jan 6, 2027 at 10:15 AM ET', '1 of 1 package affected'], ['Reason for delay']);
    }

    public function test_delivered_email_and_its_coupon(): void
    {
        $order = $this->order('out_for_delivery');
        $data = ['delivery_date' => '2027-01-04', 'delivery_time' => '09:35', 'delivered_at' => '2027-01-04T14:35:00Z', 'delivered_by' => 'UPS', 'delivery_confirmation' => 'confirmed', 'signed_by' => 'Marcus Johnson', 'packages_delivered' => 2];
        $this->to($order, 'delivered', $data);
        $this->has($this->mail('Your Mecarvi order has been delivered'), ['Monday, Jan 4, 2027', '9:35 AM ET', '2 of 2', 'Signed for by', '456 Sample Street Apt 2 Brooklyn, NY 11201 United States'], ['THANKYOU5', 'YOUR NEXT ORDER', '555-0198']);

        EcommerceCoupon::create(['code' => 'THANKYOU5', 'title' => 'Thanks', 'discount_type' => 'percentage', 'discount_value' => 7.5, 'is_active' => true]);
        unset($data['signed_by'], $data['packages_delivered']);
        $this->to($this->order('out_for_delivery', ['order_number' => 'ORD-2026-3']), 'delivered', $data);
        $this->has($this->mail('Your Mecarvi order has been delivered'), ['7.5% OFF', 'THANKYOU5'], ['Signed for by', 'Packages delivered']);
        EcommerceCoupon::query()->update(['is_active' => false]);
        $this->to($this->order('out_for_delivery', ['order_number' => 'ORD-2026-4']), 'delivered', $data);
        $this->has($this->mail('Your Mecarvi order has been delivered'), ['ORD-2026-4'], ['THANKYOU5']);
    }

    public function test_pickup_emails_and_their_deadline(): void
    {
        $week = array_fill_keys(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], ['open' => '09:00 AM', 'close' => '06:00 PM', 'status' => 'open']) + ['Saturday' => ['open' => '10:00 AM', 'close' => '03:30 PM', 'status' => 'open'], 'Sunday' => ['open' => '', 'close' => '', 'status' => 'closed']];
        $store = StorePickupLocation::create(['name' => 'Downtown counter', 'code' => 'DT', 'address' => '123 Example Avenue, New York, NY 10001', 'status' => true, 'weekly_schedule' => $week]);
        $order = $this->order('preparing_for_shipment', ['pickup_location_id' => $store->id, 'shipping_method' => 'Store Pickup']);
        $this->to($order, 'ready_for_pickup');
        $this->has($this->mail('Your Mecarvi order is ready for pickup'), ['Ready on: Jan 4, 2027', 'Pick up by: Jan 11, 2027', 'Downtown counter', '123 Example Avenue', 'Mon–Fri: 9 AM–6 PM', 'Sat: 10 AM–3:30 PM', 'Sun: Closed']);

        $sent = fn (string $s) => count(array_keys($this->subjects(), $s, true));
        [$reminder, $overdue] = ['Reminder: Your Mecarvi order is ready for pickup', 'Your Mecarvi order pickup is overdue'];
        foreach (['2027-01-04' => [0, 0], '2027-01-07' => [0, 0], '2027-01-08' => [1, 0], '2027-01-10' => [1, 0], '2027-01-13' => [1, 0], '2027-01-14' => [1, 1], '2027-01-16' => [1, 1]] as $day => $counts) {
            Carbon::setTestNow($day . ' 16:00:00');
            $this->artisan('emails:send-reminders')->assertSuccessful();
            $this->assertSame($counts, [$sent($reminder), $sent($overdue)], $day);
        }
        $this->has($this->mail($reminder), ['Monday, Jan 11, 2027', '3 days remaining', 'Ready since: Jan 4, 2027']);
        $this->has($this->mail($overdue), ['3 days overdue', 'Pickup deadline: Jan 11, 2027']);

        $this->to($order, 'picked_up');
        $this->has($this->mail('Your Mecarvi order has been picked up'), ['Picked up', 'Jan 16, 2027 at 11:00 AM ET', '6 of 6'], ['Picked up by']);

        // A hold time of the store itself.
        $store->update(['order_hold_duration' => '2 weeks']);
        $this->to($this->order('preparing_for_shipment', ['order_number' => 'ORD-2026-5', 'pickup_location_id' => $store->id, 'shipping_method' => 'Store Pickup']), 'ready_for_pickup');
        $this->has($this->mail('Your Mecarvi order is ready for pickup'), ['Pick up by: Jan 30, 2027']);
    }

    public function test_mecarvi_cash_emails(): void
    {
        $order = $this->order('processing');
        WalletService::adjustWallet($this->customer->id, 40, 'debit', 'Payment for order', $order->order_number);
        $row = EcommerceWalletTransaction::latest('id')->first();
        $this->assertMatchesRegularExpression('/^MC-2027-\d{6}$/', $row->transaction_number);
        $this->has($this->mail('Your Mecarvi Cash has been redeemed'), ['-$40.00 USD', '$60.00 USD', $row->transaction_number, 'Jan 4, 2027', 'Redemption', 'Completed', 'ORD-2026-203892', '$95.00']);

        WalletService::adjustWallet($this->customer->id, 50, 'deposit', 'Wallet top-up', 'TOPUP-1', true, ['category' => 'topup']);
        $this->has($this->mail('Mecarvi Cash has been credited to your Vault'), ['+$50.00 USD', '$110.00 USD', EcommerceWalletTransaction::latest('id')->first()->transaction_number, 'Deposit']);

        $res = $this->admin()->postJson("/api/v1/admin/mecarvi-cash/{$this->customer->id}/adjust", ['amount' => -10, 'reason' => 'Balance correction', 'notify_customer' => true]);
        $this->assertSame(200, $res->status(), $res->content());
        $row = EcommerceWalletTransaction::latest('id')->first();
        $this->assertMatchesRegularExpression('/^WAD-\d{7}$/', $row->reference_id);
        $this->has($this->mail('Your Mecarvi Cash balance has been adjusted'), ['$110.00 USD', '-$10.00 USD', '$100.00 USD', $row->reference_id, 'Balance decrease', 'Balance correction']);

        WalletService::adjustWallet($this->customer->id, 20, 'Refund credit', 'Refund for returned order', (string) $order->id, true, ['reason' => 'Wrong size', 'refund_reference' => '#RTN-2027-11111']);
        $this->has($this->mail('Your Mecarvi Cash refund has been credited'), ['+$20.00 USD', '$120.00 USD', 'Order refund', 'RTN-2027-11111', 'Wrong size', 'ORD-2026-203892', '$95.00'], ['#RTN']);
    }

    public function test_vault_emails(): void
    {
        $account = MecarviCashService::account($this->customer);
        $url = "/api/v1/admin/mecarvi-cash/{$this->customer->id}";
        $body = ['effective' => 'immediately', 'funds_action' => 'void'];
        $this->admin()->postJson("$url/disable", $body + ['reason' => 'Suspected Fraud'])->assertOk();
        $this->has($this->mail('Your Mecarvi Vault has been disabled'), ['Disabled', $account->vault_number, 'Suspected Fraud', 'once the review is complete', 'The remaining balances were removed from your Vault.', 'Jan 4, 2027'], ['remain in your Vault']);
        $this->admin()->postJson("$url/enable")->assertOk();
        $this->has($this->mail('Your Mecarvi Vault has been re-enabled'), ['Active', $account->vault_number, 'Jan 4, 2027']);

        WalletService::adjustWallet($this->customer->id, 30, 'credit', 'Gift', 'G1', false);
        $this->admin()->postJson("$url/disable", $body + ['reason' => 'Account Closure'])->assertOk();
        $this->has($this->mail('Your Mecarvi Vault has been permanently closed'), ['Closed', 'Account Closure', '$30.00 USD', '$0.00 USD', 'Jan 4, 2027']);
    }

    public function test_a_new_account_gets_two_emails(): void
    {
        $body = ['name' => 'Nora Lane', 'email' => 'nora@example.test', 'audience' => 'customer'];
        $this->postJson('/api/v1/internal/notifications/user-registered', $body)->assertStatus(401);
        $this->postJson('/api/v1/internal/notifications/user-registered', $body, ['X-Internal-Notification-Secret' => 'test-secret'])->assertOk();
        $user = User::where('email', 'nora@example.test')->sole();
        $this->has($this->mail('Your Mecarvi Vault is open and active'), ['Hi Nora,', 'Active', MecarviCashService::account($user)->vault_number, 'Jan 4, 2027', '$0.00 USD']);
        $subjects = $this->subjects();
        $this->assertCount(2, $subjects);
        $this->postJson('/api/v1/internal/notifications/user-registered', $body, ['X-Internal-Notification-Secret' => 'test-secret'])->assertOk();
        $this->assertSame(1, count(array_keys($this->subjects(), 'Your Mecarvi Vault is open and active', true)));
    }

    public function test_the_admin_can_change_the_words(): void
    {
        app(\App\Services\EmailNotificationService::class)->ensureDefaultTemplates();
        foreach (['order_shipped' => 'Your order has shipped', 'order_refunded' => 'Need assistance?'] as $event => $text) {
            $t = EmailTemplate::where('event_key', $event)->where('audience', 'customer')->sole();
            $this->assertStringContainsString($text, $t->body_text . $t->footer_text);
        }
        $t = EmailTemplate::where('event_key', 'order_shipped')->where('audience', 'customer')->sole();
        $body = ['subject' => 'On its way: {{order_number}}', 'heading' => 'Parcel sent', 'body_text' => str_replace(['Your order has shipped and is on its way to you.', 'Items shipped:'], ['We sent your parcel today.', 'Pieces:'], $t->body_text), 'button_text' => 'See it'];
        $this->admin()->putJson("/api/v1/admin/email/templates/{$t->id}", $body)->assertOk();
        $this->to($this->order('preparing_for_shipment'), 'shipped', $this->tracking(['items_shipped' => 6]));
        $this->has($this->mail('On its way: ORD-2026-203892'), ['Parcel sent', 'We sent your parcel today.', 'Pieces', '6 of 6', '1Z0000000000000001']);
    }
}
