@php
    $reports = \App\Models\SharedWorkReport::where('user_id', auth()->id())
        ->latest()
        ->get()
        ->map(function (\App\Models\SharedWorkReport $rep) {
            $dates = $rep->getActivityDates();
            $dateStrings = $dates->map(fn ($d) => $d->translatedFormat('d M Y'))->values()->all();
            $dateChips = $dates->map(fn ($d) => [
                'short' => $d->translatedFormat('d M') . ($d->year !== now()->year ? ' ' . $d->format('Y') : ''),
                'full' => $d->translatedFormat('l, d F Y'),
            ])->values()->all();

            return [
                'model' => $rep,
                'shareUrl' => route('shared-work-report.show', ['uuid' => $rep->uuid]),
                'actCount' => $rep->activities_count,
                'dateCount' => count($dateChips),
                'dateChips' => $dateChips,
                'searchIndex' => strtolower(implode(' ', array_filter([
                    $rep->title,
                    $rep->tag_slug,
                    $rep->description,
                    implode(' ', $dateStrings),
                ]))),
            ];
        });
@endphp

<style>
    .wk-modal-root {
        display: flex;
        flex-direction: column;
        gap: 1rem;
        color: #1e293b;
        font-size: 0.8125rem;
    }
    .dark .wk-modal-root {
        color: #f1f5f9;
    }
    .wk-banner {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        padding: 1rem 1.125rem;
        border-radius: 0.875rem;
        border: 1px solid #e2e8f0;
        background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
    }
    .dark .wk-banner {
        border-color: #334155;
        background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
    }
    .wk-banner-title {
        margin: 0;
        font-size: 0.9375rem;
        font-weight: 700;
        color: #0f172a;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    .dark .wk-banner-title {
        color: #ffffff;
    }
    .wk-banner-sub {
        margin: 0.25rem 0 0;
        font-size: 0.75rem;
        color: #64748b;
    }
    .dark .wk-banner-sub {
        color: #94a3b8;
    }
    .wk-form-box {
        padding: 1rem 1.125rem;
        border-radius: 0.875rem;
        border: 1px solid #7dd3fc;
        background: rgba(240, 249, 255, 0.85);
        box-shadow: 0 4px 12px rgba(2, 132, 199, 0.08);
    }
    .dark .wk-form-box {
        border-color: #075985;
        background: rgba(12, 74, 110, 0.25);
    }
    .wk-input {
        width: 100%;
        padding: 0.5rem 0.75rem;
        font-size: 0.75rem;
        border-radius: 0.5rem;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #0f172a;
        outline: none;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .wk-input:focus {
        border-color: #0284c7;
        box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
    }
    .dark .wk-input {
        border-color: #475569;
        background: #0f172a;
        color: #f8fafc;
    }
    .wk-search-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
    }
    .wk-search-input-wrap {
        position: relative;
        flex: 1 1 260px;
    }
    .wk-search-icon {
        position: absolute;
        left: 0.75rem;
        top: 50%;
        transform: translateY(-50%);
        width: 1rem;
        height: 1rem;
        color: #94a3b8;
        pointer-events: none;
    }
    .wk-search-input {
        padding-left: 2.25rem;
        padding-right: 2rem;
    }
    .wk-search-clear {
        position: absolute;
        right: 0.65rem;
        top: 50%;
        transform: translateY(-50%);
        font-size: 0.75rem;
        color: #94a3b8;
        background: transparent;
        border: none;
        cursor: pointer;
    }
    .wk-search-clear:hover {
        color: #475569;
    }
    .wk-empty-dates {
        font-size: 0.75rem;
        font-style: italic;
        color: #94a3b8;
    }
    .wk-cards {
        display: flex;
        flex-direction: column;
        gap: 0.75rem;
    }
    .wk-card {
        display: flex;
        flex-direction: column;
        gap: 0.75rem;
        padding: 1rem 1.125rem;
        border-radius: 0.875rem;
        border: 1px solid #e2e8f0;
        background: #ffffff;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .wk-card:hover {
        border-color: #cbd5e1;
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.06);
    }
    .dark .wk-card {
        border-color: #334155;
        background: #0f172a;
    }
    .dark .wk-card:hover {
        border-color: #475569;
    }
    @media (min-width: 640px) {
        .wk-card-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 1rem;
        }
    }
    .wk-card-main {
        min-width: 0;
        flex: 1 1 auto;
    }
    .wk-card-title {
        font-size: 0.9375rem;
        font-weight: 700;
        color: #0f172a;
        line-height: 1.35;
        margin: 0;
    }
    .dark .wk-card-title {
        color: #ffffff;
    }
    .wk-meta-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.375rem;
        margin-top: 0.4rem;
    }
    .wk-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
        padding: 0.15rem 0.55rem;
        border-radius: 9999px;
        font-size: 0.6875rem;
        font-weight: 600;
        line-height: 1.4;
    }
    .wk-pill-tag {
        background: #e0f2fe;
        color: #0369a1;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    }
    .dark .wk-pill-tag {
        background: rgba(14, 165, 233, 0.18);
        color: #7dd3fc;
    }
    .wk-pill-count {
        background: #dcfce7;
        color: #166534;
    }
    .dark .wk-pill-count {
        background: rgba(16, 185, 129, 0.18);
        color: #6ee7b7;
    }
    .wk-pill-neutral {
        background: #f1f5f9;
        color: #475569;
    }
    .dark .wk-pill-neutral {
        background: #1e293b;
        color: #94a3b8;
    }
    .wk-desc {
        margin: 0.45rem 0 0;
        font-size: 0.75rem;
        color: #64748b;
        line-height: 1.45;
    }
    .dark .wk-desc {
        color: #94a3b8;
    }
    .wk-actions {
        display: flex;
        align-items: center;
        gap: 0.4rem;
        flex-shrink: 0;
        margin-top: 0.5rem;
    }
    @media (min-width: 640px) {
        .wk-actions {
            margin-top: 0;
        }
    }
    .wk-btn-copy {
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
        padding: 0.45rem 0.85rem;
        border-radius: 0.55rem;
        font-size: 0.75rem;
        font-weight: 600;
        border: 1px solid #059669;
        background: #059669;
        color: #ffffff;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease, transform 0.1s ease;
        white-space: nowrap;
    }
    .wk-btn-copy:hover {
        background: #047857;
        border-color: #047857;
    }
    .wk-btn-copy.is-copied {
        background: #0f766e;
        border-color: #0f766e;
    }
    .wk-btn-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0.45rem 0.6rem;
        border-radius: 0.55rem;
        font-size: 0.75rem;
        font-weight: 600;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #334155;
        cursor: pointer;
        text-decoration: none;
        transition: background-color 0.15s ease, border-color 0.15s ease;
        white-space: nowrap;
    }
    .wk-btn-icon:hover {
        background: #f8fafc;
        border-color: #94a3b8;
    }
    .dark .wk-btn-icon {
        border-color: #475569;
        background: #1e293b;
        color: #e2e8f0;
    }
    .dark .wk-btn-icon:hover {
        background: #334155;
    }
    .wk-dates-panel {
        padding-top: 0.65rem;
        border-top: 1px dashed #e2e8f0;
        display: flex;
        flex-direction: column;
        gap: 0.4rem;
    }
    .dark .wk-dates-panel {
        border-top-color: #334155;
    }
    .wk-dates-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem;
        font-size: 0.7rem;
        font-weight: 600;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.03em;
    }
    .dark .wk-dates-header {
        color: #94a3b8;
    }
    .wk-dates-grid {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.35rem;
    }
    .wk-date-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
        padding: 0.2rem 0.55rem;
        border-radius: 0.4rem;
        font-size: 0.7125rem;
        font-weight: 600;
        background: #f8fafc;
        color: #0f172a;
        border: 1px solid #cbd5e1;
    }
    .dark .wk-date-chip {
        background: #1e293b;
        color: #e2e8f0;
        border-color: #475569;
    }
    .wk-date-toggle {
        display: inline-flex;
        align-items: center;
        padding: 0.2rem 0.55rem;
        border-radius: 0.4rem;
        font-size: 0.7125rem;
        font-weight: 600;
        background: #eff6ff;
        color: #1d4ed8;
        border: 1px solid #bfdbfe;
        cursor: pointer;
    }
    .dark .wk-date-toggle {
        background: rgba(59, 130, 246, 0.16);
        color: #93c5fd;
        border-color: #1e40af;
    }
    .wk-url-row {
        display: flex;
        align-items: center;
        gap: 0.4rem;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 0.6875rem;
        color: #64748b;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 0.45rem;
        padding: 0.25rem 0.55rem;
        overflow: hidden;
    }
    .dark .wk-url-row {
        color: #94a3b8;
        background: #1e293b;
        border-color: #334155;
    }
    .wk-url-text {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        flex: 1 1 auto;
    }
    .wk-dropdown {
        position: relative;
        display: inline-block;
    }
    .wk-dropdown-menu {
        position: absolute;
        right: 0;
        top: calc(100% + 0.35rem);
        width: 12.5rem;
        border-radius: 0.75rem;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        box-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
        padding: 0.35rem;
        z-index: 60;
    }
    .dark .wk-dropdown-menu {
        background: #1e293b;
        border-color: #334155;
        box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
    }
    .wk-dropdown-item {
        width: 100%;
        display: flex;
        align-items: center;
        gap: 0.5rem;
        padding: 0.45rem 0.65rem;
        border-radius: 0.45rem;
        font-size: 0.75rem;
        font-weight: 500;
        color: #334155;
        background: transparent;
        border: none;
        text-align: left;
        text-decoration: none;
        cursor: pointer;
    }
    .wk-dropdown-item:hover {
        background: #f1f5f9;
    }
    .dark .wk-dropdown-item {
        color: #e2e8f0;
    }
    .dark .wk-dropdown-item:hover {
        background: #334155;
    }
    .wk-dropdown-divider {
        height: 1px;
        background: #e2e8f0;
        margin: 0.3rem 0;
    }
    .dark .wk-dropdown-divider {
        background: #334155;
    }
