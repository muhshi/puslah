<?php

namespace App\Filament\Resources\SuratTugasResource\Support;

use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\DatePicker;
use Filament\Schemas\Components\Group;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use App\Models\BlockedSuratTugasNumber;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\SuratTugasNumberingService;
use App\Settings\SystemSettings;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SuratTugasFormFactory
{
    /**
     * Skema form pembuatan Surat Tugas dari nomor terblokir/reserved.
     * Digunakan bersama oleh ManageBlockedNumbers dan SkippedNumbersInfoWidget.
     */
    public static function getBlockedNumberFormSchema(?BlockedSuratTugasNumber $record = null, ?array $blockedOptions = null, ?int $defaultBlockedId = null): array
    {
        $schema = [];

        // Jika dipanggil dari Widget dengan multiple opsi nomor terblokir
        if ($blockedOptions !== null) {
            $schema[] = Select::make('blocked_id')
                ->label('Pilih Nomor Urut Terblokir')
                ->options($blockedOptions)
                ->default($defaultBlockedId)
                ->required()
                ->live();
        } elseif ($record !== null) {
            $preview = SuratTugasNumberingService::formatNomorSurat($record->nomor_urut, 'KP.650', $record->year);
            $schema[] = TextEntry::make('nomor_surat_info')
                ->label('Nomor Surat')
                ->state($preview);
        }

        $schema = array_merge($schema, [
            Select::make('survey_id')
                ->label('Kegiatan / Pelatihan (Opsional)')
                ->options(fn () => self::getActiveSurveyOptions())
                ->searchable()
                ->preload()
                ->live()
                ->afterStateUpdated(function (Set $set, $state) {
                    $set('user_id', null);
                    $set('lampiran_user_ids', []);
                    self::applySurveyDefaultsToForm($set, $state);
                }),

            Select::make('user_id')
                ->label('Pegawai yang Ditugaskan')
                ->options(function (Get $get) {
                    $surveyId = $get('survey_id');
                    if ($surveyId) {
                        return self::getSurveyParticipantOptions((int) $surveyId, enforceSingleConstraint: false);
                    }

                    return User::with('profile')->get()->mapWithKeys(function ($user) {
                        $jabatan = $user->profile->jabatan ?? '-';

                        return [$user->id => "{$user->name} ({$jabatan})"];
                    });
                })
                ->searchable()
                ->preload()
                ->live()
                ->required()
                ->afterStateUpdated(function (Set $set, $state) {
                    if (! SuratTugas::isTerlampirUserId($state)) {
                        $set('lampiran_user_ids', []);
                    }

                    if ($state) {
                        $profile = UserProfile::where('user_id', $state)->first();
                        if ($profile && $profile->jabatan) {
                            $set('jabatan', $profile->jabatan);
                        }
                    }
                }),

            self::makeLampiranUsersField(),

            TextInput::make('jabatan')
                ->label('Jabatan (Saat Tugas)')
                ->required()
                ->maxLength(255),

            TextInput::make('kode_klasifikasi')
                ->label('Klasifikasi')
                ->default('KP.650')
                ->required(),

            Textarea::make('keperluan')
                ->label('Keperluan')
                ->required(),

            TextInput::make('tempat_tugas')
                ->label('Tempat Tugas')
                ->maxLength(255),

            DatePicker::make('tanggal')
                ->label('Tanggal Surat')
                ->required()
                ->default(fn () => ($record && $record->year !== now()->year) ? Carbon::create($record->year, 12, 31) : now()),

            Group::make([
                DatePicker::make('waktu_mulai')
                    ->label('Mulai')
                    ->default(now()),
                DatePicker::make('waktu_selesai')
                    ->label('Selesai')
                    ->default(now()),
            ])->columns(2),

            ...self::makeOverlapBypassFields(),
        ]);

        return $schema;
    }

    /**
     * Komponen toggle izin tumpang tindih + alasan wajib untuk role berwenang.
     *
     * @return array<int, \Filament\Forms\Components\Component>
     */
    public static function makeOverlapBypassFields(): array
    {
        return [
            Toggle::make('abaikan_validasi')
                ->label('Izinkan Tumpang Tindih Tanggal')
                ->helperText('Tersedia untuk Admin, Kepala, Kasubag, dan Ketua Tim (wajib mengisi alasan). ST periode panjang (>= 30 hari) otomatis diizinkan dengan catatan.')
                ->default(false)
                ->live()
                ->visible(fn () => SuratTugas::canBypassOverlap(auth()->user())),
            Textarea::make('overlap_reason')
                ->label('Alasan Tumpang Tindih')
                ->placeholder('Contoh: Jadwal lapangan berbeda hari (Ubinan hanya saat panen)')
                ->rows(2)
                ->maxLength(500)
                ->visible(fn (Get $get) => (bool) $get('abaikan_validasi') && SuratTugas::canBypassOverlap(auth()->user()))
                ->required(fn (Get $get) => (bool) $get('abaikan_validasi') && SuratTugas::canBypassOverlap(auth()->user()))
                ->columnSpanFull(),
        ];
    }

    /**
     * Komponen multi-select daftar petugas lampiran untuk Surat Tugas "Terlampir".
     */
    public static function makeLampiranUsersField(): Select
    {
        return Select::make('lampiran_user_ids')
            ->label('Daftar Petugas Lampiran')
            ->multiple()
            ->searchable()
            ->preload()
            ->options(fn (Get $get, mixed $record = null) => self::getLampiranParticipantOptions(
                $get('survey_id') ? (int) $get('survey_id') : null,
                $record instanceof SuratTugas ? $record->id : null
            ))
            ->visible(fn (Get $get) => SuratTugas::isTerlampirUserId($get('user_id')))
            ->required(fn (Get $get, mixed $record = null) => SuratTugas::isTerlampirUserId($get('user_id'))
                && (! ($record instanceof SuratTugas)
                    || ! SuratTugas::isTerlampirUserId($record->user_id)
                    || $record->lampiranUsers()->exists()))
            ->helperText('Pilih petugas yang akan dicantumkan di halaman lampiran Surat Tugas.');
    }

    /**
     * Validasi bentrok tanggal anggota lampiran dengan prefix key `data.` untuk form Filament.
     *
     * @param  array<int, mixed>  $userIds
     *
     * @throws ValidationException
     */
    public static function validateLampiranOverlapsForForm(
        array $userIds,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): void {
        try {
            SuratTugas::validateLampiranOverlaps($userIds, $surveyId, $waktuMulai, $waktuSelesai, $excludeId);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(
                collect($e->errors())
                    ->mapWithKeys(fn (array $messages, string $key): array => ["data.{$key}" => $messages])
                    ->all()
            );
        }
    }

    /**
     * Daftar opsi kegiatan dan pelatihan aktif untuk dropdown Surat Tugas.
     *
     * @return array<int, string>
     */
    public static function getActiveSurveyOptions(?int $includeSurveyId = null, bool $onlyWithRemainingParticipants = false): array
    {
        $query = Survey::query()
            ->where(function ($outer) use ($includeSurveyId, $onlyWithRemainingParticipants) {
                $outer->where('is_active', true);

                if ($onlyWithRemainingParticipants) {
                    $outer->where(function ($eligible) {
                        $eligible->where('is_multiple', true)
                            ->orWhereHas('participants', function ($participants) {
                                $participants
                                    ->whereRaw('LOWER(users.name) NOT LIKE ?', ['%terlampir%'])
                                    ->whereRaw('LOWER(users.name) NOT LIKE ?', ['%lampiran%'])
                                    ->whereDoesntHave('suratTugas', function ($suratTugas) {
                                        $suratTugas->whereColumn('surat_tugas.survey_id', 'surveys.id');
                                    })
                                    ->whereDoesntHave('lampiranSuratTugas', function ($lampiranSuratTugas) {
                                        $lampiranSuratTugas->whereColumn('surat_tugas.survey_id', 'surveys.id');
                                    });
                            });
                    });
                }

                if ($includeSurveyId) {
                    $outer->orWhere('id', $includeSurveyId);
                }
            })
            ->orderByDesc('is_active')
            ->orderByDesc('created_at');

        return $query->get()
            ->mapWithKeys(fn (Survey $survey) => [$survey->id => $survey->selector_label])
            ->all();
    }

    /**
     * Daftar opsi peserta kegiatan/pelatihan (opsional filter role Organik/Mitra).
     *
     * @return array<int, string>
     */
    public static function getSurveyParticipantOptions(
        int $surveyId,
        ?string $userRole = null,
        bool $includeTerlampir = true,
        bool $enforceSingleConstraint = true,
    ): array {
        $survey = Survey::find($surveyId);
        $query = SurveyUser::where('survey_id', $surveyId);

        if ($userRole !== null) {
            $query->whereHas('user.roles', fn ($q) => $q->where('name', $userRole));
        }

        if ($enforceSingleConstraint && $survey && ! $survey->is_multiple) {
            $query->where(function ($q) use ($surveyId, $includeTerlampir) {
                if ($includeTerlampir) {
                    $q->whereHas('user', fn ($uq) => $uq->where(function ($nq) {
                        $nq->whereRaw('LOWER(name) LIKE ?', ['%terlampir%'])
                            ->orWhereRaw('LOWER(name) LIKE ?', ['%lampiran%']);
                    }))->orWhere(fn ($sub) => self::applyUnassignedSurveyConstraint($sub, $surveyId));
                } else {
                    self::applyUnassignedSurveyConstraint($q, $surveyId);
                }
            });
        }

        return $query->with('user.profile')
            ->get()
            ->filter(fn (SurveyUser $su) => $su->user !== null)
            ->mapWithKeys(fn (SurveyUser $su) => [$su->user_id => self::formatParticipantLabel($su, $survey)])
            ->all();
    }

    /**
     * Daftar opsi peserta untuk lampiran Surat Tugas (tanpa akun dummy Terlampir/Lampiran).
     *
     * @return array<int, string>
     */
    public static function getLampiranParticipantOptions(?int $surveyId, ?int $excludeSuratTugasId = null, ?string $userRole = null): array
    {
        if (! $surveyId) {
            return User::with('profile')
                ->whereRaw('LOWER(name) NOT LIKE ?', ['%terlampir%'])
                ->whereRaw('LOWER(name) NOT LIKE ?', ['%lampiran%'])
                ->when($userRole !== null, fn ($q) => $q->whereHas('roles', fn ($rq) => $rq->where('name', $userRole)))
                ->get()
                ->mapWithKeys(function (User $user): array {
                    $jabatan = $user->profile?->jabatan ?? '-';

                    return [$user->id => "{$user->name} ({$jabatan})"];
                })
                ->all();
        }

        $survey = Survey::find($surveyId);
        $query = SurveyUser::where('survey_id', $surveyId)
            ->whereHas('user', function ($uq) {
                $uq->whereRaw('LOWER(name) NOT LIKE ?', ['%terlampir%'])
                    ->whereRaw('LOWER(name) NOT LIKE ?', ['%lampiran%']);
            });

        if ($userRole !== null) {
            $query->whereHas('user.roles', fn ($q) => $q->where('name', $userRole));
        }

        if ($survey && ! $survey->is_multiple) {
            self::applyUnassignedSurveyConstraint($query, $surveyId, $excludeSuratTugasId);
        }

        return $query->with('user.profile')
            ->get()
            ->filter(fn (SurveyUser $su) => $su->user !== null)
            ->mapWithKeys(fn (SurveyUser $su) => [$su->user_id => self::formatParticipantLabel($su, $survey)])
            ->all();
    }

    private static function applyUnassignedSurveyConstraint($query, int $surveyId, ?int $excludeSuratTugasId = null): void
    {
        $query
            ->whereDoesntHave('user.suratTugas', function ($sq) use ($surveyId, $excludeSuratTugasId) {
                $sq->where('survey_id', $surveyId)
                    ->when($excludeSuratTugasId, fn ($q) => $q->where('id', '!=', $excludeSuratTugasId));
            })
            ->whereDoesntHave('user.lampiranSuratTugas', function ($lq) use ($surveyId, $excludeSuratTugasId) {
                $lq->where('surat_tugas.survey_id', $surveyId)
                    ->when($excludeSuratTugasId, fn ($q) => $q->where('surat_tugas.id', '!=', $excludeSuratTugasId));
            });
    }

    /**
     * Format label peserta beserta informasi peran & kelas bila kegiatan berupa Pelatihan.
     */
    public static function formatParticipantLabel(SurveyUser $surveyUser, ?Survey $survey = null): string
    {
        $jabatan = $surveyUser->user?->profile?->jabatan ?? '-';
        $label = "{$surveyUser->user?->name} ({$jabatan})";

        if ($survey?->is_pelatihan) {
            $details = array_filter([
                $surveyUser->role_pelatihan,
                $surveyUser->kelas,
            ]);

            if ($details !== []) {
                $label .= ' — '.implode(' · ', $details);
            }
        }

        return $label;
    }

    /**
     * Isi otomatis field keperluan, tanggal pelaksanaan, dan tempat tugas dari kegiatan/pelatihan terpilih.
     */
    public static function applySurveyDefaultsToForm(Set $set, mixed $surveyId, bool $includeTempatTugas = true): ?Survey
    {
        if (! $surveyId) {
            return null;
        }

        $survey = Survey::find($surveyId);
        if (! $survey) {
            return null;
        }

        $set('keperluan', "{$survey->name}");

        if ($survey->start_date) {
            $set('waktu_mulai', Carbon::parse($survey->start_date)->format('Y-m-d'));
        }

        if ($survey->end_date) {
            $set('waktu_selesai', Carbon::parse($survey->end_date)->format('Y-m-d'));
        }

        if ($includeTempatTugas && filled($survey->lokasi)) {
            $set('tempat_tugas', $survey->lokasi);
        }

        return $survey;
    }

    /**
     * Eksekusi pembuatan Surat Tugas dari nomor yang di-block dan hapus (release) status block-nya.
     *
     * @throws Exception
     */
    public static function createSuratTugasFromBlocked(BlockedSuratTugasNumber $record, array $data): SuratTugas
    {
        $settings = app(SystemSettings::class);
        $klasifikasi = $data['kode_klasifikasi'] ?? 'KP.650';
        $abaikanValidasi = (bool) ($data['abaikan_validasi'] ?? false) && SuratTugas::canBypassOverlap(auth()->user());
        $manualReason = trim((string) ($data['overlap_reason'] ?? ''));
        $lampiranIds = $data['lampiran_user_ids'] ?? [];
        $softWarningSummary = null;

        $suratTugas = DB::transaction(function () use ($record, $data, $settings, $klasifikasi, $abaikanValidasi, $manualReason, $lampiranIds, &$softWarningSummary) {
            $tanggalYear = Carbon::parse($data['tanggal'])->year;
            if ($tanggalYear !== (int) $record->year) {
                throw new Exception("Tahun tanggal surat ({$tanggalYear}) harus sama dengan tahun nomor terblokir ({$record->year}).");
            }

            if ($abaikanValidasi && $manualReason === '') {
                throw new Exception('Overlap: Alasan Tumpang Tindih wajib diisi ketika mengizinkan tumpang tindih tanggal.');
            }

            $softOverlap = null;
            $softUserName = null;

            if (SuratTugas::isTerlampirUserId($data['user_id'])) {
                $classification = SuratTugas::classifyLampiranOverlap(
                    $lampiranIds,
                    $data['survey_id'] ?? null,
                    $data['waktu_mulai'] ?? null,
                    $data['waktu_selesai'] ?? null
                );

                if (! $abaikanValidasi && $classification['blocking'] !== null) {
                    $overlapMsg = SuratTugas::formatOverlapMessage(
                        $classification['blocking']['user']->name,
                        $classification['blocking']['overlap']
                    );
                    throw new Exception("Overlap: {$overlapMsg}");
                }

                if ($classification['soft'] !== null) {
                    $softOverlap = $classification['soft']['overlap'];
                    $softUserName = $classification['soft']['user']->name;
                }
            } else {
                $classification = SuratTugas::classifyOverlap(
                    (int) $data['user_id'],
                    $data['survey_id'] ?? null,
                    $data['waktu_mulai'] ?? null,
                    $data['waktu_selesai'] ?? null
                );

                if (! $abaikanValidasi && $classification['blocking'] !== null) {
                    $user = User::find($data['user_id']);
                    $userName = $user ? $user->name : 'Pegawai ini';
                    $overlapMsg = SuratTugas::formatOverlapMessage($userName, $classification['blocking']);
                    throw new Exception("Overlap: {$overlapMsg}");
                }

                if ($classification['soft'] !== null) {
                    $softOverlap = $classification['soft'];
                    $user = User::find($data['user_id']);
                    $softUserName = $user ? $user->name : 'Pegawai';
                }
            }

            $recordOverlapReason = null;
            if ($abaikanValidasi && $manualReason !== '') {
                $recordOverlapReason = $manualReason;
            } elseif ($softOverlap !== null) {
                $recordOverlapReason = SuratTugas::formatSoftOverlapNote($softOverlap);
                $softWarningSummary = "{$softUserName} ({$softOverlap->nomor_surat})";
            }

            $nomorSurat = SuratTugasNumberingService::formatNomorSurat($record->nomor_urut, $klasifikasi, $record->year);

            // Cek apakah nomor_surat sudah ada
            if (SuratTugas::where('nomor_surat', $nomorSurat)->exists()) {
                throw new Exception("Nomor surat {$nomorSurat} sudah ada di database.");
            }

            $suratTugas = SuratTugas::create([
                'user_id' => $data['user_id'],
                'survey_id' => $data['survey_id'] ?? null,
                'nomor_surat' => $nomorSurat,
                'nomor_urut' => $record->nomor_urut,
                'kode_klasifikasi' => $klasifikasi,
                'jabatan' => $data['jabatan'],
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

            if (SuratTugas::isTerlampirUserId($data['user_id'])) {
                $suratTugas->syncLampiranUsers($lampiranIds);
            }

            // Release nomor yang di-block
            $record->delete();

            return $suratTugas;
        });

        if ($softWarningSummary !== null) {
            Notification::make()
                ->title('Perhatian: Terdapat Surat Tugas Beririsan')
                ->body('Pegawai memiliki ST periode panjang (>= '.SuratTugas::LONG_DURATION_THRESHOLD_DAYS." hari) yang beririsan dan dicatat otomatis: {$softWarningSummary}")
                ->warning()
                ->persistent()
                ->send();
        }

        return $suratTugas;
    }
}
