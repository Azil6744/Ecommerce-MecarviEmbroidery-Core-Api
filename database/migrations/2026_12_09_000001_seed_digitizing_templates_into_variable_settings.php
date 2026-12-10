<?php

use App\Models\VariableSetting;
use App\Services\OrderProofBuilderService;
use Illuminate\Database\Migrations\Migration;

/**
 * Copies the built-in "Add Order Proof" digitizing templates into Variable Settings
 * (group order_proofs, type digitizing_templates) so the admin can edit them there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (VariableSetting::where('type', OrderProofBuilderService::TEMPLATE_TYPE)->exists()) {
            return;
        }
        foreach (OrderProofBuilderService::defaultDigitizingTemplates() as $i => $template) {
            VariableSetting::create([
                'group' => OrderProofBuilderService::TEMPLATE_GROUP,
                'type' => OrderProofBuilderService::TEMPLATE_TYPE,
                'name' => $template['name'],
                'extra_data' => ['sections' => $template['sections']],
                'sort_order' => $i,
                'is_active' => true,
            ]);
        }
    }

    public function down(): void
    {
        VariableSetting::where('type', OrderProofBuilderService::TEMPLATE_TYPE)->delete();
    }
};
