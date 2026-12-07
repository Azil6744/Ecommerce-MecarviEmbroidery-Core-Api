<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_replacements', 'withdraw_reason')) {
                $table->string('withdraw_reason', 150)->nullable()->after('withdrawn_at');
            }
            if (! Schema::hasColumn('ecommerce_replacements', 'withdraw_details')) {
                $table->text('withdraw_details')->nullable()->after('withdraw_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            $table->dropColumn(['withdraw_reason', 'withdraw_details']);
        });
    }
};
