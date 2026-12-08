<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin "Add Order Proof" popup (user mockup 2026-12-08): a proof reference ID, version, revision
 * limit and the approval deadline's timezone get real columns; the builder sections (checklist,
 * proof uploads, mockups, digitizing details, file deliverables) live in the `details` JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_order_proofs', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_order_proofs', 'reference_code')) {
                $table->string('reference_code', 32)->nullable()->unique()->after('order_id');
            }
            if (! Schema::hasColumn('ecommerce_order_proofs', 'version')) {
                $table->string('version', 20)->nullable()->after('title');
            }
            if (! Schema::hasColumn('ecommerce_order_proofs', 'revision_limit')) {
                $table->unsignedSmallInteger('revision_limit')->nullable()->after('version');
            }
            if (! Schema::hasColumn('ecommerce_order_proofs', 'deadline_timezone')) {
                $table->string('deadline_timezone', 64)->nullable()->after('expires_at');
            }
            if (! Schema::hasColumn('ecommerce_order_proofs', 'details')) {
                $table->json('details')->nullable()->after('metadata');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_order_proofs', function (Blueprint $table) {
            $table->dropUnique(['reference_code']);
            $table->dropColumn(['reference_code', 'version', 'revision_limit', 'deadline_timezone', 'details']);
        });
    }
};