</style>

<div
    class="wk-modal-root"
    x-data="{
        search: '',
        showForm: false,
        isEditing: false,
        copiedId: null,
        formData: {
            id: null,
            title: '',
            tag_slug: '',
            period_start: '',
            period_end: '',
            description: ''
        },
        isSaving: false,
        showAiModal: false,
        isGeneratingAi: false,
        aiSummaryTitle: '',
        aiSummaryText: '',
        copiedAi: false,
        copyText(text, onSuccess) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    if (onSuccess) onSuccess();
                }).catch(() => {
                    this.fallbackCopy(text, onSuccess);
                });
            } else {
                this.fallbackCopy(text, onSuccess);
            }
        },
        fallbackCopy(text, onSuccess) {
            const el = document.createElement('textarea');
            el.value = text;
            el.setAttribute('readonly', '');
            el.style.position = 'fixed';
            el.style.opacity = '0';
            document.body.appendChild(el);
            el.select();
            try {
                document.execCommand('copy');
                if (onSuccess) onSuccess();
            } finally {
                document.body.removeChild(el);
            }
        },
        openAiSummary(id, title) {
            this.aiSummaryTitle = title;
            this.aiSummaryText = '';
            this.isGeneratingAi = true;
            this.showAiModal = true;
            this.copiedAi = false;

            fetch('/bukti-dukung/wadah/' + id + '/ai-summary', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                }
            })
            .then(async res => {
                const data = await res.json();
                if (res.ok && data.success) {
                    this.aiSummaryText = data.summary;
                } else {
                    this.aiSummaryText = data.message || 'Gagal menghasilkan ringkasan AI.';
                }
            })
            .catch(err => {
                this.aiSummaryText = 'Terjadi kesalahan jaringan: ' + err.message;
            })
            .finally(() => {
                this.isGeneratingAi = false;
            });
        },
        saveWadah() {
            if (!this.formData.title || !this.formData.title.trim()) {
                alert('Nama Butir Kegiatan KIPAPP wajib diisi!');
                return;
            }
            this.isSaving = true;
            const url = this.isEditing
                ? '/bukti-dukung/wadah/' + this.formData.id + '/update'
                : '{{ route("shared-work-report.store") }}';

            fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                },
                body: JSON.stringify(this.formData)
            })
            .then(async res => {
                if (res.ok) {
                    window.location.reload();
                } else {
                    const data = await res.json().catch(() => ({}));
                    alert(data.message || 'Gagal menyimpan data wadah.');
                    this.isSaving = false;
                }
            })
            .catch(err => {
                alert('Terjadi kesalahan jaringan: ' + err.message);
                this.isSaving = false;
            });
        },
        deleteWadah(id) {
            if (!confirm('Apakah Anda yakin ingin menghapus wadah KIPAPP ini? Link publik akan dinonaktifkan.')) {
                return;
            }
            fetch('/bukti-dukung/wadah/' + id + '/delete', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                }
            })
            .then(res => {
                if (res.ok) {
                    window.location.reload();
                } else {
                    alert('Gagal menghapus wadah.');
                }
            })
            .catch(err => alert('Error: ' + err.message));
        },
        openCreate() {
            this.isEditing = false;
            this.formData = { id: null, title: '', tag_slug: '', period_start: '', period_end: '', description: '' };
            this.showForm = true;
        },
        openEdit(item) {
            this.isEditing = true;
            this.formData = {
                id: item.id,
                title: item.title,
                tag_slug: item.tag_slug || '',
                period_start: item.period_start ? item.period_start.substring(0, 10) : '',
                period_end: item.period_end ? item.period_end.substring(0, 10) : '',
                description: item.description || ''
            };
            this.showForm = true;
        },
        cancelForm() {
            this.showForm = false;
            this.isEditing = false;
        }
    }"
