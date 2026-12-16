<?php

namespace App\Livewire;

use App\Models\BulkExportTask;
use App\Services\SuratTugasBulkExportService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

class BulkExportProgressTray extends Component
{
    public ?int $activeTaskId = null;

    public bool $minimized = false;

    public ?string $dispatchedReadyForUuid = null;

    /**
     * Load the user's latest non-dismissed bulk export task on initial mount.
     */
    public function mount(): void
    {
        $task = $this->findLatestTask();

        if ($task) {
            $this->activeTaskId = $task->id;
            $this->dispatchReadyIfNeeded($task);
        }
    }

    /**
     * Activate and expand the tray when a new bulk export starts for the current user.
     */
    #[On('bulk-export-started')]
    public function onExportStarted(int $taskId): void
    {
        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $task = BulkExportTask::query()
            ->where('id', $taskId)
            ->where('user_id', $userId)
            ->where('is_dismissed', false)
            ->first();

        if (! $task) {
            return;
        }

        $this->activeTaskId = $task->id;
        $this->minimized = false;
        $this->dispatchedReadyForUuid = null;

        $this->dispatchReadyIfNeeded($task);
    }

    /**
     * Toggle between the expanded modal and the minimized bottom-right floating pill.
     */
    public function toggleMinimize(): void
    {
        $this->minimized = ! $this->minimized;
    }

    /**
     * Explicitly set the minimized state (used when syncing sessionStorage).
     */
    public function setMinimized(bool $state): void
    {
        $this->minimized = $state;
    }

    /**
     * Poll callback invoked while an export task is active to emit completion events.
     */
    public function refreshProgress(): void
    {
        $task = $this->getTaskProperty();

        if (! $task) {
            return;
        }

        if ($task->status === BulkExportTask::STATUS_COMPLETED) {
            $this->dispatchReadyIfNeeded($task);
            $this->dispatch('bulk-export-updated', taskId: $task->id);
        } elseif ($task->status === BulkExportTask::STATUS_FAILED) {
            $this->dispatch('bulk-export-updated', taskId: $task->id);
        }
    }

    /**
     * Synchronously execute a stalled queued export when record count is within safe limits.
     */
    public function runFallbackNow(): void
    {
        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $task = $this->getTaskProperty();

        if (
            ! $task
            || (int) $task->user_id !== (int) $userId
            || (int) $task->total_records > 30
            || empty($task->record_ids)
        ) {
            return;
        }

        $claimed = BulkExportTask::whereKey($task->id)
            ->where('user_id', $userId)
            ->where('status', BulkExportTask::STATUS_QUEUED)
            ->update([
                'status' => BulkExportTask::STATUS_PROCESSING,
                'started_at' => now(),
                'current_stage' => 'Memproses langsung...',
            ]);

        if ($claimed !== 1) {
            return;
        }

        $task->refresh();

        $updatedTask = app(SuratTugasBulkExportService::class)->execute(
            $task->record_ids,
            $task->type,
            (int) $userId,
            $task,
        );

        $this->activeTaskId = $updatedTask->id;
        $this->dispatchReadyIfNeeded($updatedTask);
        $this->dispatch('bulk-export-updated', taskId: $updatedTask->id);
    }

    /**
     * Mark the task as auto-downloaded so the browser does not re-trigger downloads.
     */
    public function markAutoDownloaded(string $uuid): void
    {
        $userId = auth()->id();
        if (! $userId || trim($uuid) === '') {
            return;
        }

        $task = BulkExportTask::query()
            ->where('uuid', $uuid)
            ->where('user_id', $userId)
            ->first();

        if ($task && $task->auto_downloaded_at === null) {
            $task->update(['auto_downloaded_at' => now()]);
        }
    }

    /**
     * Dismiss the export tray for the given (or active) task belonging to the user.
     */
    public function dismissTask(?int $taskId = null): void
    {
        $userId = auth()->id();
        $targetId = $taskId ?? $this->activeTaskId;

        if (! $userId || ! $targetId) {
            return;
        }

        $task = BulkExportTask::query()
            ->where('id', $targetId)
            ->where('user_id', $userId)
            ->first();

        if (! $task) {
            return;
        }

        $task->update(['is_dismissed' => true]);

        if ($this->activeTaskId === $task->id) {
            $this->activeTaskId = null;
        }

        $this->dispatchedReadyForUuid = null;
        $this->dispatch('bulk-export-updated', taskId: $task->id);
    }

    /**
     * Resolve the currently tracked BulkExportTask for the authenticated user.
     */
    public function getTaskProperty(): ?BulkExportTask
    {
        $userId = auth()->id();
        if (! $userId || ! $this->activeTaskId) {
            return null;
        }

        return BulkExportTask::query()
            ->where('id', $this->activeTaskId)
            ->where('user_id', $userId)
            ->where('is_dismissed', false)
            ->first();
    }

    protected function findLatestTask(): ?BulkExportTask
    {
        $userId = auth()->id();
        if (! $userId) {
            return null;
        }

        return BulkExportTask::query()
            ->where('user_id', $userId)
            ->where('is_dismissed', false)
            ->where('created_at', '>=', now()->subHours(24))
            ->orderByRaw('CASE WHEN status IN (?, ?, ?) THEN 0 ELSE 1 END', [
                BulkExportTask::STATUS_QUEUED,
                BulkExportTask::STATUS_PROCESSING,
                BulkExportTask::STATUS_MERGING,
            ])
            ->latest('id')
            ->first();
    }

    protected function dispatchReadyIfNeeded(BulkExportTask $task): void
    {
        if (
            $task->status !== BulkExportTask::STATUS_COMPLETED
            || $task->auto_downloaded_at !== null
            || $task->download_url === null
            || $this->dispatchedReadyForUuid === $task->uuid
        ) {
            return;
        }

        $this->dispatchedReadyForUuid = $task->uuid;

        $this->dispatch(
            'bulk-export-ready',
            uuid: $task->uuid,
            url: $task->download_url,
            fileName: $task->file_name ?? basename((string) $task->file_path),
        );
    }

    public function render(): View
    {
        return view('livewire.bulk-export-progress-tray', [
            'task' => $this->getTaskProperty(),
        ]);
    }
}
