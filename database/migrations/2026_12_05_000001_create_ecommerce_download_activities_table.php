<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-user activity for every entry on the panel Downloads page
        // (customer files, proofs, digital products, customization files).
        if (! Schema::hasTable('ecommerce_download_activities')) {
            Schema::create('ecommerce_download_activities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('download_id', 191);
                $table->unsignedInteger('view_count')->default(0);
                $table->unsignedInteger('download_count')->default(0);
                $table->unsignedInteger('print_count')->default(0);
                $table->timestamp('last_viewed_at')->nullable();
                $table->timestamp('last_downloaded_at')->nullable();
                $table->timestamp('last_printed_at')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'download_id']);
            });
        }

        // Optional per-file overrides; when null the Downloads settings
        // (max_downloads_limit / download_expiry) apply.
        Schema::table('ecommerce_customer_files', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_customer_files', 'download_limit')) {
                $table->unsignedInteger('download_limit')->nullable()->after('download_count');
            }
            if (! Schema::hasColumn('ecommerce_customer_files', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('download_limit');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_download_activities');
        Schema::table('ecommerce_customer_files', function (Blueprint $table) {
            foreach (['download_limit', 'expires_at'] as $col) {
                if (Schema::hasColumn('ecommerce_customer_files', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
