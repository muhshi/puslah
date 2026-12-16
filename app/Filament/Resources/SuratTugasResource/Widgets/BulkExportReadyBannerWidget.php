<?php

namespace App\Filament\Resources\SuratTugasResource\Widgets;

use App\Models\BulkExportTask;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

class BulkExportReadyBannerWidget extends Widget
{
    protected string $view = 'filament.resources.surat-tugas-resource.widgets.bulk-export-ready-banner';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->check();
    }

    #[On('bulk-export-updated')]
    #[On('bulk-export-started')]
    public function refreshBanner(): void
    {
        // Triggers widget re-render when export state changes
    }

    public function getTaskProperty(): ?BulkExportTask
    {
        $userId = auth()->id();
        if (! $userId) {
            return null;
        }

        return BulkExportTask::query()
            ->where('user_id', $userId)
            ->where('is_dismissed', false)
            ->whereIn('status', [
                BulkExportTask::STATUS_COMPLETED,
                BulkExportTask::STATUS_FAILED,
            ])
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->first();
    }

    public function dismiss(int $taskId): void
    {
        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $task = BulkExportTask::query()
            ->where('id', $taskId)
            ->where('user_id', $userId)
            ->first();

        if (! $task) {
            return;
        }

        $task->update(['is_dismissed' => true]);
    }

    protected function getViewData(): array
    {
        return [
            'task' => $this->getTaskProperty(),
        ];
    }
}
