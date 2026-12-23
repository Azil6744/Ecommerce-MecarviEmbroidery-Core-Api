<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceQuotation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A quote from the request to the paid order. */
class QuotationFlowTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/ecommerce/quotations';

    private ?\Closure $stripe = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (Sent $r) => $this->stripe && str_contains($r->url(), 'api.stripe.com') ? ($this->stripe)($r) : Http::response([], 500));
        config(['mail.default' => 'array', 'services.stripe.secret' => null, 'services.stripe.key' => null]);
        \App\Models\PaymentGateway::where('provider', 'stripe')->update(['is_active' => false]);
    }

    private function user(string $email, string $role = 'customer'): User
    {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('quote-test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withHeaders(['Accept' => 'application/json']);
    }

    private function quote(User $owner, array $with = []): EcommerceQuotation
    {
        return EcommerceQuotation::create($with + [
            'quote_number' => 'Q-T-' . uniqid(), 'user_id' => $owner->id, 'customer_name' => 'Quote Tester', 'customer_email' => $owner->email,
            'contact_email' => $owner->email, 'quantity' => 10, 'status' => 'pending', 'total_estimated' => 80, 'valid_until' => now()->addDays(10)->toDateString(),
        ]);
    }

    private function builder(array $with = []): array
    {
        return $with + [
            'items' => [
                ['name' => 'Cap', 'qty' => 10, 'unitPrice' => 12, 'color' => 'Black'],
                ['name' => 'Polo', 'qty' => 5, 'unitPrice' => 20],
            ],
            'extraCharges' => [['label' => 'Setup Fee', 'amount' => 25]],
            'subtotal' => 220, 'discountAmount' => 22, 'shippingFee' => 15, 'deliveryFee' => 0, 'taxAmount' => 17.62, 'taxRate' => 8.9, 'totalAmount' => 255.62,
            'shippingAddress' => "1 Test St\nAtlanta, GA 30301", 'internalNotes' => 'secret margin',
        ];
    }

    private function send(User $admin, EcommerceQuotation $quote, array $with = [])
    {
        return $this->as($admin)->postJson("/api/v1/admin/quotations/{$quote->id}/send-quote", $with + [
            'quote_price' => 255.62, 'quote_details' => 'Ready', 'valid_until' => now()->addDays(7)->toDateString(), 'metadata' => ['builder_data' => $this->builder()],
        ]);
    }

    public function test_a_new_request_cannot_set_what_is_ours(): void
    {
        $user = $this->user('q-new@example.test');
        $answer = $this->as($user)->postJson(self::API, [
            'customer_name' => 'New', 'customer_email' => $user->email, 'status' => 'accepted', 'quote_number' => 'MINE', 'valid_until' => '2090-01-01',
            'metadata' => ['source' => 'x', 'order_id' => 1, 'builder_data' => ['totalAmount' => 1], 'timeline' => [['title' => 'fake']]],
            'customization' => ['attachments' => [['name' => 'a', 'url' => 'https://evil.test/a.png'], ['name' => 'ok.png', 'url' => '/storage/quote-attachments/requests/' . \Illuminate\Support\Str::uuid() . '.png']]],
        ])->assertCreated();

        $quote = EcommerceQuotation::findOrFail($answer->json('data.id'));
        $this->assertSame('pending', $quote->status);
        $this->assertNotSame('MINE', $quote->quote_number);
        $this->assertSame(['source' => 'x'], $quote->metadata);
        $this->assertSame(['ok.png'], array_column($quote->customization['attachments'], 'name'));
        $this->assertTrue($quote->valid_until->isBefore(now()->addDays(15)));

        $this->guest()->postJson(self::API, ['customer_name' => 'No email'])->assertStatus(422)->assertJsonValidationErrors('customer_email');
        $this->guest()->postJson(self::API, ['customer_name' => 'Gone', 'customer_email' => 'g@example.test', 'product_id' => 99999999])->assertStatus(422);
    }

    public function test_artwork_upload_takes_design_files_only(): void
    {
        Storage::fake('public');
        $url = $this->guest()->post('/api/v1/ecommerce/quotation-artwork', ['file' => UploadedFile::fake()->create('logo.dst', 20)])->assertCreated()->json('data.url');
        Storage::disk('public')->assertExists(str_replace('/storage/', '', $url));
        $this->guest()->post('/api/v1/ecommerce/quotation-artwork', ['file' => UploadedFile::fake()->create('x.svg', 5)])->assertStatus(422);
        $this->guest()->post('/api/v1/ecommerce/quotation-artwork', ['file' => UploadedFile::fake()->create('x.html', 5)])->assertStatus(422);
    }

    public function test_customer_cannot_price_or_accept_an_unpriced_quote(): void
    {
        $user = $this->user('q-own@example.test');
        $quote = $this->quote($user);
        $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'accepted'])->assertStatus(422);
        $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'quoted'])->assertStatus(422);
        $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['total_estimated' => 1, 'valid_until' => '2090-01-01', 'customer_email' => 'x@example.test'])->assertStatus(422);
        $this->assertSame('80.00', $quote->fresh()->total_estimated);

        $other = $this->user('q-other@example.test');
        $this->as($other)->getJson(self::API . "/{$quote->quote_number}")->assertNotFound();
        $this->as($other)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'declined'])->assertNotFound();
        $this->as($other)->postJson("/api/v1/admin/quotations/{$quote->id}/send-quote", ['quote_price' => 1])->assertForbidden();
        $this->guest()->getJson(self::API)->assertUnauthorized();
    }

    public function test_priced_quote_becomes_one_order_with_the_same_amounts(): void
    {
        $user = $this->user('q-buy@example.test');
        $admin = $this->user('q-admin@example.test', 'super_admin');
        $quote = $this->quote($user);
        $this->send($admin, $quote)->assertOk()->assertJsonPath('status', 'quoted');

        $seen = $this->as($user)->getJson(self::API . "/{$quote->quote_number}")->assertOk();
        $this->assertStringNotContainsString('secret margin', $seen->getContent());

        $answer = $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'accepted', 'customer_note' => 'Call me first'])->assertOk();
        $order = EcommerceOrder::with('items')->findOrFail($answer->json('order.id'));
        $this->assertSame(['255.62', '245.00', '22.00', '15.00', '17.62'], [$order->total_amount, $order->subtotal, $order->discount_amount, $order->shipping_amount, $order->tax_amount]);
        $this->assertSame(['Cap', 'Polo', 'Setup Fee'], $order->items->pluck('product_name')->all());
        $this->assertSame(['unpaid', $user->id, 'Call me first'], [$order->payment_status, $order->user_id, $order->notes]);
        $this->assertSame('accepted', $quote->fresh()->status);

        // Again: the same order, never a second one.
        $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'accepted'])->assertOk()->assertJsonPath('order.id', $order->id);
        $this->assertSame(1, EcommerceOrder::where('user_id', $user->id)->count());

        // The price and the decision are final.
        $this->send($admin, $quote, ['quote_price' => 5])->assertStatus(422);
        $this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'declined'])->assertStatus(422);
        $this->as($admin)->putJson("/api/v1/admin/quotations/{$quote->id}/status", ['status' => 'pending'])->assertStatus(422);
        $this->as($user)->getJson("/api/ecommerce/orders/{$order->id}")->assertOk();
    }

    public function test_price_without_matching_breakdown_is_still_charged_exactly(): void
    {
        $user = $this->user('q-simple@example.test');
        $admin = $this->user('q-admin2@example.test', 'super_admin');
        $product = Product::query()->where('is_active', true)->first()
            ?? Product::create(['name' => 'Cap', 'sku' => 'Q-CAP', 'description' => 'x', 'price' => 40, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 100]);
        $stock = $product->stock_quantity;
        $quote = $this->quote($user, ['product_id' => $product->id, 'quantity' => 3]);
        $this->send($admin, $quote, ['quote_price' => 100])->assertOk();
        $this->as($admin)->putJson("/api/v1/admin/quotations/{$quote->id}/status", ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'accepted');

        $order = EcommerceOrder::with('items')->findOrFail($quote->fresh()->metadata['order_id']);
        $this->assertSame(['100.00', '0.00'], [$order->total_amount, $order->tax_amount]);
        $this->assertSame([3, '100.00', $product->id], [(int) $order->items[0]->quantity, (string) $order->items[0]->total_price, $order->items[0]->product_id]);

        app(\App\Services\OrderStatusChangeService::class)->releaseResources($order, 'cancelled', $admin);
        $this->assertEquals($stock, $product->fresh()->stock_quantity);
    }

    public function test_expiry_revision_decline_and_notes(): void
    {
        $user = $this->user('q-rev@example.test');
        $admin = $this->user('q-admin3@example.test', 'super_admin');
        $quote = $this->quote($user);
        $url = self::API . "/{$quote->quote_number}";
        $this->send($admin, $quote, ['valid_until' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->send($admin, $quote, ['quote_price' => 0])->assertStatus(422);
        $this->as($admin)->putJson("/api/v1/admin/quotations/{$quote->id}/status", ['status' => 'accepted'])->assertStatus(422);
        $this->send($admin, $quote)->assertOk();

        $quote->refresh()->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->as($user)->putJson($url, ['status' => 'accepted'])->assertStatus(422);
        $this->as($user)->putJson($url, ['status' => 'revision_requested', 'revision_notes' => 'Make it blue', 'revision_reason' => 'Colors'])->assertOk()
            ->assertJsonPath('data.status', 'revision_requested')->assertJsonPath('data.metadata.latest_revision_request.reason', 'Colors');
        $this->as($user)->putJson($url, ['customer_note' => 'Also a tag'])->assertOk()->assertJsonPath('data.metadata.customer_notes.0.note', 'Also a tag')->assertJsonPath('data.status', 'revision_requested');

        $this->send($admin, $quote)->assertOk()->assertJsonPath('metadata.version', 2)->assertJsonPath('metadata.previous_price', 255.62);
        $this->as($user)->putJson($url, ['status' => 'declined', 'decline_reason' => 'Price is too high'])->assertOk();
        $this->as($user)->putJson($url, ['status' => 'accepted'])->assertStatus(422);
        $this->as($user)->deleteJson($url)->assertStatus(422);
        $this->as($admin)->getJson('/api/v1/admin/quotations?search=' . strtolower($quote->quote_number))->assertOk()->assertJsonPath('total', 1);
    }

    public function test_quote_order_can_be_paid_by_card_from_the_panel(): void
    {
        $user = $this->user('q-pay@example.test');
        $admin = $this->user('q-admin4@example.test', 'super_admin');
        $quote = $this->quote($user);
        $this->send($admin, $quote)->assertOk();
        $order = EcommerceOrder::findOrFail($this->as($user)->putJson(self::API . "/{$quote->quote_number}", ['status' => 'accepted'])->json('order.id'));

        config(['services.stripe.secret' => 'sk_test_' . str_repeat('a', 24), 'services.stripe.key' => 'pk_test_' . str_repeat('a', 24)]);
        $state = ['payment_status' => 'unpaid', 'amount' => 25562, 'pi' => 'pi_quote_1', 'opened' => 0, 'refunds' => 0];
        $this->stripe = function (Sent $r) use (&$state, $order) {
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/checkout/sessions')) {
                $state['opened']++;
                $this->assertSame(25562, (int) $r['line_items[0][price_data][unit_amount]']);
            }
            if (str_ends_with($r->url(), '/refunds')) {
                $state['refunds']++;
            }

            return Http::response(str_contains($r->url(), 'payment_intents') ? ['status' => 'succeeded'] : [
                'id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/pay/cs_test_1', 'status' => 'open', 'success_url' => 'http://localhost:3001/checkout/payment/success',
                'amount_total' => $state['amount'], 'payment_status' => $state['payment_status'], 'payment_intent' => $state['pi'],
                'metadata' => ['purpose' => 'order_payment', 'order_id' => (string) $order->id],
            ]);
        };
        $service = app(\App\Http\Controllers\Api\Ecommerce\PaymentController::class);
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['order_id' => $order->id, 'payment_method' => 'stripe'], [], [], ['HTTP_ORIGIN' => 'http://localhost:3001', 'HTTP_X_ORDER_KEY' => \App\Support\OrderAccess::key($order)]);
        foreach ([1, 2] as $_) {
            $this->assertSame('https://checkout.stripe.com/pay/cs_test_1', $service->process($request)->getData(true)['redirect_url']);
        }
        $this->assertSame(1, $state['opened']);

        $confirm = fn () => $this->as($user)->postJson('/api/ecommerce/payment/stripe/success', ['order_id' => $order->id, 'session_id' => 'cs_test_1']);
        $confirm()->assertStatus(402);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $state = ['payment_status' => 'paid', 'amount' => 100] + $state;
        $confirm()->assertStatus(409);
        $state['amount'] = 25562;
        $confirm()->assertOk();
        $confirm()->assertOk();
        $this->assertSame(['paid', 'confirmed', 'stripe', 0], [$order->fresh()->payment_status, $order->fresh()->status, $order->fresh()->payment_method, $state['refunds']]);

        // A second, different payment for the same order goes back to the card.
        $state['pi'] = 'pi_quote_2';
        $confirm()->assertStatus(409);
        $this->assertSame(1, $state['refunds']);

        $another = $this->quote($user);
        $this->send($admin, $another)->assertOk();
        $second = $this->as($user)->putJson(self::API . "/{$another->quote_number}", ['status' => 'accepted'])->json('order.id');
        $this->as($user)->postJson('/api/ecommerce/payment/stripe/success', ['order_id' => $second, 'session_id' => 'cs_test_1'])->assertStatus(422);
    }
}
