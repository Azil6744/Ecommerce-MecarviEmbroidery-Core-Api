<?php

use App\Services\EmailNotificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three templates can still have their very first text (summer 2026), which the design migrations took for
 * a text edited by an admin. They get the text of their approved design; edited texts stay as they are.
 */
return new class extends Migration
{
    private const FIRST = [
        'order_delivered' => ['Order {{order_number}} has been delivered', "Hi {{customer_name}},\n\nYour order {{order_number}} has been marked as delivered. Thank you for choosing Mecarvi Embroidery."],
        'order_shipped' => ['Order {{order_number}} has shipped', "Hi {{customer_name}},\n\nYour order {{order_number}} has shipped.\n\nTracking number: {{tracking_number}}"],
        'gift_card_issued' => ['Your gift card is ready', "Hi {{customer_name}},\n\nYour gift card is ready.\n\nCode: {{gift_card_code}}\nBalance: {{gift_card_balance}}"],
    ];

    public function up(): void
    {
        $same = fn (?string $a, string $b) => preg_replace('/\s+/', ' ', trim((string) $a)) === preg_replace('/\s+/', ' ', $b);
        foreach (DB::table('email_templates')->whereIn('event_key', array_keys(self::FIRST))->get() as $row) {
            [$subject, $body] = self::FIRST[$row->event_key];
            $new = EmailNotificationService::defaultContent($row->event_key, $row->audience ?: 'customer');
            if ($new && $same($row->subject, $subject) && $same($row->body_text, $body)) {
                $new['variables'] = json_encode($new['variables']);
                DB::table('email_templates')->where('id', $row->id)->update($new + ['updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // The texts can be edited in Admin > Email Notifications.
    }
};
