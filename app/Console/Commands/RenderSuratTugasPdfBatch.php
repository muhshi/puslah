<?php

namespace App\Console\Commands;

use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Services\SuratTugasBulkExportService;
use Illuminate\Console\Command;

class RenderSuratTugasPdfBatch extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:render-surat-tugas-pdf-batch {taskId} {manifestPath}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Render a batch of Surat Tugas PDFs to temporary files for bulk export';

    /**
     * Execute the console command.
     */
    public function handle(SuratTugasBulkExportService $bulkExportService): int
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $taskId = (int) $this->argument('taskId');
        $manifestPath = (string) $this->argument('manifestPath');

        if (! is_file($manifestPath) || ! is_readable($manifestPath)) {
            $this->error("Manifest file not found: {$manifestPath}");

            return self::FAILURE;
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            $this->error("Invalid JSON manifest: {$manifestPath}");

            return self::FAILURE;
        }

        if (empty($manifest)) {
            return self::SUCCESS;
        }

        $ids = array_values(array_map('intval', array_keys($manifest)));
        $records = SuratTugas::whereIn('id', $ids)
            ->with(['survey', 'user.profile', 'lampiranUsers.profile', 'lampiranUsers.roles'])
            ->get()
            ->keyBy('id');

        $count = 0;
        foreach ($manifest as $rawId => $tempPath) {
            $record = $records->get((int) $rawId);
            if ($record && is_string($tempPath) && $tempPath !== '') {
                $bulkExportService->renderSinglePdfToFile($record, $tempPath);
            }

            if ($taskId > 0) {
                BulkExportTask::whereKey($taskId)->increment('processed_records');
            }

            $count++;
            if ($count % 15 === 0) {
                gc_collect_cycles();
            }
        }

        return self::SUCCESS;
    }
}
