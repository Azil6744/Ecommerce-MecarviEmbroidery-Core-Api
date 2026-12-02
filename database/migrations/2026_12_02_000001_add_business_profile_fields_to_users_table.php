<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'business_website')) {
                $table->string('business_website', 255)->nullable();
            }
            if (!Schema::hasColumn('users', 'fax_number')) {
                $table->string('fax_number', 100)->nullable();
            }
            if (!Schema::hasColumn('users', 'tax_exemption_status')) {
                $table->string('tax_exemption_status', 100)->nullable();
            }
            if (!Schema::hasColumn('users', 'payment_terms')) {
                $table->string('payment_terms', 100)->nullable();
            }
            if (!Schema::hasColumn('users', 'credit_limit')) {
                $table->string('credit_limit', 100)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['business_website', 'fax_number', 'tax_exemption_status', 'payment_terms', 'credit_limit'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
