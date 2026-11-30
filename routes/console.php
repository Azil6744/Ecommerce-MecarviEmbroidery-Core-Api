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
    $settings = \App\Services\ReplacementSettingsService::get();
    if (empty($settings['auto_expire_enabled'])) {
        $this->info('Automatic replacement expiration is disabled.');
        return;
    }

    $notifier = app(\App\Services\ReplacementNotificationService::class);
    $count = 0;

    $overdue = \App\Models\EcommerceReplacement::where(function ($q) {
        $q->where('status', \App\Models\EcommerceReplacement::STATUS_AWAITING_CUSTOMER_RESPONSE)
          ->whereNotNull('customer_response_deadline_at')
          ->where('customer_response_deadline_at', '<', now());
    })->orWhere(function ($q) {
        $q->where('status', \App\Models\EcommerceReplacement::STATUS_AWAITING_PRODUCT_RETURN)
          ->whereNotNull('return_deadline_at')
          ->where('return_deadline_at', '<', now());
    })->get();

    foreach ($overdue as $rep) {
        $oldStatus = $rep->status;
        $rep->update([
            'status' => \App\Models\EcommerceReplacement::STATUS_EXPIRED,
            'expires_at' => now(),
        ]);
        $rep->recordAudit('expired', ['status' => $oldStatus], ['status' => \App\Models\EcommerceReplacement::STATUS_EXPIRED]);
        $notifier->notifyCustomer(
            $rep,
            'expired',
            "Replacement Request {$rep->request_number} Expired",
            'Your replacement request has expired because the response or return deadline passed.'
        );
        $count++;
    }

    $this->info("Expired {$count} overdue replacement request(s).");
})->purpose('Automatically expire overdue replacement requests');

