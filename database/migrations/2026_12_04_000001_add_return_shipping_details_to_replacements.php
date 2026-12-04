<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the customer enters in the Upload Return Tracking popup when the original item comes back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_replacements', 'return_estimated_delivery_at')) {
                $table->date('return_estimated_delivery_at')->nullable()->after('return_shipped_at');
            }
            if (! Schema::hasColumn('ecommerce_replacements', 'return_shipping_documents')) {
                $table->json('return_shipping_documents')->nullable()->after('return_estimated_delivery_at');
            }
            if (! Schema::hasColumn('ecommerce_replacements', 'return_declaration_confirmed_at')) {
                $table->timestamp('return_declaration_confirmed_at')->nullable()->after('return_shipping_documents');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            foreach (['return_declaration_confirmed_at', 'return_shipping_documents', 'return_estimated_delivery_at'] as $column) {
                if (Schema::hasColumn('ecommerce_replacements', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
