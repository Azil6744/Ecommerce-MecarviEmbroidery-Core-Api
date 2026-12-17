<?php

use App\Http\Controllers\Api\Admin\VariableSettingController;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use Illuminate\Database\Migrations\Migration;

/**
 * Admin Disputes take their Resolution dropdowns from Settings > Variables > Disputes:
 * resolution types, resolution statuses, refund methods.
 * Existing rows are kept.
 */
return new class extends Migration
{
    private const TYPES = ['dispute_resolution_types', 'dispute_resolution_statuses', 'dispute_refund_methods'];

    public function up(): void
    {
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
