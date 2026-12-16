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
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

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
            expect($passedTask?->status)->toBe(BulkExportTask::STATUS_PROCESSING);
            expect($passedTask?->started_at)->not->toBeNull();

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

it('skips GenerateBulkSuratTugasZip handle when task is completed, merging, or actively processing', function () {
    $owner = User::factory()->create();

    $completedTask = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'current_stage' => 'Selesai!',
        'file_path' => 'exports/done.pdf',
        'file_name' => 'done.pdf',
        'record_ids' => [11, 12],
        'completed_at' => now(),
    ]);

    $processingTask = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 2,
        'processed_records' => 1,
        'progress_percent' => 50,
        'current_stage' => 'Merender PDF (1/2)...',
        'record_ids' => [13, 14],
        'started_at' => now()->subSeconds(90),
    ]);
    BulkExportTask::whereKey($processingTask->id)->update(['updated_at' => now()->subSeconds(90)]);

    $mergingTask = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_MERGING,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 90,
        'current_stage' => 'Menggabungkan halaman PDF...',
        'record_ids' => [16, 17],
        'started_at' => now()->subSeconds(40),
    ]);

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldNotReceive('execute');

    (new GenerateBulkSuratTugasZip([11, 12], BulkExportTask::TYPE_PDF, $owner->id, $completedTask->id))
        ->handle($mockService);

    (new GenerateBulkSuratTugasZip([13, 14], BulkExportTask::TYPE_PDF, $owner->id, $processingTask->id))
        ->handle($mockService);

    (new GenerateBulkSuratTugasZip([16, 17], BulkExportTask::TYPE_PDF, $owner->id, $mergingTask->id))
        ->handle($mockService);

    expect($completedTask->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED)
        ->and($completedTask->fresh()->progress_percent)->toBe(100)
        ->and($completedTask->fresh()->file_path)->toBe('exports/done.pdf');

    expect($processingTask->fresh()->status)->toBe(BulkExportTask::STATUS_PROCESSING)
        ->and($processingTask->fresh()->progress_percent)->toBe(50)
        ->and($processingTask->fresh()->current_stage)->toBe('Merender PDF (1/2)...');

    expect($mergingTask->fresh()->status)->toBe(BulkExportTask::STATUS_MERGING)
        ->and($mergingTask->fresh()->progress_percent)->toBe(90)
        ->and($mergingTask->fresh()->current_stage)->toBe('Menggabungkan halaman PDF...');
});

it('allows GenerateBulkSuratTugasZip handle to recover stale processing task older than 180 seconds', function () {
    $owner = User::factory()->create();

    $staleTask = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 1,
        'processed_records' => 0,
        'progress_percent' => 5,
        'record_ids' => [15],
        'started_at' => now()->subSeconds(200),
    ]);
    BulkExportTask::whereKey($staleTask->id)->update(['updated_at' => now()->subSeconds(200)]);

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldReceive('execute')
        ->once()
        ->withArgs(function (array $ids, string $type, int $uid, ?BulkExportTask $passedTask) use ($staleTask) {
            expect($passedTask?->id)->toBe($staleTask->id);
            expect($passedTask?->status)->toBe(BulkExportTask::STATUS_PROCESSING);
            expect($passedTask?->started_at?->gt(now()->subSeconds(10)))->toBeTrue();

            return true;
        })
        ->andReturnUsing(function () use ($staleTask) {
            $staleTask->update(['status' => BulkExportTask::STATUS_COMPLETED, 'progress_percent' => 100]);

            return $staleTask->fresh();
        });

    (new GenerateBulkSuratTugasZip([15], BulkExportTask::TYPE_PDF, $owner->id, $staleTask->id))
        ->handle($mockService);

    expect($staleTask->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED);
});

