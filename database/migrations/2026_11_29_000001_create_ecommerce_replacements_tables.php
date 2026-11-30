<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ecommerce_replacements')) {
            Schema::create('ecommerce_replacements', function (Blueprint $table) {
                $table->id();
                $table->string('request_number')->unique();
                $table->string('rma_number')->nullable()->unique();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('order_id')->constrained('ecommerce_orders')->cascadeOnDelete();
                $table->string('order_number');
                $table->foreignId('replacement_order_id')->nullable()->constrained('ecommerce_orders')->nullOnDelete();

                $table->string('status')->default('pending_review')->index();
                $table->string('replacement_type')->default('same_product');
                $table->string('reason');
                $table->text('description')->nullable();
                $table->json('evidence_urls')->nullable();

                $table->json('shipping_address')->nullable();
                $table->boolean('shipping_address_changed')->default(false);
                $table->boolean('shipping_address_verified')->default(false);
                $table->string('shipping_cost_responsibility')->default('company');

                $table->boolean('require_return')->default(false);
                $table->string('return_tracking_carrier')->nullable();
                $table->string('return_tracking_number')->nullable();
                $table->timestamp('return_shipped_at')->nullable();
                $table->timestamp('return_received_at')->nullable();
                $table->timestamp('return_deadline_at')->nullable();

                $table->string('replacement_tracking_carrier')->nullable();
                $table->string('replacement_tracking_number')->nullable();
                $table->timestamp('shipped_at')->nullable();

                $table->timestamp('customer_response_deadline_at')->nullable();
                $table->timestamp('expires_at')->nullable();

                $table->decimal('estimated_value', 10, 2)->default(0.00);
                $table->boolean('requires_senior_approval')->default(false);
                $table->foreignId('escalated_to')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('escalated_at')->nullable();
                $table->text('escalation_reason')->nullable();

                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('declined_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('declined_at')->nullable();
                $table->string('decline_reason')->nullable();
                $table->text('decline_details')->nullable();

                $table->text('admin_notes')->nullable();
                $table->json('supporting_documents')->nullable();
                $table->timestamp('withdrawn_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('ecommerce_replacement_items')) {
            Schema::create('ecommerce_replacement_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('replacement_id')->constrained('ecommerce_replacements')->cascadeOnDelete();
                $table->foreignId('original_order_item_id')->nullable()->constrained('ecommerce_order_items')->nullOnDelete();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->string('product_name');
                $table->string('sku')->nullable();
                $table->json('specifications')->nullable();
                $table->unsignedInteger('requested_qty');
                $table->unsignedInteger('approved_qty')->default(0);
                $table->unsignedBigInteger('replacement_product_id')->nullable();
                $table->string('replacement_product_name')->nullable();
                $table->string('replacement_sku')->nullable();
                $table->json('replacement_specs')->nullable();
                $table->decimal('unit_price', 10, 2)->default(0.00);
                $table->string('reason')->nullable();
                $table->string('status')->default('pending');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ecommerce_replacement_messages')) {
            Schema::create('ecommerce_replacement_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('replacement_id')->constrained('ecommerce_replacements')->cascadeOnDelete();
                $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sender_role')->default('customer');
                $table->boolean('is_internal')->default(false);
                $table->text('message');
                $table->json('attachments')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ecommerce_replacement_audit_logs')) {
            Schema::create('ecommerce_replacement_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('replacement_id')->constrained('ecommerce_replacements')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_role')->nullable();
                $table->string('action');
                $table->json('old_values')->nullable();
                $table->json('new_values')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        Schema::table('ecommerce_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_orders', 'is_replacement')) {
                $table->boolean('is_replacement')->default(false)->index()->after('status');
            }
            if (! Schema::hasColumn('ecommerce_orders', 'parent_order_id')) {
                $table->unsignedBigInteger('parent_order_id')->nullable()->index()->after('is_replacement');
            }
            if (! Schema::hasColumn('ecommerce_orders', 'replacement_request_id')) {
                $table->unsignedBigInteger('replacement_request_id')->nullable()->index()->after('parent_order_id');
            }
            if (! Schema::hasColumn('ecommerce_orders', 'order_type')) {
                $table->string('order_type')->default('standard')->after('replacement_request_id');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'is_flagged_for_abuse')) {
                $table->boolean('is_flagged_for_abuse')->default(false);
            }
            if (! Schema::hasColumn('users', 'abuse_flag_reason')) {
                $table->string('abuse_flag_reason')->nullable();
            }
            if (! Schema::hasColumn('users', 'abuse_flagged_at')) {
                $table->timestamp('abuse_flagged_at')->nullable();
            }
        });

        if (Schema::hasTable('site_settings') && ! Schema::hasColumn('site_settings', 'replacement_settings')) {
            Schema::table('site_settings', function (Blueprint $table) {
                $table->json('replacement_settings')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_replacement_audit_logs');
        Schema::dropIfExists('ecommerce_replacement_messages');
        Schema::dropIfExists('ecommerce_replacement_items');
        Schema::dropIfExists('ecommerce_replacements');
    }
};
