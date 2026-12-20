<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_banners', function (Blueprint $table) {
            $table->json('colors')->nullable();
        });
        Schema::table('knowledge_base_banners', function (Blueprint $table) {
            $table->json('colors')->nullable();
            // Positions of the highlighted words; null = use the older "highlight" text.
            $table->json('title_pink_words')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_banners', function (Blueprint $table) {
            $table->dropColumn('colors');
        });
        Schema::table('knowledge_base_banners', function (Blueprint $table) {
            $table->dropColumn(['colors', 'title_pink_words']);
        });
    }
};
