<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_vouchers', function (Blueprint $table) {
            // Multi Use vouchers: how many orders may redeem it (null = no limit, kept for vouchers issued before this).
            if (! Schema::hasColumn('ecommerce_vouchers', 'max_uses')) {
                $table->unsignedInteger('max_uses')->nullable()->after('usage_type');
            }
            // How many orders have redeemed it so far.
            if (! Schema::hasColumn('ecommerce_vouchers', 'use_count')) {
                $table->unsignedInteger('use_count')->default(0)->after('max_uses');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_vouchers', function (Blueprint $table) {
            foreach (['use_count', 'max_uses'] as $column) {
                if (Schema::hasColumn('ecommerce_vouchers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
