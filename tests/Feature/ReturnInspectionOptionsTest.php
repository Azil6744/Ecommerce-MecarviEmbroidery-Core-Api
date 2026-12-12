<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use App\Services\ReturnInspectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The Return Inspection popup takes its four dropdown lists from Settings > Variables > Returns. */
class ReturnInspectionOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['conditions' => 'return_conditions', 'locations' => 'return_inspection_locations', 'dispositions' => 'return_dispositions', 'actions' => 'return_recommended_actions'];

    public function test_options_added_in_variables_show_save_and_stay_on_the_report(): void
    {
        Mail::fake();
        Storage::fake('public');
        Http::fake(fn () => Http::response(['success' => false], 500));
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $admin->assignRole('super_admin');
        $token = $admin->createToken('t')->plainTextToken;
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);

        $order = EcommerceOrder::create([
            'order_number' => 'ORD-1', 'user_id' => $admin->id, 'customer_name' => 'x', 'customer_email' => 'x@example.com', 'status' => 'completed', 'payment_status' => 'paid',
            'payment_method' => 'card', 'total_amount' => 100, 'subtotal' => 100, 'order_date' => now(), 'shipping_address' => '{}',
        ]);
        $item = $order->items()->create(['product_name' => 'Hoodie', 'product_sku' => 'H', 'quantity' => 2, 'unit_price' => 50, 'total_price' => 100]);
        $return = EcommerceReturn::create([
            'return_number' => '#RTN-9', 'user_id' => $admin->id, 'order_id' => $order->id, 'order_number' => 'ORD-1', 'customer_name' => 'x', 'reason' => 'x', 'status' => 'item_received',
            'refund_amount' => 100, 'refund_origin' => 'return_refund', 'received_at' => now(), 'return_items' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ]);
        $url = "/api/ecommerce/admin/refunds/{$return->id}";

        $options = $this->getJson($url)->assertOk()->json('data.inspection.options');
        foreach (self::TYPES as $key => $type) {
            $this->assertSame(AdminFormOptions::LISTS[$type][1], $options[$key]);
        }

        // Commas and quotes are allowed in a name.
        $added = [];
        foreach (self::TYPES as $key => $type) {
            $added[$key] = "New {$key}, \"A\" / B " . str_repeat('x', 200);
            $this->postJson('/api/v1/admin/variable-settings', ['group' => 'returns', 'type' => $type, 'name' => $added[$key], 'sort_order' => 99])->assertCreated();
        }
        $options = $this->getJson($url)->assertOk()->json('data.inspection.options');
        foreach ($added as $key => $name) {
            $this->assertSame($name, end($options[$key]));
        }

        $report = [
            'issue_verified' => 'confirmed', 'inspected_by' => 'A', 'inspection_date' => now()->toDateString(), 'inspection_time' => '10:00', 'result' => 'passed',
            'disposition' => $added['dispositions'], 'recommended_action' => $added['actions'], 'details' => 'ok',
            'products' => ["oi-{$item->id}" => [
                'received_qty' => 2, 'condition' => $added['conditions'], 'location' => $added['locations'], 'description' => 'ok',
                'checklist' => array_fill_keys(array_keys(ReturnInspectionService::CHECKLIST), 'pass'),
            ]],
        ];
        $send = fn (array $r) => $this->post("{$url}/inspect", ['report' => json_encode($r), "evidence_oi-{$item->id}" => [UploadedFile::fake()->image('a.png')]]);

        $send(['disposition' => 'New dispositions'] + $report)->assertStatus(422)->assertJsonValidationErrors('disposition');
        $send(['recommended_action' => 'Nope'] + $report)->assertStatus(422)->assertJsonValidationErrors('recommended_action');
        foreach (['condition', 'location'] as $field) {
            $bad = $report;
            $bad['products']["oi-{$item->id}"][$field] = 'Nope';
            $send($bad)->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $send($report)->assertOk();

        // Deleting the options does not change the saved report.
        VariableSetting::whereIn('name', array_values($added))->delete();
        $inspection = $this->getJson($url)->assertOk()->json('data.inspection');
        $this->assertFalse($inspection['canInspect']);
        $this->assertNotContains($added['actions'], $inspection['options']['actions']);
        $this->assertSame($added['dispositions'], $inspection['report']['disposition']);
        $this->assertSame($added['actions'], $inspection['report']['recommended_action']);
        $this->assertSame($added['conditions'], $inspection['report']['products']["oi-{$item->id}"]['condition']);
        $this->assertSame($added['locations'], $inspection['report']['products']["oi-{$item->id}"]['location']);
    }
}