it('marks word bulk export task failed when template is missing', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Word Missing',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);
    $st = makeSuratTugasForBulk($owner, $survey, 301);

    $result = app(SuratTugasBulkExportService::class)->execute([$st->id], BulkExportTask::TYPE_WORD, $owner->id);

    expect($result->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($result->error_message)->toContain('Template Word belum diupload');
});

it('exports word documents into a zip archive and marks task completed', function () {
    $owner = User::factory()->create(['name' => 'Petugas Word']);
    $owner->profile->update([
        'full_name' => 'Petugas Word, S.Stat',
        'jabatan' => 'Statistisi',
    ]);

    $survey = Survey::create([
        'name' => 'Survei Word OK',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st1 = makeSuratTugasForBulk($owner, $survey, 302);
    $st2 = makeSuratTugasForBulk($owner, $survey, 303);

    $phpWord = new PhpWord();
    $section = $phpWord->addSection();
    $section->addText('Nomor: ${nomor_surat} - Nama: ${nama_pegawai} - Periode: ${periode_tugas}');

    Storage::disk('public')->makeDirectory('templates');
    $templateRelative = 'templates/surat_tugas_test.docx';
    $templateFull = Storage::disk('public')->path($templateRelative);
    IOFactory::createWriter($phpWord, 'Word2007')->save($templateFull);

    SystemSettings::fake(array_merge(SystemSettings::defaults(), [
        'surat_tugas_template_path' => $templateRelative,
    ]));

    $result = app(SuratTugasBulkExportService::class)->execute(
        [$st1->id, $st2->id],
        BulkExportTask::TYPE_WORD,
        $owner->id
    );

    expect($result->status)->toBe(BulkExportTask::STATUS_COMPLETED);
    expect($result->progress_percent)->toBe(100);
    expect($result->processed_records)->toBe(2);
    expect($result->file_path)->toEndWith('.zip');
    expect(Storage::disk('public')->exists($result->file_path))->toBeTrue();

    $zip = new ZipArchive();
    expect($zip->open(Storage::disk('public')->path($result->file_path)))->toBeTrue();
    expect($zip->numFiles)->toBe(2);
    $docXml = $zip->getFromName('Surat_Tugas_B-0302_33210_KP.650_2026.docx');
    $zip->close();

    expect($docXml)->not->toBeFalse();
});

it('rejects invalid export types and marks task failed', function () {
    $owner = User::factory()->create();

    $result = app(SuratTugasBulkExportService::class)->execute([1], 'csv', $owner->id);

    expect($result->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($result->error_message)->toContain('Tipe ekspor tidak valid');
});

it('throws when mergePdfFiles receives empty or missing input files', function () {
    $service = app(SuratTugasBulkExportService::class);
    $outputPath = storage_path('app/test_empty_merge_' . uniqid() . '.pdf');

    expect(fn () => $service->mergePdfFiles([], $outputPath))
        ->toThrow(RuntimeException::class, 'Tidak ada file PDF valid untuk digabungkan.');

    expect(fn () => $service->mergePdfFiles([storage_path('app/nonexistent_' . uniqid() . '.pdf')], $outputPath))
        ->toThrow(RuntimeException::class, 'Tidak ada file PDF valid untuk digabungkan.');
});

it('throws when mergePdfFiles finds neither qpdf nor gs binary', function () {
    $input = storage_path('app/test_input_' . uniqid() . '.pdf');
    $output = storage_path('app/test_output_' . uniqid() . '.pdf');
    file_put_contents($input, '%PDF-1.4 dummy');

    try {
        $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
        $service->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('hasBinary')->with('qpdf')->andReturn(false);
        $service->shouldReceive('hasBinary')->with('gs')->andReturn(false);

        expect(fn () => $service->mergePdfFiles([$input], $output))
            ->toThrow(RuntimeException::class, 'Binary penggabung PDF (qpdf atau gs) tidak ditemukan.');
    } finally {
        @unlink($input);
        @unlink($output);
    }
});

it('builds qpdf merge args with warning-exit-0 and 256-bit AES encryption when password is set', function () {
    $service = app(SuratTugasBulkExportService::class);

    $encryptedArgs = $service->buildQpdfMergeArgs(['/tmp/a.pdf', '/tmp/b.pdf'], '/tmp/out.pdf', 'secret123');
    expect($encryptedArgs)->toBe([
        'qpdf',
        '--warning-exit-0',
        '--empty',
        '--pages',
        '/tmp/a.pdf',
        '/tmp/b.pdf',
        '--',
        '--encrypt',
        '',
        'secret123',
        '256',
        '--print=full',
        '--modify=none',
        '--',
        '/tmp/out.pdf',
    ]);

    $plainArgs = $service->buildQpdfMergeArgs(['/tmp/a.pdf'], '/tmp/out.pdf', null);
    expect($plainArgs)->toBe([
        'qpdf',
        '--warning-exit-0',
        '--empty',
        '--pages',
        '/tmp/a.pdf',
        '--',
        '/tmp/out.pdf',
    ]);
});

it('falls back to Ghostscript when qpdf fails during mergePdfFiles', function () {
    $input = storage_path('app/test_qpdf_fb_in_' . uniqid() . '.pdf');
    $output = storage_path('app/test_qpdf_fb_out_' . uniqid() . '.pdf');
    file_put_contents($input, '%PDF-1.4 dummy');

    try {
        $failedQpdf = Mockery::mock(Process::class);
        $failedQpdf->shouldReceive('run')->once();
        $failedQpdf->shouldReceive('isSuccessful')->once()->andReturn(false);
        $failedQpdf->shouldReceive('getErrorOutput')->once()->andReturn('qpdf error');

        $okGs = Mockery::mock(Process::class);
        $okGs->shouldReceive('run')->once()->andReturnUsing(function () use ($output) {
            file_put_contents($output, '%PDF-1.4 gs-fallback');

            return 0;
        });
        $okGs->shouldReceive('isSuccessful')->once()->andReturn(true);

        $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
        $service->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('hasBinary')->with('qpdf')->andReturn(true);
        $service->shouldReceive('hasBinary')->with('gs')->andReturn(true);
        $service->shouldReceive('createProcess')
            ->once()
            ->withArgs(fn (array $cmd) => $cmd[0] === 'qpdf')
            ->andReturn($failedQpdf);
        $service->shouldReceive('createProcess')
            ->once()
            ->withArgs(fn (array $cmd) => $cmd[0] === 'gs')
            ->andReturn($okGs);

        $service->mergePdfFiles([$input], $output, 'masterpass');

        expect(file_exists($output))->toBeTrue();
        expect(file_get_contents($output))->toBe('%PDF-1.4 gs-fallback');
    } finally {
        @unlink($input);
        @unlink($output);
    }
});

it('handles legacy serialized GenerateBulkSuratTugasZip payloads missing exportTaskId property', function () {
    $serialized = serialize(new GenerateBulkSuratTugasZip([10, 20], 'pdf', 1));
    $legacyPayload = str_replace(
        ['O:34:"App\\Jobs\\GenerateBulkSuratTugasZip":4:{', 's:15:"' . "\0*\0" . 'exportTaskId";N;'],
        ['O:34:"App\\Jobs\\GenerateBulkSuratTugasZip":3:{', ''],
        $serialized
    );
    expect($legacyPayload)->not->toContain('exportTaskId');

    /** @var GenerateBulkSuratTugasZip $job */
    $job = unserialize($legacyPayload);

    $service = Mockery::mock(SuratTugasBulkExportService::class);
    $service->shouldReceive('execute')
        ->once()
        ->with([10, 20], 'pdf', 1, null)
        ->andReturn(new BulkExportTask(['status' => BulkExportTask::STATUS_COMPLETED]));

    $job->handle($service);
    $job->failed(new RuntimeException('Legacy failure test'));
});
