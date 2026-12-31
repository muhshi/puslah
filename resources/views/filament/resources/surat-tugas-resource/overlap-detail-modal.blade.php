@php
    use App\Filament\Resources\SuratTugasResource;
    use App\Models\SuratTugas;
    use App\Services\SuratTugasPdfService;

    $currentSurveyName = $record->survey?->name ?? $record->keperluan ?? 'Kegiatan';
    $currentPeriode = SuratTugasPdfService::formatPeriodeTugas($record->waktu_mulai, $record->waktu_selesai);
    $currentDays = $record->getDurationDays();
    $isTerlampir = SuratTugas::isTerlampirUser($record->user);
    $assigneeLabel = $isTerlampir
        ? 'Terlampir (' . $record->lampiranUsers->count() . ' petugas)'
        : ($record->user?->name ?? '-');
@endphp

<div class="space-y-4 text-sm">
    {{-- Surat Tugas Ini --}}
    <div class="rounded-xl border border-slate-200 bg-slate-50/80 p-4 dark:border-slate-700 dark:bg-slate-800/60">
        <div class="mb-2 flex items-center justify-between gap-2">
            <span class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                Surat Tugas Ini
            </span>
            <span class="inline-flex items-center rounded-full bg-sky-100 px-2.5 py-0.5 text-xs font-semibold text-sky-800 dark:bg-sky-900/50 dark:text-sky-200">
                {{ $currentDays }} hari
            </span>
        </div>

        <div class="font-semibold text-slate-900 dark:text-white">
            {{ $currentSurveyName }}
        </div>
        <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-300">
            <span class="font-mono font-medium">{{ $record->nomor_surat }}</span>
            <span>Pegawai: <strong class="font-semibold text-slate-800 dark:text-slate-100">{{ $assigneeLabel }}</strong></span>
            <span>Rentang: <strong class="font-semibold text-slate-800 dark:text-slate-100">{{ $currentPeriode }}</strong></span>
        </div>
    </div>

    {{-- Daftar Surat Tugas Lawan yang Beririsan --}}
    <div class="space-y-2.5">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                Beririsan Dengan ({{ count($overlaps) }} Surat Tugas)
            </span>
        </div>

        @forelse ($overlaps as $item)
            @php
                $statusBadgeClass = match ($item['status']) {
                    'approved' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300',
                    'rejected' => 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300',
                    default => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
                };
            @endphp
            <div class="rounded-xl border border-amber-200/90 bg-white p-4 shadow-xs dark:border-amber-700/50 dark:bg-slate-900">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="font-semibold text-slate-900 dark:text-white">
                            {{ $item['survey_name'] }}
                        </div>
                        <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                            <a
                                href="{{ SuratTugasResource::getUrl('edit', ['record' => $item['surat_tugas']]) }}"
                                target="_blank"
                                class="font-mono font-semibold text-primary-600 hover:underline dark:text-primary-400"
                            >
                                {{ $item['nomor_surat'] }}
                            </a>
                            <span>&bull;</span>
                            <span>{{ $item['duration_days'] }} hari</span>
                            @if ($item['is_long_duration'])
                                <span class="inline-flex items-center rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                    Periode Panjang (&ge; {{ SuratTugas::LONG_DURATION_THRESHOLD_DAYS }} hari)
                                </span>
                            @endif
                        </div>
                    </div>

                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize {{ $statusBadgeClass }}">
                        {{ $item['status'] }}
                    </span>
                </div>

                <div class="mt-3 grid grid-cols-1 gap-2 rounded-lg bg-slate-50 p-2.5 text-xs sm:grid-cols-2 dark:bg-slate-800/70">
                    <div>
                        <div class="text-slate-500 dark:text-slate-400">Rentang ST Tersebut</div>
                        <div class="mt-0.5 font-semibold text-slate-800 dark:text-slate-100">
                            {{ $item['periode'] }}
                        </div>
                    </div>
                    <div>
                        <div class="text-amber-700 dark:text-amber-400">Tanggal Saling Beririsan</div>
                        <div class="mt-0.5 font-semibold text-amber-900 dark:text-amber-200">
                            {{ $item['overlap_periode'] }} ({{ $item['overlap_days'] }} hari)
                        </div>
                    </div>
                </div>

                @if ($isTerlampir && ! empty($item['clashing_users']))
                    <div class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                        <span class="text-slate-500 dark:text-slate-400">Petugas beririsan:</span>
                        <strong class="font-medium text-slate-800 dark:text-slate-100">
                            {{ implode(', ', $item['clashing_users']) }}
                        </strong>
                    </div>
                @endif
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-slate-300 p-4 text-xs text-slate-500 dark:border-slate-700 dark:text-slate-400">
                Tidak ditemukan lagi Surat Tugas aktif lain yang beririsan pada rentang tanggal ini (kemungkinan ST lawan sebelumnya telah dihapus atau tanggalnya diubah).
            </div>
        @endforelse
    </div>

    {{-- Catatan / Alasan Tumpang Tindih Tersimpan --}}
    @if (filled($record->overlap_reason))
        <div class="rounded-xl border border-amber-200 bg-amber-50/80 p-3.5 dark:border-amber-800/60 dark:bg-amber-950/30">
            <div class="text-xs font-semibold uppercase tracking-wider text-amber-800 dark:text-amber-300">
                Catatan / Alasan Tumpang Tindih
            </div>
            <p class="mt-1 whitespace-pre-line text-xs leading-relaxed text-amber-950 dark:text-amber-100">
                {{ $record->overlap_reason }}
            </p>
        </div>
    @endif
</div>
