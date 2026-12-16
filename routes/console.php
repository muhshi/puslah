<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('app:clean-old-exports', function () {
    $disk = Storage::disk('public');

    if (! $disk->exists('exports')) {
        $this->info('Exports directory does not exist; nothing to clean.');

        return 0;
    }

    $cutoff = now()->subDays(7)->timestamp;
    $deleted = 0;

    foreach ($disk->files('exports') as $file) {
        if (str_starts_with(basename($file), '.')) {
            continue;
        }

        if ($disk->lastModified($file) < $cutoff) {
            if ($disk->delete($file)) {
                $deleted++;
            }
        }
    }

    $this->info("Cleaned {$deleted} old export file(s).");

    return 0;
})->purpose('Remove bulk export files older than 7 days from public storage without modifying database records');

\Illuminate\Support\Facades\Schedule::command('backup:clean')->weekly()->at('01:00');
\Illuminate\Support\Facades\Schedule::command('backup:run')->weekly()->at('01:30');
\Illuminate\Support\Facades\Schedule::command('surveys:deactivate-expired')->daily();
\Illuminate\Support\Facades\Schedule::command('activitylog:clean')->daily();
\Illuminate\Support\Facades\Schedule::command('app:generate-certificates')->daily();
\Illuminate\Support\Facades\Schedule::command('app:clean-old-exports')->daily();
\Illuminate\Support\Facades\Schedule::command('recap:update')->dailyAt('23:00');
\Illuminate\Support\Facades\Schedule::command('sipetra:sync-profiles')->everyThirtyMinutes();

// Pengingat Laporan Kinerja Harian Telegram (Multi-Tier, Hari Kerja)
\Illuminate\Support\Facades\Schedule::command('daily-activity:send-reminders --tier=15:00')->weekdays()->at('15:00')->timezone('Asia/Jakarta');
\Illuminate\Support\Facades\Schedule::command('daily-activity:send-reminders --tier=16:00')->weekdays()->at('16:00')->timezone('Asia/Jakarta');
\Illuminate\Support\Facades\Schedule::command('daily-activity:send-reminders --tier=18:30')->weekdays()->at('18:30')->timezone('Asia/Jakarta');

