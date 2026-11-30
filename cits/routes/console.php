<?php


use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('cits:cleanup-temp')->daily();
Schedule::command('cits:purge-auth-logs')->dailyAt('19:25'); // 03:25 Asia/Taipei; cron runs every 5 minutes
Schedule::command('cits:needinfo-remind')->dailyAt('01:30'); // 09:30 Asia/Taipei (app runs in UTC)

Schedule::command('cits:send-outbox')->everyMinute()->withoutOverlapping();
Artisan::command('cits:backup-tick', function (\App\Services\Backup\BackupScheduler $scheduler) {
    $scheduler->tick();
})->purpose('Dispatch due backup slots, retries and failure notices');
Schedule::command('cits:backup-tick')->everyMinute();
Artisan::command('cits:backup-maintenance', function (\App\Services\Backup\BackupRetention $retention, \App\Services\Backup\BackupCapacity $capacity) {
    $retention->calendar();
    $capacity->poll();
})->purpose('Protect month-end backups and evaluate destination capacity');
Schedule::command('cits:backup-maintenance')->everyFiveMinutes()->withoutOverlapping()->runInBackground();
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
