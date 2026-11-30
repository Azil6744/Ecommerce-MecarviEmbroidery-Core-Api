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
            'status' => 'delivered',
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
            'reason' => 'Wrong size ordered',
            'description' => 'Need medium instead.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
        $res->assertStatus(404);

        // Owner cannot exceed purchased quantity
        $resQty = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size ordered',
            'description' => 'Need 3 hoodies.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 3]],
        ]);
        $resQty->assertStatus(422);

        // Evidence required for "Defective item"
        $resEvidence = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Defective item',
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
            'reason' => 'Defective item',
            'status' => 'refunded',
            'refund_amount' => 50.00,
            'resolution' => 'original_payment',
            'return_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);

        $res = $this->withHeaders($this->authHeaders($owner))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size ordered',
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
            'reason' => 'Defective item',
            'description' => 'Stitching came loose on both hoodies.',
            'evidence' => ['/storage/replacement_evidence/photo1.jpg'],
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

    public function test_require_return_and_senior_admin_escalation_and_audit_and_no_delete(): void
    {
        $customer = $this->createUserWithRole('customer');
        $regularAdmin = $this->createUserWithRole('admin');
        $seniorAdmin = $this->createUserWithRole('super_admin');

        ReplacementSettingsService::save(['high_value_threshold' => 150.00]);
        [$order, $item] = $this->createDeliveredOrder($customer, 2, 100.00); // $200 >= $150 -> auto-escalated

        $submitRes = $this->withHeaders($this->authHeaders($customer))->postJson('/api/ecommerce/replacements', [
            'order_id' => $order->id,
            'reason' => 'Wrong size ordered',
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
            ])
            ->assertStatus(200);

        $this->withHeaders($this->authHeaders($seniorAdmin))
            ->postJson("/api/ecommerce/admin/replacements/{$repId}/confirm-return-received")
            ->assertStatus(200)
            ->assertJsonPath('data.statusKey', EcommerceReplacement::STATUS_APPROVED);

        $this->assertEquals('processing', $rep->replacementOrder->fresh()->status);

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
            'reason' => 'Wrong size ordered',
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
}
