<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Live Chat (website chat widget <-> admin /admin/live-chat).
 * Before this the chats lived in a JSON file inside the Next app; now everything is in the database:
 * conversations + messages, internal notes, bans, quick replies (categories + replies) and the chat settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_chat_conversations', function (Blueprint $t) {
            $t->id();
            $t->string('public_id', 80)->unique();          // id the widget keeps in sessionStorage (cht-vis-...)
            $t->string('visitor_token', 80);                // secret the widget sends back; only that browser can read/write the chat
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('visitor_name')->nullable();
            $t->string('visitor_email')->nullable()->index();
            $t->string('visitor_phone', 60)->nullable();
            $t->string('visitor_location')->nullable();
            $t->string('status', 20)->default('waiting')->index(); // waiting | active | resolved
            $t->string('department', 120)->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('agent_name')->nullable();
            $t->unsignedInteger('unread_count')->default(0);
            $t->text('last_message')->nullable();
            $t->timestamp('last_message_at')->nullable()->index();
            $t->timestamp('last_seen_at')->nullable()->index();   // widget heartbeat: "Online"
            $t->timestamp('visitor_typing_at')->nullable();
            $t->timestamp('agent_typing_at')->nullable();
            $t->string('ip_address', 64)->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('ended_by')->nullable();
            $t->timestamps();
        });

        Schema::create('live_chat_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('live_chat_conversations')->cascadeOnDelete();
            $t->string('public_id', 80)->nullable()->index();
            $t->string('sender', 20);                       // visitor | agent | bot | system
            $t->string('sender_name')->nullable();
            $t->unsignedBigInteger('sender_user_id')->nullable();
            $t->string('type', 20)->default('text');        // text | image | file | voice | system ...
            $t->longText('body')->nullable();
            $t->json('meta')->nullable();                   // imageUrl, fileData, voiceDuration, orderData ...
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['conversation_id', 'id']);
        });

        Schema::create('live_chat_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('live_chat_conversations')->cascadeOnDelete();
            $t->string('note_type', 120)->nullable();
            $t->string('priority', 60)->nullable();
            $t->text('body');                               // sanitized HTML from the note editor
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('author_name')->nullable();
            $t->string('author_role')->nullable();
            $t->timestamps();
        });

        Schema::create('live_chat_bans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->nullable()->constrained('live_chat_conversations')->nullOnDelete();
            $t->string('visitor_email')->nullable()->index();
            $t->string('ip_address', 64)->nullable()->index();
            $t->string('visitor_token', 80)->nullable()->index();
            $t->string('reason');
            $t->text('description');
            $t->string('ban_type', 60);
            $t->timestamp('expires_at')->nullable();
            $t->unsignedBigInteger('issued_by_id')->nullable();
            $t->string('issued_by')->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamp('lifted_at')->nullable();
            $t->string('lifted_by')->nullable();
            $t->timestamps();
        });

        Schema::create('live_chat_quick_reply_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('icon', 40)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });

        Schema::create('live_chat_quick_replies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('category_id')->constrained('live_chat_quick_reply_categories')->cascadeOnDelete();
            $t->text('message');
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });

        Schema::create('live_chat_settings', function (Blueprint $t) {
            $t->id();
            $t->json('settings');
            $t->timestamps();
        });

        Schema::create('live_chat_transcripts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('live_chat_conversations')->cascadeOnDelete();
            $t->string('to_email');
            $t->string('subject');
            $t->boolean('with_pdf')->default(false);
            $t->string('sent_by')->nullable();
            $t->string('status', 20)->default('sent');
            $t->timestamps();
        });

        $now = now();
        $categories = [
            ['Welcome Message', 'message', [
                'Hi there! 👋 How can we help you today?',
                'Welcome to Mecarvi Embroidery! What can we assist you with?',
                'Thanks for reaching out! Please let us know how we can help.',
                'Hi! Are you looking for a quote, order update, or product information?',
                "We're here to help! What would you like to know today?",
            ]],
            ['Order Status', 'cart', [
                'Could you please share your order number so I can check the status for you?',
                'Your order is currently in production. We will email you as soon as it ships.',
                'Your order has shipped! You can track it from the Orders page in your account.',
                'I have checked your order and everything is on schedule.',
            ]],
            ['Turnaround Time', 'timer', [
                'Our standard turnaround time is 7–10 business days after proof approval.',
                'Rush orders can be completed in 2–3 business days depending on order size and design.',
                'Turnaround starts once the digitized proof is approved.',
            ]],
            ['Shipping Information', 'truck', [
                'We ship with UPS, FedEx and USPS. Shipping options are shown at checkout.',
                'Once your order ships you will receive a tracking number by email.',
                'Local pickup is also available at no extra cost.',
            ]],
            ['Returns & Exchanges', 'swap', [
                'You can request a return from the Orders page within 30 days of delivery.',
                'Custom embroidered items can only be returned if they arrive damaged or with a production error.',
                'Once we receive the returned item, refunds are processed within 5–7 business days.',
            ]],
        ];
        foreach ($categories as $i => [$name, $icon, $replies]) {
            $id = DB::table('live_chat_quick_reply_categories')->insertGetId([
                'name' => $name, 'icon' => $icon, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($replies as $j => $message) {
                DB::table('live_chat_quick_replies')->insert([
                    'category_id' => $id, 'message' => $message, 'sort_order' => $j + 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_chat_transcripts');
        Schema::dropIfExists('live_chat_settings');
        Schema::dropIfExists('live_chat_quick_replies');
        Schema::dropIfExists('live_chat_quick_reply_categories');
        Schema::dropIfExists('live_chat_bans');
        Schema::dropIfExists('live_chat_notes');
        Schema::dropIfExists('live_chat_messages');
        Schema::dropIfExists('live_chat_conversations');
    }
};
