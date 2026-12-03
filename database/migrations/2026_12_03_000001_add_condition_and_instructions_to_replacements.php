<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the customer says about the item's condition, and any notes for the replacement itself. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_replacements', 'item_condition')) {
                $table->string('item_condition', 20)->nullable()->after('description');
            }
            if (! Schema::hasColumn('ecommerce_replacements', 'additional_instructions')) {
                $table->text('additional_instructions')->nullable()->after('item_condition');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            foreach (['additional_instructions', 'item_condition'] as $column) {
                if (Schema::hasColumn('ecommerce_replacements', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
