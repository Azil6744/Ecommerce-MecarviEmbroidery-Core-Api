<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The random transaction ID shown in the Mecarvi Cash emails. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ecommerce_wallet_transactions', 'transaction_number')) {
            Schema::table('ecommerce_wallet_transactions', fn (Blueprint $table) => $table->string('transaction_number', 30)->nullable()->unique());
        }
    }

    public function down(): void
    {
        Schema::table('ecommerce_wallet_transactions', fn (Blueprint $table) => $table->dropColumn('transaction_number'));
    }
};
