<?php

use App\Models\BulkExportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    Storage::fake('public');
});

it('allows owner to download completed bulk export file with attachment header', function () {
    $user = User::factory()->create();
    Storage::disk('public')->put('exports/test-gabung.pdf', '%PDF-1.4 fake');

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/test-gabung.pdf',
        'file_name' => 'Surat_Tugas_PDF_Bulk_Test.pdf',
        'file_size' => 13,
        'record_ids' => [1, 2],
        'completed_at' => now(),
    ]);

    $response = $this->actingAs($user)->get(route('bulk-exports.download', $task->uuid));

    $response->assertOk();
    $response->assertHeader('content-disposition', 'attachment; filename=Surat_Tugas_PDF_Bulk_Test.pdf');
});

it('forbids other non-admin users from downloading another users export task', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Storage::disk('public')->put('exports/secret.pdf', '%PDF-1.4 secret');

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 1,
        'processed_records' => 1,
        'progress_percent' => 100,
        'file_path' => 'exports/secret.pdf',
        'file_name' => 'secret.pdf',
        'record_ids' => [1],
    ]);

    $this->actingAs($other)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertForbidden();
});

it('returns 404 when bulk export task is not yet completed', function () {
    $user = User::factory()->create();

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 4,
        'processed_records' => 1,
        'progress_percent' => 25,
        'record_ids' => [1, 2, 3, 4],
    ]);

    $this->actingAs($user)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertNotFound();
});

it('detects stalled queued tasks after threshold seconds', function () {
    $user = User::factory()->create();

    $fresh = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 5,
        'record_ids' => [1, 2, 3, 4, 5],
    ]);

    $stalled = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 5,
        'record_ids' => [1, 2, 3, 4, 5],
    ]);
    $stalled->forceFill(['created_at' => now()->subSeconds(15)])->saveQuietly();

    expect($fresh->isStalled(10))->toBeFalse();
    expect($stalled->isStalled(10))->toBeTrue();
});

it('allows super_admin to download another users completed bulk export file', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    Storage::disk('public')->put('exports/admin-access.pdf', '%PDF-1.4 admin');

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 1,
        'processed_records' => 1,
        'progress_percent' => 100,
        'file_path' => 'exports/admin-access.pdf',
        'file_name' => 'admin-access.pdf',
        'record_ids' => [1],
    ]);

    expect($task->uuid)->not->toBeEmpty();

    $this->actingAs($admin)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=admin-access.pdf');
});

it('redirects unauthenticated requests and returns 404 when completed file is missing on disk', function () {
    $user = User::factory()->create();

    $task = BulkExportTask::create([
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_WORD,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 1,
        'processed_records' => 1,
        'progress_percent' => 100,
        'file_path' => 'exports/missing.zip',
        'file_name' => 'missing.zip',
        'record_ids' => [1],
    ]);

    $this->get(route('bulk-exports.download', $task->uuid))
        ->assertRedirect();

    $this->actingAs($user)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertNotFound();
});

it('computes active state, download url, and formatted file size accessors', function () {
    $user = User::factory()->create();

    $queued = BulkExportTask::create([
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 3,
        'record_ids' => [1, 2, 3],
    ]);

    $merging = new BulkExportTask(['status' => BulkExportTask::STATUS_MERGING]);
    $failed = new BulkExportTask(['status' => BulkExportTask::STATUS_FAILED]);

    $completed = BulkExportTask::create([
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 3,
        'processed_records' => 3,
        'progress_percent' => 100,
        'file_path' => 'exports/done.pdf',
        'file_size' => 1572864,
        'record_ids' => [1, 2, 3],
    ]);

    expect($queued->isActive())->toBeTrue()
        ->and($merging->isActive())->toBeTrue()
        ->and($failed->isActive())->toBeFalse()
        ->and($completed->isActive())->toBeFalse()
        ->and($queued->download_url)->toBeNull()
        ->and($completed->download_url)->toBe(route('bulk-exports.download', $completed->uuid))
        ->and($queued->formatted_file_size)->toBeNull()
        ->and($completed->formatted_file_size)->toBe('1.5 MB');
});
