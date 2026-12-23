<?php

namespace App\Services;

use App\Models\EcommerceReturn;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

/** Tells the customer about every step of a return or refund claim, in their panel and by email. */
class ReturnNotificationService
{
    /** @return array{panel: bool, email: string} what was sent, for the audit log */
    public static function send(EcommerceReturn $return, string $event, string $title, string $body, bool $email = true): array
    {
        $direct = ReturnRefundService::isDirect($return);
        $result = ['panel' => false, 'email' => 'not sent'];

        if ($return->user_id) {
            try {
                UserNotification::create([
                    'user_id' => $return->user_id,
                    'category' => $direct ? 'refunds' : 'returns',
                    'type' => "return_{$event}",
                    'title' => $title,
                    'body' => $body,
                    'link' => $direct ? '/refunds' : '/order-returns',
                    'data' => ['return_id' => $return->id, 'return_number' => $return->return_number, 'order_number' => $return->order_number, 'status' => $return->status],
                ]);
                $result['panel'] = true;
            } catch (\Throwable $e) {
                Log::warning('Return notification failed: ' . $e->getMessage());
            }
        }

        $address = $return->user?->email ?: $return->order?->customer_email;
        if ($email && $address) {
            try {
                $logs = app(EmailNotificationService::class)->sendEvent('customer_return_' . (['cancellation_requested' => 'under_review', 'cancellation_declined' => 'approved'][$event] ?? $event), [
                    'customer_name' => $return->customer_name ?: $return->user?->name ?: 'Customer',
                    'customer_email' => $address,
                    'order_number' => $return->order_number,
                    'return_number' => $return->return_number,
                    'request_type' => $direct ? 'Refund claim' : 'Return',
                    'rma_number' => $return->rma_number,
                    'return_deadline' => $return->return_window_deadline ? \App\Support\CustomerEmailTriggers::day($return->return_window_deadline) : null,
                    'title' => $title,
                    'message' => $body,
                    'return_url' => rtrim((string) config('services.user_panel.url'), '/') . ($direct ? '/refunds' : '/order-returns'),
                ], $address, null, true, ['about' => $return->order]);
                $result['email'] = (string) ($logs[0]->status ?? 'sent');
            } catch (\Throwable $e) {
                $result['email'] = 'failed';
                Log::warning("Return email [{$event}] failed: " . $e->getMessage());
            }
        }

        return $result;
    }
}
