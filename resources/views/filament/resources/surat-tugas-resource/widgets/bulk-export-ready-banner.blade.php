@php
    use App\Models\BulkExportTask;
@endphp

<x-filament-widgets::widget @class(['hidden' => ! $task])>
    @if ($task)
        @php
            $isCompleted = $task->status === BulkExportTask::STATUS_COMPLETED;
            $isFailed = $task->status === BulkExportTask::STATUS_FAILED;
            $isWord = $task->type === BulkExportTask::TYPE_WORD;
            $title = $isCompleted
                ? ($isWord ? 'File ZIP Word Siap Didownload' : 'File PDF Gabungan Siap Didownload')
                : 'Ekspor Dokumen Gagal';
        @endphp

        @if ($isCompleted)
            <div
                role="status"
                aria-live="polite"
                class="rounded-xl border border-emerald-200 dark:border-emerald-800/60 bg-emerald-50 dark:bg-emerald-950/40 p-4 shadow-xs"
            >
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start sm:items-center gap-3 min-w-0">
                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-100 dark:bg-emerald-900/60 text-emerald-600 dark:text-emerald-400">
                            <x-heroicon-o-check-circle class="h-6 w-6" />
                        </span>

                        <div class="min-w-0 space-y-0.5">
                            <h3 class="text-sm font-semibold text-emerald-950 dark:text-emerald-100">
                                {{ $title }}
                            </h3>
                            <p class="text-xs text-emerald-800 dark:text-emerald-300 break-all">
                                <span class="font-medium">{{ $task->total_records }} Surat Tugas</span>
                                @if ($task->file_name)
                                    &middot; {{ $task->file_name }}
                                @endif
                                @if ($task->formatted_file_size)
                                    ({{ $task->formatted_file_size }})
                                @endif
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 shrink-0">
                        @if ($task->download_url)
                            <a
                                href="{{ $task->download_url }}"
                                download="{{ $task->file_name ?? '' }}"
                                class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition"
                            >
                                <x-heroicon-o-arrow-down-tray class="h-4 w-4" />
                                <span>Download Sekarang</span>
                            </a>
                        @endif

                        <button
                            type="button"
                            wire:click="dismiss({{ $task->id }})"
                            class="inline-flex items-center justify-center rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 px-3 py-2 text-xs font-medium text-gray-700 dark:text-gray-200 transition"
                        >
                            Tutup
                        </button>
                    </div>
                </div>
            </div>
        @elseif ($isFailed)
            <div
                role="alert"
                class="rounded-xl border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 p-4 shadow-xs"
            >
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start sm:items-center gap-3 min-w-0">
                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-100 dark:bg-rose-900/60 text-rose-600 dark:text-rose-400">
                            <x-heroicon-o-exclamation-triangle class="h-6 w-6" />
                        </span>

                        <div class="min-w-0 space-y-0.5">
                            <h3 class="text-sm font-semibold text-rose-950 dark:text-rose-100">
                                {{ $title }}
                            </h3>
                            <p class="text-xs text-rose-800 dark:text-rose-300">
                                {{ $task->error_message ?: 'Terjadi kesalahan saat memproses ekspor dokumen.' }}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <button
                            type="button"
                            wire:click="dismiss({{ $task->id }})"
                            class="inline-flex items-center justify-center rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 px-3 py-2 text-xs font-medium text-gray-700 dark:text-gray-200 transition"
                        >
                            Tutup
                        </button>
                    </div>
                </div>
            </div>
        @endif
    @endif
</x-filament-widgets::widget>
