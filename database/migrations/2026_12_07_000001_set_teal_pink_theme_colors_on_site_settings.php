<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site theme is teal (primary) + pink (secondary). Replace the old orange/magenta
 * defaults; colors an admin already picked are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('theme_primary_color')->nullable()->default('#008080')->change();
            $table->string('theme_secondary_color')->nullable()->default('#E91E63')->change();
        });

        DB::table('site_settings')
            ->where(fn ($q) => $q->whereNull('theme_primary_color')->orWhereRaw('LOWER(theme_primary_color) = ?', ['#ff6c00']))
            ->update(['theme_primary_color' => '#008080']);
        DB::table('site_settings')
            ->where(fn ($q) => $q->whereNull('theme_secondary_color')->orWhereRaw('LOWER(theme_secondary_color) = ?', ['#ff00a7']))
            ->update(['theme_secondary_color' => '#E91E63']);
    }

    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('theme_primary_color')->nullable()->default('#ff6c00')->change();
            $table->string('theme_secondary_color')->nullable()->default('#ff00a7')->change();
        });
    }
};
