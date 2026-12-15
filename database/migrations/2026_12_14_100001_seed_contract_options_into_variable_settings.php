<?php

use App\Http\Controllers\Api\Admin\VariableSettingController;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use Illuminate\Database\Migrations\Migration;

/**
 * The admin Contracts module takes its dropdowns from Settings > Variables > Contracts.
 * Adds the options that were written in code; existing rows are kept.
 */
return new class extends Migration
{
    private const TYPES = ['contract_types', 'contract_billing_frequencies', 'contract_document_types', 'contract_note_types', 'contract_contact_methods'];

    public function up(): void
    {
        // The controller only adds its own defaults while the table is empty, so they must go in first.
        if (VariableSetting::where('group', '!=', 'order_proofs')->count() === 0) {
            app(VariableSettingController::class)->seedDefaults();
        }

        foreach (self::TYPES as $type) {
            [$group, $names] = AdminFormOptions::LISTS[$type];
            $have = VariableSetting::where('type', $type)->pluck('name')->map(fn ($n) => strtolower(trim((string) $n)))->all();
            $order = (int) VariableSetting::where('type', $type)->max('sort_order');
            foreach ($names as $name) {
                if (! in_array(strtolower($name), $have, true)) {
                    VariableSetting::create(['group' => $group, 'type' => $type, 'name' => $name, 'sort_order' => ++$order, 'is_active' => true]);
                }
            }
        }
    }

    public function down(): void
    {
        VariableSetting::whereIn('type', self::TYPES)->delete();
    }
};