>
    {{-- Header Banner & Tombol Tambah Wadah Baru --}}
    <div class="wk-banner">
        <div>
            <h4 class="wk-banner-title">
                <span>📁</span>
                <span>Wadah Butir Kegiatan KIPAPP / E-Kinerja</span>
            </h4>
            <p class="wk-banner-sub">
                Lihat daftar wadah beserta tanggal kegiatannya, lalu klik <strong>Salin Link</strong> untuk langsung disematkan di KIPAPP.
            </p>
        </div>

        <x-filament::button
            type="button"
            color="primary"
            icon="heroicon-m-plus"
            size="sm"
            @click="openCreate()"
        >
            Buat Wadah Baru
        </x-filament::button>
    </div>

    {{-- Form Inline Tambah / Ubah Wadah --}}
    <div x-show="showForm" x-cloak x-transition class="wk-form-box space-y-3">
        <div class="flex items-center justify-between border-b border-sky-200 dark:border-sky-900/50 pb-2">
            <h5 class="text-xs font-bold text-sky-900 dark:text-sky-200 flex items-center gap-1.5" x-text="isEditing ? '✏️ Ubah Wadah KIPAPP' : '➕ Buat Wadah Butir KIPAPP Baru'"></h5>
            <button type="button" @click="cancelForm()" class="text-xs font-bold text-slate-500 hover:text-slate-700 dark:hover:text-slate-200 cursor-pointer">Batal ✕</button>
        </div>

        <div class="space-y-3 text-xs">
            <div>
                <label class="block font-bold text-slate-800 dark:text-slate-200 mb-1">Nama Butir Kegiatan KIPAPP *</label>
                <input
                    type="text"
                    name="title"
                    x-model="formData.title"
                    required
                    placeholder="Contoh: Pengolahan dan Pemutakhiran Peta Wilkerstat"
                    class="wk-input"
                />
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="block font-bold text-slate-800 dark:text-slate-200 mb-1">Hashtag Telegram (#bot)</label>
                    <input
                        type="text"
                        name="tag_slug"
                        x-model="formData.tag_slug"
                        placeholder="contoh: wilkerstat"
                        class="wk-input"
                    />
                    <span class="text-[10px] text-slate-500 mt-0.5 block">Ketik di bot: #wilkerstat</span>
                </div>
                <div>
                    <label class="block font-bold text-slate-800 dark:text-slate-200 mb-1">Periode Mulai (Opsional)</label>
                    <input
                        type="date"
                        name="period_start"
                        x-model="formData.period_start"
                        class="wk-input"
                    />
                </div>
                <div>
                    <label class="block font-bold text-slate-800 dark:text-slate-200 mb-1">Periode Selesai (Opsional)</label>
                    <input
                        type="date"
                        name="period_end"
                        x-model="formData.period_end"
                        class="wk-input"
                    />
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-800 dark:text-slate-200 mb-1">Catatan / Keterangan (Opsional)</label>
                <textarea
                    name="description"
                    x-model="formData.description"
                    rows="2"
                    placeholder="Uraian ringkas atau catatan butir SKP..."
                    class="wk-input"
                ></textarea>
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-sky-200/60 dark:border-sky-900/40">
                <x-filament::button
                    type="button"
                    color="gray"
                    size="sm"
                    @click="cancelForm()"
                >
                    Batal
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="primary"
                    size="sm"
                    icon="heroicon-m-check"
                    @click="saveWadah()"
                    x-bind:disabled="isSaving"
                >
                    <span x-text="isSaving ? 'Menyimpan...' : (isEditing ? 'Simpan Perubahan' : 'Buat Wadah KIPAPP')">Buat Wadah KIPAPP</span>
                </x-filament::button>
            </div>
        </div>
    </div>

    {{-- Daftar Wadah KIPAPP --}}
    @if($reports->isEmpty())
        <div class="p-8 text-center bg-white dark:bg-slate-900 rounded-xl border border-dashed border-slate-300 dark:border-slate-700">
            <div class="text-3xl mb-2">📂</div>
            <h4 class="text-sm font-bold text-slate-800 dark:text-slate-200">Belum Ada Wadah Butir KIPAPP</h4>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-sm mx-auto">
                Klik tombol <strong>"+ Buat Wadah Baru"</strong> di atas untuk membuat wadah bukti dukung pertama Anda (misal: Wilkerstat, Pengembangan Inovasi, dsb).
            </p>
        </div>
    @else
        {{-- Pencarian Cepat Wadah / Tanggal --}}
        <div class="wk-search-bar">
            <div class="wk-search-input-wrap">
                <svg xmlns="http://www.w3.org/2000/svg" class="wk-search-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z" />
                </svg>
                <input
                    type="text"
                    x-model="search"
                    placeholder="Cari nama wadah, #hashtag, atau tanggal (misal: Okt, 13, wilkerstat)..."
                    class="wk-input wk-search-input"
                />
                <button
                    type="button"
                    x-show="search.length > 0"
                    x-cloak
                    @click="search = ''"
                    class="wk-search-clear"
                    title="Hapus pencarian"
                >
                    ✕
                </button>
            </div>
            <span class="wk-pill wk-pill-neutral">
                Total {{ $reports->count() }} Wadah
            </span>
        </div>

        <div class="wk-cards">
            @foreach($reports as $item)
                @php
                    /** @var \App\Models\SharedWorkReport $rep */
                    $rep = $item['model'];
                    $shareUrl = $item['shareUrl'];
                    $actCount = $item['actCount'];
                    $dateChips = $item['dateChips'];
                    $dateCount = $item['dateCount'];
                @endphp
                <div
                    class="wk-card"
                    x-data="{ expandedDates: false, openMenu: false }"
                    x-show="!search.trim() || {{ json_encode($item['searchIndex']) }}.includes(search.trim().toLowerCase())"
                >
                    <div class="wk-card-top">
                        <div class="wk-card-main">
                            <h5 class="wk-card-title">{{ $rep->title }}</h5>

                            <div class="wk-meta-row">
                                <span class="wk-pill wk-pill-tag">#{{ $rep->tag_slug ?: 'kegiatan' }}</span>
                                <span class="wk-pill wk-pill-count">
                                    📅 {{ $dateCount }} Tanggal ({{ $actCount }} Kegiatan)
                                </span>
                                @if($rep->period_start && $rep->period_end)
                                    <span class="wk-pill wk-pill-neutral">
                                        Periode: {{ $rep->period_start->translatedFormat('d M') }} – {{ $rep->period_end->translatedFormat('d M Y') }}
                                    </span>
                                @endif
                                <span class="wk-pill wk-pill-neutral">
                                    👁 {{ $rep->view_count }}x
                                </span>
                            </div>

                            @if($rep->description)
                                <p class="wk-desc">{{ $rep->description }}</p>
                            @endif
                        </div>

                        {{-- Aksi Utama: Langsung Copas Link + Buka + Menu Lainnya --}}
                        <div class="wk-actions">
                            <button
                                type="button"
                                class="wk-btn-copy"
                                x-bind:class="{ 'is-copied': copiedId === {{ $rep->id }} }"
                                @click="copyText('{{ $shareUrl }}', () => { copiedId = {{ $rep->id }}; setTimeout(() => { if (copiedId === {{ $rep->id }}) copiedId = null; }, 2500); })"
                                title="Salin tautan publik untuk langsung ditempel ke KIPAPP"
                            >
                                <span x-show="copiedId !== {{ $rep->id }}">📋 Salin Link</span>
                                <span x-show="copiedId === {{ $rep->id }}" x-cloak>✓ Tersalin!</span>
                            </button>

                            <a
                                href="{{ $shareUrl }}"
                                target="_blank"
                                class="wk-btn-icon"
                                title="Buka halaman publik di tab baru"
                            >
                                🌐 Buka
                            </a>

                            <div class="wk-dropdown" @click.away="openMenu = false">
                                <button
                                    type="button"
                                    @click="openMenu = !openMenu"
                                    class="wk-btn-icon"
                                    title="Pilihan lainnya (Word, PDF, AI, Edit, Hapus)"
                                >
                                    ⋮
                                </button>

                                <div
                                    x-show="openMenu"
                                    x-cloak
                                    x-transition
                                    class="wk-dropdown-menu"
                                >
                                    <a
                                        href="{{ route('shared-work-report.download', ['uuid' => $rep->uuid]) }}"
                                        @click="openMenu = false"
                                        class="wk-dropdown-item"
                                    >
                                        <span>📥</span>
                                        <span>Unduh Dokumen Word</span>
                                    </a>

                                    <a
                                        href="{{ route('shared-work-report.download-pdf', ['uuid' => $rep->uuid]) }}"
                                        @click="openMenu = false"
                                        class="wk-dropdown-item"
                                    >
                                        <span>📄</span>
                                        <span>Unduh Buku PDF</span>
                                    </a>

                                    <button
                                        type="button"
                                        @click="openAiSummary({{ $rep->id }}, '{{ addslashes($rep->title) }}'); openMenu = false;"
                                        class="wk-dropdown-item"
                                        style="color: #7e22ce;"
                                    >
                                        <span>✨</span>
                                        <span>Ringkasan SKP (AI)</span>
                                    </button>

                                    <div class="wk-dropdown-divider"></div>

                                    <button
                                        type="button"
                                        @click="openEdit({{ json_encode($rep) }}); openMenu = false;"
                                        class="wk-dropdown-item"
                                        style="color: #d97706;"
                                    >
                                        <span>✏️</span>
                                        <span>Ubah Wadah Ini</span>
                                    </button>

                                    <button
                                        type="button"
                                        @click="deleteWadah({{ $rep->id }}); openMenu = false;"
                                        class="wk-dropdown-item"
                                        style="color: #dc2626;"
                                    >
                                        <span>🗑️</span>
                                        <span>Hapus Wadah</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Preview URL Ringkas --}}
                    <div class="wk-url-row">
                        <span>🔗</span>
                        <span class="wk-url-text">{{ $shareUrl }}</span>
                    </div>

                    {{-- Daftar Tanggal Kegiatan yang Masuk ke Wadah --}}
                    <div class="wk-dates-panel">
                        <div class="wk-dates-header">
                            <span>Daftar Tanggal Kegiatan</span>
                            @if($dateCount > 0)
                                <span>{{ $dateCount }} Hari Tercatat</span>
                            @endif
                        </div>

                        @if($dateCount === 0)
                            <div class="wk-empty-dates">
                                Belum ada kegiatan yang masuk ke wadah ini.
                            </div>
                        @else
                            <div class="wk-dates-grid">
                                @foreach($dateChips as $idx => $chip)
                                    <span
                                        class="wk-date-chip"
                                        title="{{ $chip['full'] }}"
                                        @if($idx >= 8)
                                            x-show="expandedDates"
                                            x-cloak
                                        @endif
                                    >
                                        {{ $chip['short'] }}
                                    </span>
                                @endforeach

                                @if($dateCount > 8)
                                    <button
                                        type="button"
                                        class="wk-date-toggle"
                                        @click="expandedDates = !expandedDates"
                                        x-text="expandedDates ? 'Ringkas' : '+{{ $dateCount - 8 }} tanggal lainnya'"
                                    ></button>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- Pop-up Modal Ringkasan SKP (Gemini AI) --}}
    <div
        x-show="showAiModal"
        x-cloak
        x-transition
        class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4"
    >
        <div
            @click.away="showAiModal = false"
            class="w-full max-w-lg bg-white dark:bg-slate-900 rounded-2xl shadow-2xl border border-slate-200 dark:border-slate-800 p-5 space-y-4 text-xs"
        >
            <div class="flex items-center justify-between border-b border-slate-200 dark:border-slate-800 pb-3">
                <div>
                    <h4 class="text-sm font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <span>✨</span> Ringkasan Capaian SKP (Gemini AI)
                    </h4>
                    <p class="text-[11px] text-sky-600 dark:text-sky-400 font-semibold mt-0.5" x-text="aiSummaryTitle"></p>
                </div>
                <button
                    type="button"
                    @click="showAiModal = false"
                    class="p-1 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 cursor-pointer"
                >
                    ✕
                </button>
            </div>

            <div x-show="isGeneratingAi" class="py-8 text-center space-y-3">
                <div class="inline-block animate-spin text-2xl">⏳</div>
                <p class="text-slate-500 font-medium">Gemini AI sedang membaca seluruh log kegiatan dan menyintesis narasi capaian kinerja...</p>
            </div>

            <div x-show="!isGeneratingAi" class="space-y-3">
                <label class="block font-semibold text-slate-700 dark:text-slate-300">
                    Uraian Realisasi (Siap Disalin ke Kotak Realisasi E-Kinerja):
                </label>
                <div
                    class="p-3.5 rounded-xl bg-slate-50 dark:bg-slate-800/70 border border-slate-200 dark:border-slate-700 font-sans text-slate-800 dark:text-slate-100 leading-relaxed max-h-60 overflow-y-auto select-all"
                    x-text="aiSummaryText"
                ></div>

                <div class="flex items-center justify-between pt-2">
                    <span class="text-[10px] text-slate-400">💡 Anda dapat langsung menyalin teks di atas ke formulir E-Kinerja BPS.</span>
                    <div class="flex items-center gap-2">
                        <x-filament::button
                            type="button"
                            color="gray"
                            size="sm"
                            @click="showAiModal = false"
                        >
                            Tutup
                        </x-filament::button>
                        <x-filament::button
                            type="button"
                            color="primary"
                            size="sm"
                            icon="heroicon-m-clipboard-document-check"
                            @click="copyText(aiSummaryText, () => { copiedAi = true; setTimeout(() => copiedAi = false, 2500); })"
                        >
                            <span x-text="copiedAi ? 'Tersalin! ✅' : 'Salin Ringkasan 📋'">Salin Ringkasan</span>
                        </x-filament::button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
