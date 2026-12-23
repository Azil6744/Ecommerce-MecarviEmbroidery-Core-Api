<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceReferralCommission;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReturn;
use App\Models\EcommerceWalletTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Returns & refunds spec, step 1: no money leaves before inspection, and never twice. */
class ReturnRefundPayoutSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private EcommerceOrder $order;
    private array $admin;
    private int $stripeStatus = 200;
    private array $stripeBody = ['id' => 're_1', 'status' => 'succeeded'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.stripe.com')) {
                return Http::response($this->stripeBody, $this->stripeStatus);
            }

            return Http::response(['success' => false], 500); // Central Auth unreachable: local wallet is used
        });
        config(['services.stripe.key' => 'pk_test_' . str_repeat('a1B2', 8), 'services.stripe.secret' => 'sk_test_' . str_repeat('a1B2', 8)]);

        $this->customer = User::factory()->create(['email' => 'buyer@example.com', 'wallet_balance' => 0]);
        $this->order = EcommerceOrder::create([
            'user_id' => $this->customer->id, 'order_number' => 'ORD-RR-1', 'subtotal' => 100, 'total_amount' => 110,
            'payment_status' => 'paid', 'payment_method' => 'card', 'status' => 'completed', 'customer_name' => 'Buyer',
            'customer_email' => 'buyer@example.com', 'customer_phone' => '1', 'order_date' => now(),
        ]);
        $this->order->items()->create([
            'product_name' => 'Hoodie', 'product_sku' => 'H1', 'quantity' => 2, 'unit_price' => 50, 'total_price' => 100,
        ]);

        $user = User::factory()->create(['role' => 'super_admin']);
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $user->assignRole('super_admin');
        $this->admin = $this->headersFor($user);
    }

    private function headersFor(User $user): array
    {
        $token = $user->createToken('t')->plainTextToken;

        return ['Authorization' => 'Bearer ' . $token, 'X-Central-Auth-Token' => $token];
    }

    private function makeReturn(array $extra = []): EcommerceReturn
    {
        return EcommerceReturn::create($extra + [
            'user_id' => $this->customer->id, 'order_id' => $this->order->id, 'order_number' => 'ORD-RR-1',
            'return_number' => '#RTN-T-' . random_int(1, 999999), 'reason' => 'Wrong size', 'status' => 'pending',
            'refund_amount' => 50, 'refund_origin' => 'return_refund',
            'return_items' => [['order_item_id' => $this->order->items()->first()->id, 'quantity' => 1, 'price' => 50]],
        ]);
    }

    private function inspected(array $extra = []): EcommerceReturn
    {
        return $this->makeReturn($extra + ['status' => 'inspection', 'received_at' => now(), 'inspection_condition' => 'Good']);
    }

    private function claim(array $extra = []): EcommerceReturn
    {
        return $this->makeReturn($extra + ['refund_origin' => 'direct_refund', 'claim_type' => 'incorrect_amount_charged', 'refund_amount' => 5]);
    }

    private function approve(EcommerceReturn $r, array $body)
    {
        return $this->withHeaders($this->admin)->postJson("/api/ecommerce/admin/refunds/{$r->id}/approve", $body);
    }

    private function walletTotal(): float
    {
        return (float) EcommerceWalletTransaction::where('user_id', $this->customer->id)->sum('amount');
    }

    private function submitClaim(array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->headersFor($this->customer))->postJson('/api/ecommerce/returns', $extra + [
            'order_id' => $this->order->id, 'refund_origin' => 'direct_refund', 'claim_type' => 'incorrect_amount_charged',
            'reason' => 'Incorrect amount charged', 'customer_explanation' => 'Charged 5 too much', 'refund_amount' => 5,
        ]);
    }

    public function test_customer_cannot_ask_for_a_refund_without_a_return(): void
    {
        $this->submitClaim()->assertStatus(422)->assertJson(['code' => 'return_required']);
        $this->submitClaim(['refund_origin' => 'anything_else'])->assertStatus(422);
        $this->assertSame(0, EcommerceReturn::count());

        // An older direct claim does not lock the order's items.
        $this->claim();
        $this->submitClaim(['refund_origin' => 'return_refund', 'refund_amount' => 100, 'resolution' => 'wallet',
            'return_items' => [['order_item_id' => $this->order->items()->first()->id, 'quantity' => 2]]])->assertCreated();
        $return = EcommerceReturn::latest('id')->first();
        // A claim type sent with a return is ignored.
        $this->assertSame(['return_refund', null, 'wallet', 'pending'], [$return->refund_origin, $return->claim_type, $return->resolution, $return->status]);
        $this->assertEquals(0.0, $this->walletTotal());
    }

    public function test_return_refund_needs_receipt_then_inspection(): void
    {
        $r = $this->makeReturn();
        $body = ['approved_amount' => 50, 'refund_method' => 'wallet'];
        $url = "/api/ecommerce/admin/refunds/{$r->id}";

        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'not_received']);
        $this->postJson("$url/receive")->assertStatus(422)->assertJson(['code' => 'not_approved']);
        $this->approve($r, ['is_return_authorization' => true])->assertOk();
        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'not_received']);
        $this->postJson("$url/inspect", ['inspection_condition' => 'Good'])->assertStatus(422);
        $this->postJson("$url/receive")->assertOk();
        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'not_inspected']);
        $this->putJson("$url/status", ['status' => 'refunded'])->assertStatus(422);
        $this->assertEquals(0.0, $this->walletTotal());

        $this->postJson("$url/inspect", ['inspection_condition' => 'Good'])->assertOk();
        $this->approve($r, $body)->assertOk();
        $this->assertEquals(50.0, $this->walletTotal());
        $this->assertSame('refunded', $r->fresh()->status);

        // The full history survives the refund form's own adjustments.
        $this->assertSame(
            ['return_authorized', 'approval_notification_sent', 'item_received', 'inspection_recorded', 'refund_approved', 'return_completed'],
            array_column($r->fresh()->adjustments['audit_log'], 'action')
        );
    }

    public function test_audit_log_survives_form_adjustments_and_cannot_be_overwritten(): void
    {
        $r = $this->inspected(['adjustments' => ['audit_log' => [['action' => 'inspection_recorded']]]]);
        $this->approve($r, ['approved_amount' => 40, 'refund_method' => 'wallet', 'adjustments' => ['restockingFee' => 10, 'audit_log' => [], 'refund_payout' => ['amount' => 1]]])->assertOk();
        $adj = $r->fresh()->adjustments;
        $this->assertSame(['inspection_recorded', 'fee_adjusted', 'refund_approved', 'return_completed'], array_column($adj['audit_log'], 'action'));
        $this->assertEquals(10, $adj['restockingFee']);
        $this->assertEquals(40.0, $this->walletTotal());
    }

    public function test_refund_is_never_paid_twice(): void
    {
        $r = $this->inspected();
        $body = ['approved_amount' => 50, 'refund_method' => 'wallet'];
        $this->approve($r, $body)->assertOk();
        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'already_refunded']);

        // Not even by re-opening it first.
        $this->postJson("/api/ecommerce/admin/refunds/{$r->id}/request-info", [])->assertStatus(422);
        $this->postJson("/api/ecommerce/admin/refunds/{$r->id}/decline", ['reason' => 'x'])->assertStatus(422);
        $this->putJson("/api/ecommerce/admin/refunds/{$r->id}/status", ['status' => 'pending'])->assertStatus(422);
        $this->assertEquals(50.0, $this->walletTotal());
    }

    public function test_interrupted_refund_is_finished_without_paying_again(): void
    {
        $r = $this->inspected(['adjustments' => ['refund_payout' => [
            'amount' => 50, 'method' => 'wallet', 'split' => ['gift_card' => 0, 'voucher' => 0, 'other' => 50], 'status' => 'wallet_credited', 'reference' => null,
        ]]]);
        $this->postJson("/api/ecommerce/admin/refunds/{$r->id}/decline", ['reason' => 'x'], $this->admin)->assertStatus(422);
        $this->approve($r, ['approved_amount' => 30, 'refund_method' => 'gift_card'])->assertOk();
        $this->assertEquals(0.0, $this->walletTotal());
        $this->assertEquals(50.0, (float) $r->fresh()->approved_amount);
    }

    public function test_amount_is_capped(): void
    {
        $r = $this->inspected();
        $this->approve($r, ['approved_amount' => 51, 'refund_method' => 'wallet'])->assertStatus(422)->assertJson(['code' => 'amount_too_high']);
        // Fees must really come off.
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'wallet', 'adjustments' => ['restockingFee' => 5]])->assertStatus(422);

        // Earlier refunds on the order count: $110 paid, $90 already refunded.
        $this->makeReturn(['status' => 'refunded', 'approved_amount' => 90, 'refunded_at' => now()]);
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'wallet'])->assertStatus(422);
        $this->approve($r, ['approved_amount' => 20, 'refund_method' => 'wallet'])->assertOk();
        $this->assertEquals(20.0, $this->walletTotal());
    }

    public function test_direct_claim_pays_the_claimed_amount_or_less(): void
    {
        $c = $this->claim();
        $this->withHeaders($this->admin)->getJson("/api/ecommerce/admin/refunds/{$c->id}")
            ->assertOk()->assertJsonPath('data.refundAmount', 5)->assertJsonPath('data.requestedAmount', 5)->assertJsonPath('data.canProcessRefund', true);
        $this->approve($c, ['approved_amount' => 100, 'refund_method' => 'wallet'])->assertStatus(422)->assertJson(['code' => 'amount_too_high']);
        $this->approve($c, ['refund_method' => 'wallet'])->assertOk(); // default = claimed amount
        $this->assertEquals(5.0, $this->walletTotal());

        $c2 = $this->claim(['claim_type' => 'overpayment', 'refund_amount' => 8]);
        $this->approve($c2, ['approved_amount' => 3, 'refund_method' => 'wallet'])->assertOk();
        $this->assertEquals(8.0, $this->walletTotal());
    }

    public function test_return_approval_does_not_touch_commission_or_totals(): void
    {
        $referrer = User::factory()->create();
        $commission = EcommerceReferralCommission::create([
            'referrer_id' => $referrer->id, 'referred_id' => $this->customer->id, 'order_id' => $this->order->id,
            'order_amount' => 100, 'commission_percentage' => 10, 'commission_amount' => 10, 'status' => 'pending',
        ]);
        $r = $this->makeReturn();
        $this->approve($r, ['is_return_authorization' => true])->assertOk();
        $this->assertEquals(0.0, (float) $commission->fresh()->refunded_amount);
        $this->assertEquals(0, $this->getJson('/api/ecommerce/admin/refunds/stats')->json('lifetimeRefundTotal'));

        $r->update(['received_at' => now(), 'inspection_condition' => 'Good', 'status' => 'inspection']);
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'wallet'])->assertOk();
        $this->assertEquals(5.0, (float) $commission->fresh()->refunded_amount);
        $this->assertEquals(50, $this->getJson('/api/ecommerce/admin/refunds/stats')->json('lifetimeRefundTotal'));
    }

    public function test_failed_gateway_refund_stays_open(): void
    {
        $this->order->update(['metadata' => ['charge_id' => 'ch_123']]);
        $this->stripeStatus = 402;
        $this->stripeBody = ['error' => ['message' => 'Insufficient funds']];
        $r = $this->inspected();
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'original'])->assertStatus(422)->assertJson(['code' => 'manual_payout_required']);
        $this->assertSame('inspection', $r->fresh()->status);
        $this->assertNull($r->fresh()->refunded_at);

        // Definite decline: can be retried.
        $this->stripeStatus = 200;
        $this->stripeBody = ['id' => 're_9', 'status' => 'succeeded'];
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'original'])->assertOk();
        $this->assertSame('re_9', $r->fresh()->adjustments['refund_breakdown']['gateway_refund_id']);
    }

    public function test_unknown_gateway_outcome_is_not_retried_or_paid_another_way(): void
    {
        $this->order->update(['metadata' => ['charge_id' => 'ch_123']]);
        $this->stripeStatus = 500;
        $r = $this->inspected();
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'original'])->assertStatus(422);

        $this->stripeStatus = 200;
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'original'])->assertStatus(422)->assertJson(['code' => 'manual_payout_required']);
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'wallet'])->assertStatus(422);
        $this->assertEquals(0.0, $this->walletTotal());

        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'original', 'manual_payout_confirmed' => true, 'manual_payout_reference' => 're_manual'])->assertOk();
        $this->assertSame('manual_confirmed', $r->fresh()->adjustments['refund_breakdown']['payout_status']);
    }

    public function test_bank_transfer_and_unrefundable_payments_need_confirmation(): void
    {
        foreach (['bank_transfer', 'original'] as $method) {
            $r = $this->inspected();
            $this->approve($r, ['approved_amount' => 50, 'refund_method' => $method])->assertStatus(422)->assertJson(['code' => 'manual_payout_required']);
            $this->assertNull($r->fresh()->refunded_at);
            $this->approve($r, ['approved_amount' => 50, 'refund_method' => $method, 'manual_payout_confirmed' => true])->assertOk();
        }
    }

    public function test_replacement_creates_an_order_and_moves_no_money(): void
    {
        $r = $this->inspected();
        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'Replacement', 'notify_customer' => false])->assertOk();

        $rep = EcommerceReplacement::sole();
        $this->assertEquals(0.0, (float) $rep->replacementOrder->total_amount);
        $this->assertSame(1, (int) $rep->replacementOrder->items()->sole()->quantity);
        $r->refresh();
        $this->assertSame('completed', $r->status);
        $this->assertNull($r->refunded_at);
        $this->assertEquals(0.0, (float) $r->refund_amount);
        $this->assertEquals(0.0, $this->walletTotal());
        $this->assertEquals(0, $this->getJson('/api/ecommerce/admin/refunds/stats')->json('lifetimeRefundTotal'));

        $this->approve($r, ['approved_amount' => 50, 'refund_method' => 'wallet'])->assertStatus(422);
        $this->approve($this->makeReturn(), ['refund_method' => 'Replacement'])->assertStatus(422); // not inspected
    }
}
