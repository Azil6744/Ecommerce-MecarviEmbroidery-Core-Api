<?php

namespace Tests\Feature;

use App\Models;
use App\Models\User;
use App\Services\DisputeCaseService;
use App\Services\MecarviCashService;
use App\Support\CustomerEmailTriggers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Every action sends its own email, once: the actions the other email tests do not go through. */
class EmailTriggersTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response([], 500));
        config(['mail.default' => 'array']);
        Carbon::setTestNow('2027-01-04 15:00:00');
        $this->customer = User::factory()->create(['name' => 'Marcus Johnson', 'email' => 'buyer@example.test']);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'email' => 'boss@example.test']);
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $this->admin->assignRole('super_admin');
        CustomerEmailTriggers::$enabled = true;
    }

    protected function tearDown(): void
    {
        CustomerEmailTriggers::$enabled = false;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin()
    {
        app('auth')->forgetGuards();
        $token = $this->admin->createToken('t')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    /** The customer's emails since the last look, by event. */
    private function sent(): array
    {
        $rows = Models\EmailNotificationLog::where('recipient_email', 'buyer@example.test')->where('id', '>', $this->last)->orderBy('id')->get();
        $this->last = (int) ($rows->max('id') ?: $this->last);
        foreach ($rows as $row) {
            $this->assertSame('sent', $row->status, $row->event_key . ': ' . $row->error_message);
        }

        return $rows->pluck('event_key')->all();
    }

    private int $last = 0;

    private function order(string $status, array $more = []): Models\EcommerceOrder
    {
        $order = Models\EcommerceOrder::create($more + [
            'user_id' => $this->customer->id, 'order_number' => Models\EcommerceOrder::generateOrderNumber(), 'subtotal' => 95, 'total_amount' => 95, 'payment_status' => 'paid', 'payment_method' => 'card', 'status' => $status,
            'customer_name' => 'Marcus Johnson', 'customer_email' => 'buyer@example.test', 'order_date' => now(), 'shipping_address' => json_encode(['street' => '456 Sample Street', 'city' => 'Brooklyn', 'state' => 'NY', 'zip' => '11201']),
        ]);
        $order->items()->create(['product_name' => 'Polo', 'product_sku' => 'P', 'quantity' => 6, 'unit_price' => 15, 'total_price' => 90]);

        return $order;
    }

    private function remind(): array
    {
        $this->artisan('emails:send-reminders')->assertSuccessful();

        return $this->sent();
    }

    public function test_intake(): void
    {
        $intake = Models\OrderIntake::create(['order_number' => 'ORD-1', 'order_type' => 'Embroidery', 'order_date' => '2027-01-04', 'status' => 'Pending', 'customer' => ['name' => 'Marcus Johnson', 'email' => 'buyer@example.test'], 'items' => [['title' => 'Polo', 'receivedQty' => 3, 'pickedUpQty' => 3]], 'drop_off' => [], 'pick_up' => []]);
        $this->assertSame([], $this->sent());
        $intake->update(['drop_off' => ['customerSignature' => 'x', 'byStaff' => 'Anna']]);
        $this->assertSame(['intake_drop_off'], $this->sent());
        $intake->update(['pick_up' => ['customerSignature' => 'x', 'byStaff' => 'Anna']]);
        $this->assertSame(['intake_pick_up'], $this->sent());
        $intake->update(['priority_status' => 'High']);
        $this->assertSame([], $this->sent());
    }

    public function test_product_reports(): void
    {
        foreach (['Resolved' => 'resolved', 'Dismissed' => 'denied', 'Closed' => 'closed'] as $status => $event) {
            $r = Models\ProductReport::create(['user_id' => $this->customer->id, 'issue' => 'Defect', 'description' => 'Torn', 'status' => 'Pending', 'report_code' => 'REP-' . $event, 'customer_name' => 'Marcus Johnson', 'customer_email' => 'buyer@example.test', 'product_name' => 'Polo']);
            $this->sent();
            $r->update(['admin_feedback' => ['history' => [['id' => 'a' . $event, 'message' => 'We are looking at it.']]]]);
            $this->assertSame(['product_report_response'], $this->sent());
            $r->update(['status' => $status]);
            $this->assertSame(['product_report_' . $event], $this->sent());
        }
    }

    public function test_downloads(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $f = Models\EcommerceCustomerFile::create(['user_id' => $this->customer->id, 'file_name' => 'logo.dst', 'file_path' => 'a/logo.dst', 'file_type' => 'dst', 'category' => 'design', 'size_bytes' => 10, 'status' => 'Active', 'expires_at' => now()->addDays(20)]);
        $this->assertSame(['download_ready'], $this->sent());
        $f->update(['file_path' => 'a/logo2.dst']);
        $this->assertSame(['download_updated'], $this->sent());
        $this->assertSame([], $this->remind());
        $this->travelTo(now()->addDays(19));
        $this->assertSame(['download_expiring'], $this->remind());
        $this->assertSame([], $this->remind());
        $this->travelTo(now()->addDays(2));
        $this->assertSame(['download_expired'], $this->remind());
    }

    public function test_disputes(): void
    {
        $service = app(DisputeCaseService::class);
        $make = fn (string $n) => Models\EcommerceDispute::create(['dispute_number' => 'DSP-' . $n, 'user_id' => $this->customer->id, 'customer_name' => 'Marcus Johnson', 'email' => 'buyer@example.test', 'status' => 'Open', 'description' => 'Wrong item', 'type' => 'Order']);
        $d = $make('1');
        $this->sent();
        $service->changeStatus($d, 'Awaiting Customer Response', $this->admin, 'Send a photo.');
        $this->assertSame(['dispute_info_required'], $this->sent());
        $this->travel(4)->days();
        $this->assertSame(['dispute_response_reminder'], $this->remind());
        Models\EcommerceDisputeMessage::create(['ecommerce_dispute_id' => $d->id, 'user_id' => $this->admin->id, 'sender_type' => 'admin', 'sender_name' => 'Anna', 'body' => 'Any news?', 'is_internal' => false]);
        $this->assertSame(['dispute_response'], $this->sent());
        Models\EcommerceDisputeMessage::create(['ecommerce_dispute_id' => $d->id, 'user_id' => $this->admin->id, 'sender_type' => 'admin', 'sender_name' => 'Anna', 'body' => 'Team only', 'is_internal' => true]);
        $this->assertSame([], $this->sent());
        foreach (['Escalated' => 'dispute_escalated', 'Resolved' => 'dispute_resolved', 'Open' => 'dispute_reopened'] as $status => $event) {
            $service->changeStatus($d->fresh(), $status, $this->admin, 'Note');
            $this->assertSame([$event], $this->sent(), $status);
        }
        foreach (array_flip((new \ReflectionClassConstant(DisputeCaseService::class, 'STATUS_EMAIL'))->getValue()) as $event => $status) {
            if (in_array($event, ['dispute_denied', 'dispute_cancelled', 'dispute_closed'], true)) {
                $service->changeStatus($make($event), $status, $this->admin, 'Note');
                $this->assertSame([$event], $this->sent(), $status);
            }
        }
    }

    public function test_proofs_and_verifications(): void
    {
        $proof = Models\EcommerceOrderProof::create(['order_id' => $this->order('awaiting_proof_approval')->id, 'reference_code' => 'PRF-1', 'proof_type' => 'digital', 'title' => 'Logo', 'version' => 'V2', 'status' => 'awaiting_approval', 'file_path' => 'p.png', 'expires_at' => now()->addDays(3)]);
        $this->sent();
        \App\Services\OrderProofRevisionService::notifyProofSent($proof);
        $this->assertSame(['order_proof_revised'], $this->sent());
        $this->travel(60)->hours();
        $this->assertSame(['order_proof_reminder'], $this->remind());
        $this->travel(1)->days();
        $this->assertSame(['order_proof_expired'], $this->remind());

        $o = $this->order('on_hold');
        Models\EcommerceOrderVerification::create(['order_id' => $o->id, 'order_number' => $o->order_number, 'user_id' => $this->customer->id, 'status' => 'pending', 'risk_level' => 'low', 'flag_reason' => 'New address', 'deadline_at' => now()->addDays(2), 'reason_title' => 'ID check']);
        $this->sent();
        $this->travel(30)->hours();
        $this->assertSame(['order_verification_reminder'], $this->remind());
    }

    public function test_orders(): void
    {
        $o = $this->order('processing', ['payment_status' => 'unpaid']);
        $route = collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with($r->getActionName(), 'AdminOrderController@updateAfterSalesStatus'));
        $call = fn (string $to) => $this->admin()->json($route->methods()[0], '/' . str_replace('{id}', $o->id, $route->uri()), ['after_sales_status' => $to, 'note' => 'Asked by phone.'])->assertOk();
        $call('cancellation_requested');
        $this->assertSame(['order_cancellation_requested'], $this->sent());
        $call('none');
        $this->assertSame(['order_cancellation_rejected'], $this->sent());
        $call('cancellation_requested');
        $this->sent();
        $this->admin()->putJson("/api/ecommerce/admin/orders/{$o->id}/status", ['status' => 'cancelled', 'cancellation_reason' => 'Duplicate Order', 'note' => 'As asked.', 'refund_action' => 'none', 'notify_email' => true])->assertOk();
        $this->assertSame(['order_cancellation_approved'], $this->sent());

        $o = $this->order('processing');
        $this->admin()->putJson("/api/ecommerce/admin/orders/{$o->id}/status", ['status' => 'on_hold', 'hold_reason' => 'Awaiting Artwork / Design Changes', 'note' => 'Send it.', 'next_action' => 'Awaiting Artwork', 'resolution_type' => 'until_further_notice', 'customer_action_required' => true, 'customer_action' => 'Send the artwork.', 'notify_email' => true])->assertOk();
        $this->assertSame(['order_artwork_required'], $this->sent());

        $this->order('delivered', ['delivered_at' => now()]);
        $this->travel(8)->days();
        $this->assertSame(['order_review_request'], $this->remind());
        $this->assertSame([], $this->remind());
    }

    public function test_return_deadline(): void
    {
        $o = $this->order('delivered', ['after_sales_status' => 'return_requested']);
        Models\EcommerceReturn::create(['return_number' => 'RTN-1', 'user_id' => $this->customer->id, 'order_id' => $o->id, 'order_number' => $o->order_number, 'customer_name' => 'Marcus Johnson', 'reason' => 'Size', 'return_items' => [], 'status' => 'approved', 'refund_amount' => 10, 'return_window_deadline' => now()->addDays(2)]);
        $this->sent();
        $this->assertSame(['customer_return_deadline_reminder'], $this->remind());
        $this->travel(3)->days();
        $this->assertSame(['customer_return_deadline_expired'], $this->remind());
    }

    public function test_store_credit_ticket_escalation_and_rewards(): void
    {
        MecarviCashService::account($this->customer);
        $r = $this->admin()->postJson("/api/v1/admin/mecarvi-cash/{$this->customer->id}/store-credit", ['amount' => 20, 'reason' => 'Courtesy', 'validity' => 'none', 'notify_customer' => true]);
        $this->assertSame(200, $r->status(), $r->content());
        $this->assertSame(['store_credit_issued'], $this->sent());

        $t = Models\EcommerceTicket::create(['ticket_number' => 'SUP-1', 'user_id' => $this->customer->id, 'customer_name' => 'Marcus Johnson', 'contact_email' => 'buyer@example.test', 'subject' => 'Help', 'category' => 'other', 'priority' => 'medium', 'status' => 'open', 'message' => 'Hi']);
        $this->assertSame(['ticket_created'], $this->sent());
        app(\App\Services\SupportTicketService::class)->changeStatus($t->fresh(), 'waiting_customer', $this->admin);
        $this->assertSame(['ticket_info_required'], $this->sent());
        $this->travel(4)->days();
        $this->assertSame(['ticket_response_reminder'], $this->remind());

        // A sign-up reward that is taken back before it was approved.
        $friend = User::factory()->create();
        Models\EcommerceReferralCommission::create(['referrer_id' => $this->customer->id, 'referred_id' => $friend->id, 'source_type' => 'signup', 'status' => 'pending', 'commission_percentage' => 0, 'commission_amount' => 5]);
        $this->assertSame([], $this->sent());
        \App\Services\AffiliateCommissionService::resetFirstPurchaseIfNone($this->customer->id, $friend->id);
        $this->assertSame(['affiliate_commission_denied'], $this->sent());
    }
}
