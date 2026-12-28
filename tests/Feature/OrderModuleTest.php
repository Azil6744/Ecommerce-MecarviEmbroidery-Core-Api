<?php

namespace Tests\Feature;

use App\Models\Donation;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\EcommerceWalletTransaction;
use App\Models\User;
use App\Services\ReturnRefundService;
use App\Support\OrderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(fn () => Http::response([], 500));
    }

    private function user(string $role = 'customer'): User
    {
        $user = User::factory()->create(['role' => $role]);
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($role);

        return $user;
    }

    private function actAs(User $user)
    {
        app('auth')->forgetGuards();
        $token = $user->createToken('t')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function order(?User $customer, string $status = 'pending', array $extra = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($extra + [
            'order_number' => EcommerceOrder::generateOrderNumber(), 'user_id' => $customer?->id, 'customer_name' => 'Ann Lee', 'customer_email' => $customer?->email ?? 'guest@shop.test',
            'status' => $status, 'payment_status' => 'paid', 'payment_method' => 'stripe', 'total_amount' => 40, 'subtotal' => 40, 'order_date' => now(),
            'shipping_address' => json_encode(['street' => '1 A St', 'city' => 'Macon', 'state' => 'GA']),
        ]);
        $order->items()->create(['product_name' => 'Navy Cap', 'product_sku' => 'C', 'quantity' => 2, 'unit_price' => 20, 'total_price' => 40]);

        return $order;
    }

    public function test_only_the_owner_or_the_guest_with_the_key_can_open_an_order(): void
    {
        $guest = $this->order(null, 'pending', ['metadata' => ['admin_notes' => [['text' => 'STAFFNOTE']]]]);
        $url = "/api/ecommerce/payment/orders/{$guest->order_number}";
        $this->getJson($url)->assertNotFound();
        $this->getJson($url, [OrderAccess::HEADER => OrderAccess::key($this->order(null))])->assertNotFound();
        $body = $this->getJson($url, [OrderAccess::HEADER => OrderAccess::key($guest)])->assertOk()->getContent();
        $this->assertStringNotContainsString('STAFFNOTE', $body);
        $this->flushHeaders();
        $this->postJson('/api/ecommerce/payment/process', ['order_id' => $guest->id, 'payment_method' => 'stripe'])->assertNotFound();
        $this->getJson("/api/ecommerce/orders/{$guest->order_number}")->assertStatus(401);

        $owner = $this->user();
        $mine = $this->order($owner);
        $this->actAs($owner)->getJson("/api/ecommerce/payment/orders/{$mine->order_number}")->assertOk();
        $this->actAs($this->user())->getJson("/api/ecommerce/payment/orders/{$mine->order_number}")->assertNotFound();
        $this->actAs($this->user())->getJson("/api/ecommerce/orders/{$mine->id}")->assertNotFound();
    }

    public function test_cancelling_a_card_order_asks_staff_for_the_refund_once(): void
    {
        $customer = $this->user();
        $order = $this->order($customer);
        $data = $this->actAs($customer)->postJson("/api/ecommerce/orders/{$order->id}/cancel", ['reason' => 'Found a better price'])->assertOk()->json('data');
        $this->assertSame(['cancelled', 'Refund Initiated', 40.0, 'Found a better price'], [$data['status'], $data['refund_status'], (float) $data['refund_amount'], $data['cancellation_reason']]);

        $request = EcommerceReturn::where('order_id', $order->id)->sole();
        $this->assertSame(['order_cancellation', 'processing', 40.0], [$request->claim_type, $request->status, (float) $request->refund_amount]);
        $this->actAs($customer)->postJson("/api/ecommerce/orders/{$order->id}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->assertSame(1, EcommerceReturn::count());

        // Staff sends it: the order says refunded.
        $this->actAs($this->user('super_admin'))->postJson("/api/ecommerce/admin/refunds/{$request->id}/approve", ['refund_method' => 'Bank Transfer', 'approved_amount' => 40, 'manual_payout_confirmed' => true, 'manual_payout_reference' => 'BT-1'])->assertOk();
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertSame('Refunded', $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->json('data.refund_status'));
    }

    public function test_cancelling_an_unpaid_or_produced_order(): void
    {
        $customer = $this->user();
        $unpaid = $this->order($customer, 'pending', ['payment_status' => 'unpaid']);
        Donation::create(['order_id' => $unpaid->order_number, 'user_id' => $customer->id, 'donor_name' => 'x', 'donor_email' => 'x@shop.test', 'charity_name' => 'Kids', 'charity_category' => 'Children', 'payment_method_brand' => 'Visa', 'payment_method_details' => 'x', 'amount' => 5, 'status' => 'Pending']);
        $data = $this->actAs($customer)->postJson("/api/ecommerce/orders/{$unpaid->id}/cancel", ['reason' => 'x'])->assertOk()->json('data');
        $this->assertSame(['No Refund', 0.0], [$data['refund_status'], (float) $data['refund_amount']]);
        $this->assertSame(0, EcommerceReturn::count());
        $this->assertSame('Failed', Donation::sole()->status);
        $this->assertSame(0, EcommerceWalletTransaction::count());

        $made = $this->order($customer, 'in_production');
        $this->actAs($customer)->postJson("/api/ecommerce/orders/{$made->id}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->assertSame('in_production', $made->fresh()->status);
        $this->actAs($this->user())->postJson("/api/ecommerce/orders/{$made->id}/cancel", ['reason' => 'x'])->assertNotFound();
    }

    public function test_a_part_already_back_in_the_wallet_is_never_refunded_twice(): void
    {
        $order = $this->order($this->user(), 'cancelled', ['metadata' => ['refund_status' => 'Refund Initiated', 'refund_amount' => 40, 'wallet_restored_amount' => 15]]);
        $request = EcommerceReturn::create(['return_number' => 'RF-9', 'user_id' => $order->user_id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'x', 'status' => 'processing', 'refund_origin' => 'direct_refund', 'claim_type' => 'order_cancellation', 'refund_amount' => 25]);
        $this->assertEqualsWithDelta(25, ReturnRefundService::maxRefund($request), 0.01);
    }

    public function test_a_donation_counts_once_the_order_is_paid(): void
    {
        $order = $this->order($this->user(), 'pending', ['payment_status' => 'unpaid']);
        $donation = Donation::create(['order_id' => $order->order_number, 'user_id' => $order->user_id, 'donor_name' => 'x', 'donor_email' => 'x@shop.test', 'charity_name' => 'Kids', 'charity_category' => 'Children', 'payment_method_brand' => 'Visa', 'payment_method_details' => 'x', 'amount' => 5, 'status' => 'Pending']);
        $order->update(['payment_status' => 'paid']);
        $this->assertSame('Completed', $donation->fresh()->status);
    }

    public function test_the_customer_sees_only_real_values(): void
    {
        $customer = $this->user();
        $order = $this->order($customer, 'delivered', ['payment_status' => 'unpaid', 'delivered_at' => now()->subDays(5)]);
        $data = $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->assertOk()->json('data');
        $this->assertNull($data['items'][0]['color'] ?? null);
        $this->assertNull($data['items'][0]['size'] ?? null);
        $this->assertNull($data['payment_date']);
        $this->assertSame(0.0, (float) $data['amount_paid']);
        $this->assertNull($data['cancellation_reason']);
        $this->assertTrue($data['can_return']);
        $window = (int) \App\Services\ReturnSettingsService::get()['returnWindowDays'];
        $this->assertSame(now()->subDays(5)->addDays($window)->format('M d, Y'), $data['return_eligible_until']);

        $order->update(['delivered_at' => now()->subDays($window + 1)]);
        $this->assertFalse($this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->json('data.can_return'));
        $this->actAs($customer)->postJson("/api/ecommerce/orders/{$order->id}/tip", ['tip_amount' => 10])->assertStatus(422);
        $this->assertSame(40.0, (float) $order->fresh()->total_amount);
    }

    public function test_the_completed_card_counts_what_its_tab_lists(): void
    {
        $customer = $this->user();
        foreach (['completed', 'delivered', 'picked_up', 'shipped', 'cancelled'] as $status) {
            $this->order($customer, $status);
        }
        $listed = $this->actAs($customer)->getJson('/api/ecommerce/orders?status=completed&per_page=50')->json('data.data');
        $stats = $this->actAs($customer)->getJson('/api/ecommerce/orders/stats')->assertOk()->json('data');
        $this->assertCount(3, $listed);
        $this->assertSame(3, $stats['completed']);
    }

    public function test_admin_search_filters_and_revenue(): void
    {
        $admin = $this->user('super_admin');
        $visa = $this->order($this->user(), 'completed', ['metadata' => ['card_brand' => 'Visa', 'card_last_four' => '4242'], 'shipping_method' => 'Express Delivery']);
        $this->order($this->user(), 'completed', ['customer_name' => 'Bob', 'customer_email' => 'bob@example.test', 'payment_status' => 'unpaid', 'payment_method' => 'paypal', 'total_amount' => 500]);
        $list = fn (string $q) => collect($this->actAs($admin)->getJson("/api/ecommerce/admin/orders?{$q}")->assertOk()->json('data.data') ?? $this->actAs($admin)->getJson("/api/ecommerce/admin/orders?{$q}")->json('data'));
        $this->assertCount(1, $list('search=ANN'));
        $this->assertCount(2, $list('search=navy'));
        $this->assertCount(1, $list('search=' . urlencode('#' . strtolower($visa->order_number))));
        $this->assertSame([$visa->id], $list('payment=VISA')->pluck('id')->all());
        $this->assertCount(1, $list('payment=PayPal'));
        $this->assertCount(0, $list('payment=Other'));
        $this->assertSame([$visa->id], $list('fulfillment=express')->pluck('id')->all());
        $row = $list('payment=VISA')->first();
        $this->assertSame(['4242', 'Macon, GA'], [$row['card_last4'], $row['customer_location']]);
        $this->assertStringContainsString('"revenue":40', str_replace([' ', '.00', '"40'], ['', '', '40'], preg_replace('/"(total_)?revenue":"?/', '"revenue":', $this->actAs($admin)->getJson('/api/ecommerce/admin/orders/stats')->assertOk()->getContent())));
    }
}
