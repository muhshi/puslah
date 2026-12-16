<?php

use App\Livewire\BulkExportProgressTray;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Services\SuratTugasBulkExportService;
use App\Settings\SystemSettings;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
});

it('loads active export task, expands modal on start event, and toggles minimize state', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 8,
        'processed_records' => 3,
        'progress_percent' => 38,
        'current_stage' => 'Merender PDF (3/8)...',
        'record_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->dispatch('bulk-export-started', taskId: $task->id)
        ->assertSet('activeTaskId', $task->id)
        ->assertSet('minimized', false)
        ->assertSee('3 / 8')
        ->call('toggleMinimize')
        ->assertSet('minimized', true)
        ->call('setMinimized', false)
        ->assertSet('minimized', false)
        ->call('toggleMinimize')
        ->assertSet('minimized', true)
        ->call('toggleMinimize')
        ->assertSet('minimized', false);
});

it('dispatches bulk-export-ready browser event once when task completes and records auto_downloaded_at', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 4,
        'processed_records' => 4,
        'progress_percent' => 100,
        'file_path' => 'exports/done.pdf',
        'file_name' => 'done.pdf',
        'file_size' => 2048,
        'record_ids' => [1, 2, 3, 4],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->assertDispatched('bulk-export-ready', uuid: $task->uuid)
        ->call('markAutoDownloaded', $task->uuid);

    expect($task->fresh()->auto_downloaded_at)->not->toBeNull();

    // Subsequent mount should not re-dispatch bulk-export-ready once auto_downloaded_at is recorded
    Livewire::test(BulkExportProgressTray::class)
        ->assertNotDispatched('bulk-export-ready');
});

it('dispatches bulk-export-ready and bulk-export-updated during refreshProgress when active task finishes', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_WORD,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 2,
        'processed_records' => 1,
        'progress_percent' => 50,
        'current_stage' => 'Menyiapkan dokumen...',
        'record_ids' => [1, 2],
    ]);

    $component = Livewire::test(BulkExportProgressTray::class)
        ->assertSet('activeTaskId', $task->id)
        ->assertSeeHtml('wire:poll.1000ms="refreshProgress"')
        ->assertNotDispatched('bulk-export-ready');

    $task->update([
        'status' => BulkExportTask::STATUS_COMPLETED,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/word-bundle.zip',
        'file_name' => 'word-bundle.zip',
        'file_size' => 4096,
        'completed_at' => now(),
    ]);

    $component->call('refreshProgress')
        ->assertDispatched('bulk-export-ready', uuid: $task->uuid)
        ->assertDispatched('bulk-export-updated', taskId: $task->id)
        ->assertDontSeeHtml('wire:poll.1000ms="refreshProgress"');

    // Calling refreshProgress again before markAutoDownloaded must not re-dispatch bulk-export-ready
    $component->call('refreshProgress')
        ->assertNotDispatched('bulk-export-ready');
});

it('allows synchronous fallback execution when queued task is stalled', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $survey = Survey::create([
        'name' => 'Survei Fallback',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);
    $st = SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $user->id,
        'nomor_surat' => 'B-0001/33210/KP.650/2026',
        'nomor_urut' => 1,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Survei',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala',
        'signer_nip' => '1975',
        'signer_title' => 'Kepala BPS',
        'signer_city' => 'Demak',
        'status' => 'approved',
    ]);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [$st->id],
    ]);
    $task->forceFill(['created_at' => now()->subSeconds(15)])->saveQuietly();

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldReceive('execute')
        ->once()
        ->andReturnUsing(function ($ids, $type, $uid, $t) {
            expect($t->status)->toBe(BulkExportTask::STATUS_PROCESSING);
            expect($t->started_at)->not->toBeNull();
            expect($t->current_stage)->toBe('Memproses langsung...');

            $t->update([
                'status' => BulkExportTask::STATUS_COMPLETED,
                'processed_records' => 1,
                'progress_percent' => 100,
                'file_path' => 'exports/fallback.pdf',
                'file_name' => 'fallback.pdf',
                'completed_at' => now(),
            ]);

            return $t->fresh();
        });
    app()->instance(SuratTugasBulkExportService::class, $mockService);

    Livewire::test(BulkExportProgressTray::class)
        ->assertSee('Proses Langsung Sekarang')
        ->call('runFallbackNow')
        ->assertDispatched('bulk-export-ready')
        ->assertDispatched('bulk-export-updated', taskId: $task->id);

    expect($task->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED);
});

