<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Texts a banner shows beyond the standard fields (Home: second button, trust badges 2 and 3). */
    public function up(): void
    {
        Schema::table('website_banners', function (Blueprint $table) {
            $table->json('extras')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_banners', function (Blueprint $table) {
            $table->dropColumn('extras');
        });
    }
};
