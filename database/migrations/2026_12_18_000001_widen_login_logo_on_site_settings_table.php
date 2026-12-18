<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** login_logo was varchar(255) while every other logo column is 1000. */
    public function up(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('login_logo', 1000)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('login_logo', 255)->nullable()->change();
        });
    }
};
