<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceReferralCommission;
use App\Models\EcommerceReplacement;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Services\ReplacementSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderReplacementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response([], 500)); // never the running sign-in service
        \Illuminate\Support\Facades\Storage::fake('public');
    }

    private function authHeaders(User $user): array
    {
        $token = $user->createToken('test-token')->plainTextToken;

        return [
            'Authorization' => 'Bearer ' . $token,
            'X-Central-Auth-Token' => $token,
        ];
    }

    private function createUserWithRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($role);

        return $user;
    }

    private function createDeliveredOrder(User $customer, int $qty = 2, float $unitPrice = 50.00): array
    {
        $order = EcommerceOrder::create([
            'order_number' => 'ORD-2026-' . random_int(100000, 999999),
            'user_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => $qty * $unitPrice,
            'subtotal' => $qty * $unitPrice,
            'order_date' => now()->toDateString(),
            'delivered_at' => now()->subDays(3),
            'shipping_address' => '123 Main St, Atlanta, GA 30303, USA',
        ]);

        $item = EcommerceOrderItem::create([
            'order_id' => $order->id,
            'product_id' => null,
            'product_name' => 'Custom Embroidered Hoodie',
            'product_sku' => 'CEH-BLK-L',
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'total_price' => $qty * $unitPrice,
            'product_options' => ['color' => 'Black', 'size' => 'Large', 'artwork' => 'logo-v2.png'],
        ]);

        EcommerceOrderProof::create([
            'order_id' => $order->id,
            'proof_type' => 'embroidery',
            'title' => 'Approved Chest Logo',
            'file_path' => 'proofs/logo-v2.png',
            'status' => 'approved',
            'approved_at' => now()->subDays(5),
        ]);

        return [$order, $item];
    }

    public function test_customer_cannot_submit_replacement_for_other_users_order_or_exceeding_quantity(): void
    {
        $owner = $this->createUserWithRole('customer');
        $other = $this->createUserWithRole('customer');
        [$order, $item] = $this->createDeliveredOrder($owner, 2, 40.00);

        // Other user cannot submit for owner's order
        $res = $this->withHeaders($this->authHeaders($other))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Need medium instead.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $res->assertStatus(404);

        // Owner cannot exceed purchased quantity
        $resQty = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Need 3 hoodies.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 3]],
        ]);
        $resQty->assertStatus(422);

        // Evidence required for "Defective / Damaged"
        $resEvidence = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Defective / Damaged',
            'description' => 'Hole in sleeve.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $resEvidence->assertStatus(422);
    }

    public function test_customer_cannot_replace_already_refunded_item_or_create_duplicate(): void
    {
        $owner = $this->createUserWithRole('customer');
        [$order, $item] = $this->createDeliveredOrder($owner, 1, 50.00);

        EcommerceReturn::create([
            'return_number' => '#RTN-2026-00001',
            'user_id' => $owner->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $owner->name,
            'reason' => 'Defective / Damaged',
            'status' => 'refunded',
            'refund_amount' => 50.00,
            'resolution' => 'original_payment',
            'return_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);

        $res = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Want replacement too.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $res->assertStatus(422);
    }

    public function test_full_approval_creates_zero_balance_replacement_order_with_copied_proofs_and_no_commission(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('super_admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 2, 50.00);

        $submitRes = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Defective / Damaged',
            'description' => 'Stitching came loose on both hoodies.',
            'evidence' => [$this->photo()],
            'items' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ]);
        $submitRes->assertStatus(201);
        $repId = $submitRes->json('data.id');

        // Partial approval of 1 out of 2
        $approveRes = $this->withHeaders($this->authHeaders($admin))->postJson("/api/ecommerce/admin/replacements/{$repId}/approve", [
            'items' => [['id' => $submitRes->json('data.items.0.id'), 'approved_qty' => 1]],
            'adminNotes' => 'Approved 1 unit.',
        ]);
        $approveRes->assertStatus(200);
        $approveRes->assertJsonPath('data.status', 'Partially Approved');

        $rep = EcommerceReplacement::findOrFail($repId);
        $this->assertNotNull($rep->replacement_order_id);

        $repOrder = EcommerceOrder::with(['items', 'proofs'])->findOrFail($rep->replacement_order_id);
        $this->assertTrue((bool) $repOrder->is_replacement);
        $this->assertEquals($order->id, $repOrder->parent_order_id);
        $this->assertEquals(0.00, (float) $repOrder->total_amount);
        $this->assertEquals(0, (int) $repOrder->loyalty_points_earned);
        $this->assertEquals(1, $repOrder->items->first()->quantity);
        $this->assertEquals('logo-v2.png', $repOrder->items->first()->product_options['artwork'] ?? null);
        $this->assertCount(1, $repOrder->proofs);
        $this->assertEquals(0, EcommerceReferralCommission::where('order_id', $repOrder->id)->count());

        // Original order unchanged
        $order->refresh();
        $this->assertEquals(100.00, (float) $order->total_amount);
    }

    public function test_customer_payload_carries_decision_popup_details(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('super_admin');

        // Approved request
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 40.00);
        $submit = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Defective / Damaged',
            'description' => 'Hole near the pocket.',
            'evidence' => [$this->photo()],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertStatus(201);
        $id = $submit->json('data.id');
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/ecommerce/admin/replacements/{$id}/approve", [])->assertStatus(200);

        $mine = $this->withHeaders($this->authHeaders($customer))->getJson("/api/ecommerce/replacements/{$id}")->assertOk();
        $mine->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.replacement_type', 'same_product');
        $this->assertNotEmpty($mine->json('data.replacement_order_number'));
        $this->assertNotEmpty($mine->json('data.reviewed_at'));
        $this->assertNotEmpty($mine->json('data.approved_at'));
        $this->assertArrayHasKey('replacement_specs', $mine->json('data.items.0'));
        $this->assertArrayHasKey('order_status_dates', $mine->json('data'));

        // Declined request
        [$order2, $item2] = $this->createDeliveredOrder($customer, 1, 30.00);
        $id2 = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order2->id,
            'reason' => 'Wrong size received',
            'description' => 'Need S.',
            'items' => [['order_item_id' => $item2->id, 'quantity' => 1]],
        ])->json('data.id');
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/ecommerce/admin/replacements/{$id2}/decline", [
            'decline_reason' => 'Does Not Meet Replacement Policy',
            'decline_details' => 'Normal wear and tear.',
        ])->assertStatus(200);

        $declined = $this->withHeaders($this->authHeaders($customer))->getJson('/api/ecommerce/replacements')->assertOk();
        $row = collect($declined->json('data.data'))->firstWhere('id', $id2);
        $this->assertSame('declined', $row['status']);
        $this->assertSame('Does Not Meet Replacement Policy', $row['decline_reason']);
        $this->assertSame('Normal wear and tear.', $row['decline_details']);
        $this->assertNotEmpty($row['declined_at']);
        $this->assertNotEmpty($row['reviewed_at']);
    }

    public function test_require_return_and_senior_admin_escalation_and_audit_and_no_delete(): void
    {
        $customer = $this->createUserWithRole('customer');
        $regularAdmin = $this->createUserWithRole('admin');
        $seniorAdmin = $this->createUserWithRole('super_admin');

        ReplacementSettingsService::save(['high_value_threshold' => 150.00]);
        [$order, $item] = $this->createDeliveredOrder($customer, 2, 100.00); // $200 >= $150 -> auto-escalated

        $submitRes = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Need XL instead of L.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ]);
        $submitRes->assertStatus(201);
        $repId = $submitRes->json('data.id');
        $this->assertEquals(EcommerceReplacement::STATUS_ESCALATED, $submitRes->json('data.status'));

        // Regular admin cannot approve escalated high-value request
        $this->withHeaders($this->authHeaders($regularAdmin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/approve", ['require_return' => true])
            ->assertStatus(403);

        // Senior admin approves with require_return
        $this->withHeaders($this->authHeaders($seniorAdmin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/approve", ['require_return' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.statusKey', EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN);

        $rep = EcommerceReplacement::findOrFail($repId);
        $this->assertEquals('on_hold_awaiting_return', $rep->replacementOrder->status);

        // Customer uploads return tracking, senior admin confirms receipt
        $this->withHeaders($this->authHeaders($customer))
            ->postJson("/api/ecommerce/replacements/{$repId}/tracking", [
                'carrier' => 'FedEx',
                'tracking_number' => 'FDX-998877',
                'shipping_date' => now()->toDateString(),
                'estimated_delivery' => now()->addDays(3)->toDateString(),
                'files' => [$this->photo()],
                'customer_confirmed' => true,
            ])
            ->assertStatus(200);

        $this->withHeaders($this->authHeaders($seniorAdmin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/confirm-return-received")
            ->assertStatus(200)
            ->assertJsonPath('data.statusKey', EcommerceReplacement::STATUS_APPROVED);

        $this->assertEquals('confirmed', $rep->replacementOrder->fresh()->status);

        // Permanent delete is forbidden for both customer and admin
        $this->withHeaders($this->authHeaders($customer))->deleteJson("/api/ecommerce/replacements/{$repId}")->assertStatus(403);
        $this->withHeaders($this->authHeaders($seniorAdmin))->deleteJson("/api/ecommerce/admin/replacements/{$repId}")->assertStatus(403);
    }

    public function test_decline_requires_mandatory_reason_and_expiry_command_works(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('super_admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 30.00);

        $submitRes = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Need S.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $repId = $submitRes->json('data.id');

        // Decline without reason fails validation
        $this->withHeaders($this->authHeaders($admin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/decline", [])
            ->assertStatus(422);

        // Request more details, backdate deadline, and run expire command
        $this->withHeaders($this->authHeaders($admin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/request-details", ['message' => 'Please upload photo of tag.'])
            ->assertStatus(200)
            ->assertJsonPath('data.statusKey', EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE);

        EcommerceReplacement::where('id', $repId)->update(['customer_response_deadline_at' => now()->subDay()]);
        Artisan::call('replacements:expire-overdue');

        $this->assertEquals(EcommerceReplacement::STATUS_EXPIRED, EcommerceReplacement::findOrFail($repId)->status);
    }

    private function photo(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    private function actAs(User $user)
    {
        app('auth')->forgetGuards();

        return $this->withHeaders($this->authHeaders($user));
    }

    private function submit(User $customer, EcommerceOrder $order, array $items, array $extra = [])
    {
        return $this->actAs($customer)->postJson('/api/ecommerce/replacements', array_merge([
            'order_id' => $order->id,
            'reason' => 'Wrong size received',
            'description' => 'Not what I ordered.',
            'items' => $items,
        ], $extra));
    }

    private function admin(User $admin, $id, string $action, array $data = [])
    {
        return $this->actAs($admin)->postJson("/api/ecommerce/admin/replacements/{$id}/{$action}", $data);
    }

    /** Takes an approved replacement through production and quality control. */
    private function produce(User $admin, $id): void
    {
        foreach (['in_production', 'quality_control'] as $stage) {
            $this->admin($admin, $id, 'advance', ['status' => $stage])->assertStatus(200);
        }
    }

    public function test_quantity_and_product_cannot_be_manipulated(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('admin');
        $senior = $this->createUserWithRole('super_admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 2, 5.00);
        $line = ['order_item_id' => $item->id, 'quantity' => 2];

        $this->submit($customer, $order, [$line, $line])->assertStatus(422);
        // Only a real, sellable product can be chosen; names, SKUs and artwork sent by the browser are ignored.
        $this->submit($customer, $order, [$line + ['replacement_product_id' => 999999]])->assertStatus(422);
        $hidden = \App\Models\Product::create(['name' => 'Hidden', 'sku' => 'HID', 'description' => 'x', 'price' => 5, 'is_active' => false, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 5, 'attributes' => []]);
        $this->submit($customer, $order, [$line + ['replacement_product_id' => $hidden->id]])->assertStatus(422);

        // Same product in another colour and size: decoration and artwork stay.
        $res = $this->submit($customer, $order, [$line + ['color' => 'Navy', 'size' => 'XL', 'replacement_specs' => ['artwork' => 'other.png']]]);
        $res->assertStatus(201)->assertJsonPath('data.status', EcommerceReplacement::STATUS_PENDING_REVIEW);
        $this->admin($admin, $res->json('data.id'), 'approve')->assertStatus(200);
        $made = EcommerceReplacement::find($res->json('data.id'))->replacementOrder;
        $this->assertSame('Custom Embroidered Hoodie', $made->items->first()->product_name);
        $this->assertSame(['Navy', 'XL', 'logo-v2.png'], array_values(\Illuminate\Support\Arr::only($made->items->first()->product_options, ['color', 'size', 'artwork'])));
        $this->assertSame($order->order_number . '-R1', $made->order_number);
        $shown = $this->actAs($admin)->getJson('/api/ecommerce/admin/replacements/' . $res->json('data.id'))->json('data.items.0');
        $this->assertSame(['Black', 'Large', 'Navy', 'XL'], [$shown['originalProduct']['color'], $shown['originalProduct']['size'], $shown['replacementProduct']['color'], $shown['replacementProduct']['size']]);

        // A different product at another price is sent to senior review with the difference, then made as chosen.
        [$order2, $item2] = $this->createDeliveredOrder($customer, 1, 20.00);
        $polo = \App\Models\Product::create(['name' => 'Polo', 'sku' => 'POLO-1', 'description' => 'x', 'price' => 35, 'is_active' => true, 'is_digital' => false, 'product_type' => 'physical', 'stock_quantity' => 5, 'attributes' => []]);
        $res = $this->submit($customer, $order2, [['order_item_id' => $item2->id, 'quantity' => 1, 'replacement_product_id' => $polo->id, 'color' => 'White', 'size' => 'M']]);
        $res->assertStatus(201)->assertJsonPath('data.status', EcommerceReplacement::STATUS_ESCALATED);
        $rep = EcommerceReplacement::find($res->json('data.id'));
        $this->assertSame('different_product', $rep->replacement_type);
        $this->assertStringContainsString('customer owes $15.00', collect($rep->review_flags)->firstWhere('code', 'price_difference')['message']);
        $this->admin($senior, $rep->id, 'approve')->assertStatus(200);
        $line2 = $rep->fresh()->replacementOrder->items->first();
        $this->assertSame([$polo->id, 'Polo', 'POLO-1', 'White', 'M'], [$line2->product_id, $line2->product_name, $line2->product_sku, $line2->product_options['color'], $line2->product_options['size']]);
        $this->assertArrayNotHasKey('artwork', $line2->product_options);
        $this->assertSame(4, (int) $polo->fresh()->stock_quantity);

        // Already being replaced: not again, and not refunded as well.
        $this->submit($customer, $order, [$line])->assertStatus(422);
        $this->actAs($customer)->postJson('/api/ecommerce/returns', [
            'order_id' => $order->id, 'reason' => 'x', 'return_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    public function test_compensated_items_are_refused(): void
    {
        $customer = $this->createUserWithRole('customer');
        $make = function (array $return = [], array $orderChange = []) use ($customer) {
            [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
            $order->update($orderChange ?: ['notes' => 'x']);
            if ($return) {
                EcommerceReturn::create($return + [
                    'return_number' => '#RTN-' . uniqid(), 'user_id' => $customer->id, 'order_id' => $order->id,
                    'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'x', 'refund_amount' => 1,
                    'return_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
                ]);
            }

            return $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->status();
        };
        ReplacementSettingsService::save(['abuse_flag_threshold_count' => 100, 'max_requests_per_account' => 100]);

        $this->assertSame(422, $make([], ['payment_status' => 'refunded']));
        $this->assertSame(422, $make(['status' => 'pending']));
        $this->assertSame(422, $make(['status' => 'refunded', 'refund_origin' => 'direct_refund', 'claim_type' => 'package_not_received']));
        $this->assertSame(201, $make(['status' => 'refunded', 'refund_origin' => 'direct_refund', 'claim_type' => 'duplicate_charge']));
        $this->assertSame(201, $make(['status' => 'declined']));
    }

    public function test_a_replacement_cannot_be_replaced_or_returned_again(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 40.00);

        $first = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $this->admin($admin, $first, 'approve')->assertStatus(200);
        $this->produce($admin, $first);
        $this->admin($admin, $first, 'ship', ['carrier' => 'UPS', 'tracking_number' => '1Z'])->assertStatus(200);
        $this->admin($admin, $first, 'complete')->assertStatus(200);

        $made = EcommerceReplacement::find($first)->replacementOrder;
        $made->update(['status' => 'completed']); // even once completed
        $line = [['order_item_id' => $made->items->first()->id, 'quantity' => 1]];
        $this->submit($customer, $made, $line)->assertStatus(422)->assertJsonFragment(['message' => 'A replacement or complimentary item cannot be replaced again.']);
        $this->actAs($customer)->postJson('/api/ecommerce/returns', ['order_id' => $made->id, 'reason' => 'Wrong size', 'return_items' => $line])->assertStatus(422);
        $shown = $this->actAs($customer)->getJson("/api/ecommerce/orders/{$made->id}")->json('data');
        $this->assertTrue($shown['is_replacement']);
        $this->assertFalse($shown['can_return']);
        $this->assertSame(1, EcommerceReplacement::count());
    }

    public function test_steps_cannot_be_skipped_and_request_follows_its_order(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('admin');
        $senior = $this->createUserWithRole('super_admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
        $id = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $ship = ['carrier' => 'UPS', 'tracking_number' => '1Z9'];

        $this->admin($admin, $id, 'ship', $ship)->assertStatus(422);
        $this->admin($admin, $id, 'complete')->assertStatus(422);
        $this->admin($admin, $id, 'approve', ['require_return' => true])->assertStatus(200);
        $made = EcommerceReplacement::find($id)->replacementOrder;
        $this->admin($admin, $id, 'ship', $ship)->assertStatus(422);
        $this->admin($admin, $id, 'advance', ['status' => 'in_production'])->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$made->id}/status", ['status' => 'shipped'])->assertStatus(422);
        $this->admin($admin, $id, 'approve')->assertStatus(422);
        $this->admin($admin, $id, 'decline', ['decline_reason' => 'x'])->assertStatus(403);

        $this->actAs($customer)->postJson("/api/ecommerce/replacements/{$id}/tracking", ['carrier' => 'UPS', 'tracking_number' => 'RET1', 'shipping_date' => now()->toDateString(), 'files' => [$this->photo()], 'customer_confirmed' => true])->assertStatus(200);
        $this->admin($admin, $id, 'confirm-return-received')->assertStatus(200);
        $this->admin($admin, $id, 'ship', $ship)->assertStatus(422);
        $this->produce($admin, $id);
        // A failed quality check goes back to production.
        $this->admin($admin, $id, 'advance', ['status' => 'in_production'])->assertStatus(200);
        $this->admin($admin, $id, 'advance', ['status' => 'quality_control'])->assertStatus(200);

        // The normal Orders page works too, and the request follows.
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$made->id}/status", [
            'status' => 'shipped', 'payment_status' => 'paid', 'tracking_carrier' => 'UPS', 'tracking_number' => '1Z9', 'ship_from' => 'Mecarvi Warehouse', 'ship_to' => 'Customer address',
        ])->assertStatus(200);
        $rep = EcommerceReplacement::find($id);
        $this->assertSame('1Z9', $rep->replacement_tracking_number);
        $this->assertSame('complimentary', $made->fresh()->payment_status);
        $this->admin($senior, $id, 'decline', ['decline_reason' => 'too late'])->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$made->id}/status", ['status' => 'delivered'])->assertStatus(422);
        $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$made->id}/status", [
            'status' => 'delivered', 'delivery_date' => now()->toDateString(), 'delivery_time' => now()->subMinute()->format('H:i'), 'delivered_by' => 'UPS – Ground', 'delivery_confirmation' => 'confirmed',
        ])->assertStatus(200);
        $this->assertSame('completed', $rep->fresh()->status);
        $this->admin($admin, $id, 'decline', ['decline_reason' => 'x'])->assertStatus(422);

        foreach (['submitted', 'awaiting_product_return', 'return_tracking_received', 'return_received', 'in_production', 'quality_control', 'shipped', 'delivered'] as $event) {
            $this->assertTrue(\App\Models\UserNotification::where('user_id', $customer->id)->where('type', "replacement_{$event}")->exists(), $event);
            $log = \App\Models\EmailNotificationLog::where('event_key', "customer_replacement_{$event}")->first();
            $this->assertNotNull($log, "email {$event}");
            $this->assertStringNotContainsString('No active template', (string) $log->error_message);
        }
    }

    public function test_approval_can_be_withdrawn_before_shipping_and_expiry_cancels_the_order(): void
    {
        $customer = $this->createUserWithRole('customer');
        $senior = $this->createUserWithRole('super_admin');
        ReplacementSettingsService::save(['abuse_flag_threshold_count' => 100]);

        [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
        $id = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $this->admin($senior, $id, 'approve')->assertStatus(200);
        $this->admin($senior, $id, 'decline', ['decline_reason' => 'Mistake'])->assertStatus(200);
        $this->assertSame('cancelled', EcommerceReplacement::find($id)->replacementOrder->status);

        $id = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $this->assertNotNull($id, 'a declined request frees the item');
        $this->admin($senior, $id, 'approve', ['require_return' => true])->assertStatus(200);
        EcommerceReplacement::whereKey($id)->update(['return_deadline_at' => now()->subDay()]);
        Artisan::call('replacements:expire-overdue');
        $rep = EcommerceReplacement::find($id);
        $this->assertSame('expired', $rep->status);
        $this->assertSame('cancelled', $rep->replacementOrder->status);
        $this->expectException(\LogicException::class);
        $rep->delete();
    }

    public function test_address_evidence_settings_and_permissions(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('admin');
        $editor = $this->createUserWithRole('editor');
        ReplacementSettingsService::save(['abuse_flag_threshold_count' => 100, 'max_requests_per_account' => 100]);
        $home = ['street' => '1 A St', 'city' => 'Atlanta', 'state' => 'GA', 'zip' => '30303'];
        $make = function (array $extra) use ($customer, $home) {
            [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
            $order->update(['shipping_address' => json_encode($home)]);

            return $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]], $extra);
        };

        $make(['shipping_address' => $home])->assertStatus(201)->assertJsonPath('data.shipping_address_changed', false);
        $moved = $make(['shipping_address' => ['street' => '9 New Rd', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101']]);
        $moved->assertJsonPath('data.shipping_address_changed', true);
        $this->admin($admin, $moved->json('data.id'), 'approve')->assertStatus(422);
        $this->admin($admin, $moved->json('data.id'), 'verify-address')->assertStatus(200);
        $this->admin($admin, $moved->json('data.id'), 'approve')->assertStatus(200);
        $saved = json_decode(EcommerceReplacement::find($moved->json('data.id'))->replacementOrder->shipping_address, true);
        $this->assertSame(['9 New Rd', 'Miami', 'FL', '33101'], [$saved['street'], $saved['city'], $saved['state'], $saved['zip']]);

        $make(['reason' => 'Defective / Damaged', 'evidence' => ['not a file']])->assertStatus(422);
        $make(['reason' => 'Defective / Damaged', 'evidence' => ['data:image/png;base64,' . base64_encode('<html><script>1</script></html>')]])->assertStatus(422);
        $make(['reason' => 'Defective / Damaged', 'evidence' => [$this->photo()]])->assertStatus(201);
        ReplacementSettingsService::save(['require_evidence' => false]);
        $open = $make(['reason' => 'Defective / Damaged']);
        $open->assertStatus(201);

        $this->admin($editor, $open->json('data.id'), 'approve')->assertStatus(403);
        $this->actAs($admin)->postJson('/api/ecommerce/admin/replacements/settings', ['eligibility_window_days' => -5])->assertStatus(422);
        $this->actAs($admin)->postJson('/api/ecommerce/admin/replacements/settings', [
            'eligible_reasons' => [['label' => 'Only reason', 'require_evidence' => false, 'shipping_responsibility' => 'customer']],
            'shipping_cost_responsibility' => 'reason_based',
        ])->assertStatus(200);
        $make([])->assertStatus(422);
        $paid = $make(['reason' => 'Only reason']);
        $paid->assertStatus(201)->assertJsonPath('data.shipping_cost_responsibility', 'customer');

        // A customer-paid shipping fee keeps the order at zero and blocks shipping until it is recorded.
        $id = $paid->json('data.id');
        $this->admin($admin, $id, 'approve', ['shipping_fee' => 9.5])->assertStatus(200);
        $this->assertEquals(0, (float) EcommerceReplacement::find($id)->replacementOrder->total_amount);
        $this->produce($admin, $id);
        $this->admin($admin, $id, 'ship', ['carrier' => 'UPS', 'tracking_number' => '1'])->assertStatus(422);
        $this->admin($admin, $id, 'shipping-fee', ['action' => 'waived', 'reference' => 'x'])->assertStatus(403);
        $this->admin($admin, $id, 'shipping-fee', ['action' => 'paid', 'reference' => 'CHK-1'])->assertStatus(200);
        $this->admin($admin, $id, 'ship', ['carrier' => 'UPS', 'tracking_number' => '1'])->assertStatus(200);
    }

    public function test_limits_go_to_senior_review_and_late_requests_need_an_exception(): void
    {
        $customer = $this->createUserWithRole('customer');
        $admin = $this->createUserWithRole('admin');
        $senior = $this->createUserWithRole('super_admin');
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
        $order->update(['delivered_at' => now()->subDays(60)]);
        $line = [['order_item_id' => $item->id, 'quantity' => 1]];

        $this->submit($customer, $order, $line)->assertStatus(422);
        $grant = ['order_number' => $order->order_number, 'reason' => 'VIP', 'valid_days' => 7];
        $this->actAs($admin)->postJson('/api/ecommerce/admin/replacements/exceptions', $grant)->assertStatus(403);
        $this->actAs($senior)->postJson('/api/ecommerce/admin/replacements/exceptions', $grant)->assertStatus(201);
        $late = $this->submit($customer, $order, $line);
        $late->assertStatus(201)->assertJsonPath('data.status', 'escalated');

        // Escalated requests can come back to normal review, and be withdrawn by the customer.
        $id = $late->json('data.id');
        $this->admin($admin, $id, 'return-to-review', ['note' => 'x'])->assertStatus(403);
        $this->admin($senior, $id, 'return-to-review', ['note' => 'fine', 'lift_senior_requirement' => true])->assertStatus(200);
        $this->actAs($customer)->postJson("/api/ecommerce/replacements/{$id}/withdraw")->assertStatus(200);
        $this->submit($customer, $order, $line)->assertStatus(422); // the exception is used up

        ReplacementSettingsService::save(['abuse_flag_threshold_count' => 2]);
        foreach ([1, 2] as $n) {
            \App\Models\EcommerceDispute::create(['dispute_number' => "D{$n}", 'user_id' => $customer->id, 'order_number' => 'X', 'customer_name' => 'x', 'type' => 'x', 'status' => 'Open', 'description' => 'x']);
        }
        [$order2, $item2] = $this->createDeliveredOrder($customer, 1, 20.00);
        $flagged = $this->submit($customer, $order2, [['order_item_id' => $item2->id, 'quantity' => 1]]);
        $flagged->assertJsonPath('data.status', 'escalated');
        $this->assertTrue((bool) $customer->fresh()->is_flagged_for_abuse);
        $this->admin($admin, $flagged->json('data.id'), 'account-flag', ['flagged' => false, 'reason' => 'ok'])->assertStatus(403);
        $this->admin($senior, $flagged->json('data.id'), 'account-flag', ['flagged' => false, 'reason' => 'ok'])->assertStatus(200);
        $this->assertFalse((bool) $customer->fresh()->is_flagged_for_abuse);

        // Private notes never reach the customer.
        $this->admin($admin, $flagged->json('data.id'), 'messages', ['message' => 'SECRET', 'is_internal' => true])->assertStatus(200);
        $this->actAs($customer)->postJson('/api/ecommerce/replacements/' . $flagged->json('data.id') . '/messages', ['message' => 'Hello'])->assertStatus(200);
        $seen = $this->actAs($customer)->getJson('/api/ecommerce/replacements/' . $flagged->json('data.id'));
        $this->assertStringNotContainsString('SECRET', $seen->getContent());
        $this->actAs($admin)->getJson('/api/ecommerce/admin/replacements/' . $flagged->json('data.id'))->assertSee('SECRET')->assertSee('Hello');
        $this->actAs($customer)->getJson("/api/ecommerce/replacements/eligibility/{$order2->id}")->assertJsonPath('data.items.0.eligible_qty', 0);
    }

    public function test_replaced_goods_cannot_be_refunded_as_well(): void
    {
        $customer = $this->createUserWithRole('customer');
        $senior = $this->createUserWithRole('super_admin');
        ReplacementSettingsService::save(['abuse_flag_threshold_count' => 100, 'max_requests_per_account' => 100]);
        // Claims made before returns became required; customers can no longer submit them.
        $claim = fn ($order, $type, $amount) => EcommerceReturn::create([
            'return_number' => '#RFN-' . uniqid(), 'user_id' => $customer->id, 'order_id' => $order->id, 'order_number' => $order->order_number,
            'customer_name' => 'x', 'reason' => 'x', 'status' => 'pending', 'refund_origin' => 'direct_refund', 'claim_type' => $type, 'refund_amount' => $amount,
        ]);
        $pay = ['refund_method' => 'Bank Transfer', 'manual_payout_confirmed' => true];

        // Everything replaced: nothing to pay for the goods.
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
        $id = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $this->admin($senior, $id, 'approve')->assertStatus(200);
        $this->actAs($customer)->postJson('/api/ecommerce/returns', ['order_id' => $order->id, 'reason' => 'Wrong size', 'return_items' => [['order_item_id' => $item->id, 'quantity' => 1]]])->assertStatus(422);
        $goods = $claim($order, 'package_not_received', 20);
        $this->actAs($senior)->postJson("/api/ecommerce/admin/returns/{$goods->id}/approve", $pay + ['approved_amount' => 20])->assertStatus(422);
        $goods->delete();
        $this->actAs($senior)->putJson("/api/ecommerce/admin/orders/{$order->id}/payment-status", ['payment_status' => 'refunded', 'note' => 'Refunded by bank'])->assertStatus(422);
        $this->actAs($senior)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertStatus(422);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->admin($senior, $id, 'decline', ['decline_reason' => 'Refund instead'])->assertStatus(200);
        $this->actAs($senior)->putJson("/api/ecommerce/admin/orders/{$order->id}/payment-status", ['payment_status' => 'refunded', 'note' => 'Refunded by bank'])->assertStatus(200);

        // Partly replaced: only the rest can be claimed, also when the claim was opened first and paid later.
        [$order, $item] = $this->createDeliveredOrder($customer, 3, 20.00);
        $id = $this->submit($customer, $order, [['order_item_id' => $item->id, 'quantity' => 1]])->json('data.id');
        $this->admin($senior, $id, 'approve')->assertStatus(200);
        $return = $claim($order, 'package_not_received', 60);
        $this->actAs($senior)->postJson("/api/ecommerce/admin/returns/{$return->id}/approve", $pay + ['approved_amount' => 60])->assertStatus(422);
        $this->actAs($senior)->postJson("/api/ecommerce/admin/returns/{$return->id}/approve", $pay + ['approved_amount' => 40])->assertStatus(200);
    }

    public function test_staff_roles_email_orders_and_pickup_through_returns(): void
    {
        $customer = $this->createUserWithRole('customer');
        $stranger = $this->createUserWithRole('customer');
        $senior = $this->createUserWithRole('super_admin');
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'manage-returns-replacements', 'guard_name' => 'web']);
        $manager = $this->createUserWithRole('manager');
        $plain = $this->createUserWithRole('staff');
        $manager->givePermissionTo('manage-returns-replacements');

        // A guest order placed with the customer's email.
        [$order, $item] = $this->createDeliveredOrder($customer, 1, 20.00);
        $order->update(['user_id' => null, 'customer_email' => strtoupper($customer->email)]);
        $line = [['order_item_id' => $item->id, 'quantity' => 1]];
        $this->submit($stranger, $order, $line)->assertStatus(404);
        $id = $this->submit($customer, $order, $line)->assertStatus(201)->json('data.id');
        // Another account's order is not theirs, even with the same email on it.
        [$other, $otherItem] = $this->createDeliveredOrder($stranger, 1, 20.00);
        $other->update(['customer_email' => $customer->email]);
        $this->submit($customer, $other, [['order_item_id' => $otherItem->id, 'quantity' => 1]])->assertStatus(404);

        foreach (['/api/ecommerce/admin/replacements', '/api/v1/admin/replacements'] as $url) {
            $this->actAs($manager)->getJson($url)->assertStatus(200);
            $this->actAs($plain)->getJson($url)->assertStatus(403);
            $this->actAs($customer)->getJson($url)->assertStatus(403);
        }
        $this->admin($plain, $id, 'approve')->assertStatus(403);
        $this->admin($customer, $id, 'approve')->assertStatus(403);
        $this->admin($manager, $id, 'approve')->assertStatus(200);

        // A pickup order replaced through a return stays a pickup order.
        [$pickup, $pickupItem] = $this->createDeliveredOrder($customer, 1, 20.00);
        $pickup->setAttribute('pickup_location_id', 7);
        $return = EcommerceReturn::create([
            'return_number' => '#RTN-P1', 'user_id' => $customer->id, 'order_id' => $pickup->id, 'order_number' => $pickup->order_number, 'customer_name' => 'x',
            'reason' => 'x', 'status' => 'inspection', 'refund_amount' => 20, 'received_at' => now(), 'inspection_condition' => 'Good',
            'return_items' => [['order_item_id' => $pickupItem->id, 'quantity' => 1]],
        ]);
        $return->setRelation('order', $pickup);
        $rep = \App\Services\ReturnRefundService::createReplacement($return, $senior, null);
        $this->assertSame('pickup', $rep->fulfillment_method);
        $this->assertSame('company', $rep->shipping_cost_responsibility);
        $this->assertSame('Store Pickup', $rep->replacementOrder->shipping_method);
    }

    public function test_form_gets_reasons_dates_and_choices_and_saves_condition_and_instructions(): void
    {
        $customer = $this->createUserWithRole('customer');
        [$order, $item] = $this->createDeliveredOrder($customer, 2, 30.00);
        $order->update(['delivered_at' => now()->subDays(5), 'order_date' => now()->subDays(10)]);

        $policy = $this->actAs($customer)->getJson('/api/ecommerce/replacements/policy')->assertOk()->json('data.eligible_reasons');
        $this->assertSame('Wrong size received', $policy[0]['label']);
        $this->assertSame('The item was received in a different size than ordered.', $policy[0]['description']);
        $this->assertContains('Other (please specify)', array_column($policy, 'label'));

        $form = $this->actAs($customer)->getJson("/api/ecommerce/replacements/eligibility/{$order->id}")->assertOk()->json('data');
        $this->assertSame(now()->subDays(5)->addDays(30)->toDateString(), $form['eligible_until']);
        $this->assertSame(now()->subDays(10)->toDateString(), $form['order_date']);
        $this->assertSame(['Black', 'Large', 2], [$form['items'][0]['color'], $form['items'][0]['size'], $form['items'][0]['eligible_qty']]);
        $this->assertEquals(30, $form['items'][0]['unit_price']);

        $line = [['order_item_id' => $item->id, 'quantity' => 1, 'color' => 'Navy', 'size' => 'M']];
        $this->submit($customer, $order, $line, ['item_condition' => 'broken'])->assertStatus(422);
        $res = $this->submit($customer, $order, $line, ['item_condition' => 'used', 'additional_instructions' => 'Please send in original packaging.'])->assertStatus(201);
        $res->assertJsonPath('data.item_condition', 'used')->assertJsonPath('data.additional_instructions', 'Please send in original packaging.');
        $this->assertStringStartsWith('#REP-', $res->json('data.request_number'));
        $admin = $this->createUserWithRole('admin');
        $shown = $this->actAs($admin)->getJson('/api/ecommerce/admin/replacements/' . $res->json('data.id'))->assertOk()->json('data');
        $this->assertSame(['used', 'Please send in original packaging.'], [$shown['itemCondition'], $shown['additionalInstructions']]);
    }
}
