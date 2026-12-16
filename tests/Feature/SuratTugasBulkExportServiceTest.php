<?php

use App\Jobs\GenerateBulkSuratTugasZip;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Services\SuratTugasBulkExportService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
    Storage::fake('public');
});

function makeSuratTugasForBulk(User $user, Survey $survey, int $urut, string $status = 'approved'): SuratTugas
{
    return SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $user->id,
        'nomor_surat' => sprintf('B-%04d/33210/KP.650/2026', $urut),
        'nomor_urut' => $urut,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas Lapangan',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Pendataan Lapangan',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala BPS',
        'signer_nip' => '197512091999011001',
        'signer_title' => 'Kepala BPS Kabupaten Demak',
        'signer_city' => 'Demak',
        'status' => $status,
        'hash' => null,
    ]);
}

it('renders and merges pdfs in requested order, populates missing hashes, and marks task completed', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Bulk',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st1 = makeSuratTugasForBulk($owner, $survey, 1, 'approved');
    $st2 = makeSuratTugasForBulk($owner, $survey, 2, 'pending');

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 2,
        'record_ids' => [$st2->id, $st1->id],
    ]);

    $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('mergePdfFiles')
        ->once()
        ->withArgs(function (array $inputs, string $outputPath) {
            expect(count($inputs))->toBe(2);
            foreach ($inputs as $file) {
                expect(file_exists($file))->toBeTrue();
            }
            file_put_contents($outputPath, '%PDF-1.4 merged-ok');

            return true;
        });

    $result = $service->execute([$st2->id, $st1->id], BulkExportTask::TYPE_PDF, $owner->id, $task);

    expect($result->status)->toBe(BulkExportTask::STATUS_COMPLETED);
    expect($result->progress_percent)->toBe(100);
    expect($result->processed_records)->toBe(2);
    expect($result->file_path)->toStartWith('exports/');
    expect($result->file_size)->toBe(strlen('%PDF-1.4 merged-ok'));
    expect($st1->fresh()->hash)->not->toBeEmpty();
    expect($st2->fresh()->hash)->not->toBeEmpty();
});

it('marks task failed when merge produces no output or throws', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Gagal',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);
    $st = makeSuratTugasForBulk($owner, $survey, 10);

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [$st->id],
    ]);

    $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('mergePdfFiles')->once()->andThrow(new RuntimeException('Merge binary failed'));

    $result = $service->execute([$st->id], BulkExportTask::TYPE_PDF, $owner->id, $task);

    expect($result->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($result->error_message)->toContain('Merge binary failed');
});

it('updates linked BulkExportTask to failed inside job failed handler', function () {
    $owner = User::factory()->create();
    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 3,
        'record_ids' => [1, 2, 3],
    ]);

    $job = new GenerateBulkSuratTugasZip([1, 2, 3], 'pdf', $owner->id, $task->id);
    $job->failed(new RuntimeException('Job exceeded timeout'));

    expect($task->fresh()->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($task->fresh()->error_message)->toContain('Job exceeded timeout');
});

it('preserves exact requested record order and cleans up temp files even when merge fails', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Urutan',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st1 = makeSuratTugasForBulk($owner, $survey, 101);
    $st2 = makeSuratTugasForBulk($owner, $survey, 102);

    $capturedInputs = [];

    $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('mergePdfFiles')
        ->once()
        ->withArgs(function (array $inputs, string $outputPath) use (&$capturedInputs, $st1, $st2) {
            $capturedInputs = $inputs;
            expect($inputs[0])->toContain("_{$st2->id}_");
            expect($inputs[1])->toContain("_{$st1->id}_");

            return true; // Intentionally produce no output file
        });

    $result = $service->execute([$st2->id, $st1->id], BulkExportTask::TYPE_PDF, $owner->id);

    expect($result->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($result->error_message)->toContain('tidak terbentuk atau kosong');
    expect($capturedInputs)->toHaveCount(2);
    foreach ($capturedInputs as $tempFile) {
        expect(file_exists($tempFile))->toBeFalse();
    }
});

it('renders batch manifest via artisan command and increments task processed_records', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Batch',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st1 = makeSuratTugasForBulk($owner, $survey, 201);
    $st2 = makeSuratTugasForBulk($owner, $survey, 202);

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 2,
        'processed_records' => 0,
        'record_ids' => [$st2->id, $st1->id],
    ]);

    $out1 = storage_path('app/test_batch_' . uniqid() . '_1.pdf');
    $out2 = storage_path('app/test_batch_' . uniqid() . '_2.pdf');
    $manifestPath = storage_path('app/test_batch_manifest_' . uniqid() . '.json');

    file_put_contents($manifestPath, json_encode([
        (string) $st2->id => $out2,
        (string) $st1->id => $out1,
    ], JSON_THROW_ON_ERROR));

    try {
        $this->artisan('app:render-surat-tugas-pdf-batch', [
            'taskId' => (string) $task->id,
            'manifestPath' => $manifestPath,
        ])->assertSuccessful();

        expect(file_exists($out1))->toBeTrue();
        expect(file_exists($out2))->toBeTrue();
        expect(file_get_contents($out1))->toStartWith('%PDF-');
        expect(file_get_contents($out2))->toStartWith('%PDF-');
        expect($task->fresh()->processed_records)->toBe(2);
    } finally {
        @unlink($out1);
        @unlink($out2);
        @unlink($manifestPath);
    }
});

it('delegates GenerateBulkSuratTugasZip handle to SuratTugasBulkExportService', function () {
    $owner = User::factory()->create();
    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [99],
    ]);

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldReceive('execute')
        ->once()
        ->withArgs(function (array $ids, string $type, int $userId, ?BulkExportTask $passedTask) use ($owner, $task) {
            expect($ids)->toBe([99]);
            expect($type)->toBe(BulkExportTask::TYPE_PDF);
            expect($userId)->toBe($owner->id);
            expect($passedTask?->id)->toBe($task->id);

            return true;
        })
        ->andReturnUsing(function () use ($task) {
            $task->update(['status' => BulkExportTask::STATUS_COMPLETED, 'progress_percent' => 100]);

            return $task->fresh();
        });

    $job = new GenerateBulkSuratTugasZip([99], BulkExportTask::TYPE_PDF, $owner->id, $task->id);
    $job->handle($mockService);

    expect($task->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED);
});
