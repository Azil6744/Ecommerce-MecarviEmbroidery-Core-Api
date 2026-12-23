<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every email template now has a Customer and a Business version, belongs to a module, and each sent
 * email remembers what it was about, so the same email is never sent twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', function (Blueprint $table) {
            $table->string('audience', 20)->default('customer');
            $table->string('module', 40)->nullable();
            $table->string('section', 120)->nullable();
            $table->index(['event_key', 'audience']);
        });
        Schema::table('email_notification_logs', function (Blueprint $table) {
            $table->string('audience', 20)->nullable();
            $table->string('module', 40)->nullable();
            $table->string('related_type', 60)->nullable();
            $table->unsignedBigInteger('related_id')->nullable();
            $table->string('dedupe_key', 191)->nullable();
            $table->index(['dedupe_key', 'created_at']);
            $table->index(['related_type', 'related_id']);
        });
        // Announcements to many people (plan, loyalty and affiliate program changes), sent in small groups.
        Schema::create('email_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 100);
            $table->string('subject_key', 100)->nullable();
            $table->json('payload');
            $table->unsignedBigInteger('last_recipient_id')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->string('status', 20)->default('pending');
            $table->timestamp('send_after')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'send_after']);
        });
        $this->refreshTexts();
    }

    /** Listed templates that still have their old starting text get the new one; edited texts stay. */
    private function refreshTexts(): void
    {
        foreach (\Illuminate\Support\Facades\DB::table('email_templates')->whereNotNull('event_key')->get() as $row) {
            $old = \App\Services\EmailNotificationService::EVENTS[$row->event_key] ?? null;
            $new = \App\Services\EmailNotificationService::defaultContent($row->event_key, 'customer');
            if (! $new) {
                continue;
            }
            $edited = $old && ($row->subject !== $old['subject'] || $row->body_text !== $old['body_text']);
            $values = $edited ? ['module' => $new['module'], 'section' => $new['section'], 'name' => $new['name']] : $new;
            if (isset($values['variables'])) {
                $values['variables'] = json_encode($values['variables']);
            }
            \Illuminate\Support\Facades\DB::table('email_templates')->where('id', $row->id)->update($values + ['updated_at' => now()]);
        }
        app(\App\Services\EmailNotificationService::class)->ensureDefaultTemplates();
    }

    public function down(): void
    {
        Schema::dropIfExists('email_broadcasts');
        Schema::table('email_notification_logs', function (Blueprint $table) {
            $table->dropIndex(['dedupe_key', 'created_at']);
            $table->dropIndex(['related_type', 'related_id']);
            $table->dropColumn(['audience', 'module', 'related_type', 'related_id', 'dedupe_key']);
        });
        Schema::table('email_templates', function (Blueprint $table) {
            $table->dropIndex(['event_key', 'audience']);
            $table->dropColumn(['audience', 'module', 'section']);
        });
    }
};
