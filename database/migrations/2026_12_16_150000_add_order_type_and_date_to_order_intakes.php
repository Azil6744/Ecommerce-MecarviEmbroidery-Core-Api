<?php

use App\Http\Controllers\Api\Admin\VariableSettingController;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add Order Intake (2026-12-16 mockup): Order Type + Order Date in Order Information.
 * Order types come from Settings > Variables > Order Intake.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_intakes', function (Blueprint $table) {
            if (! Schema::hasColumn('order_intakes', 'order_type')) {
                $table->string('order_type', 120)->nullable()->after('order_number');
            }
            if (! Schema::hasColumn('order_intakes', 'order_date')) {
                $table->string('order_date', 64)->nullable()->after('order_type');
            }
        });

        if (VariableSetting::where('group', '!=', 'order_proofs')->count() === 0) {
            app(VariableSettingController::class)->seedDefaults();
        }

        $type = 'order_intake_types';
        [$group, $names] = AdminFormOptions::LISTS[$type];
        $have = VariableSetting::where('type', $type)->pluck('name')->map(fn ($n) => strtolower(trim((string) $n)))->all();
        $order = (int) VariableSetting::where('type', $type)->max('sort_order');
        foreach ($names as $name) {
            if (! in_array(strtolower($name), $have, true)) {
                VariableSetting::create(['group' => $group, 'type' => $type, 'name' => $name, 'sort_order' => ++$order, 'is_active' => true]);
            }
        }
    }

    public function down(): void
    {
        VariableSetting::where('type', 'order_intake_types')->delete();
        Schema::table('order_intakes', function (Blueprint $table) {
            foreach (['order_date', 'order_type'] as $col) {
                if (Schema::hasColumn('order_intakes', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
