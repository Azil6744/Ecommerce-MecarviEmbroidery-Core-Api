<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('affiliate:release-commissions')->daily();
        $schedule->command('live-chat:housekeep')->everyMinute(); // Live Chat Settings: idle chats, reassign, daily summary
        $schedule->command('affiliate:process-payouts')->daily();
        $schedule->command('ecommerce:check-expired-gift-cards')->daily();
        $schedule->command('ecommerce:send-scheduled-gift-cards')->hourly();
        $schedule->command('ecommerce:expire-loyalty-points')->daily();
        $schedule->command('ecommerce:award-birthday-loyalty-bonus')->dailyAt('08:00'); // Runs every morning at 8 AM
        // After Central's billing job (daily at midnight): reminders, receipts, failed-payment notices.
        $schedule->command('ecommerce:send-membership-billing-notices')->dailyAt('06:00');
        // File Manager: permanently remove trash older than 30 days.
        $schedule->command('filemanager:purge-trash')->daily();
        $schedule->command('downloads:send-expiry-reminders')->dailyAt('09:00');
        $schedule->command('mecarvi-cash:sweep')->dailyAt('01:00');
        $schedule->command('replacements:expire-overdue')->daily();
        $schedule->command('order-verifications:expire-overdue')->hourly();
        $schedule->command('orders:auto-complete')->hourly();
        // Customer emails that depend on a date (deadlines, due dates, expirations), during the day only.
        $schedule->command('emails:send-reminders')->hourly()->between('08:00', '20:00')->withoutOverlapping();
        // Loyalty, affiliate and membership plan changes, announced to their members in small groups.
        $schedule->call(fn () => \App\Services\ProgramChangeEmails::process())->everyMinute()->name('program-change-emails')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
