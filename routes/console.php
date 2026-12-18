<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('filemanager:purge-trash', function () {
    $n = app(\App\Http\Controllers\Api\Admin\AdminFileManagerController::class)->purgeExpired();
    $this->info("Permanently removed {$n} expired trash item(s).");
})->purpose('Permanently delete File Manager trash older than 30 days');

Artisan::command('vouchers:send-expiry-reminders', function () {
    $n = \App\Services\VoucherService::sendExpiryReminders();
    $this->info("Processed {$n} voucher expiry reminder(s).");
})->purpose('Send voucher expiration reminder emails per Voucher Settings');


Artisan::command('mecarvi-cash:sweep', function () {
    $n = \App\Services\MecarviCashService::sweep();
    $this->info("Applied $n scheduled/inactivity wallet disable(s).");
})->purpose('Apply scheduled and inactivity-based Mecarvi Cash wallet disables');

Artisan::command('replacements:expire-overdue', function () {
    if (empty(\App\Services\ReplacementSettingsService::get()['auto_expire_enabled'])) {
        $this->info('Automatic replacement expiration is disabled.');
        return;
    }

    $deadlines = [
        'awaiting_customer_response' => ['customer_response_deadline_at', 'the response deadline passed'],
        // A return already on its way is not expired.
        'awaiting_product_return' => ['return_deadline_at', 'the original merchandise was not returned in time'],
        'pending_review' => ['expires_at', 'the request period ended'],
    ];
    $count = 0;
    foreach ($deadlines as $status => [$column, $why]) {
        $ids = \App\Models\EcommerceReplacement::where('status', $status)->whereNotNull($column)->where($column, '<', now())
            ->when($status === 'awaiting_product_return', fn ($q) => $q->whereNull('return_tracking_number'))
            ->pluck('id');
        foreach ($ids as $id) {
            try {
                $rep = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $status, $why) {
                    $rep = \App\Models\EcommerceReplacement::whereKey($id)->where('status', $status)->lockForUpdate()->first();
                    if (! $rep) {
                        return null;
                    }
                    app(\App\Services\ReplacementOrderService::class)->cancel($rep, "Replacement request expired: {$why}.");
                    $rep->update(['status' => \App\Models\EcommerceReplacement::STATUS_EXPIRED, 'expired_at' => now()]);
                    $rep->recordAudit('expired', ['status' => $status], ['status' => $rep->status, 'reason' => $why]);

                    return $rep;
                });
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Replacement {$id} could not be expired: " . $e->getMessage());
                continue;
            }
            if ($rep) {
                app(\App\Services\ReplacementNotificationService::class)->notifyCustomer($rep, 'expired', "Replacement Request {$rep->request_number} Expired", "Your replacement request has expired because {$why}.");
                $count++;
            }
        }
    }

    $this->info("Expired {$count} overdue replacement request(s).");
})->purpose('Automatically expire overdue replacement requests');

Artisan::command('orders:auto-complete', function () {
    $this->info('Completed ' . \App\Services\OrderAutoCompleteService::run() . ' delivered order(s).');
})->purpose('Mark delivered orders as completed after ORDER_AUTO_COMPLETE_DAYS days');

Artisan::command('order-verifications:expire-overdue', function () {
    $this->info('Expired ' . \App\Services\OrderVerificationService::expireOverdue() . ' order verification(s).');
})->purpose('Close order verifications whose deadline passed');

Artisan::command('downloads:send-expiry-reminders', function () {
    $settings = \App\Services\DownloadSettingsService::get();
    if (! $settings['notify_expiring']) {
        $this->info('Download expiry reminders are disabled.');
        return;
    }

    $days = $settings['notify_expiring_days'];
    $now = now();
    $sent = 0;

    \App\Models\EcommerceCustomerFile::query()
        ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Inactive', 'Deactivated']))
        ->chunkById(200, function ($files) use ($settings, $days, $now, &$sent) {
            foreach ($files as $file) {
                $expiry = $file->expires_at
                    ?? ($settings['download_expiry'] > 0 && $file->created_at ? $file->created_at->copy()->addDays($settings['download_expiry']) : null);
                if (! $expiry || $expiry->lte($now) || $expiry->gt($now->copy()->addDays($days))) {
                    continue;
                }
                $n = \App\Models\UserNotification::firstOrCreate(
                    ['user_id' => $file->user_id, 'dedupe_key' => 'download-expiring-' . $file->id . '-' . $expiry->format('Ymd')],
                    [
                        'category' => 'downloads',
                        'type' => 'download_expiring',
                        'title' => 'A file is about to expire',
                        'body' => '"' . $file->file_name . '" expires on ' . $expiry->format('M j, Y g:i A') . '. Download it before then.',
                        'link' => '/downloads',
                        'data' => ['customer_file_id' => $file->id, 'expires_at' => $expiry->toIso8601String()],
                    ]
                );
                if ($n->wasRecentlyCreated) {
                    $sent++;
                }
            }
        });

    $this->info("Sent {$sent} download expiry reminder(s).");
})->purpose('Notify customers when a downloadable file is about to expire (Download Settings)');

Artisan::command('live-chat:housekeep', function () {
    \Illuminate\Support\Facades\Cache::forget('live_chat_housekeep');
    \App\Services\LiveChatRules::housekeep();
    $this->info('Live chat settings rules applied.');
})->purpose('Live Chat Settings: end idle chats, reassign unanswered chats, send the daily chat summary');
