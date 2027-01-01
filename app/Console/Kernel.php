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
        // Scan-station tokens expire (PointageScanController::TOKEN_LIFETIME_DAYS); drop the dead rows.
        $schedule->command('sanctum:prune-expired --hours=24')->daily();
        // Daily database backup (config/backup.php). On the office PC a Windows scheduled task
        // runs `php artisan db:backup` itself, since nothing runs schedule:run there.
        $schedule->command('db:backup')->dailyAt('13:00');
        // The activity log's old lines (JournalActiviteService::purger()).
        $schedule->command('journal:purger')->dailyAt('03:30');
        // Notification reminders (NotificationService::TYPES), each at its hour on the app's clock
        // (config app.timezone). Not 'Africa/Casablanca': PHP's time zone data still puts Morocco
        // at UTC+1, while the farm's clocks (Windows' Morocco Standard Time) read UTC.
        foreach (\App\Services\RappelsService::RAPPELS as $type => $methode) {
            $schedule->command('notifications:rappels '.$type)
                ->dailyAt(\App\Services\NotificationService::TYPES[$type]['heure'])
                ->withoutOverlapping();
        }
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
