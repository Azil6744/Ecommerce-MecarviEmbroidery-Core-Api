<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages page redesign (user + business panels and admin):
 * conversations get a category, priority, department / assigned staff and who created them;
 * messages can carry several attachments; admins keep internal notes per conversation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_conversations', 'category')) {
                $table->string('category')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'priority')) {
                $table->string('priority')->default('Medium');
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'department')) {
                $table->string('department')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'assigned_to_id')) {
                $table->unsignedBigInteger('assigned_to_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'created_by_type')) {
                $table->string('created_by_type')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'created_by_id')) {
                $table->unsignedBigInteger('created_by_id')->nullable();
            }
            if (! Schema::hasColumn('ecommerce_conversations', 'account_type')) {
                $table->string('account_type')->nullable();
            }
        });

        Schema::table('ecommerce_conversation_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('ecommerce_conversation_messages', 'attachments')) {
                $table->json('attachments')->nullable();
            }
        });

        if (! Schema::hasTable('ecommerce_conversation_notes')) {
            Schema::create('ecommerce_conversation_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained('ecommerce_conversations')->cascadeOnDelete();
                $table->unsignedBigInteger('author_id')->nullable();
                $table->string('author_name')->nullable();
                $table->string('type')->default('note'); // note | assignment | transfer
                $table->text('note');
                $table->timestamps();

                $table->index(['conversation_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_conversation_notes');

        Schema::table('ecommerce_conversation_messages', function (Blueprint $table) {
            if (Schema::hasColumn('ecommerce_conversation_messages', 'attachments')) {
                $table->dropColumn('attachments');
            }
        });

        Schema::table('ecommerce_conversations', function (Blueprint $table) {
            foreach (['category', 'priority', 'department', 'assigned_to_id', 'created_by_type', 'created_by_id', 'account_type'] as $col) {
                if (Schema::hasColumn('ecommerce_conversations', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
