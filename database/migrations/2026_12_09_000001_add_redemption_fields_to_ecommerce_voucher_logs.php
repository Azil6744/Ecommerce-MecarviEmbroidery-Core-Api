<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_voucher_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_voucher_logs', 'order_number')) {
                $table->string('order_number', 100)->nullable()->after('details');
            }
            if (! Schema::hasColumn('ecommerce_voucher_logs', 'amount_used')) {
                $table->decimal('amount_used', 10, 2)->nullable()->after('order_number');
            }
            if (! Schema::hasColumn('ecommerce_voucher_logs', 'remaining_balance')) {
                $table->decimal('remaining_balance', 10, 2)->nullable()->after('amount_used');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_voucher_logs', function (Blueprint $table) {
            foreach (['remaining_balance', 'amount_used', 'order_number'] as $column) {
                if (Schema::hasColumn('ecommerce_voucher_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
