<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_order_verifications', function (Blueprint $table) {
            if (!Schema::hasColumn('ecommerce_order_verifications', 'allow_partial')) {
                $table->boolean('allow_partial')->default(true)->after('required_documents');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_order_verifications', function (Blueprint $table) {
            if (Schema::hasColumn('ecommerce_order_verifications', 'allow_partial')) {
                $table->dropColumn('allow_partial');
            }
        });
    }
};
