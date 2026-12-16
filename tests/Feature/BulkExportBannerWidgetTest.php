<?php

use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Filament\Resources\SuratTugasResource\Widgets\BulkExportReadyBannerWidget;
use App\Filament\Resources\SuratTugasResource\Widgets\SkippedNumbersInfoWidget;
use App\Models\BulkExportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
});

it('renders prominent download banner for completed non-dismissed export and hides on dismiss', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 8,
        'processed_records' => 8,
        'progress_percent' => 100,
        'file_path' => 'exports/gabung-8.pdf',
        'file_name' => 'Surat_Tugas_PDF_Bulk_20261216.pdf',
        'file_size' => 102400,
        'record_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('File PDF Gabungan Siap Didownload')
        ->assertSee('8 Surat Tugas')
        ->assertSee(route('bulk-exports.download', $task->uuid))
        ->call('dismiss', $task->id)
        ->assertDontSee('File PDF Gabungan Siap Didownload');

    expect($task->fresh()->is_dismissed)->toBeTrue();
});

it('does not show another users completed export banner and cannot dismiss another users task', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 5,
        'processed_records' => 5,
        'progress_percent' => 100,
        'file_path' => 'exports/owner.pdf',
        'file_name' => 'owner.pdf',
        'record_ids' => [1, 2, 3, 4, 5],
        'completed_at' => now(),
    ]);

    $this->actingAs($other);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertDontSee('File PDF Gabungan Siap Didownload')
        ->call('dismiss', $task->id);

    expect($task->fresh()->is_dismissed)->toBeFalse();
});

it('renders failed banner for failed export and allows dismissal', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_WORD,
        'status' => BulkExportTask::STATUS_FAILED,
        'total_records' => 4,
        'processed_records' => 1,
        'progress_percent' => 25,
        'error_message' => 'LibreOffice gagal mengonversi dokumen.',
        'record_ids' => [1, 2, 3, 4],
    ]);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('Ekspor Dokumen Gagal')
        ->assertSee('LibreOffice gagal mengonversi dokumen.')
        ->call('dismiss', $task->id)
        ->assertDontSee('Ekspor Dokumen Gagal');

    expect($task->fresh()->is_dismissed)->toBeTrue();
});

it('renders word zip label for completed word export and refreshes on livewire events', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertDontSee('File ZIP Word Siap Didownload');

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_WORD,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 3,
        'processed_records' => 3,
        'progress_percent' => 100,
        'file_path' => 'exports/word-3.zip',
        'file_name' => 'Surat_Tugas_Word_Bulk_20261216.zip',
        'file_size' => 51200,
        'record_ids' => [1, 2, 3],
        'completed_at' => now(),
    ]);

    $component->dispatch('bulk-export-updated', taskId: $task->id)
        ->assertSee('File ZIP Word Siap Didownload')
        ->assertSee('3 Surat Tugas')
        ->assertSee(route('bulk-exports.download', $task->uuid));
});

it('registers BulkExportReadyBannerWidget before SkippedNumbersInfoWidget in ListSuratTugas header widgets', function () {
    $page = new ListSuratTugas();
    $method = new ReflectionMethod($page, 'getHeaderWidgets');
    $method->setAccessible(true);

    $widgets = $method->invoke($page);

    expect($widgets)->toBe([
        BulkExportReadyBannerWidget::class,
        SkippedNumbersInfoWidget::class,
    ]);
});

it('hides banner when no task exists, task is still active, or task is older than 24 hours', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    // No task yet -> root widget is hidden
    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('fi-wi-widget fi-grid-col lg:fi-grid-col-span hidden', false)
        ->assertDontSee('File PDF Gabungan Siap Didownload');

    // Active task -> not shown in ready banner
    BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 5,
        'processed_records' => 2,
        'progress_percent' => 40,
        'record_ids' => [1, 2, 3, 4, 5],
    ]);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('fi-wi-widget fi-grid-col lg:fi-grid-col-span hidden', false)
        ->assertDontSee('File PDF Gabungan Siap Didownload');

    // Completed task older than 24 hours -> not shown
    $oldTask = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 5,
        'processed_records' => 5,
        'progress_percent' => 100,
        'file_path' => 'exports/old.pdf',
        'file_name' => 'old.pdf',
        'record_ids' => [1, 2, 3, 4, 5],
        'completed_at' => now()->subHours(25),
    ]);
    $oldTask->timestamps = false;
    $oldTask->forceFill(['created_at' => now()->subHours(25)])->save();

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('fi-wi-widget fi-grid-col lg:fi-grid-col-span hidden', false)
        ->assertDontSee('File PDF Gabungan Siap Didownload');
});
