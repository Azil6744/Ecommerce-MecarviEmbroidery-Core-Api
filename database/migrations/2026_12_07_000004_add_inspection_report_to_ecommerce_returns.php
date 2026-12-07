<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The full Return Inspection form (per-product findings, checklist, result and recommendation). */
    public function up(): void
    {
        if (! Schema::hasColumn('ecommerce_returns', 'inspection_report')) {
            Schema::table('ecommerce_returns', function (Blueprint $table) {
                $table->json('inspection_report')->nullable()->after('inspection_evidence');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecommerce_returns', 'inspection_report')) {
            Schema::table('ecommerce_returns', function (Blueprint $table) {
                $table->dropColumn('inspection_report');
            });
        }
    }
};
