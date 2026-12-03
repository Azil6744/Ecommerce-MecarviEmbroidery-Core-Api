<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** After-sales status (return, refund, replacement, dispute), kept apart from the order status. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ecommerce_orders', 'after_sales_status')) {
            Schema::table('ecommerce_orders', function (Blueprint $table) {
                $table->string('after_sales_status')->nullable()->after('payment_status')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecommerce_orders', 'after_sales_status')) {
            Schema::table('ecommerce_orders', fn (Blueprint $table) => $table->dropColumn('after_sales_status'));
        }
    }
};
