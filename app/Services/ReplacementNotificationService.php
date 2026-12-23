<?php

namespace App\Services;

use App\Models\EcommerceReplacement;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

class ReplacementNotificationService
{
    /** Customers are told about every admin action and status change: in their panel and by email. */
    public function notifyCustomer(EcommerceReplacement $replacement, string $event, string $title, string $body): void
    {
        if ($replacement->user_id) {
            try {
                UserNotification::create([
                    'user_id' => $replacement->user_id,
                    'category' => 'replacements',
                    'type' => "replacement_{$event}",
                    'title' => $title,
                    'body' => $body,
                    'link' => '/order-returns',
                    'data' => [
                        'replacement_id' => $replacement->id,
                        'request_number' => $replacement->request_number,
                        'order_number' => $replacement->order_number,
                        'status' => $replacement->status,
                        'replacement_order_id' => $replacement->replacement_order_id,
                    ],
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed creating replacement UserNotification: ' . $e->getMessage());
            }
        }

        try {
            $replacement->loadMissing(['user', 'order']);
            $email = $replacement->user?->email ?: $replacement->order?->customer_email;
            if ($email) {
                $pickup = $event === 'ready_for_pickup' ? $replacement->replacementOrder?->pickupLocation : null;
                app(EmailNotificationService::class)->sendEvent("customer_replacement_{$event}", [
                    'customer_name' => $replacement->user?->name ?: $replacement->order?->customer_name ?: 'Customer',
                    'customer_email' => $email,
                    'order_number' => $replacement->order_number,
                    'request_number' => $replacement->request_number,
                    'status' => $replacement->statusLabel(),
                    'title' => $title,
                    'message' => $body,
                    'carrier' => $replacement->replacement_tracking_carrier ?: $replacement->replacementOrder?->tracking_carrier,
                    'tracking_number' => $replacement->replacement_tracking_number ?: $replacement->replacementOrder?->tracking_number,
                    'pickup_location_name' => $pickup?->name,
                    'pickup_address' => $pickup?->address,
                    'pickup_hours' => is_string($pickup?->hours) ? $pickup->hours : null,
                    'replacement_url' => rtrim((string) config('services.user_panel.url'), '/') . '/order-returns',
                ], $email, null, true, ['about' => $replacement->order]);
            }
        } catch (\Throwable $e) {
            Log::warning("Failed sending replacement email [{$event}]: " . $e->getMessage());
        }
    }
}
