<?php

namespace App\Services;

use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\User;
use App\Settings\SystemSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

class SuratTugasBulkExportService
{
    public function __construct(
        protected ?SuratTugasPdfService $pdfService = null,
    ) {
    }

    /**
     * Execute a bulk PDF or Word export and track real-time progress on BulkExportTask.
     *
     * @param  array<int, int|string>  $recordIds
     */
    public function execute(array $recordIds, string $type, int $userId, ?BulkExportTask $task = null): BulkExportTask
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        $orderedIds = array_values(array_unique(array_filter(
            array_map('intval', $recordIds),
            fn (int $id): bool => $id > 0
        )));

        $task ??= BulkExportTask::create([
            'user_id' => $userId,
            'type' => $type,
            'status' => BulkExportTask::STATUS_QUEUED,
            'total_records' => count($orderedIds),
            'processed_records' => 0,
            'progress_percent' => 0,
            'record_ids' => $orderedIds,
        ]);

        $tempFiles = [];
        $manifestFiles = [];

        try {
            if (! in_array($type, [BulkExportTask::TYPE_PDF, BulkExportTask::TYPE_WORD], true)) {
                throw new RuntimeException("Tipe ekspor tidak valid: {$type}.");
            }

            if (empty($orderedIds)) {
                throw new RuntimeException('Tidak ada data Surat Tugas yang dipilih.');
            }

            $task->update([
                'status' => BulkExportTask::STATUS_PROCESSING,
                'total_records' => count($orderedIds),
                'processed_records' => 0,
                'progress_percent' => 5,
                'current_stage' => 'Menyiapkan dokumen...',
                'started_at' => $task->started_at ?? now(),
                'error_message' => null,
            ]);

            $records = $this->loadOrderedRecords($orderedIds);
            if ($records->isEmpty()) {
                throw new RuntimeException('Data Surat Tugas tidak ditemukan.');
            }

            $total = $records->count();
            if ($total !== (int) $task->total_records) {
                $task->update(['total_records' => $total]);
            }

            $this->preGenerateMissingHashes($records);
            $this->warmLogoCache();

            Storage::disk('public')->makeDirectory('exports');

            $isPdf = ($type === BulkExportTask::TYPE_PDF);
            $ext = $isPdf ? 'pdf' : 'zip';
            $fileName = 'Surat_Tugas_' . strtoupper($type) . '_Bulk_' . now()->format('YmdHis') . "_{$task->id}.{$ext}";
            $relativePath = "exports/{$fileName}";
            $outputPath = Storage::disk('public')->path($relativePath);

            if ($isPdf) {
                $this->exportPdf($records, $task, $outputPath, $tempFiles, $manifestFiles);
            } else {
                $this->exportWordZip($records, $task, $outputPath, $tempFiles);
            }

            if (! file_exists($outputPath) || filesize($outputPath) === 0) {
                throw new RuntimeException('File hasil ekspor tidak terbentuk atau kosong.');
            }

            $fileSize = (int) filesize($outputPath);

            $task->update([
                'status' => BulkExportTask::STATUS_COMPLETED,
                'processed_records' => $total,
                'progress_percent' => 100,
                'current_stage' => 'Selesai!',
                'file_path' => $relativePath,
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'completed_at' => now(),
                'error_message' => null,
            ]);

            $this->sendBackupNotification($task->fresh() ?? $task);

            return $task->fresh() ?? $task;
        } catch (Throwable $e) {
            Log::error("Bulk export task #{$task->id} failed: {$e->getMessage()}", ['exception' => $e]);

            $task->update([
                'status' => BulkExportTask::STATUS_FAILED,
                'current_stage' => 'Gagal memproses ekspor.',
                'error_message' => $e->getMessage(),
            ]);

            return $task->fresh() ?? $task;
        } finally {
            $this->cleanupFiles($tempFiles);
            $this->cleanupFiles($manifestFiles);
        }
    }

    protected function pdfService(): SuratTugasPdfService
    {
        if (! isset($this->pdfService)) {
            $this->pdfService = app(SuratTugasPdfService::class);
        }

        return $this->pdfService;
    }

    /**
     * Render a single SuratTugas PDF (unencrypted for subsequent merge) to a temp file.
     */
    public function renderSinglePdfToFile(SuratTugas $record, string $tempPath): bool
    {
        try {
            $viewData = $this->pdfService()->buildViewData($record, false);
            $pdf = Pdf::loadView('surat-tugas.pdf_table_layout', $viewData)->setPaper('a4', 'portrait');
            $output = $pdf->output();
            unset($pdf);

            if ($output === '' || $output === null) {
                return false;
            }

            $written = file_put_contents($tempPath, $output);

            return $written !== false && $written > 0;
        } catch (Throwable $e) {
            Log::warning("Skipped PDF for SuratTugas #{$record->id} ({$record->nomor_surat}): {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Merge PDF files in exact input order using qpdf (preferred) or Ghostscript fallback.
     *
     * @param  array<int, string>  $inputPaths
     */
    public function mergePdfFiles(array $inputPaths, string $outputPath, ?string $ownerPassword = null): void
    {
        $validInputs = array_values(array_filter(
            $inputPaths,
            fn (string $path): bool => file_exists($path) && filesize($path) > 0
        ));

        if (empty($validInputs)) {
            throw new RuntimeException('Tidak ada file PDF valid untuk digabungkan.');
        }

        $outputDir = dirname($outputPath);
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $merged = false;

        if ($this->hasBinary('qpdf')) {
            $args = $this->buildQpdfMergeArgs($validInputs, $outputPath, $ownerPassword);
            $process = $this->createProcess($args, 180);
            $process->run();
            clearstatcache(true, $outputPath);

            if ($process->isSuccessful() && file_exists($outputPath) && filesize($outputPath) > 0) {
                $merged = true;
            } else {
                $error = trim($process->getErrorOutput() ?: $process->getOutput());
                if ($this->hasBinary('gs')) {
                    Log::warning("qpdf merge gagal, fallback ke Ghostscript: {$error}");
                } else {
                    throw new RuntimeException("qpdf gagal menggabungkan PDF: {$error}");
                }
            }
        }

        if (! $merged) {
            if (! $this->hasBinary('gs')) {
                throw new RuntimeException('Binary penggabung PDF (qpdf atau gs) tidak ditemukan.');
            }

            $args = $this->buildGhostscriptMergeArgs($validInputs, $outputPath, $ownerPassword);
            $process = $this->createProcess($args, 180);
            $process->run();
            clearstatcache(true, $outputPath);

            if (! $process->isSuccessful()) {
                $error = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new RuntimeException("Ghostscript gagal menggabungkan PDF: {$error}");
            }
        }

        if (! file_exists($outputPath) || filesize($outputPath) === 0) {
            throw new RuntimeException('File PDF hasil penggabungan kosong atau tidak ditemukan.');
        }
    }

    /**
     * Build qpdf command arguments using AES-256 encryption and warning-exit-0 for qpdf 11+ compatibility.
     *
     * @param  array<int, string>  $inputPaths
     * @return array<int, string>
     */
    public function buildQpdfMergeArgs(array $inputPaths, string $outputPath, ?string $ownerPassword = null): array
    {
        $args = ['qpdf', '--warning-exit-0', '--empty', '--pages', ...$inputPaths, '--'];

        if (! empty($ownerPassword)) {
            $args = array_merge($args, ['--encrypt', '', $ownerPassword, '256', '--print=full', '--modify=none', '--']);
        }

        $args[] = $outputPath;

        return $args;
    }

    /**
     * Build Ghostscript command arguments for PDF merging and optional owner password encryption.
     *
     * @param  array<int, string>  $inputPaths
     * @return array<int, string>
     */
    public function buildGhostscriptMergeArgs(array $inputPaths, string $outputPath, ?string $ownerPassword = null): array
    {
        $ownerFlags = [];
        if (! empty($ownerPassword)) {
            $ownerFlags = [
                "-sOwnerPassword={$ownerPassword}",
                '-dEncryptionR=3',
                '-dPermissions=-3904',
            ];
        }

        return array_merge(
            [
                'gs',
                '-dBATCH',
                '-dNOPAUSE',
                '-q',
                '-sDEVICE=pdfwrite',
                '-dAutoRotatePages=/None',
                '-dDetectDuplicateImages=true',
                '-dCompressFonts=true',
            ],
            $ownerFlags,
            ["-sOutputFile={$outputPath}"],
            $inputPaths
        );
    }

    /**
     * @param  array<int, string>  $command
     */
    protected function createProcess(array $command, int $timeout = 180): Process
    {
        return new Process($command, null, null, null, $timeout);
    }

    /**
     * @param  array<int, int>  $orderedIds
     * @return Collection<int, SuratTugas>
     */
    protected function loadOrderedRecords(array $orderedIds): Collection
    {
        $orderMap = array_flip($orderedIds);

        return SuratTugas::whereIn('id', $orderedIds)
            ->with(['survey', 'user.profile', 'lampiranUsers.profile', 'lampiranUsers.roles'])
            ->get()
            ->sortBy(fn (SuratTugas $record): int => $orderMap[$record->id] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * Populate missing hashes upfront so DomPDF rendering does not issue per-record writes.
     *
     * @param  Collection<int, SuratTugas>  $records
     */
    protected function preGenerateMissingHashes(Collection $records): void
    {
        foreach ($records as $record) {
            if (empty($record->hash)) {
                $record->forceFill(['hash' => Str::random(32)])->saveQuietly();
            }
        }
    }

    protected function warmLogoCache(): void
    {
        Cache::remember('logo_bps_static_base64', 86400, function (): ?string {
            $logoPath = public_path('images/logo_bps.png');

            if (file_exists($logoPath)) {
                return 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath));
            }

            return null;
        });
    }

    /**
     * @param  Collection<int, SuratTugas>  $records
     * @param  array<int, string>  $tempFiles
     * @param  array<int, string>  $manifestFiles
     */
    protected function exportPdf(
        Collection $records,
        BulkExportTask $task,
        string $outputPath,
        array &$tempFiles,
        array &$manifestFiles
    ): void {
        $orderedIds = $records->pluck('id')->all();

        if ($this->shouldUseParallelWorkers($orderedIds)) {
            $orderedTempFiles = $this->renderPdfParallel($records, $orderedIds, $task, $tempFiles, $manifestFiles);
        } else {
            $orderedTempFiles = $this->renderPdfSequential($records, $task, $tempFiles);
        }

        if (empty($orderedTempFiles)) {
            throw new RuntimeException('Tidak ada file PDF yang berhasil dirender.');
        }

        $task->update([
            'status' => BulkExportTask::STATUS_MERGING,
            'processed_records' => $records->count(),
            'progress_percent' => 90,
            'current_stage' => 'Menggabungkan halaman PDF...',
        ]);

        $settings = app(SystemSettings::class);
        $this->mergePdfFiles($orderedTempFiles, $outputPath, $settings->pdf_master_password);
    }

    /**
     * @param  Collection<int, SuratTugas>  $records
     * @param  array<int, string>  $tempFiles
     * @return array<int, string>
     */
    protected function renderPdfSequential(Collection $records, BulkExportTask $task, array &$tempFiles): array
    {
        $total = $records->count();
        $processed = 0;
        $orderedTempFiles = [];

        foreach ($records as $record) {
            $tempPath = $this->makeTempPath('pdf', $task->id, $record->id);
            $tempFiles[] = $tempPath;

            if ($this->renderSinglePdfToFile($record, $tempPath)) {
                $orderedTempFiles[] = $tempPath;
            }

            $processed++;
            $percent = 5 + (int) floor(($processed / max(1, $total)) * 80);

            $task->update([
                'processed_records' => $processed,
                'progress_percent' => min(85, $percent),
                'current_stage' => "Merender PDF ({$processed}/{$total})...",
            ]);

            if ($processed % 20 === 0) {
                gc_collect_cycles();
            }
        }

        return $orderedTempFiles;
    }

    /**
     * @param  Collection<int, SuratTugas>  $records
     * @param  array<int, int>  $orderedIds
     * @param  array<int, string>  $tempFiles
     * @param  array<int, string>  $manifestFiles
     * @return array<int, string>
     */
    protected function renderPdfParallel(
        Collection $records,
        array $orderedIds,
        BulkExportTask $task,
        array &$tempFiles,
        array &$manifestFiles
    ): array {
        $total = count($orderedIds);
        $workerCount = min(3, max(2, intdiv($total, 3)));
        $batchSize = max(1, (int) ceil($total / $workerCount));

        $pathById = [];
        foreach ($orderedIds as $id) {
            $tempPath = $this->makeTempPath('pdf', $task->id, $id);
            $pathById[$id] = $tempPath;
            $tempFiles[] = $tempPath;
        }

        $processes = [];
        try {
            foreach (array_chunk($orderedIds, $batchSize) as $batchIndex => $batchIds) {
                $manifest = [];
                foreach ($batchIds as $id) {
                    $manifest[(string) $id] = $pathById[$id];
                }

                $manifestPath = storage_path("app/temp_bulk_manifest_{$task->id}_{$batchIndex}_" . uniqid() . '.json');
                $manifestFiles[] = $manifestPath;
                file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));

                $process = new Process([
                    PHP_BINARY,
                    base_path('artisan'),
                    'app:render-surat-tugas-pdf-batch',
                    (string) $task->id,
                    $manifestPath,
                ], base_path(), null, null, 600);
                $process->start();
                $processes[] = $process;
            }

            $lastProcessed = -1;
            while ($this->hasRunningProcesses($processes)) {
                usleep(150000);
                $freshTask = $task->fresh();
                if (! $freshTask) {
                    continue;
                }

                $processed = min($total, (int) $freshTask->processed_records);
                if ($processed !== $lastProcessed) {
                    $lastProcessed = $processed;
                    $percent = 5 + (int) floor(($processed / max(1, $total)) * 80);

                    $task->update([
                        'progress_percent' => min(85, $percent),
                        'current_stage' => "Merender PDF ({$processed}/{$total})...",
                    ]);
                }
            }
        } catch (Throwable $e) {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }

            throw $e;
        }

        foreach ($processes as $index => $process) {
            if (! $process->isSuccessful()) {
                Log::warning("Parallel PDF worker #{$index} exited with {$process->getExitCode()}: " . trim($process->getErrorOutput()));
            }
        }

        $recordsById = $records->keyBy('id');
        $orderedTempFiles = [];

        foreach ($orderedIds as $id) {
            $path = $pathById[$id];

            // Fallback gracefully in parent process if any child process failed to render this record.
            if (! file_exists($path) || filesize($path) === 0) {
                $record = $recordsById->get($id);
                if ($record && $this->renderSinglePdfToFile($record, $path)) {
                    $orderedTempFiles[] = $path;
                }
            } else {
                $orderedTempFiles[] = $path;
            }
        }

        return $orderedTempFiles;
    }

    /**
     * @param  Collection<int, SuratTugas>  $records
     * @param  array<int, string>  $tempFiles
     */
    protected function exportWordZip(
        Collection $records,
        BulkExportTask $task,
        string $outputPath,
        array &$tempFiles
    ): void {
        $settings = app(SystemSettings::class);
        $templatePath = $settings->surat_tugas_template_path;

        if (! $templatePath || ! Storage::disk('public')->exists($templatePath)) {
            throw new RuntimeException('Template Word belum diupload di Pengaturan Sistem.');
        }

        $zip = new ZipArchive();
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Sistem gagal membuat file ZIP.');
        }

        try {
            $fullTemplatePath = Storage::disk('public')->path($templatePath);
            $total = $records->count();
            $processed = 0;

            foreach ($records as $record) {
                $template = new TemplateProcessor($fullTemplatePath);

                $template->setValue('nomor_surat', $record->nomor_surat ?? '-');
                $template->setValue('nama_pegawai', $record->user?->profile?->full_name ?? $record->user?->name ?? '-');
                $template->setValue('nip_pegawai', '-');
                $template->setValue('jabatan_pegawai', $record->user?->profile?->jabatan ?? '-');
                $template->setValue('jabatan_tugas', $record->jabatan ?? '-');
                $template->setValue('keperluan', $record->keperluan ?? '-');
                $template->setValue('dasar_surat', $record->survey?->dasar_surat ?? '-');
                $template->setValue('tempat_tugas', $record->tempat_tugas ?? '-');
                $template->setValue('tanggal_surat', $record->tanggal?->translatedFormat('d F Y') ?? '-');

                $periodeTugas = SuratTugasPdfService::formatPeriodeTugas($record->waktu_mulai, $record->waktu_selesai);
                $template->setValue('periode_tugas', $periodeTugas);

                $template->setValue('nama_kepala', $record->signer_name);
                $template->setValue('nip_kepala', $record->signer_nip);
                $template->setValue('jabatan_kepala', $record->signer_title);
                $template->setValue('kota_penetapan', $record->signer_city);

                $safeFilename = str_replace(['/', '\\'], '_', $record->nomor_surat);
                $fileName = "Surat_Tugas_{$safeFilename}.docx";
                $tempPath = $this->makeTempPath('docx', $task->id, $record->id);

                $template->saveAs($tempPath);
                $tempFiles[] = $tempPath;
                $zip->addFile($tempPath, $fileName);

                unset($template);

                $processed++;
                $percent = 5 + (int) floor(($processed / max(1, $total)) * 90);

                $task->update([
                    'processed_records' => $processed,
                    'progress_percent' => min(95, $percent),
                    'current_stage' => "Membuat dokumen Word ({$processed}/{$total})...",
                ]);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<int, int>  $orderedIds
     */
    protected function shouldUseParallelWorkers(array $orderedIds): bool
    {
        return count($orderedIds) >= 6 && $this->canUseParallelWorkers();
    }

    protected function canUseParallelWorkers(): bool
    {
        return PHP_SAPI === 'cli'
            && ! app()->runningUnitTests()
            && function_exists('proc_open')
            && is_string(PHP_BINARY)
            && PHP_BINARY !== ''
            && file_exists(PHP_BINARY);
    }

    /**
     * @param  array<int, Process>  $processes
     */
    protected function hasRunningProcesses(array $processes): bool
    {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                return true;
            }
        }

        return false;
    }

    protected function hasBinary(string $binary): bool
    {
        return (new ExecutableFinder())->find($binary) !== null;
    }

    protected function makeTempPath(string $extension, int $taskId, int $recordId): string
    {
        return storage_path("app/temp_bulk_{$extension}_{$taskId}_{$recordId}_" . uniqid() . ".{$extension}");
    }

    /**
     * @param  array<int, string>  $paths
     */
    protected function cleanupFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    protected function sendBackupNotification(BulkExportTask $task): void
    {
        $user = User::find($task->user_id);
        if (! $user) {
            return;
        }

        try {
            $downloadUrl = $task->download_url ?? asset("storage/{$task->file_path}");

            Notification::make()
                ->title('File Surat Tugas Siap!')
                ->body("Proses pembuatan {$task->total_records} file " . strtoupper($task->type) . ' telah selesai.')
                ->success()
                ->actions([
                    Action::make('download')
                        ->label('Download File')
                        ->button()
                        ->url($downloadUrl)
                        ->openUrlInNewTab(),
                ])
                ->sendToDatabase($user);
        } catch (Throwable $e) {
            Log::warning("Gagal mengirim notifikasi bulk export task #{$task->id}: {$e->getMessage()}");
        }
    }
}
