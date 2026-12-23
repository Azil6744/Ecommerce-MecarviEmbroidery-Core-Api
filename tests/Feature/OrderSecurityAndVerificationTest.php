<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderVerification;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderSecurityAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/order-verifications';

    private const MINE = '/api/ecommerce/order-verifications';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('public');
        Storage::fake('local');
        Http::fake(fn () => Http::response([], 500)); // Central Auth unreachable: local tokens are used
    }

    private function user(string $role): User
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

    private function order(User $customer, string $status = 'processing', array $extra = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($extra + [
            'order_number' => 'ORD-' . random_int(100000, 999999), 'user_id' => $customer->id, 'customer_name' => 'x', 'customer_email' => $customer->email,
            'status' => $status, 'payment_status' => 'paid', 'total_amount' => 40, 'subtotal' => 40, 'order_date' => now(), 'shipping_address' => json_encode(['street' => '1 A St']),
        ]);
        $order->items()->create(['product_name' => 'Cap', 'product_sku' => 'C', 'quantity' => 2, 'unit_price' => 20, 'total_price' => 40]);

        return $order;
    }

    private function start(User $admin, EcommerceOrder $order, array $extra = []): int
    {
        return $this->actAs($admin)->postJson(self::ADMIN, $extra + [
            'order_number' => $order->order_number, 'flag_reason' => 'SECRETFLAG', 'reason_text' => 'Please upload', 'required_documents' => ['Photo ID', 'Payment Card (Front & Back)'],
        ])->assertOk()->json('data.id');
    }

    private function upload(User $customer, int $id, array $types, $file = null)
    {
        return $this->actAs($customer)->post(self::MINE . "/{$id}/documents", [
            'files' => array_map(fn () => $file ?: UploadedFile::fake()->image('a.jpg'), $types), 'file_types' => $types,
        ], ['Accept' => 'application/json']);
    }

    public function test_customers_cannot_delete_or_make_orders_or_move_them_after_production(): void
    {
        $owner = $this->user('customer');
        $other = $this->user('customer');
        $order = $this->order($owner);

        $this->actAs($other)->deleteJson("/api/ecommerce/orders/{$order->id}")->assertStatus(403);
        $this->actAs($owner)->deleteJson("/api/ecommerce/orders/{$order->id}")->assertStatus(403);
        $this->assertTrue(EcommerceOrder::whereKey($order->id)->exists());
        $this->actAs($other)->postJson('/api/ecommerce/orders', ['order_number' => 'FAKE', 'status' => 'delivered', 'payment_status' => 'paid', 'total_amount' => 500, 'customer_email' => 'x@example.test', 'customer_name' => 'x', 'order_date' => now()])->assertStatus(403);
        $this->assertFalse(EcommerceOrder::where('order_number', 'FAKE')->exists());

        $address = ['type' => 'shipping', 'name' => 'x', 'street' => '9 New', 'city' => 'Miami', 'zip' => '33101', 'country' => 'US'];
        $this->actAs($owner)->patchJson("/api/ecommerce/orders/{$order->id}/address", $address)->assertOk();
        foreach (['shipped', 'in_production', 'on_hold'] as $status) {
            $this->actAs($owner)->patchJson('/api/ecommerce/orders/' . $this->order($owner, $status)->id . '/address', $address)->assertStatus(422);
        }
        $replacement = $this->order($owner, 'confirmed', ['is_replacement' => true, 'order_type' => 'replacement', 'payment_status' => 'complimentary', 'total_amount' => 0]);
        $this->actAs($owner)->patchJson("/api/ecommerce/orders/{$replacement->id}/address", $address)->assertStatus(422);
        $shipped = $this->order($owner, 'shipped');
        $this->actAs($owner)->putJson("/api/ecommerce/orders/{$shipped->id}", ['shipping_address' => 'elsewhere', 'notes' => 'hi']);
        $this->assertStringNotContainsString('elsewhere', (string) $shipped->fresh()->shipping_address);

        // An order of another account with my email on it is not mine.
        $theirs = $this->order($other, 'delivered', ['customer_email' => $owner->email]);
        $this->actAs($owner)->getJson("/api/ecommerce/orders/{$theirs->id}")->assertStatus(404);
    }

    public function test_private_notes_and_documents_stay_private(): void
    {
        $customer = $this->user('customer');
        $admin = $this->user('super_admin');
        $order = $this->order($customer);
        $id = $this->start($admin, $order);
        $this->actAs($admin)->postJson(self::ADMIN . "/{$id}/notes", ['note' => 'SECRETNOTE'])->assertOk()->assertSee('SECRETNOTE');
        EcommerceReturn::create(['return_number' => '#RTN-1', 'user_id' => $customer->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'x', 'status' => 'pending', 'refund_amount' => 1, 'admin_note' => 'SECRETRETURN', 'adjustments' => ['audit_log' => [['action' => 'SECRETAUDIT']]]]);
        $order->update(['metadata' => array_merge((array) $order->fresh()->metadata, ['admin_notes' => ['SECRETORDER']])]);

        foreach ([self::MINE . "/{$id}", self::MINE, "/api/ecommerce/orders/{$order->id}", '/api/ecommerce/returns'] as $url) {
            $body = $this->actAs($customer)->getJson($url)->assertOk()->getContent();
            foreach (['SECRETFLAG', 'SECRETNOTE', 'SECRETRETURN', 'SECRETAUDIT', 'SECRETORDER', '6.99'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, "{$secret} in {$url}");
            }
        }

        $this->upload($customer, $id, ['Photo ID'], UploadedFile::fake()->createWithContent('id.html', '<script>1</script>'))->assertStatus(422);
        $this->upload($customer, $id, ['Photo ID'])->assertOk();
        $this->assertSame([], Storage::disk('public')->allFiles());
        $url = $this->actAs($customer)->getJson(self::MINE . "/{$id}")->json('data.submitted_documents.1.file_url')
            ?? $this->actAs($customer)->getJson(self::MINE . "/{$id}")->json('data.submitted_documents.0.file_url');
        $path = parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
        $this->get($path)->assertOk();
        $this->get(parse_url($url, PHP_URL_PATH))->assertStatus(403);
        $this->travel(31)->minutes();
        $this->get($path)->assertStatus(403);
    }

    public function test_order_is_held_until_verification_is_approved(): void
    {
        $customer = $this->user('customer');
        $admin = $this->user('super_admin');
        $order = $this->order($customer, 'processing');
        $status = fn (string $to) => $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => $to, 'note' => 'Moving on']);
        $id = $this->start($admin, $order, ['allow_partial' => false]);
        $this->assertSame('on_hold', $order->fresh()->status);
        $status('shipped')->assertStatus(422);
        $status('in_production')->assertStatus(422);
        $this->actAs($admin)->postJson(self::ADMIN, ['order_number' => $order->order_number])->assertStatus(422);

        $this->actAs($customer)->postJson(self::MINE . "/{$id}/documents", ['document_type' => 'Photo ID'])->assertStatus(422);
        $this->upload($customer, $id, ['Photo ID'])->assertStatus(422); // all together
        $this->actAs($admin)->postJson(self::ADMIN . "/{$id}/approve")->assertStatus(422);
        $this->upload($customer, $id, ['Photo ID', 'Payment Card (Front & Back)'])->assertOk()->assertJsonPath('data.status', 'under_review');

        // More documents: earlier files and notes are kept, the customer must act.
        $this->actAs($admin)->postJson(self::ADMIN . "/{$id}/request-additional", ['requested_documents' => ['Bank Statement'], 'reason_text' => 'one more'])->assertOk();
        $v = EcommerceOrderVerification::find($id);
        $this->assertSame('action_required', $v->status);
        $this->assertCount(3, $v->submitted_documents);
        $this->upload($customer, $id, ['Bank Statement'])->assertOk()->assertJsonPath('data.status', 'under_review');

        $this->actAs($admin)->postJson(self::ADMIN . "/{$id}/approve")->assertOk();
        $this->assertSame('processing', $order->fresh()->status);
        $this->upload($customer, $id, ['Photo ID'])->assertStatus(422);
        $this->actAs($admin)->postJson(self::ADMIN . "/{$id}/decline", ['decline_reason' => 'x'])->assertStatus(422);
        $status('confirmed')->assertOk();
        foreach (['required', 'submitted', 'more_info', 'approved'] as $event) {
            $this->assertTrue(UserNotification::where('user_id', $customer->id)->where('type', "order_verification_{$event}")->exists(), $event);
        }
    }

    public function test_decline_deadline_and_permissions(): void
    {
        $customer = $this->user('customer');
        $admin = $this->user('super_admin');
        $editor = $this->user('editor');
        $manager = $this->user('manager');
        Permission::firstOrCreate(['name' => 'manage-order-proofs-verification', 'guard_name' => 'web']);
        $manager->givePermissionTo('manage-order-proofs-verification');
        $order = $this->order($customer);
        $id = $this->start($manager, $order);

        $this->actAs($editor)->postJson(self::ADMIN . "/{$id}/approve", ['override_reason' => 'x'])->assertStatus(403);
        $this->actAs($customer)->postJson(self::ADMIN . "/{$id}/approve", ['override_reason' => 'x'])->assertStatus(403);
        $this->actAs($manager)->deleteJson(self::ADMIN . "/{$id}")->assertStatus(403);
        $this->actAs($manager)->putJson(self::ADMIN . "/{$id}/status", ['status' => 'banana'])->assertStatus(422);
        $this->actAs($manager)->postJson(self::ADMIN . "/{$id}/decline")->assertStatus(422);
        $this->actAs($manager)->postJson(self::ADMIN . "/{$id}/decline", ['decline_reason' => 'Card does not match'])->assertOk();
        $this->assertSame('on_hold', $order->fresh()->status);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => 'processing'])->assertStatus(422);
        $this->actAs($manager)->postJson(self::ADMIN . "/{$id}/approve", ['override_reason' => 'x'])->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", [
            'status' => 'cancelled', 'cancellation_reason' => 'Fraud / Suspicious Order', 'note' => 'Verification declined', 'refund_action' => 'none', 'notify_email' => true,
        ])->assertOk();
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => 'processing'])->assertStatus(422);

        $this->actAs($manager)->postJson(self::ADMIN, ['order_number' => 'NOPE-1'])->assertStatus(404);
        $this->actAs($manager)->postJson(self::ADMIN, ['order_number' => $this->order($customer, 'delivered')->order_number])->assertStatus(422);

        // Deadline, and a guest order with the email in capitals.
        $guest = $this->order($customer, 'processing', ['user_id' => null, 'customer_email' => strtoupper($customer->email)]);
        $id = $this->start($manager, $guest);
        $this->actAs($customer)->getJson(self::MINE . "/{$id}")->assertOk();
        EcommerceOrderVerification::whereKey($id)->update(['deadline_at' => now()->subHour()]);
        $this->upload($customer, $id, ['Photo ID'])->assertStatus(422);
        Artisan::call('order-verifications:expire-overdue');
        $this->assertSame('expired', EcommerceOrderVerification::find($id)->status);
        $this->assertSame('on_hold', $guest->fresh()->status);
        $this->actAs($manager)->postJson(self::ADMIN . "/{$id}/approve", ['override_reason' => 'Verified by phone'])->assertOk();
        $this->assertSame('processing', $guest->fresh()->status);
    }

    public function test_tracking_status_rules_filters_and_timeline(): void
    {
        $customer = $this->user('customer');
        $admin = $this->user('super_admin');
        $order = $this->order($customer, 'preparing_for_shipment');
        $tracking = ['tracking_carrier' => 'UPS', 'tracking_number' => '1Z', 'estimated_delivery_at' => now()->addDays(3)->toDateString(), 'ship_from' => 'Mecarvi Warehouse', 'ship_to' => '1 A St'];
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/tracking", $tracking)->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => 'shipped'] + $tracking)->assertOk();
        $this->actAs($admin)->putJson("/api/v1/admin/orders/{$order->id}/tracking", ['tracking_number' => '1Z2'] + $tracking)->assertOk();
        $this->assertSame('1Z2', $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->json('data.tracking_number'));

        $done = $this->order($customer, 'delivered');
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$done->id}/status", ['status' => 'pending'])->assertStatus(422);
        foreach (['quality_control', 'ready_for_pickup'] as $status) {
            $steps = $this->actAs($customer)->getJson('/api/ecommerce/orders/' . $this->order($customer, $status)->id)->json('data.timeline');
            $this->assertTrue(collect($steps)->firstWhere('key', 'in_production')['completed'], $status);
        }
        $this->order($customer, 'pending');
        $statuses = fn (string $filter) => collect($this->actAs($customer)->getJson("/api/ecommerce/orders?status={$filter}&per_page=50")->json('data.data') ?? [])->pluck('status')->unique()->sort()->values()->all();
        $this->assertNotContains('pending', $statuses('processing'));
        $this->assertSame(['delivered'], $statuses('completed'));
        $this->assertNotEmpty($this->actAs($customer)->getJson('/api/ecommerce/orders?search=' . strtolower($order->order_number))->json('data.data'));
    }

    public function test_tracking_window_saves_shipping_details_and_respects_the_chosen_channels(): void
    {
        $customer = $this->user('customer');
        $admin = $this->user('super_admin');
        $emails = fn (EcommerceOrder $o) => \App\Models\EmailNotificationLog::where('recipient_email', $customer->email)->where('recipient_type', 'customer')
            ->get()->filter(fn ($l) => ($l->payload['order_number'] ?? '') === $o->order_number)->pluck('event_key')->all();
        $texts = [];
        $this->mock(\App\Services\SmsService::class, function ($m) use (&$texts) {
            $m->shouldReceive('sendSms')->andReturnUsing(function ($to, $text) use (&$texts) {
                $texts[] = $text;

                return true;
            });
        });
        $put = fn (EcommerceOrder $o, string $what, array $body) => $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$o->id}/{$what}", $body);
        $base = ['tracking_carrier' => 'UPS', 'tracking_number' => '1Z', 'tracking_url' => 'https://ups.test/1Z', 'shipped_at' => now()->subDay()->toDateString(),
            'shipment_method' => 'UPS Ground', 'handover' => 'courier_pickup', 'notify_customer' => true, 'notify_delivery' => true, 'notify_channels' => ['email'],
            'ship_from' => 'Mecarvi Warehouse', 'ship_to' => '1 A St'];
        $delivered = ['status' => 'delivered', 'delivery_date' => now()->toDateString(), 'delivery_time' => now()->subMinute()->format('H:i'), 'delivered_by' => 'UPS – Ground', 'delivery_confirmation' => 'confirmed'];

        // Email only.
        $order = $this->order($customer, 'preparing_for_shipment', ['customer_phone' => '+15550100', 'metadata' => ['keep' => 1]]);
        $put($order, 'status', ['status' => 'shipped', 'tracking_url' => 'javascript:alert(1)'] + $base)->assertStatus(422);
        $put($order, 'status', ['status' => 'shipped', 'handover' => 'x'] + $base)->assertStatus(422);
        $put($order, 'status', ['status' => 'shipped', 'shipped_at' => now()->addWeek()->toDateString()] + $base)->assertStatus(422);
        $saved = $put($order, 'status', ['status' => 'shipped'] + $base)->assertOk()->json('data.order');
        $this->assertSame(now()->subDay()->toDateString(), substr($saved['shipped_at'], 0, 10));
        $this->assertSame(1, $order->fresh()->metadata['keep']);
        $shipment = $saved['metadata']['shipment'];
        $this->assertEquals(['method' => 'UPS Ground', 'handover' => 'courier_pickup', 'notify_customer' => true, 'notify_delivery' => true, 'channels' => ['email'], 'ship_from' => 'Mecarvi Warehouse', 'ship_to' => '1 A St'],
            array_intersect_key($shipment, array_flip(['method', 'handover', 'notify_customer', 'notify_delivery', 'channels', 'ship_from', 'ship_to'])));
        $this->assertSame(['order_shipped'], $emails($order));
        $this->assertSame([], $texts);

        // A new number is sent again, unchanged tracking is not; SMS when chosen.
        $edit = ['notify_channels' => ['sms']] + $base;
        $put($order, 'tracking', $edit)->assertOk();
        $this->assertCount(0, $texts);
        $put($order, 'tracking', ['tracking_number' => '1Z2', 'tracking_url' => null] + $edit)->assertOk();
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('1Z2', $texts[0]);
        $this->assertSame('https://www.ups.com/track?tracknum=1Z2', $order->fresh()->tracking_url); // a cleared link is made from the carrier
        $put($order, 'status', ['status' => 'out_for_delivery', 'note' => 'With the driver'])->assertOk();
        $this->assertStringContainsString('out for delivery', $texts[1]);
        $put($order, 'status', $delivered)->assertOk();
        $this->assertCount(3, $texts);
        $this->assertSame(['order_shipped'], $emails($order));

        // Both switched off: nothing is sent, also later on delivery.
        $quiet = $this->order($customer, 'preparing_for_shipment', ['customer_phone' => '+15550100']);
        $put($quiet, 'status', ['status' => 'shipped', 'notify_customer' => false, 'notify_delivery' => false, 'notify_channels' => ['email', 'sms']] + $base)->assertOk();
        $put($quiet, 'status', $delivered)->assertOk();
        $this->assertSame([], $emails($quiet));
        $this->assertCount(3, $texts);

        // Without any choice (other screens) the customer is told as before.
        $plain = $this->order($customer, 'preparing_for_shipment', ['customer_phone' => '+15550100']);
        $put($plain, 'status', ['status' => 'shipped', 'tracking_carrier' => 'UPS', 'tracking_number' => '1Z3', 'ship_from' => 'Mecarvi Warehouse', 'ship_to' => '1 A St'])->assertOk();
        $this->assertSame(['order_shipped'], $emails($plain));
        $this->assertCount(4, $texts);
    }

    public function test_return_replacement_review_and_report_wait_for_a_completed_order(): void
    {
        $customer = $this->user('customer');
        $product = \App\Models\Product::create(['name' => 'Cap', 'sku' => 'CAP-1', 'description' => 'x', 'price' => 20, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 10, 'attributes' => []]);
        $order = $this->order($customer, 'shipped');
        $item = $order->items()->first();
        $item->update(['product_id' => $product->id, 'product_sku' => 'CAP-1']);
        $line = [['order_item_id' => $item->id, 'quantity' => 1]];
        // One product cannot be returned and replaced at the same time.
        $other = $order->items()->create(['product_id' => $product->id, 'product_name' => 'Cap', 'product_sku' => 'CAP-1', 'quantity' => 1, 'unit_price' => 20, 'total_price' => 20]);
        $second = [['order_item_id' => $other->id, 'quantity' => 1]];
        $try = fn () => [
            'return' => $this->actAs($customer)->postJson('/api/ecommerce/returns', ['order_id' => $order->id, 'reason' => 'Wrong size', 'return_items' => $line])->status(),
            'replacement' => $this->actAs($customer)->postJson('/api/ecommerce/replacements', ['order_id' => $order->id, 'reason' => 'Wrong size received', 'description' => 'x', 'items' => $second])->status(),
            'review' => $this->actAs($customer)->postJson('/api/ecommerce/reviews', ['product_id' => $product->id, 'rating' => 5, 'comment' => 'Great cap, fits well.'])->status(),
            'report' => $this->actAs($customer)->postJson('/api/v1/product-reports', ['product_id' => $product->id, 'reason' => 'misleading_description', 'comment' => 'The colour is not as shown.'])->status(),
        ];

        $this->assertSame(['return' => 422, 'replacement' => 422, 'review' => 403, 'report' => 403], $try());
        $this->assertFalse($this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->json('data.can_return'));

        // Delivered counts too: the customer has the products.
        $order->update(['status' => 'delivered', 'delivered_at' => now()->subDay()]);
        $done = $try();
        foreach ($done as $what => $code) {
            $this->assertContains($code, [200, 201], $what);
        }
    }

    public function test_order_report_needs_a_photo_and_description_and_is_once_per_product_per_order(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $customer = $this->user('customer');
        $product = \App\Models\Product::create(['name' => 'Hoodie', 'sku' => 'HOOD-1', 'description' => 'x', 'price' => 40, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 10, 'attributes' => []]);
        $order = $this->order($customer, 'completed');
        $order->items()->first()->update(['product_id' => $product->id, 'product_sku' => 'HOOD-1']);

        $send = fn (array $extra) => $this->actAs($customer)->post('/api/v1/product-reports/submit', array_merge([
            'product_id' => $product->id,
            'source' => 'order',
            'order_number' => $order->order_number,
            'reason' => 'item_not_as_advertised',
        ], $extra), ['Accept' => 'application/json']);

        $send(['comment' => 'Logo is missing.'])->assertStatus(422)->assertJsonValidationErrors('photos');
        $send(['photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg')]])->assertStatus(422)->assertJsonValidationErrors('comment');

        $ok = $send(['comment' => 'Logo is missing.', 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg')]]);
        $ok->assertCreated()
            ->assertJsonPath('data.reason', 'item_not_as_advertised')
            ->assertJsonPath('data.attachments_count', 1);
        $this->assertNotEmpty($ok->json('data.ordered_at'));
        $this->assertNotEmpty($ok->json('data.reported_at'));

        // Even once the report is closed, the same product cannot be reported again on that order.
        \App\Models\ProductReport::query()->update(['status' => \App\Models\ProductReport::STATUS_RESOLVED]);
        $send(['comment' => 'Again.', 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('b.jpg')]])
            ->assertStatus(409)->assertJsonPath('reason', 'already_reported');
    }

    public function test_write_a_review_popup_reviews_every_product_of_a_completed_order_together(): void
    {
        $customer = $this->user('customer');
        $stranger = $this->user('customer');
        $make = fn (string $name, string $sku) => \App\Models\Product::create(['name' => $name, 'sku' => $sku, 'description' => 'x', 'price' => 20, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 10, 'attributes' => []]);
        $cap = $make('Cap', 'CAP-9');
        $polo = $make('Polo', 'POLO-9');
        $other = $make('Towel', 'TOW-9');
        $order = $this->order($customer, 'shipped');
        $order->items()->first()->update(['product_id' => $cap->id, 'product_sku' => 'CAP-9']);
        $order->items()->create(['product_id' => $polo->id, 'product_name' => 'Polo', 'product_sku' => 'POLO-9', 'quantity' => 1, 'unit_price' => 20, 'total_price' => 20]);
        $url = '/api/ecommerce/order-reviews/' . $order->order_number;
        $fake = \Illuminate\Http\UploadedFile::fake()->image('p.png', 20, 20);
        $photo = 'data:image/png;base64,' . base64_encode($fake->get());
        $both = ['confirmed' => true, 'reviews' => [
            ['product_id' => $cap->id, 'rating' => 4, 'comment' => 'Great quality and the fit is perfect.', 'images' => [$photo]],
            ['product_id' => $polo->id, 'rating' => 5, 'comment' => 'Material is high quality.'],
        ]];

        // Not received yet: the Error popup message.
        $this->actAs($customer)->getJson($url)->assertOk()->assertJsonPath('data.can_review', false);
        $this->actAs($customer)->postJson($url, $both)->assertStatus(403)
            ->assertJsonPath('message', \App\Http\Controllers\Api\Ecommerce\EcommerceReviewController::ORDER_NOT_RECEIVED_MESSAGE);

        $order->update(['status' => 'completed']);
        $this->actAs($stranger)->getJson($url)->assertNotFound();
        $this->actAs($customer)->postJson($url, array_merge($both, ['confirmed' => false]))->assertStatus(422)->assertJsonValidationErrors('confirmed');
        $this->actAs($customer)->postJson($url, ['confirmed' => true, 'reviews' => [['product_id' => $cap->id, 'rating' => 5, 'comment' => str_repeat('a', 501)]]])
            ->assertStatus(422)->assertJsonValidationErrors('reviews.0.comment');
        $this->actAs($customer)->postJson($url, ['confirmed' => true, 'reviews' => [['product_id' => $cap->id, 'rating' => 5, 'images' => [$photo, $photo, $photo, $photo]]]])
            ->assertStatus(422)->assertJsonValidationErrors('reviews.0.images');
        // A product that is not in this order is refused, and nothing is saved.
        $this->actAs($customer)->postJson($url, ['confirmed' => true, 'reviews' => [$both['reviews'][0], ['product_id' => $other->id, 'rating' => 5]]])
            ->assertStatus(403)->assertJsonPath('reason', 'not_purchased');
        $this->assertSame(0, \App\Models\EcommerceReview::count());

        $res = $this->actAs($customer)->postJson($url, $both)->assertCreated();
        $this->assertCount(2, $res->json('data.reviews'));
        $this->assertSame('Cap', $res->json('data.reviews.0.product_name'));
        $this->assertCount(1, $res->json('data.reviews.0.images'));
        $this->assertSame(2, \App\Models\EcommerceReview::where('status', \App\Models\EcommerceReview::STATUS_PENDING)->where('verified_buyer', true)->count());

        $status = $this->actAs($customer)->getJson($url)->assertOk();
        $this->assertTrue($status->json('data.can_review'));
        $this->assertSame([true, true], array_column($status->json('data.items'), 'already_reviewed'));
        $this->actAs($customer)->postJson($url, ['confirmed' => true, 'reviews' => [['product_id' => $cap->id, 'rating' => 3]]])
            ->assertStatus(409)->assertJsonPath('reason', 'already_reviewed');
    }
}
