<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of the 6 mega menu cards (1-6) a top-level category fills on the
 * storefront. NULL = not featured; it is listed under "See More" instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('categories', 'mega_menu_position')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->unsignedTinyInteger('mega_menu_position')->nullable()->after('sort_order');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('categories', 'mega_menu_position')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropColumn('mega_menu_position');
            });
        }
    }
};
