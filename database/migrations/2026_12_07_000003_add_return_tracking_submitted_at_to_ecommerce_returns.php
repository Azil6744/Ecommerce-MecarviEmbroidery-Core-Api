<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ecommerce_returns', 'return_tracking_submitted_at')) {
            Schema::table('ecommerce_returns', function (Blueprint $table) {
                $table->timestamp('return_tracking_submitted_at')->nullable()->after('return_tracking_status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecommerce_returns', 'return_tracking_submitted_at')) {
            Schema::table('ecommerce_returns', function (Blueprint $table) {
                $table->dropColumn('return_tracking_submitted_at');
            });
        }
    }
};
