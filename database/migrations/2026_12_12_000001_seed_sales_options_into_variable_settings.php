<?php

use App\Http\Controllers\Api\Admin\VariableSettingController;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use Illuminate\Database\Migrations\Migration;

/**
 * Invoice / estimate / credit memo dropdowns and text templates are now managed in Settings > Variables.
 * Adds the options that were written in code and one starter template each; existing rows are kept.
 */
return new class extends Migration
{
    private const STARTERS = [
        'invoice_messages' => ['invoices', 'Standard Invoice Message', 'Thank you for your business! Please find your invoice below.'],
        'invoice_terms' => ['invoices', 'Standard Invoice Terms', '<ol><li>Payment is due as per the agreed terms.</li><li>Late payments may incur additional charges.</li><li>All sales are final unless otherwise agreed in writing.</li><li>Shipping and delivery times are estimates and not guaranteed.</li></ol>'],
        'estimate_messages' => ['estimates', 'Standard Estimate Message', 'Thank you for your interest in our products and services. Please review the estimate details below.'],
        'estimate_terms' => ['estimates', 'Standard Estimate Terms', '<ol><li>This estimate is valid until the payment due date.</li><li>Prices are subject to change without prior notice.</li><li>Production will begin upon receipt of full or partial payment as agreed.</li><li>Shipping and delivery times are estimates and not guaranteed.</li></ol>'],
        'credit_memo_messages' => ['credit_memos', 'Standard Credit Description', 'This credit is issued for the items listed below and can be applied to a future order before the expiration date.'],
    ];

    public function up(): void
    {
        // The controller only adds its own defaults while the table is empty, so they must go in first.
        if (VariableSetting::where('group', '!=', 'order_proofs')->count() === 0) {
            app(VariableSettingController::class)->seedDefaults();
        }

        foreach (AdminFormOptions::LISTS as $type => [$group, $names]) {
            $have = VariableSetting::where('type', $type)->pluck('name')->map(fn ($n) => $this->key($n))->all();
            $order = (int) VariableSetting::where('type', $type)->max('sort_order');
            foreach ($names as $name) {
                if (! in_array($this->key($name), $have, true)) {
                    VariableSetting::create(['group' => $group, 'type' => $type, 'name' => $name, 'sort_order' => ++$order, 'is_active' => true]);
                }
            }
        }

        foreach (self::STARTERS as $type => [$group, $name, $body]) {
            if (! VariableSetting::where('type', $type)->exists()) {
                VariableSetting::create(['group' => $group, 'type' => $type, 'name' => $name, 'extra_data' => ['body' => $body], 'sort_order' => 1, 'is_active' => true]);
            }
        }
    }

    /** "Net 30" and "Net 30 Days" are the same option. */
    private function key(?string $name): string
    {
        return trim(preg_replace('/\s*days?$/i', '', strtolower(trim((string) $name))));
    }

    public function down(): void
    {
        VariableSetting::whereIn('type', [...array_keys(self::STARTERS), 'fulfillment_methods', 'credit_reasons'])->delete();
    }
};
