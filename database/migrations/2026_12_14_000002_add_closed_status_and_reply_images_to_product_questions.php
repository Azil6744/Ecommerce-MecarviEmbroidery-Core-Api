<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Product Questions redesign (2026-12-14):
 * - questions can be "closed" (no more customer replies) besides answered / unanswered;
 * - staff answers can carry up to 3 images.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE ecommerce_product_questions DROP CONSTRAINT IF EXISTS ecommerce_product_questions_status_check');
            DB::statement("ALTER TABLE ecommerce_product_questions ADD CONSTRAINT ecommerce_product_questions_status_check CHECK (status IN ('unanswered','answered','closed'))");
        } elseif ($driver === 'mysql') {
            DB::statement("ALTER TABLE ecommerce_product_questions MODIFY status ENUM('unanswered','answered','closed') NOT NULL DEFAULT 'unanswered'");
        }

        if (! Schema::hasColumn('ecommerce_product_question_replies', 'images')) {
            Schema::table('ecommerce_product_question_replies', function (Blueprint $table) {
                $table->json('images')->nullable()->after('content');
            });
        }
    }

    public function down(): void
    {
        DB::table('ecommerce_product_questions')->where('status', 'closed')->update(['status' => 'answered']);

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE ecommerce_product_questions DROP CONSTRAINT IF EXISTS ecommerce_product_questions_status_check');
            DB::statement("ALTER TABLE ecommerce_product_questions ADD CONSTRAINT ecommerce_product_questions_status_check CHECK (status IN ('unanswered','answered'))");
        } elseif ($driver === 'mysql') {
            DB::statement("ALTER TABLE ecommerce_product_questions MODIFY status ENUM('unanswered','answered') NOT NULL DEFAULT 'unanswered'");
        }

        if (Schema::hasColumn('ecommerce_product_question_replies', 'images')) {
            Schema::table('ecommerce_product_question_replies', function (Blueprint $table) {
                $table->dropColumn('images');
            });
        }
    }
};
