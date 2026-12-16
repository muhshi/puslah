<?php

namespace App\Jobs;

use App\Models\BulkExportTask;
use App\Services\SuratTugasBulkExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateBulkSuratTugasZip implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600; // Allow up to 10 minutes for huge files

    public $failOnTimeout = true;

    protected array $recordIds;

    protected string $type;

    protected int $userId;

    protected ?int $exportTaskId = null;

    /**
     * Create a new job instance.
     *
     * @param  array<int, int|string>  $recordIds
     */
    public function __construct(array $recordIds, string $type, int $userId, ?int $exportTaskId = null)
    {
        $this->recordIds = $recordIds;
        $this->type = $type;
        $this->userId = $userId;
        $this->exportTaskId = $exportTaskId;
    }

    /**
     * Execute the job.
     */
    public function handle(SuratTugasBulkExportService $exportService): void
    {
        $exportTaskId = $this->exportTaskId ?? null;
        $task = $exportTaskId ? BulkExportTask::find($exportTaskId) : null;

        if ($task) {
            if ($task->status === BulkExportTask::STATUS_COMPLETED) {
                return;
            }

            if ($task->status === BulkExportTask::STATUS_QUEUED) {
                $claimed = BulkExportTask::whereKey($task->id)
                    ->where('status', BulkExportTask::STATUS_QUEUED)
                    ->update([
                        'status' => BulkExportTask::STATUS_PROCESSING,
                        'started_at' => now(),
                    ]);

                if ($claimed !== 1) {
                    return;
                }
            } elseif (in_array($task->status, [BulkExportTask::STATUS_PROCESSING, BulkExportTask::STATUS_MERGING], true)) {
                $staleCutoff = now()->subSeconds(180);

                if ($task->updated_at && $task->updated_at->gt($staleCutoff)) {
                    return;
                }

                $claimed = BulkExportTask::whereKey($task->id)
                    ->where('status', $task->status)
                    ->where(fn ($query) => $query->whereNull('updated_at')->orWhere('updated_at', '<=', $staleCutoff))
                    ->update([
                        'status' => BulkExportTask::STATUS_PROCESSING,
                        'started_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($claimed !== 1) {
                    return;
                }
            }

            $task->refresh();
        }

        if (empty($this->recordIds) && ! $task) {
            return;
        }

        $result = $exportService->execute($this->recordIds, $this->type, $this->userId, $task);

        if ($result->status === BulkExportTask::STATUS_FAILED) {
            Log::error("GenerateBulkSuratTugasZip task #{$result->id} failed: {$result->error_message}");
        }
    }

    /**
     * Handle a job failure (e.g. worker timeout or uncaught fatal exception).
     */
    public function failed(Throwable $exception): void
    {
        $exportTaskId = $this->exportTaskId ?? null;

        Log::error('GenerateBulkSuratTugasZip job failed: ' . $exception->getMessage(), [
            'export_task_id' => $exportTaskId,
            'type' => $this->type ?? null,
            'user_id' => $this->userId ?? null,
            'exception' => $exception,
        ]);

        if (! $exportTaskId) {
            return;
        }

        $task = BulkExportTask::find($exportTaskId);
        if ($task && $task->status !== BulkExportTask::STATUS_COMPLETED) {
            $task->update([
                'status' => BulkExportTask::STATUS_FAILED,
                'current_stage' => 'Gagal memproses ekspor.',
                'error_message' => $exception->getMessage(),
            ]);
        }
    }
}
