<?php

namespace App\Services;

use App\Models\EcommerceReplacement;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReplacementNotificationService
{
    public function notifyCustomer(EcommerceReplacement $replacement, string $event, string $title, string $body): void
    {
        if ($replacement->user_id && Schema::hasTable('user_notifications')) {
            try {
                UserNotification::create([
                    'user_id' => $replacement->user_id,
                    'category' => 'replacements',
                    'type' => "replacement_{$event}",
                    'title' => $title,
                    'body' => $body,
                    'link' => '/dashboard/returns',
                    'data' => [
                        'replacement_id' => $replacement->id,
                        'request_number' => $replacement->request_number,
                        'order_number' => $replacement->order_number,
                        'status' => $replacement->status,
                        'replacement_order_id' => $replacement->replacement_order_id,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning("Failed creating replacement UserNotification: " . $e->getMessage());
            }
        }

        try {
            $replacement->loadMissing(['user', 'order']);
            $email = $replacement->user?->email ?: $replacement->order?->customer_email;
            if ($email && class_exists(EmailNotificationService::class)) {
                app(EmailNotificationService::class)->sendEvent("customer_replacement_{$event}", [
                    'customer_name' => $replacement->user?->name ?: $replacement->order?->customer_name ?: 'Customer',
                    'order_number' => $replacement->order_number,
                    'request_number' => $replacement->request_number,
                    'status' => $replacement->statusLabel(),
                    'title' => $title,
                    'message' => $body,
                ], $email);
            }
        } catch (\Throwable $e) {
            Log::warning("Failed sending replacement email [{$event}]: " . $e->getMessage());
        }
    }
}