it('refuses runFallbackNow when task has more than 30 records or is no longer queued', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $largeTask = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 31,
        'record_ids' => range(1, 31),
    ]);
    $largeTask->forceFill(['created_at' => now()->subSeconds(20)])->saveQuietly();

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldNotReceive('execute');
    app()->instance(SuratTugasBulkExportService::class, $mockService);

    Livewire::test(BulkExportProgressTray::class)
        ->assertDontSee('Proses Langsung Sekarang')
        ->call('runFallbackNow')
        ->assertNotDispatched('bulk-export-ready');

    expect($largeTask->fresh()->status)->toBe(BulkExportTask::STATUS_QUEUED);

    // Dismiss large task and verify <= 30-record tasks in PROCESSING or COMPLETED are also refused
    $largeTask->update(['is_dismissed' => true]);

    $processingTask = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 2,
        'processed_records' => 1,
        'progress_percent' => 50,
        'current_stage' => 'Merender PDF (1/2)...',
        'record_ids' => [1, 2],
        'started_at' => now()->subSeconds(5),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->assertDontSee('Proses Langsung Sekarang')
        ->call('runFallbackNow')
        ->assertNotDispatched('bulk-export-ready');

    expect($processingTask->fresh()->status)->toBe(BulkExportTask::STATUS_PROCESSING)
        ->and($processingTask->fresh()->progress_percent)->toBe(50);

    $processingTask->update(['is_dismissed' => true]);

    $completedTask = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/already-done.pdf',
        'file_name' => 'already-done.pdf',
        'record_ids' => [1, 2],
        'completed_at' => now(),
        'auto_downloaded_at' => now(),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->assertDontSee('Proses Langsung Sekarang')
        ->call('runFallbackNow')
        ->assertNotDispatched('bulk-export-ready');

    expect($completedTask->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED)
        ->and($completedTask->fresh()->file_path)->toBe('exports/already-done.pdf');
});

it('dismisses task cleanly so tray hides', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/a.pdf',
        'file_name' => 'a.pdf',
        'record_ids' => [1, 2],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->call('dismissTask', $task->id)
        ->assertSet('activeTaskId', null)
        ->assertDispatched('bulk-export-updated', taskId: $task->id);

    expect($task->fresh()->is_dismissed)->toBeTrue();
});

it('enforces ownership across all actions for tasks belonging to another user', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    $foreignTask = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [1],
    ]);

    $this->actingAs($otherUser);

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldNotReceive('execute');
    app()->instance(SuratTugasBulkExportService::class, $mockService);

    Livewire::test(BulkExportProgressTray::class)
        ->assertSet('activeTaskId', null)
        ->dispatch('bulk-export-started', taskId: $foreignTask->id)
        ->assertSet('activeTaskId', null)
        ->call('markAutoDownloaded', $foreignTask->uuid)
        ->call('dismissTask', $foreignTask->id)
        ->call('runFallbackNow');

    expect($foreignTask->fresh()->auto_downloaded_at)->toBeNull();
    expect($foreignTask->fresh()->is_dismissed)->toBeFalse();
    expect($foreignTask->fresh()->status)->toBe(BulkExportTask::STATUS_QUEUED);
});

it('registers global render hook on panels::body.end for authenticated users alongside fallback scripts', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();

    // Unauthenticated visitors should not render the Livewire tray
    $guestHtml = FilamentView::renderHook('panels::body.end')->toHtml();
    expect($guestHtml)->not->toContain('bulk_export_tray_minimized');

    $user = User::factory()->create();
    $this->actingAs($user);

    $authHtml = FilamentView::renderHook('panels::body.end')->toHtml();

    expect($authHtml)
        ->toContain('bulk_export_tray_minimized')
        ->toContain('mapWithSearchPicker');
});
