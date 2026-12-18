<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin > Settings > Live Chat Settings: every setting now changes how chats behave.
 *  - live_chat_agents: staff picked in "Manage Agents"; last_seen_at = they have the admin Live Chat page open ("online").
 *  - conversations: chat rating, when the chat was auto-assigned, offline-form messages and their subject.
 *  - live_chat_settings.daily_summary_sent_on: the "Daily Chat Summary" email goes out once a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('live_chat_agents')) {
            Schema::create('live_chat_agents', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->unique();
                $t->boolean('enabled')->default(true);
                $t->timestamp('last_seen_at')->nullable()->index();
                $t->timestamps();
            });
        }

        Schema::table('live_chat_conversations', function (Blueprint $t) {
            if (! Schema::hasColumn('live_chat_conversations', 'rating')) {
                $t->unsignedTinyInteger('rating')->nullable();
                $t->text('rating_comment')->nullable();
                $t->timestamp('rated_at')->nullable();
                $t->timestamp('assigned_at')->nullable();
                $t->boolean('is_offline')->default(false);
                $t->string('subject')->nullable();
            }
        });

        Schema::table('live_chat_settings', function (Blueprint $t) {
            if (! Schema::hasColumn('live_chat_settings', 'daily_summary_sent_on')) {
                $t->date('daily_summary_sent_on')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_chat_agents');
        Schema::table('live_chat_conversations', function (Blueprint $t) {
            $t->dropColumn(['rating', 'rating_comment', 'rated_at', 'assigned_at', 'is_offline', 'subject']);
        });
        Schema::table('live_chat_settings', function (Blueprint $t) {
            $t->dropColumn('daily_summary_sent_on');
        });
    }
};
