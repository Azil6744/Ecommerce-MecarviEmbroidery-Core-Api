<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ReturnSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Returns & refunds spec: eligibility, status flow, per-item inspection, notifications and permissions. */
class ReturnWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/ecommerce/admin/refunds';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('public');
        Http::fake(fn () => Http::response(['success' => false], 500));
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

    private function order(User $customer, array $extra = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($extra + [
            'order_number' => 'ORD-' . random_int(100000, 999999), 'user_id' => $customer->id, 'customer_name' => 'x', 'customer_email' => $customer->email, 'status' => 'completed',
            'payment_status' => 'paid', 'payment_method' => 'card', 'total_amount' => 100, 'subtotal' => 100, 'order_date' => now(), 'delivered_at' => now()->subDay(),
            'shipping_address' => json_encode(['street' => '1 A St', 'city' => 'Atlanta', 'state' => 'GA']),
        ]);
        $order->items()->create(['product_name' => 'Hoodie', 'product_sku' => 'H', 'quantity' => 2, 'unit_price' => 50, 'total_price' => 100]);

        return $order;
    }

    private function submit(User $customer, EcommerceOrder $order, array $extra = [])
    {
        return $this->actAs($customer)->postJson('/api/ecommerce/returns', $extra + [
            'order_id' => $order->id, 'reason' => 'Wrong size', 'return_items' => [['order_item_id' => $order->items()->first()->id, 'quantity' => 2, 'reason' => 'Wrong size']],
        ]);
    }

    private function photo(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    public function test_only_eligible_items_can_be_returned(): void
    {
        $c = $this->user('customer');
        $order = $this->order($c);
        $line = ['order_item_id' => $order->items()->first()->id, 'quantity' => 1];

        $this->submit($c, $this->order($c, ['delivered_at' => now()->subDays(400)]))->assertStatus(422);
        $this->submit($c, $this->order($c, ['status' => 'processing', 'delivered_at' => null]))->assertStatus(422);
        $this->submit($c, $order, ['return_items' => [$line, $line]])->assertStatus(422);
        $this->submit($c, $order, ['return_items' => [['order_item_id' => 999999, 'quantity' => 1]]])->assertStatus(422);
        $this->submit($c, $order, ['reason' => 'Product defect'])->assertStatus(422); // needs photos
        $this->submit($c, $order, ['reason' => 'Product defect', 'photos' => ['not a file']])->assertStatus(422);
        $this->submit($c, $order, ['reason' => 'Product defect', 'photos' => ['data:image/png;base64,' . base64_encode('<script>')]])->assertStatus(422);
        $this->submit($c, $order, ['reason' => 'Product defect', 'photos' => [$this->photo()]])->assertCreated();
        $this->submit($c, $order)->assertStatus(422); // all units already in a return
    }

    public function test_request_a_return_popup_payload_and_reasons(): void
    {
        $c = $this->user('customer');
        $order = $this->order($c);
        $id = $order->items()->first()->id;
        // Exactly what the Request a Return popup sends.
        $popup = fn (string $reason, array $photos = []) => [
            'order_id' => $order->id, 'order_number' => $order->order_number, 'reason' => $reason,
            'return_items' => [['order_item_id' => $id, 'product_name' => 'Hoodie', 'product_sku' => 'H', 'variant' => 'Black', 'quantity' => 1, 'unit_price' => 50, 'price' => 50, 'reason' => $reason, 'image' => '']],
            'condition' => 'unworn', 'item_condition' => 'unworn', 'resolution' => 'wallet', 'return_method' => 'drop',
            'customer_notes' => 'Too small', 'additional_details' => 'Too small', 'refund_amount' => 50, 'photos' => $photos,
        ];

        // Fault reasons from the popup still need photos.
        foreach (['Defective / Damaged', 'Production Error', 'Wrong Style/Item', 'Quality Issue'] as $reason) {
            $this->actAs($c)->postJson('/api/ecommerce/returns', $popup($reason))->assertStatus(422);
        }
        $this->actAs($c)->postJson('/api/ecommerce/returns', $popup('Wrong Size'))->assertCreated()
            ->assertJsonPath('data.reason', 'Wrong Size');
        $r = EcommerceReturn::latest('id')->first();
        $this->assertSame(['wallet', 'unworn', 'drop', 'Too small'], [$r->resolution, $r->item_condition, $r->return_method, $r->customer_notes]);
        $this->assertEquals(50, $r->refund_amount);

        // A customized item follows the admin's reason list through the popup's short reasons.
        ReturnSettingsService::save(['allowedCustomizedReasons' => ['Product defect', 'Embroidery error']]);
        $custom = $this->order($c);
        $custom->items()->first()->update(['product_options' => ['embroidery_type' => 'flat']]);
        $cid = $custom->items()->first()->id;
        $send = fn (string $reason) => $this->actAs($c)->postJson('/api/ecommerce/returns', [
            'order_id' => $custom->id, 'reason' => $reason, 'photos' => [$this->photo()],
            'return_items' => [['order_item_id' => $cid, 'quantity' => 1, 'reason' => $reason]],
        ]);
        $send('Wrong Size')->assertStatus(422);
        $send('Defective / Damaged')->assertCreated();
        $send('Production Error')->assertCreated();
    }

    public function test_settings_are_saved_and_enforced(): void
    {
        $admin = $this->user('super_admin');
        $c = $this->user('customer');
        $this->actAs($admin)->postJson(self::ADMIN . '/settings', ['returnWindowDays' => -1])->assertStatus(422);
        $this->actAs($admin)->postJson(self::ADMIN . '/settings', ['returnWindowDays' => 2, 'requireInspectionBeforeRefund' => false, 'highValueRefundThreshold' => 60, 'allowCustomizedProductReturns' => false])->assertOk();
        $this->actAs($admin)->getJson(self::ADMIN . '/settings')->assertJsonPath('data.returnWindowDays', 2)->assertJsonPath('data.requireInspectionBeforeRefund', true);
        $this->submit($c, $this->order($c, ['delivered_at' => now()->subDays(3)]))->assertStatus(422);
        $custom = $this->order($c);
        $custom->items()->first()->update(['product_options' => ['logo_url' => 'x.png']]);
        $this->submit($c, $custom)->assertStatus(422);

        // High-value refunds need a senior admin.
        Permission::firstOrCreate(['name' => 'manage-refunds', 'guard_name' => 'web']);
        $manager = $this->user('manager');
        $manager->givePermissionTo('manage-refunds');
        $order = $this->order($c);
        $r = EcommerceReturn::create(['return_number' => '#RTN-9', 'user_id' => $c->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'x', 'status' => 'inspection', 'refund_amount' => 100, 'refund_origin' => 'return_refund', 'received_at' => now(), 'inspection_condition' => 'Good', 'return_items' => [['order_item_id' => $order->items()->first()->id, 'quantity' => 2]]]);
        $pay = ['refund_method' => 'Bank Transfer', 'manual_payout_confirmed' => true];
        $this->actAs($manager)->postJson(self::ADMIN . "/{$r->id}/approve", $pay + ['approved_amount' => 100])->assertStatus(403);
        $this->actAs($manager)->postJson(self::ADMIN . "/{$r->id}/approve", $pay + ['approved_amount' => 50])->assertOk();
    }

    public function test_full_return_with_per_item_inspection_and_notifications(): void
    {
        $c = $this->user('customer');
        $other = $this->user('customer');
        $admin = $this->user('super_admin');
        $order = $this->order($c);
        $itemId = $order->items()->first()->id;
        $id = $this->submit($c, $order)->assertCreated()->json('data.id');
        $mine = "/api/ecommerce/returns/{$id}";
        $url = self::ADMIN . "/{$id}";

        // Nothing can be tracked or skipped before approval, and a status is never set without its action.
        $this->actAs($c)->postJson("{$mine}/tracking", ['carrier' => 'UPS', 'tracking_number' => '1'])->assertStatus(422);
        $this->actAs($c)->postJson("{$mine}/respond-details", ['message' => 'hi'])->assertStatus(422);
        foreach (['approved', 'declined', 'item_received', 'refunded', 'completed', 'resolution', 'investigation'] as $status) {
            $this->actAs($admin)->putJson("{$url}/status", ['status' => $status])->assertStatus(422);
        }
        $this->actAs($admin)->putJson("{$url}/status", ['status' => 'under_review'])->assertOk();
        $this->actAs($admin)->postJson("{$url}/request-info", ['message' => 'Send a photo'])->assertOk();
        $this->actAs($c)->postJson("{$mine}/respond-details", ['message' => 'Here', 'files' => [$this->photo()]])->assertOk()->assertJsonPath('data.status', 'under_review');
        $this->actAs($admin)->postJson("{$url}/approve", ['is_return_authorization' => true, 'who_pays_shipping' => 'mecarvi', 'return_window_days' => 10])->assertOk();
        // After approval the customer can only ask for a cancellation; staff decide.
        $this->actAs($c)->postJson("{$mine}/cancel")->assertOk();
        $this->assertSame('approved', EcommerceReturn::findOrFail($id)->status);
        $this->actAs($other)->postJson("{$mine}/tracking", ['carrier' => 'UPS', 'tracking_number' => '1'])->assertStatus(403);
        $ship = ['carrier' => 'UPS', 'tracking_number' => '1Z999AA1', 'shipping_date' => now()->toDateString(), 'customer_confirmed' => true];
        // Every field marked * in the popup is required, plus a label or receipt.
        $this->actAs($c)->postJson("{$mine}/tracking", ['carrier' => 'UPS', 'tracking_number' => '1Z999AA1'])->assertStatus(422)->assertJsonValidationErrors(['shipping_date', 'customer_confirmed']);
        $this->actAs($c)->postJson("{$mine}/tracking", $ship)->assertStatus(422)->assertJsonValidationErrors('files');
        $this->actAs($c)->postJson("{$mine}/tracking", array_merge($ship, ['shipping_date' => now()->addDays(3)->toDateString(), 'files' => [$this->photo()]]))->assertStatus(422)->assertJsonValidationErrors('shipping_date');
        $this->actAs($c)->postJson("{$mine}/tracking", $ship + ['files' => [$this->photo()]])->assertOk()->assertJsonPath('data.status', 'item_returned');
        $this->actAs($admin)->postJson("{$url}/receive")->assertOk();

        $inspect = ['inspection_condition' => 'One worn', 'items' => [['order_item_id' => $itemId, 'condition' => 'Worn', 'accepted_qty' => 3]]];
        $this->actAs($admin)->postJson("{$url}/inspect", $inspect)->assertStatus(422);
        $inspect['items'][0]['accepted_qty'] = 1;
        $this->actAs($admin)->postJson("{$url}/inspect", $inspect)->assertOk();
        $pay = ['refund_method' => 'Bank Transfer', 'manual_payout_confirmed' => true];
        $this->actAs($admin)->postJson("{$url}/approve", $pay + ['approved_amount' => 100])->assertStatus(422); // one unit was not accepted
        $this->actAs($admin)->postJson("{$url}/approve", $pay + ['approved_amount' => 45, 'adjustments' => ['restockingFee' => 5]])->assertOk();

        $steps = $this->actAs($c)->getJson($mine)->json('data.timeline');
        $this->assertSame(array_fill(0, 7, true), array_column($steps, 'completed'));
        foreach (['submitted', 'under_review', 'more_info', 'approved', 'item_returned', 'item_received', 'inspected', 'refunded'] as $event) {
            $this->assertTrue(UserNotification::where('user_id', $c->id)->where('type', "return_{$event}")->exists(), $event);
        }
        $actions = array_column(EcommerceReturn::find($id)->adjustments['audit_log'], 'action');
        foreach (['submitted', 'more_info_requested', 'return_authorized', 'return_shipped', 'item_received', 'inspection_recorded', 'fee_adjusted', 'refund_approved'] as $action) {
            $this->assertContains($action, $actions);
        }
        $this->assertSame([], \App\Models\EmailNotificationLog::where('event_key', 'like', 'customer_return_%')->where('error_message', 'like', '%No active template%')->pluck('event_key')->all());
    }

    public function test_declines_and_permissions(): void
    {
        $c = $this->user('customer');
        $admin = $this->user('super_admin');
        $editor = $this->user('editor');
        Permission::firstOrCreate(['name' => 'manage-returns-replacements', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'manage-refunds', 'guard_name' => 'web']);
        $staff = $this->user('staff');
        $staff->givePermissionTo('manage-returns-replacements');

        $id = $this->submit($c, $this->order($c))->json('data.id');
        $url = self::ADMIN . "/{$id}";
        $this->actAs($editor)->postJson("{$url}/approve", ['is_return_authorization' => true])->assertStatus(403);
        $this->actAs($c)->postJson("{$url}/approve", ['is_return_authorization' => true])->assertStatus(403);
        $this->actAs($staff)->postJson("{$url}/decline", [])->assertStatus(422);
        $this->actAs($staff)->postJson("{$url}/approve", ['is_return_authorization' => true])->assertOk();
        $this->actAs($staff)->postJson("{$url}/receive")->assertOk();
        $this->actAs($staff)->postJson("{$url}/inspect", ['inspection_condition' => 'Worn'])->assertOk();
        $this->actAs($staff)->postJson("{$url}/approve", ['refund_method' => 'Bank Transfer', 'manual_payout_confirmed' => true])->assertStatus(403); // may not pay
        $this->actAs($staff)->postJson("{$url}/decline", ['decline_reason' => 'Signs of use'])->assertStatus(422); // explanation needed
        $this->actAs($staff)->postJson("{$url}/decline", ['decline_reason' => 'Signs of use', 'decline_details' => 'Washed'])->assertOk();
        $r = EcommerceReturn::find($id);
        $this->assertSame(['declined', 'Signs of use', 'Washed'], [$r->status, $r->decline_reason, $r->decline_details]);
        $this->actAs($c)->getJson("/api/ecommerce/returns/{$id}")->assertSee('Signs of use');
        $this->actAs($c)->postJson("/api/ecommerce/returns/{$id}/cancel")->assertStatus(422);

        // Direct claims made before returns became required have their own stage.
        $o = $this->order($c);
        $claim = EcommerceReturn::create(['return_number' => '#RFN-77', 'user_id' => $c->id, 'order_id' => $o->id, 'order_number' => $o->order_number, 'customer_name' => 'x', 'reason' => 'x', 'status' => 'pending', 'refund_amount' => 20, 'refund_origin' => 'direct_refund', 'claim_type' => 'package_not_received'])->id;
        $this->actAs($admin)->putJson(self::ADMIN . "/{$claim}/status", ['status' => 'investigation'])->assertOk();
        $this->assertTrue(UserNotification::where('type', 'return_investigation')->exists());
        // A return number that is not a customer's own is never guessed from its digits.
        $this->actAs($this->user('customer'))->getJson("/api/ecommerce/returns/ret-{$id}")->assertStatus(404);
    }
}
