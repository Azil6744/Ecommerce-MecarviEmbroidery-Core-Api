<?php

use App\Services\EmailNotificationService;
use App\Support\EmailCatalog;
use App\Support\EmailDesigns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The Mecarvi Vault, Mecarvi Cash, order production, pickup, delivery and refund emails got their approved design: they start with its text. Texts an admin edited stay as they are. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('email_templates')->whereIn('event_key', array_filter(array_keys(EmailDesigns::all()), fn ($k) => preg_match('/^(vault|cash|order)_/', $k)))->get() as $row) {
            $audience = $row->audience ?: 'customer';
            $new = EmailNotificationService::defaultContent($row->event_key, $audience);
            if (! $new) {
                continue;
            }
            $values = $this->isStartingText($row, $audience)
                ? $new
                : ['name' => $new['name'], 'variables' => $new['variables'], 'module' => $new['module'], 'section' => $new['section']];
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
            if ($row->event_key === 'order_returned_to_sender') { // its text of before, when it was sent as soon as the parcel turned around
                $d = ['text' => 'Your order could not be delivered and is on its way back to us. Please contact us to arrange a new delivery.', 'details' => ['order_number', 'carrier', 'tracking_number', 'reason']] + $d;
            }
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

        return false;
    }

    public function down(): void
    {
        // The texts can be edited in Admin > Email Notifications.
    }
};
