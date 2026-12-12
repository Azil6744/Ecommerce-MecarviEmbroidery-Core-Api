<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderStatusEvent;
use App\Models\EcommerceReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderStatusFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::fake(fn () => Http::response([], 500));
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

    private function order(User $customer, string $status = 'pending', array $extra = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($extra + [
            'order_number' => 'ORD-' . random_int(100000, 999999), 'user_id' => $customer->id, 'customer_name' => 'x', 'customer_email' => $customer->email,
            'status' => $status, 'payment_status' => 'paid', 'total_amount' => 40, 'subtotal' => 40, 'order_date' => now(), 'shipping_address' => json_encode(['street' => '1 A St']),
            'payment_method' => 'bank_transfer',
        ]);
        $order->items()->create(['product_name' => 'Cap', 'product_sku' => 'C', 'quantity' => 2, 'unit_price' => 20, 'total_price' => 40]);

        return $order;
    }

    private function to(User $admin, EcommerceOrder $order, string $status, array $data = [])
    {
        return $this->actAs($admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", ['status' => $status] + $data);
    }

    private function qc(array $override = []): array
    {
        return $override + [
            'qc_result' => 'passed', 'next_action' => 'Move to Fulfillment', 'note' => 'All good.', 'inspected_by' => 'David Reynolds',
            'inspected_date' => now()->toDateString(), 'inspected_time' => now()->subMinutes(2)->format('H:i'),
            'checklist' => array_fill_keys(['artwork', 'embroidery', 'color', 'size', 'material', 'quantity', 'packaging'], 'pass'),
        ];
    }

    public function test_quality_control_inspection(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $order = $this->order($customer, 'production_complete');

        $this->to($admin, $order, 'quality_control', ['note' => 'x'])->assertStatus(422); // the inspection is required
        $failed = $this->qc()['checklist'];
        $failed['color'] = 'fail';
        $this->to($admin, $order, 'quality_control', $this->qc(['checklist' => $failed]))->assertStatus(422); // passed needs every item to pass
        $this->to($admin, $order, 'quality_control', $this->qc(['qc_result' => 'rework']))->assertStatus(422); // rework needs a failed item
        $this->to($admin, $order, 'quality_control', $this->qc(['qc_result' => 'rework', 'checklist' => $failed]))->assertStatus(422); // next action must fit
        $this->to($admin, $order, 'quality_control', $this->qc(['inspected_date' => now()->addDays(3)->toDateString()]))->assertStatus(422);

        $res = $this->actAs($admin)->put("/api/ecommerce/admin/orders/{$order->id}/status", $this->qc([
            'status' => 'quality_control', 'qc_result' => 'rework', 'next_action' => 'Return to Production for Rework',
            'checklist' => json_encode($failed), 'note' => 'Thread colour off on the logo.',
            'attachments' => [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->create('report.pdf', 100, 'application/pdf')],
        ]), ['Accept' => 'application/json'])->assertOk();
        $qc = $res->json('data.order.quality_control');
        $this->assertSame('quality_control', $order->fresh()->status);
        $this->assertSame('Rework Required', $qc['final_status']);
        $this->assertSame('Production Complete', $qc['production_stage']);
        $this->assertMatchesRegularExpression('/^QC-\d{4}-\d{5}$/', $qc['reference']);
        $this->assertSame('fail', collect($qc['checklist'])->firstWhere('key', 'color')['result']);
        $this->assertCount(2, $qc['attachments']);
        $url = $qc['attachments'][0]['url'];
        $this->get(parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY))->assertOk();

        // The findings stay with staff: internal log line, hidden from the customer's order.
        $this->assertTrue((bool) EcommerceOrderStatusEvent::where('order_id', $order->id)->where('status', 'qc_inspection')->value('is_internal'));
        $mine = $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->assertOk();
        $this->assertStringNotContainsString('Thread colour off', $mine->getContent());
    }

    public function test_any_status_can_be_chosen_with_required_details(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $order = $this->order($customer);
        $note = ['note' => 'Step done'];

        $options = fn () => collect($this->actAs($admin)->getJson("/api/ecommerce/admin/orders/{$order->id}")->json('data.order.status_options'))->pluck('value')->all();
        // Every status can be chosen; the admin decides the order of steps.
        $this->assertCount(22, $options()); // all 21 statuses (Pending is automatic) + Order Verification
        $this->assertContains('completed', $options());
        $this->to($admin, $order, 'processing')->assertStatus(422); // details required
        $this->to($admin, $order, 'pending', $note)->assertStatus(422); // never chosen by hand

        $this->to($admin, $order, 'processing', $note)->assertOk();
        // Proof stage: sending and answering the proof moves the order by itself.
        $this->to($admin, $order, 'order_proof_required', $note)->assertOk();
        $proof = $order->proofs()->create(['title' => 'Logo', 'proof_type' => 'Digital Proof', 'file_path' => 'p.pdf', 'status' => 'draft']);
        $this->actAs($admin)->postJson("/api/v1/admin/order-proofs/{$proof->id}/send", [])->assertOk();
        $this->assertSame('order_proof_sent', $order->fresh()->status);
        $this->actAs($customer)->postJson("/api/ecommerce/proofs/{$proof->id}/request-revision", ['reason' => 'Bigger logo'])->assertOk();
        $this->assertSame('order_proof_required', $order->fresh()->status);
        $this->actAs($admin)->postJson("/api/v1/admin/order-proofs/{$proof->id}/send", [])->assertOk();
        $this->to($admin, $order, 'awaiting_proof_approval', $note + ['expected_status' => 'order_proof_sent'])->assertOk();
        $this->actAs($customer)->postJson("/api/ecommerce/proofs/{$proof->id}/approve")->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame(null, EcommerceOrderStatusEvent::where('order_id', $order->id)->where('status', 'confirmed')->value('user_id')); // a system change

        foreach (['in_production', 'production_complete', 'quality_control', 'preparing_for_shipment'] as $status) {
            $this->to($admin, $order, $status, ($status === 'quality_control' ? $this->qc() : $note) + ['expected_status' => $order->fresh()->status])->assertOk();
        }
        $this->to($admin, $order, 'processing', $note + ['expected_status' => 'processing'])->assertStatus(409); // stale screen

        $ship = ['tracking_carrier' => 'UPS', 'tracking_number' => '1Z9', 'ship_from' => 'Mecarvi Warehouse', 'ship_to' => '1 A St', 'notify_customer' => true, 'notify_delivery' => false, 'notify_channels' => ['email']];
        $this->to($admin, $order, 'shipped', ['tracking_carrier' => 'UPS'])->assertStatus(422); // tracking required
        $this->to($admin, $order, 'shipped', $ship)->assertOk();
        $this->to($admin, $order, 'in_transit', $note)->assertOk();
        $this->assertSame('https://www.ups.com/track?tracknum=1Z9', $order->fresh()->tracking_url);

        $this->to($admin, $order, 'delivered', ['delivery_date' => now()->toDateString()])->assertStatus(422);
        $this->to($admin, $order, 'delivered', [
            'delivery_date' => now()->toDateString(), 'delivery_time' => now()->subMinute()->format('H:i'), 'delivered_by' => 'UPS – Ground',
            'delivery_confirmation' => 'issue', 'delivery_notes' => 'Box dented', 'proof' => UploadedFile::fake()->image('door.jpg'),
        ])->assertOk()->assertJsonPath('data.order.delivery_confirmation.confirmation', 'issue');
        $proofUrl = $this->actAs($admin)->getJson("/api/ecommerce/admin/orders/{$order->id}")->json('data.order.delivery_confirmation.proof.url');
        $this->get(parse_url($proofUrl, PHP_URL_PATH) . '?' . parse_url($proofUrl, PHP_URL_QUERY))->assertOk();
        $this->to($admin, $order, 'completed', $note)->assertOk();
        $this->assertContains('processing', $options()); // even a completed order can be changed

        // Each change is in the history once, with the status before it; the history cannot be edited.
        $event = EcommerceOrderStatusEvent::where('order_id', $order->id)->where('status', 'quality_control')->sole();
        $this->assertSame('production_complete', $event->previous_status);
        $this->assertSame('Staff', $event->actor_role);
        $this->expectException(\LogicException::class);
        $event->update(['note' => 'changed']);
    }

    public function test_hold_release_and_free_status_changes(): void
    {
        $admin = $this->user('super_admin');
        $order = $this->order($this->user('customer'), 'confirmed', ['payment_status' => 'unpaid']);

        // No payment or proof gate: the admin decides.
        $order->proofs()->create(['title' => 'Logo', 'proof_type' => 'Digital Proof', 'file_path' => 'p.pdf', 'status' => 'awaiting_approval']);
        $this->to($admin, $order, 'in_production', ['note' => 'Go'])->assertOk();
        $this->to($admin, $order, 'confirmed', ['note' => 'Back'])->assertOk();

        $hold = ['hold_reason' => 'Customer Requested Hold', 'note' => 'Waiting for new art', 'next_action' => 'Awaiting Customer Update', 'resolution_type' => 'until_further_notice', 'customer_action_required' => true, 'customer_action' => 'Send the artwork'];
        $this->to($admin, $order, 'on_hold', $hold)->assertStatus(422); // no channel
        $this->to($admin, $order, 'on_hold', $hold + ['notify_email' => true, 'attachment' => UploadedFile::fake()->create('art.pdf', 100, 'application/pdf')])
            ->assertOk()->assertJsonPath('data.order.hold.active', true);
        $this->assertContains('shipped', collect($this->actAs($admin)->getJson("/api/ecommerce/admin/orders/{$order->id}")->json('data.order.status_options'))->pluck('value')->all());
        $this->to($admin, $order, 'confirmed', ['note' => 'x'])->assertStatus(422); // needs the release form
        $this->to($admin, $order, 'confirmed', ['release_outcome' => 'Hold Released – Proceed with Order', 'release_reason' => 'Customer provided updated artwork and confirmed to proceed.', 'note' => 'Art received', 'revised_delivery_date' => now()->addWeek()->toDateString()])
            ->assertOk()->assertJsonPath('data.order.hold.release.outcome', 'Hold Released – Proceed with Order');
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->to($admin, $order, 'in_production', ['note' => 'Go'])->assertOk();
    }

    public function test_cancel_with_refund_notes_activity_and_privacy(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $order = $this->order($customer, 'processing');
        $cancel = ['cancellation_reason' => 'Customer Requested Cancellation', 'note' => 'Changed requirements', 'notify_email' => true, 'notify_sms' => false];

        $this->to($admin, $order, 'cancelled', $cancel + ['refund_action' => 'partial', 'refund_method' => 'bank_transfer', 'refund_amount' => 50])->assertStatus(422);
        // Bank transfers are sent by hand: the order is cancelled and the refund waits in Refund Requests.
        $this->to($admin, $order, 'cancelled', $cancel + ['refund_action' => 'full', 'refund_method' => 'bank_transfer'])
            ->assertOk()->assertJsonPath('data.order.cancellation.refund_status', 'pending')->assertJsonPath('data.order.cancellation.audit.by', $admin->name);
        $refund = EcommerceReturn::where('order_id', $order->id)->sole();
        $this->assertSame('processing', $refund->status);
        $this->assertSame(40.0, (float) $refund->approved_amount);
        $this->to($admin, $order, 'processing', ['note' => 'Reopened'])->assertOk(); // a cancelled order can be reopened

        // Notes and replies, staff only.
        $this->actAs($admin)->post("/api/ecommerce/admin/orders/{$order->id}/notes", ['note' => 'SECRETNOTE', 'attachment' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertOk();
        $noteId = $order->notes()->value('id');
        $this->actAs($admin)->postJson("/api/ecommerce/admin/orders/{$order->id}/notes", ['note' => 'SECRETREPLY', 'parent_id' => $noteId])
            ->assertOk()->assertJsonPath('data.order.notes_thread.0.replies.0.text', 'SECRETREPLY');
        $this->actAs($admin)->postJson("/api/ecommerce/admin/orders/{$order->id}/activity", ['action' => 'invoice_downloaded'])->assertOk();
        $this->actAs($admin)->postJson("/api/ecommerce/admin/orders/{$order->id}/activity", ['action' => 'hack'])->assertStatus(422);
        $this->actAs($customer)->postJson("/api/ecommerce/admin/orders/{$order->id}/notes", ['note' => 'x'])->assertStatus(403);

        $labels = collect($this->actAs($admin)->getJson("/api/ecommerce/admin/orders/{$order->id}")->json('data.order.status_events'))->pluck('label')->all();
        foreach (['Note Added', 'Note Reply Added', 'Invoice Downloaded', 'Customer Notified', 'Refund Requested'] as $label) {
            $this->assertContains($label, $labels);
        }
        $body = $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->assertOk()->getContent();
        foreach (['SECRETNOTE', 'SECRETREPLY', 'Invoice Downloaded'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $this->actAs($admin)->deleteJson("/api/ecommerce/admin/orders/{$order->id}")->assertStatus(403);
        $this->assertTrue(EcommerceOrder::whereKey($order->id)->exists());
    }

    public function test_pickup_sets_the_handover_time(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $local = $this->order($customer, 'preparing_for_shipment', ['shipping_method' => 'Local Delivery']);
        $pickup = $this->order($customer, 'preparing_for_shipment', ['shipping_method' => 'Store Pickup']);
        $opts = fn ($o) => collect($this->actAs($admin)->getJson("/api/ecommerce/admin/orders/{$o->id}")->json('data.order.status_options'))->pluck('value')->all();

        $this->assertCount(21, $opts($local));
        $this->assertCount(21, $opts($pickup));
        $this->to($admin, $pickup, 'ready_for_pickup', ['note' => 'At the counter'])->assertOk();
        $this->to($admin, $pickup, 'picked_up', ['note' => 'Collected by the customer'])->assertOk();
        $this->to($admin, $pickup, 'completed', ['note' => 'Done'])->assertOk();
        $this->assertNotNull($pickup->fresh()->delivered_at);
    }

    public function test_payment_and_after_sales_statuses_are_separate_and_logged(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $order = $this->order($customer, 'in_production', ['payment_status' => 'unpaid']);
        $url = "/api/ecommerce/admin/orders/{$order->id}";

        $this->actAs($admin)->putJson("{$url}/payment-status", ['payment_status' => 'paid'])->assertStatus(422); // details required
        $this->actAs($admin)->putJson("{$url}/payment-status", ['payment_status' => 'banana', 'note' => 'x'])->assertStatus(422);
        $this->actAs($admin)->putJson("{$url}/payment-status", ['payment_status' => 'partially_paid', 'note' => 'Deposit by check', 'expected_status' => 'unpaid'])
            ->assertOk()->assertJsonPath('data.order.payment_status_label', 'Partially Paid');
        $this->actAs($admin)->putJson("{$url}/payment-status", ['payment_status' => 'paid', 'note' => 'x', 'expected_status' => 'unpaid'])->assertStatus(409);
        $this->actAs($customer)->putJson("{$url}/payment-status", ['payment_status' => 'paid', 'note' => 'x'])->assertStatus(403);
        $event = EcommerceOrderStatusEvent::where('order_id', $order->id)->where('status', 'payment_partially_paid')->sole();
        $this->assertSame('Deposit by check', $event->note);
        $this->assertSame('in_production', $order->fresh()->status); // the order status is untouched

        $this->actAs($admin)->putJson("{$url}/after-sales-status", ['after_sales_status' => 'order_disputed', 'note' => 'Customer called the bank'])
            ->assertOk()->assertJsonPath('data.order.after_sales_label', 'Order Disputed');
        $this->assertSame('Order Disputed', $this->actAs($customer)->getJson("/api/ecommerce/orders/{$order->id}")->json('data.after_sales_label'));
        $this->actAs($admin)->putJson("{$url}/after-sales-status", ['after_sales_status' => 'none', 'note' => 'Resolved'])->assertOk()->assertJsonPath('data.order.after_sales_status', null);
        $this->assertSame('in_production', $order->fresh()->status);

        // A return request sets the after-sales status by itself.
        EcommerceReturn::create(['return_number' => '#RTN-T1', 'user_id' => $customer->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => 'x', 'reason' => 'Wrong size', 'status' => 'pending', 'refund_amount' => 10]);
        $this->assertSame('return_requested', $order->fresh()->after_sales_status);
    }

    public function test_creating_a_sent_proof_reaches_the_customer_and_moves_the_order(): void
    {
        $admin = $this->user('super_admin');
        $customer = $this->user('customer');
        $order = $this->order($customer, 'order_proof_required');

        // A draft stays with the team.
        $this->actAs($admin)->postJson('/api/v1/admin/order-proofs', ['order_id' => $order->id, 'title' => 'Draft logo', 'status' => 'draft'])->assertCreated();
        $this->assertSame(0, count($this->actAs($customer)->getJson('/api/ecommerce/proofs')->json('data') ?? []));
        $this->assertSame('order_proof_required', $order->fresh()->status);

        // A proof cannot be sent without a file.
        $this->actAs($admin)->postJson('/api/v1/admin/order-proofs', ['order_id' => $order->id, 'title' => 'No file', 'status' => 'awaiting_approval'])->assertStatus(422);

        // Sent from the New Proof page: created as awaiting approval.
        $this->actAs($admin)->postJson('/api/v1/admin/order-proofs', ['order_id' => $order->id, 'title' => 'Logo v1', 'status' => 'awaiting_approval', 'message_to_customer' => 'Please review', 'notify_customer' => true, 'file_path' => 'order-proofs/logo-v1.png'])->assertCreated();
        $this->assertSame(['Logo v1'], collect($this->actAs($customer)->getJson('/api/ecommerce/proofs')->json('data'))->pluck('title')->all());
        $this->assertSame('order_proof_sent', $order->fresh()->status);
        $this->assertTrue(\App\Models\EmailNotificationLog::where('event_key', 'order_proof_ready')->where('recipient_email', $customer->email)->exists());
        $this->assertStringStartsWith(rtrim((string) config('services.user_panel.url'), '/'), (string) \App\Models\EmailNotificationLog::where('event_key', 'order_proof_ready')->latest('id')->value('payload->proof_url') ?: config('services.user_panel.url'));
    }
}
