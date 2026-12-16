@php
    use App\Models\BulkExportTask;
@endphp

<div
    x-data="{
        init() {
            try {
                const saved = sessionStorage.getItem('bulk_export_tray_minimized');
                if (saved === 'true' && this.$wire.activeTaskId && !this.$wire.minimized) {
                    this.$wire.setMinimized(true);
                }
            } catch (e) {}

            this.$watch('$wire.minimized', (value) => {
                try {
                    sessionStorage.setItem('bulk_export_tray_minimized', value ? 'true' : 'false');
                } catch (e) {}
            });
        },
        handleReady(detail) {
            const payload = Array.isArray(detail) ? detail[0] : detail;
            if (!payload || !payload.uuid || !payload.url) return;

            const storageKey = 'bulk_export_dl_' + payload.uuid;
            try {
                if (localStorage.getItem(storageKey)) {
                    return;
                }
                localStorage.setItem(storageKey, '1');
            } catch (e) {}

            const link = document.createElement('a');
            link.href = payload.url;
            link.setAttribute('download', payload.fileName || '');
            link.style.display = 'none';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            this.$wire.markAutoDownloaded(payload.uuid);
        },
    }"
    x-on:bulk-export-ready.window="handleReady($event.detail)"
    x-on:bulk-export-started.window="try { sessionStorage.setItem('bulk_export_tray_minimized', 'false'); } catch (e) {}"
