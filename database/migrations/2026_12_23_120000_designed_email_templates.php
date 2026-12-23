<?php

use App\Services\EmailNotificationService;
use App\Support\EmailCatalog;
use App\Support\EmailDesigns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Gives the emails with an approved design their new starting text. Texts an admin edited stay as they are. */
return new class extends Migration
{
    private const SPLIT = ['account_2fa_changed' => 'account_2fa_enabled', 'account_address_changed' => 'account_address_updated'];

    public function up(): void
    {
        foreach (DB::table('email_templates')->whereIn('event_key', [...array_keys(EmailDesigns::all()), ...array_keys(self::SPLIT)])->get() as $row) {
            $audience = $row->audience ?: 'customer';
            $key = self::SPLIT[$row->event_key] ?? $row->event_key;
            $new = EmailNotificationService::defaultContent($key, $audience);
            if (! $new) {
                continue;
            }
            $values = $this->isStartingText($row, $audience)
                ? $new
                : ['name' => $new['name'], 'variables' => $new['variables'], 'module' => $new['module'], 'section' => $new['section']];
            if ($key !== $row->event_key) {
                $values += ['event_key' => $key, 'slug' => $audience === 'business' ? $key . '-business' : $key];
            }
            $values['variables'] = json_encode($values['variables']);
            DB::table('email_templates')->where('id', $row->id)->update($values + ['updated_at' => now()]);
        }
        app(EmailNotificationService::class)->ensureDefaultTemplates();
    }

    /** The text the template was created with, before the designs. */
    private function isStartingText(object $row, string $audience): bool
    {
        $same = fn (?string $a, ?string $b) => preg_replace('/\s+/', ' ', trim((string) $a)) === preg_replace('/\s+/', ' ', trim((string) $b));
        $first = EmailNotificationService::EVENTS[$row->event_key] ?? null;
        $starts = $first ? [[$first['subject'], $first['body_text']], [$first['subject'], str_replace('{{customer_name}},', '{{business_name}},', $first['body_text'])]] : [];
        if ($d = EmailCatalog::all()[$row->event_key] ?? null) {
            $names = ['gift_card_code' => 'Gift card', 'ip_address' => 'IP address', 'date' => 'Date'];
            $lines = array_map(fn ($v) => ($names[$v] ?? ucfirst(str_replace('_', ' ', $v))) . ': {{' . $v . '}}', $d['details']);
            $greeting = $audience === 'business' ? 'Hello {{business_name}},' : 'Hi {{customer_name}},';
            $starts[] = [$d['subject'], implode("\n\n", array_filter([$greeting, $d['text'], implode("\n", $lines)]))];
        }
        foreach ($starts as [$subject, $body]) {
            if ($same($row->subject, $subject) && $same($row->body_text, $body)) {
                return true;
            }
        }

        return isset(self::SPLIT[$row->event_key]) && $row->created_at === $row->updated_at;
    }

    public function down(): void
    {
        // The texts can be edited in Admin > Email Notifications.
    }
};
