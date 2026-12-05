<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per completed download (admin "Download Activity Log").
        if (! Schema::hasTable('ecommerce_download_logs')) {
            Schema::create('ecommerce_download_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('download_id', 191)->index();
                $table->unsignedBigInteger('customer_file_id')->nullable()->index();
                $table->string('ip_address', 64)->nullable();
                $table->string('location')->nullable();
                $table->string('device_type', 20)->nullable();
                $table->string('os', 80)->nullable();
                $table->string('browser', 80)->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_download_logs');
    }
};
