<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('affiliate_page_contents')) {
            Schema::create('affiliate_page_contents', function (Blueprint $table) {
                $table->id();
                $table->json('backgrounds')->nullable();
                $table->json('hero')->nullable();
                $table->json('intro_strip')->nullable();
                $table->json('earn_on_section')->nullable();
                $table->json('earn_on_items')->nullable();
                $table->json('how_it_works_section')->nullable();
                $table->json('how_it_works_steps')->nullable();
                $table->json('benefits_section')->nullable();
                $table->json('benefits')->nullable();
                $table->json('earnings_potential')->nullable();
                $table->json('dashboard_preview')->nullable();
                $table->json('grow_earnings')->nullable();
                $table->json('resources_section')->nullable();
                $table->json('resources')->nullable();
                $table->json('bottom_cta')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('site_settings') && !Schema::hasColumn('site_settings', 'show_affiliates_page')) {
            Schema::table('site_settings', function (Blueprint $table) {
                $table->boolean('show_affiliates_page')->default(true);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_page_contents');

        if (Schema::hasTable('site_settings') && Schema::hasColumn('site_settings', 'show_affiliates_page')) {
            Schema::table('site_settings', function (Blueprint $table) {
                $table->dropColumn('show_affiliates_page');
            });
        }
    }
};
