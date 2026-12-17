<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Disputes Management (2026-12-16 mockups):
 *  - dispute information fields (reason, category, related to, transaction id/date, payment method)
 *  - one resolution per dispute (type, status, date, amount, refund method, customer message, internal notes, files)
 *  - rich-text body, attachments and sender department on dispute messages / internal notes
 *  - ecommerce_dispute_activities: the Activity Log and the Dispute Timeline
 *  - new status list: Open, Under Review, Awaiting Customer Response, Escalated, Resolution In Progress,
 *    Resolved, Denied, Completed, Cancelled ("Awaiting Response" and "Closed" are renamed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_disputes', function (Blueprint $table) {
            $add = [
                'reason' => fn () => $table->string('reason')->nullable(),
                'category' => fn () => $table->string('category')->nullable(),
                'related_to' => fn () => $table->string('related_to')->nullable(),
                'transaction_id' => fn () => $table->string('transaction_id')->nullable(),
                'transaction_date' => fn () => $table->date('transaction_date')->nullable(),
                'payment_method' => fn () => $table->string('payment_method')->nullable(),
                'resolution_type' => fn () => $table->string('resolution_type')->nullable(),
                'resolution_status' => fn () => $table->string('resolution_status')->nullable(),
                'resolution_date' => fn () => $table->date('resolution_date')->nullable(),
                'resolution_amount' => fn () => $table->decimal('resolution_amount', 12, 2)->nullable(),
                'refund_method' => fn () => $table->string('refund_method')->nullable(),
                'resolution_message' => fn () => $table->text('resolution_message')->nullable(),
                'resolution_notes' => fn () => $table->text('resolution_notes')->nullable(),
                'resolution_files' => fn () => $table->json('resolution_files')->nullable(),
                'resolved_by' => fn () => $table->string('resolved_by')->nullable(),
                'resolution_updated_at' => fn () => $table->timestamp('resolution_updated_at')->nullable(),
            ];
            foreach ($add as $column => $create) {
                if (! Schema::hasColumn('ecommerce_disputes', $column)) {
                    $create();
                }
            }
        });

        Schema::table('ecommerce_dispute_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_dispute_messages', 'body_html')) {
                $table->text('body_html')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_dispute_messages', 'attachments')) {
                $table->json('attachments')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_dispute_messages', 'sender_department')) {
                $table->string('sender_department')->nullable();
            }
        });

        if (! Schema::hasTable('ecommerce_dispute_activities')) {
            Schema::create('ecommerce_dispute_activities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ecommerce_dispute_id')->constrained('ecommerce_disputes')->cascadeOnDelete();
                $table->string('event', 50); // submitted | status | customer_response | admin_message | note | resolution | notification
                $table->string('status')->nullable(); // the dispute status an event moved to
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('actor_role', 20)->default('system'); // system | admin | customer
                $table->string('actor_name')->nullable();
                $table->string('actor_department')->nullable();
                $table->timestamps();
                $table->index(['ecommerce_dispute_id', 'created_at']);
            });
        }

        DB::table('ecommerce_disputes')->where('status', 'Awaiting Response')->update(['status' => 'Awaiting Customer Response']);
        // The old admin "Decline Dispute" button set Closed; customer panels showed it as declined.
        DB::table('ecommerce_disputes')->where('status', 'Closed')->update(['status' => 'Denied']);

        // Every existing dispute gets its "Dispute Submitted" entry (and its current status, when moved on).
        $now = now();
        DB::table('ecommerce_disputes')->orderBy('id')->chunkById(200, function ($rows) use ($now) {
            foreach ($rows as $d) {
                if (DB::table('ecommerce_dispute_activities')->where('ecommerce_dispute_id', $d->id)->exists()) {
                    continue;
                }
                DB::table('ecommerce_dispute_activities')->insert([
                    'ecommerce_dispute_id' => $d->id,
                    'event' => 'submitted',
                    'status' => 'Open',
                    'title' => 'Dispute Submitted',
                    'description' => "Dispute {$d->dispute_number} was created.",
                    'actor_role' => 'customer',
                    'actor_name' => $d->customer_name ?: 'Customer',
                    'created_at' => $d->created_at ?? $now,
                    'updated_at' => $d->created_at ?? $now,
                ]);
                if ($d->status && $d->status !== 'Open') {
                    DB::table('ecommerce_dispute_activities')->insert([
                        'ecommerce_dispute_id' => $d->id,
                        'event' => 'status',
                        'status' => $d->status,
                        'title' => $d->status,
                        'description' => "Dispute status changed to {$d->status}.",
                        'actor_role' => 'admin',
                        'actor_name' => 'Mecarvi Support',
                        'created_at' => $d->updated_at ?? $now,
                        'updated_at' => $d->updated_at ?? $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_dispute_activities');

        Schema::table('ecommerce_dispute_messages', function (Blueprint $table) {
            foreach (['body_html', 'attachments', 'sender_department'] as $column) {
                if (Schema::hasColumn('ecommerce_dispute_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('ecommerce_disputes', function (Blueprint $table) {
            foreach ([
                'reason', 'category', 'related_to', 'transaction_id', 'transaction_date', 'payment_method',
                'resolution_type', 'resolution_status', 'resolution_date', 'resolution_amount', 'refund_method',
                'resolution_message', 'resolution_notes', 'resolution_files', 'resolved_by', 'resolution_updated_at',
            ] as $column) {
                if (Schema::hasColumn('ecommerce_disputes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        DB::table('ecommerce_disputes')->where('status', 'Awaiting Customer Response')->update(['status' => 'Awaiting Response']);
        DB::table('ecommerce_disputes')->whereIn('status', ['Denied', 'Cancelled', 'Completed'])->update(['status' => 'Closed']);
        DB::table('ecommerce_disputes')->whereIn('status', ['Escalated', 'Resolution In Progress'])->update(['status' => 'Under Review']);
    }
};
