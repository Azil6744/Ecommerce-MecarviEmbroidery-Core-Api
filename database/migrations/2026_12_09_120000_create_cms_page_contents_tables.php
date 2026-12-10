<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per CMS page (about-us, contact-us, careers, scholarships, sponsorships, financing, corporate-account).
        if (!Schema::hasTable('cms_page_contents')) {
            Schema::create('cms_page_contents', function (Blueprint $table) {
                $table->id();
                $table->string('page_key', 64)->unique();
                $table->json('content')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        // Form submissions sent from CMS pages (careers inquiry, contact-us inquiry).
        if (!Schema::hasTable('cms_page_inquiries')) {
            Schema::create('cms_page_inquiries', function (Blueprint $table) {
                $table->id();
                $table->string('page_key', 64)->index();
                $table->string('status', 32)->nullable();
                $table->json('payload');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_page_inquiries');
        Schema::dropIfExists('cms_page_contents');
    }
};
