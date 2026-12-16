<?php

use App\Models\BulkExportTask;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    Storage::fake('public');
});

it('removes export files older than 7 days while keeping recent files, subdirectories, dotfiles, and database records', function () {
    $disk = Storage::disk('public');

    $user = User::factory()->create();
    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 1,
        'processed_records' => 1,
        'progress_percent' => 100,
        'file_path' => 'exports/old-export.pdf',
        'file_name' => 'old-export.pdf',
        'record_ids' => [1],
        'completed_at' => now()->subDays(10),
    ]);

    $disk->put('exports/old-export.pdf', '%PDF-old');
    $disk->put('exports/recent-export.pdf', '%PDF-recent');
    $disk->put('exports/.gitignore', "*\n");
    $disk->put('exports/daily-activities/old-report.pdf', '%PDF-daily');

    touch($disk->path('exports/old-export.pdf'), now()->subDays(8)->timestamp);
    touch($disk->path('exports/recent-export.pdf'), now()->subDays(6)->timestamp);
    touch($disk->path('exports/.gitignore'), now()->subDays(30)->timestamp);
    touch($disk->path('exports/daily-activities/old-report.pdf'), now()->subDays(15)->timestamp);

    $this->artisan('app:clean-old-exports')
        ->assertExitCode(0);

    $disk->assertMissing('exports/old-export.pdf');
    $disk->assertExists('exports/recent-export.pdf');
    $disk->assertExists('exports/.gitignore');
    $disk->assertExists('exports/daily-activities/old-report.pdf');

    expect(BulkExportTask::find($task->id))->not->toBeNull();
});

it('exits cleanly when the exports directory does not exist', function () {
    $this->artisan('app:clean-old-exports')
        ->assertExitCode(0);
});

it('schedules app:clean-old-exports daily in console schedule', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'app:clean-old-exports'));

    expect($events)->toHaveCount(1);
    expect($events->first()->expression)->toBe('0 0 * * *');
});
