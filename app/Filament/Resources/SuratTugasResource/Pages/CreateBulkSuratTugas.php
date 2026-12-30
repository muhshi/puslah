<?php

namespace App\Filament\Resources\SuratTugasResource\Pages;

use App\Filament\Resources\SuratTugasResource;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\SuratTugasNumberingService;
use App\Settings\SystemSettings;
use Carbon\Carbon;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class CreateBulkSuratTugas extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = SuratTugasResource::class;
    protected string $view = 'filament.resources.surat-tugas-resource.pages.create-bulk-surat-tugas';
    protected static ?string $title = 'Buat Surat Tugas Kolektif';

    public ?array $data = [];

    public bool $wasTerlampirSelected = false;

    public function mount(): void
    {
        $year = now()->year;
        $nextNumber = SuratTugas::getNextNomorUrut($year);

        $fillData = [
            'tanggal' => now(),
            'waktu_mulai' => now()->format('Y-m-d'),
            'waktu_selesai' => now()->format('Y-m-d'),
            'sumber_jabatan' => 'database',
            'kode_klasifikasi' => 'KP.650',
            'nomor_urut_mulai' => $nextNumber,
            'lampiran_user_ids' => [],
            'jabatan_lampiran' => 'Petugas Lapangan',
        ];

        $preselectedSurveyId = request()->integer('survey_id');
        if ($preselectedSurveyId > 0 && ($survey = Survey::find($preselectedSurveyId))) {
            $fillData['survey_id'] = $survey->id;
            $fillData['keperluan'] = $survey->name;
            if ($survey->start_date) {
                $fillData['waktu_mulai'] = Carbon::parse($survey->start_date)->format('Y-m-d');
            }
            if ($survey->end_date) {
                $fillData['waktu_selesai'] = Carbon::parse($survey->end_date)->format('Y-m-d');
            }
            if (filled($survey->lokasi)) {
                $fillData['tempat_tugas'] = $survey->lokasi;
            }
        }

        $this->form->fill($fillData);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Pilih Kegiatan / Pelatihan & Pegawai')
                    ->columnSpanFull()
                    ->description('Pilih kegiatan atau pelatihan terlebih dahulu, lalu pilih pegawai dari peserta terdaftar.')
                    ->schema([
                        Select::make('survey_id')
                            ->label('Kegiatan / Pelatihan')
                            ->options(fn () => SuratTugasFormFactory::getActiveSurveyOptions(
                                request()->integer('survey_id') ?: null,
                                onlyWithRemainingParticipants: true,
                            ))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set) {
                                // Reset user selections when survey changes
                                $set('mitra_user_ids', []);
                                $set('pegawai_bps_user_ids', []);
                                $set('lampiran_user_ids', []);
                                $set('jabatan_lampiran', 'Petugas Lapangan');
                                $this->wasTerlampirSelected = false;

                                // Auto-fill keperluan, dates, and location
                                if ($state) {
                                    $survey = SuratTugasFormFactory::applySurveyDefaultsToForm($set, $state);
                                    if (! $survey) {
                                        return;
                                    }

                                    // Checker for empty users (those who don't have surat tugas yet)
                                    $queryMitra = SurveyUser::where('survey_id', $state)
                                        ->whereHas('user.roles', fn($q) => $q->where('name', 'Mitra'));

                                    $queryOrganik = SurveyUser::where('survey_id', $state)
                                        ->whereHas('user.roles', fn($q) => $q->where('name', 'Organik'));

                                    if (!$survey->is_multiple) {
                                        $applyRemaining = function ($q) use ($state) {
                                            $q->whereHas('user', function ($uq) {
                                                $uq->whereRaw('LOWER(name) LIKE ?', ['%terlampir%'])
                                                    ->orWhereRaw('LOWER(name) LIKE ?', ['%lampiran%']);
                                            })->orWhere(function ($sub) use ($state) {
                                                $sub->whereDoesntHave('user.suratTugas', fn($sq) => $sq->where('survey_id', $state))
                                                    ->whereDoesntHave('user.lampiranSuratTugas', fn($lq) => $lq->where('surat_tugas.survey_id', $state));
                                            });
                                        };
                                        $queryMitra->where($applyRemaining);
                                        $queryOrganik->where($applyRemaining);
                                    }

                                    $hasMitra = $queryMitra->exists();
                                    $hasOrganik = $queryOrganik->exists();

                                    if (!$hasMitra && !$hasOrganik) {
                                        Notification::make()
                                            ->title('Semua petugas pada kegiatan/pelatihan ini sudah memiliki Surat Tugas.')
                                            ->warning()
                                            ->send();
                                    }
                                }
                            })
                            ->columnSpan('full')
                            ->required(),

                        Select::make('mitra_user_ids')
                            ->label('Pegawai Mitra')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->options(function (Get $get) {
                                $surveyId = $get('survey_id');
                                if (! $surveyId) {
                                    return [];
                                }

                                return SuratTugasFormFactory::getSurveyParticipantOptions((int) $surveyId, 'Mitra');
                            })
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->handleTerlampirSelectionChange($get, $set))
                            ->disabled(fn(Get $get) => !$get('survey_id'))
                            ->helperText('Hanya peserta terdaftar dengan role Mitra'),

                        Select::make('pegawai_bps_user_ids')
                            ->label('Pegawai Organik')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->options(function (Get $get) {
                                $surveyId = $get('survey_id');
                                if (! $surveyId) {
                                    return [];
                                }

                                return SuratTugasFormFactory::getSurveyParticipantOptions((int) $surveyId, 'Organik');
                            })
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->handleTerlampirSelectionChange($get, $set))
                            ->disabled(fn(Get $get) => !$get('survey_id'))
                            ->helperText('Hanya peserta terdaftar dengan role Organik'),

                        Hidden::make('lampiran_user_ids')
                            ->default([]),

                        Hidden::make('jabatan_lampiran')
                            ->default('Petugas Lapangan'),

                        Section::make('Daftar Petugas Lampiran (Untuk Surat Tugas Terlampir)')
                            ->columnSpanFull()
                            ->visible(fn (Get $get) => $this->hasTerlampirSelected($get))
                            ->schema([
                                TextEntry::make('lampiran_summary')
                                    ->hiddenLabel()
                                    ->state(function (Get $get): HtmlString {
                                        $ids = collect($get('lampiran_user_ids') ?? [])
                                            ->filter(fn (mixed $id): bool => is_scalar($id) && (int) $id > 0)
                                            ->map(fn (mixed $id): int => (int) $id)
                                            ->unique()
                                            ->values();

                                        if ($ids->isEmpty()) {
                                            return new HtmlString(
                                                '<div class="text-danger-600 dark:text-danger-400 text-sm font-medium">'
                                                . 'Belum ada petugas lampiran yang dipilih. Klik tombol di bawah untuk memilih daftar petugas lampiran.'
                                                . '</div>'
                                            );
                                        }

                                        $namesById = User::whereIn('id', $ids->all())->pluck('name', 'id');
                                        $orderedNames = $ids
                                            ->map(fn (int $id): string => e((string) ($namesById->get($id) ?? "#{$id}")))
                                            ->all();
                                        $jabatanLampiran = e((string) ($get('jabatan_lampiran') ?: 'Petugas Lapangan'));

                                        return new HtmlString(
                                            '<div class="text-sm space-y-1">'
                                            . '<div><strong>' . count($orderedNames) . ' petugas terlampir</strong> · Bertugas sebagai: <strong>' . $jabatanLampiran . '</strong></div>'
                                            . '<div class="text-gray-600 dark:text-gray-400">' . implode(', ', $orderedNames) . '</div>'
                                            . '</div>'
                                        );
                                    }),

                                Actions::make([
                                    $this->buildSelectLampiranAction('editLampiranUsers')
                                        ->label(fn (Get $get) => count($get('lampiran_user_ids') ?? []) > 0 ? 'Ubah Daftar Lampiran' : 'Pilih Petugas Lampiran')
                                        ->icon('heroicon-o-users')
                                        ->color('primary'),
                                ]),
                            ]),
                    ])->columns(2),

                Section::make('Data Surat (Berlaku untuk Semua)')
                    ->columnSpanFull()
                    ->schema([
                        Group::make()->schema([
                            ToggleButtons::make('sumber_jabatan')
                                ->label('Sumber Jabatan Pegawai')
                                ->options([
                                    'database' => 'Database',
                                    'manual' => 'Manual',
                                ])
                                ->default('database')
                                ->inline()
                                ->live()
                                ->required(),

                            TextInput::make('jabatan')
                                ->label('Jabatan (Manual)')
                                ->helperText('Berlaku sama untuk semua pegawai terpilih.')
                                ->required(fn(Get $get) => $get('sumber_jabatan') === 'manual')
                                ->visible(fn(Get $get) => $get('sumber_jabatan') === 'manual')
                                ->maxLength(255),

                            Hidden::make('kode_klasifikasi')
                                ->default('KP.650'),
                        ])->columns(2),

                        Textarea::make('keperluan')
                            ->label('Keperluan')
                            ->required()
                            ->columnSpanFull(),

                        TextInput::make('tempat_tugas')
                            ->label('Tempat Tugas')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Group::make()->schema([
                            DatePicker::make('tanggal')
                                ->label('Tanggal Surat')
                                ->required()
                                ->default(now())
                                ->live()
                                ->afterStateUpdated(function ($state, Set $set) {
                                    if ($state) {
                                        $year = Carbon::parse($state)->year;
                                        $nextNumber = SuratTugas::getNextNomorUrut($year);
                                        $set('nomor_urut_mulai', $nextNumber);
                                    }
                                }),
                            DatePicker::make('waktu_mulai')
                                ->label('Mulai')
                                ->default(now()),
                            DatePicker::make('waktu_selesai')
                                ->label('Selesai')
                                ->default(now()),
                        ])->columns(3),

                        ...SuratTugasFormFactory::makeOverlapBypassFields(),

                        Section::make('Penomoran Surat')
                            ->description('Tentukan nomor urut awal untuk surat tugas yang akan dibuat.')
                            ->schema([
                                TextInput::make('nomor_urut_mulai')
                                    ->label('Nomor Urut Mulai (Surat Tugas)')
                                    ->numeric()
                                    ->required()
                                    ->minValue(1)
                                    ->live(debounce: 500)
                                    ->default(fn(Get $get) => SuratTugas::getNextNomorUrut($get('tanggal') ? Carbon::parse($get('tanggal'))->year : now()->year))
                                    ->helperText('Nomor urut akan di-increment otomatis untuk setiap pegawai.'),



                                TextEntry::make('range_info')
                                    ->label('Preview Range Nomor')
                                    ->state(function (Get $get) {
                                        $totalPegawai = count(array_unique(array_merge(
                                            $get('mitra_user_ids') ?? [],
                                            $get('pegawai_bps_user_ids') ?? []
                                        )));
                                        $start = (int) ($get('nomor_urut_mulai') ?? 1);

                                        // Check if starting number already exists
                                        $tanggal = $get('tanggal');
                                        $year = $tanggal ? Carbon::parse($tanggal)->year : now()->year;
                                        $exists = SuratTugas::forYear($year)
                                            ->where('nomor_urut', $start)
                                            ->exists();

                                        $warning = '';
                                        if ($exists) {
                                            $warning = '⚠️ Nomor ' . $start . ' sudah dipakai, akan otomatis dilewati. ';
                                        }

                                        if ($totalPegawai > 0) {
                                            // Calculate actual numbers that will be used (skipping existing and blocked ones)
                                            $usedNumbers = SuratTugas::getOccupiedNumbers($year);
                                            $assignedNumbers = [];
                                            $currentUrut = $start - 1;
                                            for ($i = 0; $i < $totalPegawai; $i++) {
                                                $currentUrut++;
                                                while (isset($usedNumbers[$currentUrut])) {
                                                    $currentUrut++;
                                                }
                                                $assignedNumbers[] = $currentUrut;
                                            }
                                            $first = $assignedNumbers[0];
                                            $last = end($assignedNumbers);
                                            return new HtmlString(
                                                ($warning ? '<span class="text-warning-600 dark:text-warning-400">' . $warning . '</span><br>' : '')
                                                . "{$totalPegawai} pegawai terpilih → Nomor #{$first} s/d #{$last} (nomor terpakai otomatis dilewati)"
                                            );
                                        }
                                        if ($warning) {
                                            return new HtmlString(
                                                '<span class="text-warning-600 dark:text-warning-400">' . $warning . '</span>'
                                            );
                                        }
                                        return 'Pilih pegawai untuk melihat range nomor';
                                    }),

                                TextEntry::make('skipped_warning')
                                    ->hiddenLabel()
                                    ->state(function (Get $get) {
                                        $tanggal = $get('tanggal');
                                        if (!$tanggal)
                                            return '';

                                        $year = Carbon::parse($tanggal)->year;
                                        $skipped = SuratTugas::getSkippedNumbers($year);

                                        if (empty($skipped))
                                            return '';

                                        $formatted = SuratTugas::formatSkippedNumbers($skipped);
                                        return new HtmlString(
                                            '<div class="text-warning-600 dark:text-warning-400 text-sm">'
                                            . '<strong>⚠️ Nomor terlewat di tahun ' . $year . ':</strong> ' . $formatted
                                            . '</div>'
                                        );
                                    })
                                    ->visible(function (Get $get) {
                                        $tanggal = $get('tanggal');
                                        if (!$tanggal)
                                            return false;

                                        $year = Carbon::parse($tanggal)->year;
                                        return !empty(SuratTugas::getSkippedNumbers($year));
                                    }),
                            ])->columns(1),
                    ]),


            ])
            ->statePath('data');
    }

    public function selectLampiranUsersAction(): Action
    {
        return $this->buildSelectLampiranAction('selectLampiranUsers');
    }

    protected function buildSelectLampiranAction(string $name): Action
    {
        return Action::make($name)
            ->modalHeading('Pilih Daftar Petugas Lampiran')
            ->modalDescription('Centang pegawai organik dan/atau mitra yang akan dicantumkan di halaman lampiran Surat Tugas.')
            ->modalSubmitActionLabel('Simpan Daftar Lampiran')
            ->modalWidth('4xl')
            ->schema([
                Group::make([
                    CheckboxList::make('lampiran_mitra_user_ids')
                        ->label('Pegawai Mitra')
                        ->options(function (): array {
                            $surveyId = $this->data['survey_id'] ?? null;

                            return SuratTugasFormFactory::getLampiranParticipantOptions($surveyId ? (int) $surveyId : null, userRole: 'Mitra');
                        })
                        ->searchable()
                        ->bulkToggleable()
                        ->columns(1)
                        ->default(function (): array {
                            $surveyId = $this->data['survey_id'] ?? null;
                            $mitraIds = array_keys(SuratTugasFormFactory::getLampiranParticipantOptions($surveyId ? (int) $surveyId : null, userRole: 'Mitra'));
                            $selected = array_map('intval', $this->data['lampiran_user_ids'] ?? []);

                            return array_values(array_intersect($selected, $mitraIds));
                        })
                        ->rules([
                            fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                if (empty($value) && empty($get('lampiran_organik_user_ids'))) {
                                    $fail('Pilih minimal 1 petugas dari Pegawai Mitra atau Pegawai Organik.');
                                }
                            },
                        ])
                        ->helperText('Centang peserta Mitra (bisa klik Pilih Semua untuk Mitra saja).'),

                    CheckboxList::make('lampiran_organik_user_ids')
                        ->label('Pegawai Organik')
                        ->options(function (): array {
                            $surveyId = $this->data['survey_id'] ?? null;

                            return SuratTugasFormFactory::getLampiranParticipantOptions($surveyId ? (int) $surveyId : null, userRole: 'Organik');
                        })
                        ->searchable()
                        ->bulkToggleable()
                        ->columns(1)
                        ->default(function (): array {
                            $surveyId = $this->data['survey_id'] ?? null;
                            $organikIds = array_keys(SuratTugasFormFactory::getLampiranParticipantOptions($surveyId ? (int) $surveyId : null, userRole: 'Organik'));
                            $selected = array_map('intval', $this->data['lampiran_user_ids'] ?? []);

                            return array_values(array_intersect($selected, $organikIds));
                        })
                        ->helperText('Centang peserta Organik (bisa klik Pilih Semua untuk Organik saja).'),
                ])->columns(2),

                TextInput::make('jabatan_lampiran')
                    ->label('Bertugas Sebagai (Kolom Tabel Lampiran)')
                    ->default(function () {
                        if (($this->data['sumber_jabatan'] ?? 'database') === 'manual' && filled($this->data['jabatan'] ?? null)) {
                            return $this->data['jabatan'];
                        }

                        return $this->data['jabatan_lampiran'] ?? 'Petugas Lapangan';
                    })
                    ->required()
                    ->maxLength(255)
                    ->helperText('Ditampilkan di kolom "BERTUGAS SEBAGAI" pada lampiran PDF dan halaman verifikasi QR.'),
            ])
            ->action(function (array $data): void {
                $merged = array_merge(
                    $data['lampiran_mitra_user_ids'] ?? [],
                    $data['lampiran_organik_user_ids'] ?? []
                );

                $this->data['lampiran_user_ids'] = collect($merged)
                    ->filter(fn (mixed $id): bool => is_scalar($id) && (int) $id > 0)
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                $this->data['jabatan_lampiran'] = filled($data['jabatan_lampiran'] ?? null)
                    ? (string) $data['jabatan_lampiran']
                    : 'Petugas Lapangan';
            });
    }

    protected function hasTerlampirSelected(Get $get): bool
    {
        $selectedIds = array_merge(
            $get('mitra_user_ids') ?? [],
            $get('pegawai_bps_user_ids') ?? []
        );

        return SuratTugas::containsTerlampirUserId($selectedIds);
    }

    protected function handleTerlampirSelectionChange(Get $get, Set $set): void
    {
        $isSelected = $this->hasTerlampirSelected($get);

        if ($isSelected && ! $this->wasTerlampirSelected) {
            $this->wasTerlampirSelected = true;
            $this->mountAction('selectLampiranUsers');

            return;
        }

        if (! $isSelected) {
            $this->wasTerlampirSelected = false;
            $set('lampiran_user_ids', []);
        }
    }

    public function create(): void
    {
        $data = $this->form->getState();

        // Merge & deduplicate user IDs from both Mitra and Pegawai BPS
        $mitraIds = $data['mitra_user_ids'] ?? [];
        $pegawaiIds = $data['pegawai_bps_user_ids'] ?? [];
        $userIds = array_values(array_unique(array_map('intval', array_merge($mitraIds, $pegawaiIds))));

        if (empty($userIds)) {
            Notification::make()
                ->title('Pilih minimal 1 pegawai dari Mitra atau Pegawai BPS')
                ->danger()
                ->send();
            return;
        }

        $lampiranUserIds = collect($data['lampiran_user_ids'] ?? [])
            ->filter(fn (mixed $id): bool => is_scalar($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $users = User::whereIn('id', $userIds)->get()->keyBy('id');
        $terlampirUserIds = $users
            ->filter(fn (User $user): bool => SuratTugas::isTerlampirUser($user))
            ->keys()
            ->all();
        $regularUserIds = array_values(array_diff($userIds, $terlampirUserIds));
        $canBypass = SuratTugas::canBypassOverlap(auth()->user());
        $abaikanValidasi = $canBypass && (bool) ($data['abaikan_validasi'] ?? false);
        $manualReason = trim((string) ($data['overlap_reason'] ?? ''));

        if ($abaikanValidasi && $manualReason === '') {
            throw ValidationException::withMessages([
                'data.overlap_reason' => 'Alasan Tumpang Tindih wajib diisi ketika mengizinkan tumpang tindih tanggal.',
            ]);
        }

        if (! empty($terlampirUserIds)) {
            if (empty($lampiranUserIds)) {
                Notification::make()
                    ->title('Pilih minimal 1 petugas lampiran untuk Surat Tugas Terlampir')
                    ->danger()
                    ->send();
                $this->mountAction('selectLampiranUsers');
                return;
            }

            if (! $abaikanValidasi) {
                $sameBatchConflicts = array_values(array_intersect($lampiranUserIds, $regularUserIds));
                if (! empty($sameBatchConflicts)) {
                    $conflictUser = $users->get($sameBatchConflicts[0]);
                    $conflictName = $conflictUser ? $conflictUser->name : 'Pegawai';
                    Notification::make()
                        ->title('Gagal membuat surat tugas')
                        ->body("Pegawai {$conflictName} tidak dapat dibuatkan Surat Tugas individu dan dimasukkan ke Lampiran sekaligus pada waktu yang sama.")
                        ->danger()
                        ->send();
                    return;
                }
            }
        }

        $settings = app(SystemSettings::class);
        $prefix = $settings->surat_prefix ?? 'B';
        $office = $settings->office_code ?? '33210';
        $klasifikasi = $data['kode_klasifikasi'];
        $year = Carbon::parse($data['tanggal'])->year;

        // Use custom starting number from user input
        $currentUrut = (int) $data['nomor_urut_mulai'] - 1;

        $sumberJabatan = $data['sumber_jabatan'] ?? 'database';
        $jabatanManual = $data['jabatan'] ?? '-';
        $jabatanLampiran = filled($data['jabatan_lampiran'] ?? null)
            ? (string) $data['jabatan_lampiran']
            : 'Petugas Lapangan';

        // Pre-load profiles to prevent N+1 queries inside the loop
        $profiles = ($sumberJabatan === 'database')
            ? UserProfile::whereIn('user_id', $userIds)->get()->keyBy('user_id')
            : collect();

        $softWarnings = [];

        try {
            DB::transaction(function () use ($userIds, $data, $settings, $klasifikasi, $year, &$currentUrut, $sumberJabatan, $jabatanManual, $jabatanLampiran, $profiles, $users, $terlampirUserIds, $lampiranUserIds, $abaikanValidasi, $manualReason, &$softWarnings) {
                $usedNumbers = array_flip(array_unique(array_merge(
                    SuratTugas::forYear($year)->lockForUpdate()->pluck('nomor_urut')->filter()->all(),
                    \App\Models\BlockedSuratTugasNumber::where('year', $year)->lockForUpdate()->pluck('nomor_urut')->all()
                )));

                $lampiranClassification = ['blocking' => null, 'soft' => null];
                if (! empty($terlampirUserIds)) {
                    $lampiranClassification = SuratTugas::classifyLampiranOverlap(
                        $lampiranUserIds,
                        $data['survey_id'] ?? null,
                        $data['waktu_mulai'] ?? null,
                        $data['waktu_selesai'] ?? null
                    );

                    if (! $abaikanValidasi && $lampiranClassification['blocking'] !== null) {
                        $overlapMsg = SuratTugas::formatOverlapMessage(
                            $lampiranClassification['blocking']['user']->name,
                            $lampiranClassification['blocking']['overlap']
                        );
                        throw new Exception("Overlap: {$overlapMsg}");
                    }
                }

                foreach ($userIds as $userId) {
                    $isTerlampir = in_array($userId, $terlampirUserIds, true);
                    $softOverlap = null;
                    $softUserName = null;

                    if ($isTerlampir) {
                        if ($lampiranClassification['soft'] !== null) {
                            $softOverlap = $lampiranClassification['soft']['overlap'];
                            $softUserName = $lampiranClassification['soft']['user']->name;
                        }
                    } else {
                        $classification = SuratTugas::classifyOverlap(
                            $userId,
                            $data['survey_id'] ?? null,
                            $data['waktu_mulai'] ?? null,
                            $data['waktu_selesai'] ?? null
                        );

                        if (! $abaikanValidasi && $classification['blocking'] !== null) {
                            $user = $users->get($userId);
                            $userName = $user ? $user->name : 'Pegawai';
                            $overlapMsg = SuratTugas::formatOverlapMessage($userName, $classification['blocking']);
                            throw new Exception("Overlap: {$overlapMsg}");
                        }

                        if ($classification['soft'] !== null) {
                            $softOverlap = $classification['soft'];
                            $user = $users->get($userId);
                            $softUserName = $user ? $user->name : 'Pegawai';
                        }
                    }

                    $recordOverlapReason = null;
                    if ($abaikanValidasi && $manualReason !== '') {
                        $recordOverlapReason = $manualReason;
                    } elseif ($softOverlap !== null) {
                        $recordOverlapReason = SuratTugas::formatSoftOverlapNote($softOverlap);
                        $softWarnings[] = "{$softUserName} ({$softOverlap->nomor_surat})";
                    }

                    $currentUrut++;
                    // Skip over already-used nomor_urut
                    while (isset($usedNumbers[$currentUrut])) {
                        $currentUrut++;
                    }
                    $usedNumbers[$currentUrut] = true;

                    $nomorSurat = SuratTugasNumberingService::formatNomorSurat($currentUrut, $klasifikasi, $year);

                    if ($isTerlampir) {
                        $jabatanPegawai = $sumberJabatan === 'manual' ? $jabatanManual : $jabatanLampiran;
                    } else {
                        $jabatanPegawai = $jabatanManual;
                        if ($sumberJabatan === 'database') {
                            $profile = $profiles->get($userId);
                            $jabatanPegawai = $profile && !empty($profile->jabatan) ? $profile->jabatan : '-';
                        }
                    }

                    $suratTugas = SuratTugas::create([
                        'user_id' => $userId,
                        'survey_id' => $data['survey_id'],
                        'nomor_surat' => $nomorSurat,
                        'nomor_urut' => $currentUrut,
                        'kode_klasifikasi' => $klasifikasi,
                        'jabatan' => $jabatanPegawai,
                        'keperluan' => $data['keperluan'],
                        'tempat_tugas' => $data['tempat_tugas'] ?? null,
                        'tanggal' => $data['tanggal'],
                        'waktu_mulai' => $data['waktu_mulai'],
                        'waktu_selesai' => $data['waktu_selesai'],
                        'signer_city' => $settings->cert_city,
                        'signer_name' => $settings->cert_signer_name,
                        'signer_nip' => $settings->cert_signer_nip,
                        'signer_title' => $settings->cert_signer_title,
                        'signer_signature_path' => $settings->cert_signer_signature_path,
                        'overlap_reason' => $recordOverlapReason,
                        'created_by' => auth()->id(),
                    ]);

                    if ($isTerlampir) {
                        $suratTugas->syncLampiranUsers($lampiranUserIds);
                    }
                }
            });

            if (! empty($softWarnings)) {
                $uniqueWarnings = array_values(array_unique($softWarnings));
                Notification::make()
                    ->title('Perhatian: Terdapat Surat Tugas Beririsan')
                    ->body('Sebagian pegawai memiliki ST periode panjang (>= '.SuratTugas::LONG_DURATION_THRESHOLD_DAYS.' hari) yang beririsan dan dicatat otomatis: '.implode(', ', $uniqueWarnings))
                    ->warning()
                    ->persistent()
                    ->send();
            }

            Notification::make()
                ->title('Berhasil membuat ' . count($userIds) . ' surat tugas')
                ->success()
                ->send();

            $this->redirect(SuratTugasResource::getUrl('index'));
        } catch (Exception $e) {
            $msg = $e->getMessage();
            $body = str_starts_with($msg, 'Overlap:')
                ? substr($msg, 9)
                : 'Terjadi kesalahan: Nomor surat duplikat atau data tidak valid. Silakan cek nomor urut dan coba lagi.';

            Notification::make()
                ->title('Gagal membuat surat tugas')
                ->body($body)
                ->danger()
                ->send();
        }
    }
}
