<?php

namespace App\Services;

use App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Writes "Email Sent" into the activity log of the order, voucher, ticket, ... the email was about. */
class EmailActivityRecorder
{
    public static function record(string $module, string $label, string $email, array $data, ?Model $about, bool $sent): void
    {
        $title = $sent ? 'Email Sent' : 'Email Not Sent';
        $text = $sent ? "\"{$label}\" was sent to {$email}." : "\"{$label}\" could not be sent to {$email}.";
        try {
            match ($module) {
                'orders' => self::order($about, $data, $title, $text),
                'memberships' => self::membership($email, $data, $text, $label),
                'gift_cards' => $about instanceof Models\EcommerceGiftCard
                    ? $about->activityLogs()->create(['action' => $title, 'new_value' => $label, 'meta' => ['email' => $email, 'template' => $label]]) : null,
                'vouchers' => $about instanceof Models\EcommerceVoucher
                    ? Models\EcommerceVoucherLog::create(['voucher_id' => $about->id, 'log_type' => 'activity', 'action' => $title, 'details' => $text, 'performed_by' => 'System']) : null,
                'support_tickets' => $about instanceof Models\EcommerceTicket
                    ? $about->activities()->create(['type' => 'email_sent', 'title' => $title, 'description' => $text]) : null,
                'disputes' => $about instanceof Models\EcommerceDispute
                    ? app(DisputeCaseService::class)->log($about, 'notification', $title, $text) : null,
                'vault' => ($user = self::user($email))
                    ? Models\EcommerceWalletActivityLog::create(['user_id' => $user->id, 'kind' => 'email', 'title' => $title, 'description' => $text, 'reference_id' => $data['reference_number'] ?? null, 'performed_by' => 'System']) : null,
                'loyalty' => ($user = self::user($email))
                    ? Models\LoyaltyAuditLog::record($sent ? 'email_sent' : 'email_failed', null, $user->id, $text) : null,
                'account', 'affiliates' => ($user = self::user($email))
                    ? Models\UserAdminChange::create(['user_id' => $user->id, 'actor_name' => 'System', 'actor_role' => 'System', 'title' => $title, 'description' => $text, 'changed_fields' => 'Email']) : null,
                'product_reports' => $about ? self::moderation('product_report', 'report', $about, $text, $sent) : null,
                'product_questions' => $about ? self::moderation('question', 'question', $about, $text, $sent) : null,
                'credit_memos', 'estimates', 'invoices' => self::document($about, $title, $text),
                'contracts' => $about instanceof Models\Contract ? $about->log('system', 'email_sent', $title, $text, true) : null,
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning("Email activity for [{$module}] was not logged: " . $e->getMessage());
        }
    }

    private static function order(?Model $about, array $data, string $title, string $text): void
    {
        $order = $about instanceof Models\EcommerceOrder ? $about : null;
        if (! $order && filled($data['order_number'] ?? null)) {
            $order = Models\EcommerceOrder::where('order_number', $data['order_number'])->first();
        }
        $order?->logActivity('customer_notified', $title, $text, true);
    }

    private static function membership(string $email, array $data, string $text, string $label): void
    {
        if ($user = self::user($email)) {
            Models\EcommerceMembershipActivity::create([
                'user_id' => $user->id,
                'source' => 'local',
                'action' => 'email_sent',
                'to_plan' => $data['membership_plan'] ?? null,
                'performed_by' => 'system',
                'actor_name' => 'System',
                'details' => ['message' => $text, 'template' => $label],
            ]);
        }
    }

    private static function document(?Model $about, string $title, string $text): void
    {
        if ($about instanceof Models\SalesDocument) {
            $fresh = Models\SalesDocument::find($about->id);
            $fresh?->forceFill(['details' => Models\SalesDocument::withActivity((array) $fresh->details, 'email_sent', $title, $text)])->saveQuietly();
        }
    }

    private static function moderation(string $feature, string $type, Model $about, string $text, bool $sent): void
    {
        Models\ModerationActivityLog::create([
            'feature' => $feature,
            'subject_type' => $type,
            'subject_id' => $about->id,
            'product_id' => $about->product_id ?? null,
            'action' => $sent ? 'email_sent' : 'email_failed',
            'admin_name' => 'System',
            'details' => ['message' => Str::limit($text, 250)],
        ]);
    }

    private static function user(string $email): ?Models\User
    {
        return Models\User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
    }
}
