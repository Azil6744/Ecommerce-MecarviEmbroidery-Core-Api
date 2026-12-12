<?php

namespace Tests\Feature;

use App\Models\SalesDocument;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sales builders take terms and templates from Variables and taxes from Tax Configuration. */
class AdminFormOptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 401)]); // central auth is not used in tests
        $admin = User::factory()->create(['role' => 'super_admin']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');
        $token = $admin->createToken('t')->plainTextToken;
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token]);
    }

    private function payload(string $tax, string $terms): array
    {
        return ['payload' => json_encode([
            'type' => 'estimate',
            'customer' => ['type' => 'customer', 'business_name' => 'A', 'customer_name' => 'A', 'address' => 'x', 'email' => 'a@example.com', 'phone' => '1'],
            'details' => ['estimate_date' => '2026-12-01', 'payment_due_date' => '2026-12-31', 'payment_terms' => $terms],
            'items' => [['name' => 'Hat', 'qty' => 2, 'unit_price' => 50, 'tax_type' => $tax]],
            'summary' => ['tax_type' => 'items'],
        ])];
    }

    public function test_options_follow_the_settings(): void
    {
        $rate = TaxRate::create(['state' => 'Texas', 'country' => 'US', 'rate' => 6.25, 'label' => 'Sales Tax', 'is_active' => true]);
        TaxRate::create(['state' => 'Ohio', 'country' => 'US', 'rate' => 5, 'label' => 'Ohio Tax', 'is_active' => false]);
        VariableSetting::create(['group' => 'finance', 'type' => 'payment_terms', 'name' => '50% Deposit', 'sort_order' => 999, 'is_active' => true]);

        $data = $this->getJson('/api/v1/admin/sales-documents/options?type=estimate')->assertOk()->json('data');
        $this->assertSame(['none', "tax_{$rate->id}"], array_column($data['tax_types'], 'value'));
        $this->assertSame('Sales Tax - Texas (6.25%)', $data['tax_types'][1]['label']);
        $this->assertContains('50% Deposit', $data['payment_terms']);
        $this->assertContains('Net 30 Days', $data['payment_terms']);
        $this->assertCount(1, $data['templates']['message']);
        $this->assertStringContainsString('<li>', $data['templates']['terms'][0]['body']);
        $this->getJson('/api/v1/admin/form-options')->assertOk()->assertJsonPath('data.tax_types.1.rate', 6.25);
    }

    public function test_saved_document_keeps_its_tax_and_terms(): void
    {
        $rate = TaxRate::create(['state' => 'Texas', 'country' => 'US', 'rate' => 10, 'label' => 'Texas Tax', 'is_active' => true]);
        $tax = "tax_{$rate->id}";
        $id = $this->postJson('/api/v1/admin/sales-documents', $this->payload($tax, 'Net 30 Days'))->assertCreated()->json('data.id');
        $this->assertEquals(110, SalesDocument::find($id)->total);

        $this->postJson('/api/v1/admin/sales-documents', $this->payload('vat12', 'Never'))->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.tax_type', 'details.payment_terms']);

        $rate->delete();
        VariableSetting::where('name', 'Net 30 Days')->delete();
        $shown = collect($this->getJson("/api/v1/admin/sales-documents/{$id}")->assertOk()->json('data.tax_types'))->firstWhere('value', $tax);
        $this->assertSame('Texas Tax (10%)', $shown['label']);
        $this->postJson("/api/v1/admin/sales-documents/{$id}", $this->payload($tax, 'Net 30 Days'))->assertOk();
        $this->assertEquals(110, SalesDocument::find($id)->total);
    }

    public function test_term_days(): void
    {
        $this->assertSame([30, 30, 0, 0], array_map([AdminFormOptions::class, 'termDays'], ['Net 30 Days', '2/10 Net 30', 'Due on Receipt', '50% Deposit']));
    }
}
