<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order status flow and activity log: each history line keeps the previous status, who made it
 * (customer, staff or system), an optional attachment and whether it is for staff only. Admin notes
 * get their own table with replies. Orders still on old status names move to the new ones.
 */
return new class extends Migration
{
    private const RENAMED = [
        'payment_pending' => 'pending',
        'proof_ready' => 'order_proof_sent',
        'proof_revision' => 'awaiting_proof_approval',
        'approved' => 'confirmed',
        'canceled' => 'cancelled',
    ];

    public function up(): void
    {
        Schema::table('ecommerce_order_status_events', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_order_status_events', 'previous_status')) {
                $table->string('previous_status')->nullable()->after('status');
            }
            if (! Schema::hasColumn('ecommerce_order_status_events', 'actor_name')) {
                $table->string('actor_name')->nullable()->after('user_id');
                $table->string('actor_role')->nullable()->after('actor_name');
            }
            if (! Schema::hasColumn('ecommerce_order_status_events', 'attachment_path')) {
                $table->string('attachment_path')->nullable()->after('note');
                $table->string('attachment_name')->nullable()->after('attachment_path');
            }
            if (! Schema::hasColumn('ecommerce_order_status_events', 'is_internal')) {
                $table->boolean('is_internal')->default(false)->after('attachment_name');
            }
        });

        if (! Schema::hasTable('ecommerce_order_notes')) {
            Schema::create('ecommerce_order_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained('ecommerce_orders')->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('ecommerce_order_notes')->cascadeOnDelete();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('author_name')->nullable();
                $table->string('author_role')->nullable();
                $table->text('body');
                $table->string('attachment_path')->nullable();
                $table->string('attachment_name')->nullable();
                $table->unsignedInteger('attachment_size')->nullable();
                $table->timestamps();
            });

            // Notes written before this table existed lived in the order metadata.
            foreach (DB::table('ecommerce_orders')->whereNotNull('metadata')->get(['id', 'metadata']) as $row) {
                $meta = json_decode((string) $row->metadata, true);
                foreach (array_reverse((array) ($meta['admin_notes'] ?? [])) as $note) {
                    if (! is_array($note) || trim((string) ($note['text'] ?? '')) === '') {
                        continue;
                    }
                    $at = $note['created_at'] ?? now()->toIso8601String();
                    DB::table('ecommerce_order_notes')->insert([
                        'order_id' => $row->id,
                        'author_name' => $note['author'] ?? 'Admin',
                        'author_role' => 'Staff',
                        'body' => (string) $note['text'],
                        'created_at' => \Illuminate\Support\Carbon::parse($at),
                        'updated_at' => \Illuminate\Support\Carbon::parse($at),
                    ]);
                }
            }
        }

        // Admin notes were shown to customers through the history; they are staff-only.
        DB::table('ecommerce_order_status_events')->where('label', 'Admin note added')->update(['is_internal' => true]);

        foreach (self::RENAMED as $old => $new) {
            DB::table('ecommerce_orders')->whereRaw('LOWER(status) = ?', [$old])->update(['status' => $new]);
        }
        DB::table('ecommerce_orders')->whereRaw('status <> LOWER(status)')->update(['status' => DB::raw('LOWER(status)')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_order_notes');
        Schema::table('ecommerce_order_status_events', function (Blueprint $table) {
            foreach (['previous_status', 'actor_name', 'actor_role', 'attachment_path', 'attachment_name', 'is_internal'] as $column) {
                if (Schema::hasColumn('ecommerce_order_status_events', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
