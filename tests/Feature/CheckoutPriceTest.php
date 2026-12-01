<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductPriceService;
use App\Services\Shipping\ShippingRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Prices and fees come from the server; what the browser sends never lowers them. */
class CheckoutPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        \App\Models\SiteSetting::firstOrCreate([]);
        config(['services.stripe.secret' => null]);
    }

    private function product(array $extra = []): Product
    {
        return Product::create($extra + ['name' => 'Polo ' . Str::random(5), 'sku' => Str::random(8), 'description' => 'x', 'price' => 100, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 1000, 'attributes' => []]);
    }

    private function buy(Product $p, array $item = [], array $extra = [])
    {
        return $this->postJson('/api/ecommerce/checkout', $extra + [
            'items' => [$item + ['product_id' => $p->id, 'product_name' => 'x', 'quantity' => 1, 'unit_price' => 1, 'price' => 1, 'total_price' => 1]],
            'customer_name' => 'A', 'customer_email' => 'a@example.test', 'guest_shipping_address' => ['address' => '812 Kohl', 'city' => 'McDonough', 'state' => 'GA', 'zip_code' => '30253'],
            'payment_method' => 'stripe', 'shipping_type' => 'pickup', 'shipping_method' => 'Store Pickup', 'shipping_amount' => 0,
        ]);
    }

    private function delivery(string $city, string $zip, float $sent, string $service = 'Scheduled Delivery', array $group = []): array
    {
        return ['shipping_type' => 'delivery', 'shipping_method' => $service, 'shipping_amount' => $sent,
            'guest_shipping_address' => ['address' => '1 A St', 'city' => $city, 'state' => 'GA', 'zip_code' => $zip],
            'shipping_groups' => [$group + ['carrier' => 'local_delivery', 'service' => $service, 'distance_miles' => 0, 'amount' => $sent, 'address' => "1 A St, {$city}, GA {$zip}", 'zip' => $zip]]];
    }

    public function test_item_prices_come_from_the_product(): void
    {
        $p = $this->product(['sale_price' => 80]);
        $order = EcommerceOrder::find($this->buy($p, ['quantity' => 2])->assertCreated()->json('order.id'));
        $this->assertSame([160.0, 80.0, 160.0], [(float) $order->subtotal, (float) $order->items[0]->unit_price, (float) $order->items[0]->total_price]);

        // Made-up, switched off and unknown products.
        $this->buy($p, ['product_id' => null, 'product_name' => 'Nothing like it'])->assertStatus(422);
        $this->buy($this->product(['is_active' => false]))->assertStatus(422);
        $this->buy($p, ['quantity' => -5])->assertCreated()->assertJsonPath('order.subtotal', fn ($v) => (float) $v === 80.0);
        $this->assertSame(0, EcommerceOrder::where('subtotal', '<', 80)->count());
    }

    public function test_options_tiers_and_whole_order_prices(): void
    {
        $prices = app(ProductPriceService::class);
        $p = $this->product(['attributes' => [
            'quantityPricing' => [['range' => '1 - 9 pcs', 'price' => '100'], ['range' => '10 - 49 pcs', 'price' => '90'], ['range' => '50+ pcs', 'price' => '70']],
            'threadType' => ['enabled' => true, 'options' => [['name' => 'Plain', 'price' => '0'], ['name' => 'Gold', 'price' => '2.50'], ['name' => 'Old', 'price' => '0', 'checked' => false]]],
            'digitizingInstructions' => ['options' => [['name' => 'Setup', 'price' => '30', 'pricingMode' => 'Whole Order']]],
            'fabricMaterial' => ['enabled' => false, 'options' => [['name' => 'Silk', 'price' => '9']]],
            'customAttributes' => [['id' => 'c1', 'enabled' => true, 'options' => [['name' => 'Back, large', 'price' => '4'], ['name' => 'Tag', 'price' => '1']]]],
        ]]);
        $this->assertSame(100.0, $prices->total($p, 1, []));
        $this->assertSame(955.0, $prices->total($p, 10, ['thread_type' => 'Gold', 'digitizing_option' => 'Setup', 'fabric_material' => 'Silk']));
        $this->assertSame(3500.0, $prices->total($p, 50, ['total_price' => 1, 'per_item_extra' => -50, 'wholesale_tiers' => [['range' => '1+', 'price' => 1]], 'regular_price' => 1]));
        $this->assertSame(105.0, $prices->total($p, 1, ['custom_selections' => ['c1' => 'Tag'], 'thread_type' => 'Plain', 'placement' => 'Custom Location', 'x' => 1]) + 4.0);
        $this->assertSame(104.0, $prices->total($p, 1, ['custom_selections' => ['c1' => 'Back, large']]));
        foreach ([['thread_type' => 'Free gold'], ['thread_type' => 'Old'], ['custom_selections' => ['c1' => 'Free']], ['custom_selections' => ['zz' => 'Tag']]] as $fake) {
            $this->buy($p, ['product_options' => $fake])->assertStatus(422);
        }
        // A sale price above the regular price is not a discount.
        $this->assertSame(50.0, $prices->base($this->product(['price' => 50, 'sale_price' => 60])));
        // Products without their own lists use the storefront's.
        $this->assertSame(105.0, $prices->total($this->product(['price' => 37]), 2, ['thread_type' => 'High-Sheen Rayon Thread', 'digitizing_option' => 'Complex Logo Digitizing (>15k Stitches)', 'fabric_material' => 'Cotton / Polyester Blend (60/40)']));
        $digital = $this->product(['price' => 25, 'sale_price' => 19, 'is_digital' => true, 'product_type' => 'digital']);
        $this->assertSame(24.0, $prices->total($digital, 1, ['size' => 'Square (2.5" x 2.5")', 'orientation' => 'Landscape', 'design_sides' => 'Front Only', 'source_file_formats' => 'DST', 'turnaround_time' => 'Standard Delivery (24 Hours)']));
        $this->assertSame(49.0, $prices->total($digital, 1, ['design_sides' => 'Front & Back', 'source_file_formats' => 'DST, EMB', 'turnaround_time' => 'Urgent Same-Day (4 - 6 Hours)']));
    }

    public function test_the_cart_does_not_keep_a_price_from_the_browser(): void
    {
        $p = $this->product(['attributes' => ['quantityPricing' => [['range' => '5+ pcs', 'price' => '60']]]]);
        $cart = fn () => $this->withHeaders(['X-Session-ID' => 'guest_abc']);
        $cart()->postJson('/api/ecommerce/cart/items', ['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 1, 'options' => ['total_price' => 1, 'wholesale_tiers' => [['range' => '1+', 'price' => 1]]]])->assertCreated();
        $this->assertSame(100.0, (float) $cart()->getJson('/api/ecommerce/cart')->json('items.0.unit_price'));
        $id = $cart()->getJson('/api/ecommerce/cart')->json('items.0.id');
        $cart()->putJson("/api/ecommerce/cart/items/{$id}", ['quantity' => 5])->assertOk();
        $this->assertSame(300.0, (float) $cart()->getJson('/api/ecommerce/cart')->json('items.0.total_price'));
        \App\Models\EcommerceCartItem::whereKey($id)->update(['unit_price' => 1, 'total_price' => 5]);
        $this->assertSame(300.0, (float) $cart()->getJson('/api/ecommerce/cart')->json('total_amount'));
    }

    public function test_packaging_turnaround_and_delivery_fees(): void
    {
        $p = $this->product();
        $meta = fn ($r) => EcommerceOrder::find($r->assertCreated()->json('order.id'))->metadata;

        $m = $meta($this->buy($p, [], ['packaging_style' => 'premium', 'packaging_amount' => 0, 'additional_packaging_options' => [1], 'add_thank_you_card' => true, 'add_package_insurance' => true]));
        $this->assertSame(7.98, (float) $m['packaging_amount']);
        $this->assertTrue((bool) $m['add_thank_you_card']);
        $this->assertFalse((bool) $m['add_package_insurance']); // not paid for
        $this->buy($p, [], ['additional_packaging_options' => ['free-box']])->assertStatus(422);

        $m = $meta($this->buy($p, [], ['turnaround_time' => 'Rush Production', 'turnaround_time_id' => 1, 'turnaround_amount' => 0]));
        $this->assertSame([0.0, 'Standard Production'], [(float) $m['turnaround_amount'], $m['turnaround_time']]);
        $m = $meta($this->buy($p, [], ['turnaround_time' => 'Rush Production', 'turnaround_time_id' => 3, 'turnaround_amount' => 0]));
        $this->assertSame([45.0, 'Rush Production'], [(float) $m['turnaround_amount'], $m['turnaround_time']]);

        $shipping = fn ($r) => (float) EcommerceOrder::find($r->assertCreated()->json('order.id'))->shipping_amount;
        $this->assertSame(15.0, $shipping($this->buy($p, [], $this->delivery('McDonough', '30253', 0))));
        $this->assertSame(25.0, $shipping($this->buy($p, [], $this->delivery('McDonough', '30253', 1, 'Direct Delivery'))));
        // A far address with a faked distance, and delivery hidden behind "pickup" or no type at all.
        $this->buy($p, [], $this->delivery('Las Vegas', '89101', 15))->assertStatus(422);
        $this->buy($p, [], ['shipping_type' => 'pickup'] + $this->delivery('McDonough', '30253', 0))->assertStatus(422);
        $this->buy($p, [], ['shipping_type' => null, 'shipping_method' => 'Anything', 'shipping_amount' => 0])->assertStatus(422);
        $this->assertSame(0.0, $shipping($this->buy($p, [], ['shipping_amount' => 0])));
    }

    public function test_a_carrier_quote_only_ships_the_goods_it_was_made_for(): void
    {
        $p = $this->product(['weight' => 40]);
        $light = $this->product(['weight' => 1]);
        $quote = fn (array $items) => Crypt::encryptString(json_encode(['serviceId' => 's', 'carrierId' => 'ups', 'price' => 9, 'items' => $items, 'dest' => '30253|' . ShippingRateService::normalizeCountry('United States'), 'exp' => now()->addMinutes(5)->timestamp]));
        $ship = fn (array $items) => $this->buy($p, ['quantity' => 2], ['shipping_type' => 'shipping', 'shipping_method' => 'UPS', 'shipping_amount' => 9, 'shipping_rate_token' => $quote($items)]);
        $ship([$light->id => 1])->assertStatus(422);
        $ship([])->assertStatus(422);
        $ship([$p->id => 1])->assertStatus(422);
        $ship([$p->id => 2])->assertCreated();
        $this->assertSame(80.0, ShippingRateService::parcelFor([$p->id => 2])['weight']);
    }

    public function test_the_customer_is_never_charged_more_than_shown(): void
    {
        $p = $this->product();
        $token = ['checkout_token' => Str::random(30), 'stripe_payment_method' => 'pm_card_visa'];
        $this->buy($p, [], $token + ['total_amount' => 1])->assertOk()->assertJson(['success' => false, 'price_changed' => true]);
        $this->assertSame(0, EcommerceOrder::count());
        $o = EcommerceOrder::find($this->buy($p)->json('order.id'));
        $total = (float) $o->total_amount;
        $paid = $this->buy($p, [], ['checkout_token' => Str::random(30)] + $token + ['total_amount' => $total])->assertCreated();
        $this->assertSame(['paid', $total], [$paid->json('order.payment_status'), (float) $paid->json('order.total_amount')]);
    }

    public function test_price_settings_can_only_be_saved_by_staff(): void
    {
        foreach (['packaging-config', 'turnaround-config', 'turnaround-times'] as $path) {
            $this->assertContains($this->postJson("/api/ecommerce/{$path}", ['styles' => []])->status(), [401, 403, 404, 405], $path);
            $this->assertContains($this->actingAs(User::factory()->create())->postJson("/api/ecommerce/admin/{$path}", ['styles' => []])->status(), [401, 403], $path);
            $this->getJson("/api/ecommerce/{$path}")->assertOk();
            $this->app['auth']->forgetGuards();
        }
    }
}
