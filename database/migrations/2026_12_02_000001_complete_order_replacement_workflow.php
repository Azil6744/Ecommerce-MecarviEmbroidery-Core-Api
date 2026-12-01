<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            foreach ([
                'review_flags' => fn () => $table->json('review_flags')->nullable(),
                'original_shipping_address' => fn () => $table->json('original_shipping_address')->nullable(),
                'shipping_address_verified_by' => fn () => $table->unsignedBigInteger('shipping_address_verified_by')->nullable(),
                'shipping_address_verified_at' => fn () => $table->timestamp('shipping_address_verified_at')->nullable(),
                'shipping_fee' => fn () => $table->decimal('shipping_fee', 10, 2)->default(0),
                'shipping_fee_status' => fn () => $table->string('shipping_fee_status')->default('none'), // none | due | paid | waived
                'shipping_fee_reference' => fn () => $table->string('shipping_fee_reference')->nullable(),
                'fulfillment_method' => fn () => $table->string('fulfillment_method')->default('shipping'), // shipping | pickup
                'expired_at' => fn () => $table->timestamp('expired_at')->nullable(),
            ] as $column => $add) {
                if (! Schema::hasColumn('ecommerce_replacements', $column)) {
                    $add();
                }
            }
        });

        if (! Schema::hasColumn('ecommerce_replacement_items', 'root_order_item_id')) {
            Schema::table('ecommerce_replacement_items', function (Blueprint $table) {
                // The item the customer first paid for, even when a replacement is itself replaced.
                $table->unsignedBigInteger('root_order_item_id')->nullable()->index();
            });
            DB::table('ecommerce_replacement_items')->update(['root_order_item_id' => DB::raw('original_order_item_id')]);
        }

        if (! Schema::hasTable('ecommerce_replacement_exceptions')) {
            Schema::create('ecommerce_replacement_exceptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->string('order_number');
                $table->text('reason');
                $table->unsignedBigInteger('granted_by')->nullable();
                $table->timestamp('valid_until');
                $table->unsignedBigInteger('used_by_replacement_id')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('users', 'abuse_flag_cleared_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('abuse_flag_cleared_at')->nullable();
            });
        }

        // Replacement records must survive the deletion of the customer or the order they belong to.
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['order_id']);
        });
        $this->makeNullable('ecommerce_replacements', 'user_id');
        $this->makeNullable('ecommerce_replacements', 'order_id');
        Schema::table('ecommerce_replacements', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('ecommerce_orders')->nullOnDelete();
        });

        // Children can never be wiped by deleting the request, and settings changes are audited without one.
        foreach (['ecommerce_replacement_items', 'ecommerce_replacement_messages', 'ecommerce_replacement_audit_logs'] as $child) {
            Schema::table($child, function (Blueprint $table) {
                $table->dropForeign(['replacement_id']);
            });
            if ($child === 'ecommerce_replacement_audit_logs') {
                $this->makeNullable($child, 'replacement_id');
            }
            Schema::table($child, function (Blueprint $table) {
                $table->foreign('replacement_id')->references('id')->on('ecommerce_replacements')->restrictOnDelete();
            });
        }
    }

    /** doctrine/dbal is not installed, so ->change() is unavailable on Laravel 10. */
    private function makeNullable(string $table, string $column): void
    {
        DB::statement(DB::getDriverName() === 'pgsql'
            ? "ALTER TABLE {$table} ALTER COLUMN {$column} DROP NOT NULL"
            : "ALTER TABLE {$table} MODIFY {$column} BIGINT UNSIGNED NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_replacement_exceptions');
        Schema::table('ecommerce_replacement_items', fn (Blueprint $t) => $t->dropColumn('root_order_item_id'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('abuse_flag_cleared_at'));
        Schema::table('ecommerce_replacements', fn (Blueprint $t) => $t->dropColumn([
            'review_flags', 'original_shipping_address', 'shipping_address_verified_by', 'shipping_address_verified_at',
            'shipping_fee', 'shipping_fee_status', 'shipping_fee_reference', 'fulfillment_method', 'expired_at',
        ]));
    }
};
