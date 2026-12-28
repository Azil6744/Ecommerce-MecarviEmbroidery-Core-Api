<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Only money that was really taken makes a storefront order paid. */
class CheckoutChargeTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    private ?array $answers = null;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function stripeOn(array $answers = []): void
    {
        config(['services.stripe.secret' => 'sk_test_abcdefghijklmnopqrstuvwxyz', 'services.stripe.key' => 'pk_test_abcdefghijklmnopqrstuvwxyz']);
        PaymentGateway::where('provider', 'stripe')->delete();
        $this->sent = [];
        $first = $this->answers === null;
        $this->answers = $answers;
        if (! $first) {
            return;
        }
        Http::fake(function ($r) {
            $answers = $this->answers;
            if (! str_contains($r->url(), 'api.stripe.com')) {
                return Http::response([], 500);
            }
            $path = $r->method() . ' ' . preg_replace('#/pi_\w+#', '/ID', parse_url($r->url(), PHP_URL_PATH));
            $this->sent[] = [$path, $r->data()];
            $default = ['POST /v1/payment_intents' => ['id' => 'pi_1', 'status' => 'requires_capture'], 'POST /v1/payment_intents/ID/capture' => ['id' => 'pi_1', 'status' => 'succeeded'],
                'POST /v1/payment_intents/ID/cancel' => ['status' => 'canceled'], 'GET /v1/payment_intents/ID' => ['status' => 'requires_capture'], 'POST /v1/refunds' => ['status' => 'succeeded']];
            [$body, $status] = isset($answers[$path]) ? [$answers[$path][0], $answers[$path][1] ?? 200] : [$default[$path] ?? [], isset($default[$path]) ? 200 : 404];

            return Http::response($body, $status);
        });
    }

    private function paths(): array
    {
        return array_column($this->sent, 0);
    }

    private function cap(): Product
    {
        return Product::firstOrCreate(['sku' => 'CAP-1'], ['name' => 'Cap', 'description' => 'x', 'price' => 40, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 1000]);
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'items' => [['product_id' => $this->cap()->id, 'product_name' => 'Cap', 'quantity' => 1, 'unit_price' => 40, 'total_price' => 40]],
            'customer_name' => 'Ann', 'customer_email' => 'ann@example.test', 'guest_shipping_address' => ['address' => '1 A St', 'city' => 'Macon', 'state' => 'GA', 'zip_code' => '31201'],
            'payment_method' => 'stripe', 'shipping_method' => 'Store Pickup', 'shipping_type' => 'pickup', 'shipping_amount' => 0,
            'checkout_token' => Str::random(40), 'payment_status' => 'paid',
        ];
    }

    private function buy(array $extra = [])
    {
        return $this->postJson('/api/ecommerce/checkout', $this->body($extra));
    }

    public function test_the_browser_cannot_mark_an_order_paid(): void
    {
        foreach (['stripe', 'card', 'saved_card', 'cashapp', 'financing', 'paypal', 'apple_pay', 'cod'] as $method) {
            $r = $this->postJson('/api/ecommerce/checkout', array_diff_key($this->body(['payment_method' => $method]), ['checkout_token' => 1]))->assertCreated();
            $this->assertSame('unpaid', $r->json('order.payment_status'), $method);
        }
        $this->buy(['payment_method' => 'cashapp'])->assertCreated()->assertJsonPath('order.payment_status', 'unpaid');
        $this->buy(['payment_method' => 'voucher'])->assertStatus(422);
        $this->buy(['payment_method' => 'paypal'])->assertStatus(503);
        $this->assertSame(0, EcommerceOrder::where('payment_status', 'paid')->count());
    }

    public function test_a_card_is_charged_for_the_exact_total_and_only_then_paid(): void
    {
        $this->stripeOn();
        $r = $this->buy(['stripe_payment_method' => 'pm_x'])->assertCreated();
        $order = EcommerceOrder::find($r->json('order.id'));
        $this->assertSame(['POST /v1/payment_intents', 'POST /v1/payment_intents/ID/capture'], $this->paths());
        $this->assertSame((int) round($order->total_amount * 100), (int) $this->sent[0][1]['amount']);
        $this->assertSame('manual', $this->sent[0][1]['capture_method']);
        $this->assertSame(['paid', 'pi_1'], [$order->payment_status, $order->metadata['charge_id']]);
        $this->assertStringNotContainsString('pm_x', json_encode($order->metadata));
        $this->buy(['stripe_payment_method' => null])->assertStatus(422); // no card, no order
        $this->assertSame(1, EcommerceOrder::count());
    }

    public function test_a_declined_or_failed_payment_leaves_no_order(): void
    {
        $this->stripeOn(['POST /v1/payment_intents' => [['error' => ['message' => 'Your card has insufficient funds.']], 402]]);
        $this->buy(['stripe_payment_method' => 'pm_x'])->assertStatus(402)->assertJsonPath('message', 'Your card has insufficient funds.');

        $this->stripeOn(['POST /v1/payment_intents/ID/capture' => [['error' => ['message' => 'x']], 402]]);
        $this->buy(['stripe_payment_method' => 'pm_x'])->assertStatus(402);
        $this->assertContains('POST /v1/payment_intents/ID/cancel', $this->paths());
        $this->assertSame(0, EcommerceOrder::count());

        // Stripe answered late, but the money was taken: the order counts.
        $this->stripeOn(['POST /v1/payment_intents/ID/capture' => [[], 500], 'GET /v1/payment_intents/ID' => [['status' => 'succeeded']]]);
        $this->buy(['stripe_payment_method' => 'pm_x'])->assertCreated()->assertJsonPath('order.payment_status', 'paid');
    }

    public function test_a_failed_order_releases_the_card(): void
    {
        $this->stripeOn();
        $user = User::factory()->create(['wallet_balance' => 0]);
        // Wallet part fails after the card part was held.
        $this->actingAs($user)->postJson('/api/ecommerce/checkout', $this->body(['payment_method' => 'wallet', 'wallet_amount' => 10, 'wallet_secondary_method' => 'card', 'stripe_payment_method' => 'pm_x']))->assertStatus(422);
        $this->assertContains('POST /v1/payment_intents', $this->paths());
        $this->assertContains('POST /v1/payment_intents/ID/cancel', $this->paths());
        $this->assertNotContains('POST /v1/payment_intents/ID/capture', $this->paths());
        $this->actingAs($user)->postJson('/api/ecommerce/checkout', $this->body(['payment_method' => 'wallet', 'wallet_amount' => 10, 'wallet_secondary_method' => 'paypal']))->assertStatus(422);
        $this->assertSame(0, EcommerceOrder::count());
    }

    public function test_a_repeated_checkout_is_charged_once(): void
    {
        $this->stripeOn();
        $body = $this->body(['stripe_payment_method' => 'pm_x']);
        $first = $this->postJson('/api/ecommerce/checkout', $body)->assertCreated()->json('order.id');
        $this->assertSame($first, $this->postJson('/api/ecommerce/checkout', $body)->assertCreated()->json('order.id'));
        $this->assertCount(2, $this->sent);
        $this->assertSame(1, EcommerceOrder::count());
    }

    public function test_bank_confirmation_only_works_for_its_own_checkout_and_amount(): void
    {
        $this->stripeOn(['POST /v1/payment_intents' => [['id' => 'pi_9', 'status' => 'requires_action', 'client_secret' => 's']]]);
        $body = $this->body(['stripe_payment_method' => 'pm_x']);
        $this->postJson('/api/ecommerce/checkout', $body)->assertOk()->assertJson(['success' => false, 'requires_action' => true, 'payment_intent_id' => 'pi_9', 'client_secret' => 's']);
        $this->assertSame(0, EcommerceOrder::count());
        $cents = (int) $this->sent[0][1]['amount'];

        foreach ([['amount' => $cents, 'metadata' => ['checkout_token' => 'another']], ['amount' => 50, 'metadata' => ['checkout_token' => $body['checkout_token']]], ['status' => 'requires_action', 'amount' => $cents, 'metadata' => ['checkout_token' => $body['checkout_token']]]] as $bad) {
            $this->stripeOn(['GET /v1/payment_intents/ID' => [$bad + ['status' => 'requires_capture']]]);
            $this->postJson('/api/ecommerce/checkout', $body + ['payment_intent_id' => 'pi_9'])->assertStatus(402);
        }
        $this->stripeOn(['GET /v1/payment_intents/ID' => [['status' => 'requires_capture', 'amount' => $cents, 'metadata' => ['checkout_token' => $body['checkout_token']]]]]);
        $this->postJson('/api/ecommerce/checkout', $body + ['payment_intent_id' => 'pi_9'])->assertCreated()->assertJsonPath('order.payment_status', 'paid');
        $this->assertNotContains('POST /v1/payment_intents', $this->paths());
    }

    public function test_saved_cards_and_wallets_belong_to_the_signed_in_customer(): void
    {
        $this->stripeOn();
        $owner = User::factory()->create(['email' => 'owner@example.test', 'wallet_balance' => 500]);
        $card = $owner->paymentMethods()->create(['provider' => 'stripe', 'provider_customer_id' => 'cus_1', 'provider_payment_method_id' => 'pm_saved', 'brand' => 'Visa', 'last4' => '4242', 'is_default' => true]);
        // A guest who types the owner's email, and another customer.
        $this->buy(['customer_email' => 'owner@example.test', 'payment_method' => 'saved_card', 'saved_payment_method_id' => $card->id])->assertStatus(401);
        $this->buy(['customer_email' => 'owner@example.test', 'payment_method' => 'wallet'])->assertStatus(401);
        $this->actingAs(User::factory()->create())->postJson('/api/ecommerce/checkout', $this->body(['payment_method' => 'saved_card', 'saved_payment_method_id' => $card->id]))->assertStatus(422);
        $this->assertSame(500.0, (float) $owner->fresh()->wallet_balance);
        $this->assertSame([], $this->sent);

        $this->actingAs($owner)->postJson('/api/ecommerce/checkout', $this->body(['payment_method' => 'saved_card', 'saved_payment_method_id' => $card->id]))->assertCreated()->assertJsonPath('order.payment_status', 'paid');
        $this->assertSame(['cus_1', 'pm_saved'], [$this->sent[0][1]['customer'], $this->sent[0][1]['payment_method']]);
    }

    public function test_test_mode_without_keys_only_takes_the_test_card(): void
    {
        config(['services.stripe.secret' => null]);
        $this->getJson('/api/ecommerce/checkout/card-config')->assertOk()->assertJsonPath('data.mode', 'test');
        $this->buy(['stripe_payment_method' => 'test_card_4000000000000002'])->assertStatus(402);
        $this->buy(['stripe_payment_method' => 'test_card_4242424242424242'])->assertCreated()->assertJsonPath('order.payment_status', 'paid');
    }

    public function test_gift_card_pays_only_the_chosen_amount_and_the_card_the_rest(): void
    {
        $this->stripeOn();
        $card = \App\Models\EcommerceGiftCard::create(['code' => 'GFT-PART-1', 'recipient_name' => 'Gift Buyer', 'recipient_email' => 'gift.buyer@example.com', 'initial_balance' => 50, 'current_balance' => 50, 'status' => 'active', 'currency' => 'USD', 'allow_partial_redemption' => true]);
        \App\Models\SiteSetting::firstOrCreate([]); // tax defaults apply from the first order
        // $10 from the gift card, the rest by card.
        $full = (float) $this->buy(['payment_method' => 'cashapp'])->json('order.total_amount');
        $this->buy(['stripe_payment_method' => 'pm_1', 'total_amount' => $full - 10,
            'gift_card_codes' => ['GFT-PART-1'], 'gift_card_amounts' => ['GFT-PART-1' => 10]])->assertCreated();
        $this->assertSame((int) round(($full - 10) * 100), (int) $this->sent[0][1]['amount']);
        $this->assertSame(40.0, (float) $card->refresh()->current_balance);

        // The gift card covers everything: no other payment.
        $card->update(['current_balance' => 50]);
        $r = $this->buy(['payment_method' => 'giftcard', 'total_amount' => 0, 'gift_card_codes' => ['GFT-PART-1'], 'gift_card_amounts' => []])->assertCreated();
        $this->assertSame('paid', $r->json('order.payment_status'));
        $this->assertSame(round(50 - $full, 2), (float) $card->refresh()->current_balance);
    }
}
