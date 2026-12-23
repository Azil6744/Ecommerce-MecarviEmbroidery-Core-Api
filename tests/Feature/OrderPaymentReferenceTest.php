<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Ecommerce\PaymentController;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\PaymentGateway;
use App\Models\User;
use App\Services\OrderPaymentReference;
use App\Exceptions\ReturnRefundException;
use App\Services\ReturnRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrderPaymentReferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function order(array $extra = []): EcommerceOrder
    {
        return EcommerceOrder::create($extra + [
            'order_number' => 'ORD-' . random_int(100000, 999999), 'user_id' => User::factory()->create()->id, 'customer_name' => 'x', 'customer_email' => 'x@example.test',
            'status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'stripe', 'total_amount' => 100, 'subtotal' => 100, 'order_date' => now(),
        ]);
    }

    private function gateway(string $reference): object
    {
        return new class($reference) {
            public function __construct(public string $ref) {}
            public function purchase($d) { return $this; }
            public function completePurchase($d) { return $this; }
            public function send() { return $this; }
            public function isSuccessful() { return true; }
            public function isRedirect() { return false; }
            public function getTransactionReference() { return $this->ref; }
            public function getMessage() { return ''; }
        };
    }

    private function controller(string $property, string $reference): PaymentController
    {
        $controller = new PaymentController();
        (new \ReflectionProperty($controller, $property))->setValue($controller, $this->gateway($reference));

        return $controller;
    }

    private function stripe(EcommerceOrder $order, string $reference)
    {
        $this->realStripeKeys();

        $request = Request::create('/', 'POST', ['order_id' => $order->id, 'payment_method' => 'stripe', 'payment_token' => 'tok_1']);
        $request->headers->set(\App\Support\OrderAccess::HEADER, \App\Support\OrderAccess::key($order));

        return $this->controller('stripeGateway', $reference)->process($request);
    }

    private function realStripeKeys(): void
    {
        config(['services.stripe.secret' => 'sk_test_abcdefghijklmnopqrstuvwxyz', 'services.stripe.key' => 'pk_test_abcdefghijklmnopqrstuvwxyz']);
        PaymentGateway::where('provider', 'stripe')->delete();
    }

    private function claim(EcommerceOrder $order): EcommerceReturn
    {
        return EcommerceReturn::create(['return_number' => '#RFN-' . random_int(1, 99999), 'user_id' => $order->user_id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'x', 'status' => 'under_review', 'refund_origin' => 'direct_refund', 'claim_type' => 'overpayment', 'refund_amount' => 30]);
    }

    public function test_a_card_payment_is_saved_and_refunded_automatically(): void
    {
        $order = $this->order(['status' => 'pending', 'payment_status' => 'unpaid']);
        $order->transactions()->create(['order_number' => $order->order_number, 'type' => 'order', 'label' => 'Order', 'amount' => 100, 'status' => 'completed']);
        $this->assertTrue($this->stripe($order, 'ch_real1')->getData()->success);
        $order->refresh();
        $this->assertSame('ch_real1', $order->metadata['charge_id']);
        $this->assertSame('ch_real1', $order->transactions()->first()->gateway_reference);
        $this->assertSame('paid', $order->payment_status);

        // Never charged twice.
        $order->update(['status' => 'pending']);
        $this->assertSame(400, $this->stripe($order, 'ch_second')->status());
        $this->assertSame('ch_real1', $order->fresh()->metadata['charge_id']);

        Http::fake(['api.stripe.com/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'succeeded'])]);
        $paid = ReturnRefundService::payout($this->claim($order), 'original', 30, false, null);
        $this->assertSame(['gateway_refunded', 're_1'], [$paid['status'], $paid['reference']]);
        Http::assertSent(fn ($r) => $r['charge'] === 'ch_real1' && (int) $r['amount'] === 3000);
    }

    public function test_a_paypal_payment_only_counts_for_its_own_order(): void
    {
        $order = $this->order(['status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'paypal']);
        $other = $this->order(['status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'paypal', 'total_amount' => 500]);
        Cache::put('order_paypal_PAYID-1', ['type' => 'order', 'id' => $order->id, 'amount' => 100.0], 600);
        $done = fn (EcommerceOrder $o, string $pay) => $this->controller('paypalGateway', 'SALE1')->paypalSuccess(Request::create("/?paymentId={$pay}&PayerID=P&order_id={$o->id}"));

        $this->assertSame(422, $done($other, 'PAYID-1')->status());
        $this->assertSame(422, $done($order, 'PAYID-UNKNOWN')->status());
        $this->assertSame('unpaid', $other->fresh()->payment_status);
        $this->assertSame(200, $done($order, 'PAYID-1')->status());
        $this->assertSame('SALE1', OrderPaymentReference::get($order->fresh()));
    }

    public function test_an_order_without_a_real_payment_is_never_refunded_to_a_card(): void
    {
        Http::fake();
        $this->realStripeKeys();
        foreach ([[], ['charge_id' => ''], ['charge_id' => 'test_stripe_1']] as $meta) {
            try {
                ReturnRefundService::payout($this->claim($this->order(['metadata' => $meta])), 'original', 30, false, null);
                $this->fail('Refunded without a payment');
            } catch (ReturnRefundException $e) {
                $this->assertStringContainsString('no processor reference', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_payment_ids_are_not_shown_to_the_public(): void
    {
        $order = $this->order(['metadata' => ['charge_id' => 'ch_secret', 'packaging_mode' => 'together']]);
        $url = "/api/ecommerce/payment/orders/{$order->order_number}";
        $this->getJson($url)->assertNotFound();
        $body = $this->getJson($url, [\App\Support\OrderAccess::HEADER => \App\Support\OrderAccess::key($order)])->assertOk()->getContent();
        $this->assertStringNotContainsString('ch_secret', $body);
        $this->assertStringContainsString('together', $body);
    }
}