>
    @if ($task)
        @php
            $isActive = $task->isActive();
            $isCompleted = $task->status === BulkExportTask::STATUS_COMPLETED;
            $isFailed = $task->status === BulkExportTask::STATUS_FAILED;
            $isStalled = $task->isStalled(10);
            $percent = min(100, max(0, (int) $task->progress_percent));
            $title = $task->type === BulkExportTask::TYPE_WORD ? 'Download ZIP Word' : 'Download PDF Gabungan';
            $statusLabel = match ($task->status) {
                BulkExportTask::STATUS_QUEUED => 'Menunggu antrean worker...',
                BulkExportTask::STATUS_PROCESSING => 'Sedang memproses dokumen...',
                BulkExportTask::STATUS_MERGING => 'Menggabungkan file PDF...',
                BulkExportTask::STATUS_COMPLETED => 'Ekspor selesai',
                BulkExportTask::STATUS_FAILED => 'Ekspor gagal',
                default => 'Memproses...',
            };
        @endphp

        <div @if ($isActive) wire:poll.1000ms="refreshProgress" @endif>
            @if (! $minimized)
                <div
                    class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/50 dark:bg-gray-950/75 p-4 backdrop-blur-xs"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="bulk-export-modal-title"
                >
                    <div class="max-w-md w-full rounded-2xl bg-white dark:bg-gray-900 shadow-2xl ring-1 ring-gray-950/10 dark:ring-white/10 p-6 text-gray-900 dark:text-gray-100">
                        {{-- Header --}}
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-3 min-w-0">
                                @if ($isActive)
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 dark:bg-primary-950/60 text-primary-600 dark:text-primary-400">
                                        <svg class="h-5 w-5 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                                        </svg>
                                    </span>
                                @elseif ($isCompleted)
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-600 dark:text-emerald-400">
                                        <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                        </svg>
                                    </span>
                                @else
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-50 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400">
                                        <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                                        </svg>
                                    </span>
                                @endif

                                <div class="min-w-0">
                                    <h3 id="bulk-export-modal-title" class="text-base font-semibold text-gray-950 dark:text-white truncate">
                                        {{ $title }}
                                    </h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $statusLabel }}
                                    </p>
                                </div>
                            </div>

                            <div class="flex items-center gap-1 shrink-0">
                                <button
                                    type="button"
                                    wire:click="toggleMinimize"
                                    title="Minimize ke Pojok"
                                    class="inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-medium text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                                >
                                    <span>&mdash;</span>
                                    <span class="hidden sm:inline">Minimize</span>
                                </button>

                                @if (! $isActive)
                                    <button
                                        type="button"
                                        wire:click="dismissTask({{ $task->id }})"
                                        title="Tutup"
                                        aria-label="Tutup"
                                        class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 hover:text-gray-700 dark:hover:text-gray-200 transition"
                                    >
                                        &times;
                                    </button>
                                @endif
                            </div>
                        </div>

                        {{-- Progress Bar & Counter --}}
                        <div class="mt-5 space-y-2">
                            <div class="flex items-center justify-between text-xs font-medium">
                                <span class="text-gray-700 dark:text-gray-300">
                                    {{ $task->processed_records }} / {{ $task->total_records }} surat tugas
                                </span>
                                <span class="tabular-nums text-gray-900 dark:text-white font-semibold">
                                    {{ $percent }}%
                                </span>
                            </div>

                            <div class="h-2.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                                <div
                                    class="h-full rounded-full transition-all duration-300 {{ $isFailed ? 'bg-rose-500' : ($isCompleted ? 'bg-emerald-500' : 'bg-primary-600') }}"
                                    style="width: {{ $percent }}%"
                                ></div>
                            </div>

                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $task->current_stage ?: $statusLabel }}
                            </p>
                        </div>

                        {{-- Stalled Queue Worker Fallback --}}
                        @if ($isStalled)
                            <div class="mt-4 rounded-xl border border-amber-200 dark:border-amber-800/60 bg-amber-50 dark:bg-amber-950/40 p-3.5 text-xs text-amber-800 dark:text-amber-200 space-y-2.5">
                                <p class="font-medium">
                                    Queue worker belum merespons dalam 10 detik terakhir.
                                </p>

                                @if ($task->total_records <= 30)
                                    <p class="text-amber-700 dark:text-amber-300">
                                        Anda dapat memproses langsung sekarang tanpa menunggu antrean background.
                                    </p>
                                    <button
                                        type="button"
                                        wire:click="runFallbackNow"
                                        wire:loading.attr="disabled"
                                        wire:target="runFallbackNow"
                                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-amber-600 hover:bg-amber-700 disabled:opacity-60 px-3.5 py-2 text-xs font-semibold text-white shadow-xs transition"
                                    >
                                        <svg wire:loading wire:target="runFallbackNow" class="h-3.5 w-3.5 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                                        </svg>
                                        <span>Proses Langsung Sekarang</span>
                                    </button>
                                @else
                                    <p class="text-amber-700 dark:text-amber-300">
                                        Jumlah dokumen melebihi 30 surat tugas; mohon tunggu worker selesai memproses di background.
                                    </p>
                                @endif
                            </div>
                        @endif

                        {{-- Completed Box --}}
                        @if ($isCompleted)
                            <div class="mt-4 rounded-xl border border-emerald-200 dark:border-emerald-800/60 bg-emerald-50 dark:bg-emerald-950/40 p-4 space-y-3">
                                <div class="text-xs text-emerald-900 dark:text-emerald-100 space-y-1">
                                    <p class="font-semibold break-all">
                                        {{ $task->file_name ?? basename((string) $task->file_path) }}
                                        @if ($task->formatted_file_size)
                                            <span class="font-normal text-emerald-700 dark:text-emerald-300">({{ $task->formatted_file_size }})</span>
                                        @endif
                                    </p>
                                    <p class="text-emerald-700 dark:text-emerald-300">
                                        Unduhan otomatis dimulai. Jika belum terunduh, klik tombol di bawah.
                                    </p>
                                </div>

                                <div class="flex items-center gap-2">
                                    @if ($task->download_url)
                                        <a
                                            href="{{ $task->download_url }}"
                                            download="{{ $task->file_name ?? '' }}"
                                            class="inline-flex flex-1 items-center justify-center gap-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 px-4 py-2 text-xs font-semibold text-white shadow-xs transition"
                                        >
                                            Download File
                                        </a>
                                    @endif

                                    <button
                                        type="button"
                                        wire:click="dismissTask({{ $task->id }})"
                                        class="inline-flex items-center justify-center rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 px-3.5 py-2 text-xs font-medium text-gray-700 dark:text-gray-200 transition"
                                    >
                                        Tutup
                                    </button>
                                </div>
                            </div>
                        @endif

                        {{-- Failed Box --}}
                        @if ($isFailed)
                            <div class="mt-4 rounded-xl border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 p-4 space-y-3">
                                <p class="text-xs text-rose-800 dark:text-rose-200">
                                    {{ $task->error_message ?: 'Terjadi kesalahan saat memproses ekspor dokumen.' }}
                                </p>
                                <div class="flex justify-end">
                                    <button
                                        type="button"
                                        wire:click="dismissTask({{ $task->id }})"
                                        class="inline-flex items-center justify-center rounded-lg border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 px-3.5 py-2 text-xs font-medium text-gray-700 dark:text-gray-200 transition"
                                    >
                                        Tutup
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @else
                {{-- Minimized Floating Bottom-Right Pill --}}
                <div class="fixed bottom-5 right-5 z-50 w-80 rounded-xl bg-white dark:bg-gray-900 shadow-xl ring-1 ring-gray-950/10 dark:ring-white/10 p-3.5 text-gray-900 dark:text-gray-100">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5 min-w-0">
                            @if ($isActive)
                                <svg class="h-4 w-4 shrink-0 animate-spin text-primary-600 dark:text-primary-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                                </svg>
                            @elseif ($isCompleted)
                                <span class="inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white text-[10px]">&#10003;</span>
                            @else
                                <span class="inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-rose-500 text-white text-[10px]">!</span>
                            @endif

                            <div class="min-w-0">
                                <p class="text-xs font-semibold text-gray-950 dark:text-white truncate">
                                    {{ $title }}
                                </p>
                                <p class="text-[11px] text-gray-500 dark:text-gray-400 tabular-nums">
                                    {{ $percent }}% &middot; {{ $task->processed_records }}/{{ $task->total_records }}
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            @if ($isCompleted && $task->download_url)
                                <a
                                    href="{{ $task->download_url }}"
                                    download="{{ $task->file_name ?? '' }}"
                                    class="inline-flex items-center rounded-md bg-emerald-600 hover:bg-emerald-700 px-2 py-1 text-[11px] font-semibold text-white transition"
                                >
                                    Download
                                </a>
                            @endif

                            <button
                                type="button"
                                wire:click="toggleMinimize"
                                class="inline-flex items-center rounded-md bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 px-2 py-1 text-[11px] font-medium text-gray-700 dark:text-gray-200 transition"
                            >
                                Expand
                            </button>

                            @if (! $isActive)
                                <button
                                    type="button"
                                    wire:click="dismissTask({{ $task->id }})"
                                    title="Tutup"
                                    aria-label="Tutup"
                                    class="inline-flex h-6 w-6 items-center justify-center rounded-md text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                                >
                                    &times;
                                </button>
                            @endif
                        </div>
                    </div>

                    <div class="mt-2.5 h-1.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                        <div
                            class="h-full rounded-full transition-all duration-300 {{ $isFailed ? 'bg-rose-500' : ($isCompleted ? 'bg-emerald-500' : 'bg-primary-600') }}"
                            style="width: {{ $percent }}%"
                        ></div>
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
