<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SuratTugasResource\Pages\CreateBulkSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\CreateSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\EditSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugasActivities;
use App\Filament\Resources\SuratTugasResource\Pages\ManageBlockedNumbers;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Jobs\GenerateBulkSuratTugasZip;
use App\Models\BulkExportTask;
use App\Models\LaporanPerjalananDinas;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\SppdService;
use App\Services\SuratTugasNumberingService;
use App\Services\SuratTugasPdfService;
use App\Settings\SystemSettings;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Component as LivewireComponent;
use pxlrbt\FilamentExcel\Actions\ExportAction;
use pxlrbt\FilamentExcel\Actions\ExportBulkAction;
use pxlrbt\FilamentExcel\Columns\Column;
use pxlrbt\FilamentExcel\Exports\ExcelExport;

class SuratTugasResource extends Resource
{
    protected static ?string $model = SuratTugas::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Surat & Laporan';

    protected static ?string $navigationLabel = 'Surat Tugas';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Informasi Tugas')
                    ->columnSpanFull()
                    ->schema([
                    Group::make()->schema([
                        Select::make('survey_id')
                            ->label('Kegiatan / Pelatihan (Opsional)')
                            ->relationship(
                                'survey',
                                'name',
                                fn (Builder $query) => $query->orderByDesc('is_active')->orderByDesc('created_at')
                            )
                            ->getOptionLabelFromRecordUsing(fn (Survey $record) => $record->selector_label)
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function (Set $set, $state) {
                                // Reset user_id and lampiran_user_ids when survey changes
                                $set('user_id', null);
                                $set('lampiran_user_ids', []);
                                // Auto-fill keperluan, dates, and location if survey/pelatihan selected
                                if ($state) {
                                    $survey = SuratTugasFormFactory::applySurveyDefaultsToForm($set, $state);
                                    if (! $survey) {
                                        return;
                                    }

                                    // Checker for empty users
                                    $query = SurveyUser::where('survey_id', $state);
                                    if (! $survey->is_multiple) {
                                        $query->where(function ($q) use ($state) {
                                            $q->whereHas('user', function ($uq) {
                                                $uq->whereRaw('LOWER(name) LIKE ?', ['%terlampir%'])
                                                    ->orWhereRaw('LOWER(name) LIKE ?', ['%lampiran%']);
                                            })->orWhere(function ($sub) use ($state) {
                                                $sub->whereDoesntHave('user.suratTugas', function ($sq) use ($state) {
                                                    $sq->where('survey_id', $state);
                                                })->whereDoesntHave('user.lampiranSuratTugas', function ($lq) use ($state) {
                                                    $lq->where('surat_tugas.survey_id', $state);
                                                });
                                            });
                                        });
                                    }
                                    $hasParticipants = $query->exists();

                                    if (! $hasParticipants) {
                                        Notification::make()
                                            ->title('Semua petugas pada kegiatan/pelatihan ini sudah memiliki Surat Tugas.')
                                            ->warning()
                                            ->send();
                                    }
                                }
                            }),

                        Select::make('user_id')
                            ->label('Pegawai yang Ditugaskan')
                            ->relationship('user', 'name')
                            ->options(function (Get $get) {
                                $surveyId = $get('survey_id');

                                // If survey/pelatihan selected, filter by participants only
                                if ($surveyId) {
                                    return SuratTugasFormFactory::getSurveyParticipantOptions((int) $surveyId);
                                }

                                // If no survey, show all users
                                return User::with('profile')
                                    ->get()
                                    ->mapWithKeys(function ($user) {
                                        $jabatan = $user->profile->jabatan ?? '-';

                                        return [$user->id => "{$user->name} ({$jabatan})"];
                                    });
                            })
                            ->searchable()
                            ->preload()
                            ->live()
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
                            })
                            ->required(),

                        SuratTugasFormFactory::makeLampiranUsersField(),

                        TextInput::make('jabatan')
                            ->label('Jabatan (Saat Tugas)')
                            ->helperText('Otomatis diambil dari profil, bisa diedit jika perlu.')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('nomor_surat')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->default(function () {
                                // Calculate default number on load
                                $settings = app(SystemSettings::class);
                                $prefix = $settings->surat_prefix ?? 'B';
                                $office = $settings->office_code ?? '33210';

                                // Default uses current year since tanggal default is now()
                                $year = now()->year;
                                $max = SuratTugas::getNextNomorUrut($year) - 1;
                                $nextUrut = $max + 1;
                                $urut = str_pad($nextUrut, 4, '0', STR_PAD_LEFT);

                                $klasifikasi = 'KP.650';

                                return "{$prefix}-{$urut}/{$office}/{$klasifikasi}/{$year}";
                            })
                            ->readOnly()
                            ->helperText('Otomatis dibuat oleh sistem.'),

                        Hidden::make('kode_klasifikasi')
                            ->default('KP.650'),
                        Hidden::make('nomor_urut')
                            ->default(function () {
                                return SuratTugas::getNextNomorUrut(now()->year);
                            }),
                    ])->columns(1),

                    Group::make()->schema([
                        DatePicker::make('tanggal')
                            ->label('Tanggal Surat')
                            ->required()
                            ->default(now())
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state, ?SuratTugas $record) {
                                // Protect approved Surat Tugas from accidental nomor_surat mutation on date change
                                if ($record && $record->status === 'approved') {
                                    return;
                                }

                                // Only auto-assign next sequence on create, or if the year actually changed
                                if ($state) {
                                    $newYear = Carbon::parse($state)->year;
                                    $oldYear = $record?->tanggal ? Carbon::parse($record->tanggal)->year : null;

                                    if (! $record || $newYear !== $oldYear) {
                                        $next = SuratTugas::getNextNomorUrut($newYear);
                                        $set('nomor_urut', $next);
                                        self::updateNomorSurat($get, $set);

                                        if (! $record || ! $record->sppd) {
                                            $nextSppd = SuratTugas::getNextNomorUrutSppd($newYear);
                                            $set('nomor_urut_sppd', $nextSppd);
                                            self::updateNomorSppd($get, $set);
                                        }
                                    }
                                }
                            }),
                        DatePicker::make('waktu_mulai')
                            ->label('Mulai')
                            ->default(now()),
                        DatePicker::make('waktu_selesai')
                            ->label('Selesai')
                            ->default(now()),
                    ])->columns(1),

                    Textarea::make('keperluan')
                        ->required()
                        ->columnSpanFull(),

                    TextInput::make('tempat_tugas')
                        ->label('Tempat Tugas')
                        ->placeholder('Contoh: Kecamatan Demak')
                        ->maxLength(255)
                        ->columnSpanFull(),

                    ...SuratTugasFormFactory::makeOverlapBypassFields(),
                ])->columns(2),

                Section::make('Informasi SPPD')
                    ->columnSpanFull()
                    ->schema([
                    Toggle::make('is_sppd')
                        ->label('Memerlukan SPPD?')
                        ->default(false)
                        ->live(),

                    Group::make()->schema([
                        TextInput::make('nomor_sppd')
                            ->required()
                            ->maxLength(255)
                            ->unique(table: 'sppds', column: 'nomor_sppd', ignoreRecord: false, ignorable: fn (?SuratTugas $record) => $record?->sppd)
                            ->default(function () {
                                $year = now()->year;
                                $nextUrut = SuratTugas::getNextNomorUrutSppd($year);

                                return SppdService::formatNomorSppd($nextUrut, 'KP.650', $year);
                            })
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                if (preg_match('/^(?:[A-Za-z]+-)?0*(\d+)\//', (string) $state, $matches)) {
                                    $set('nomor_urut_sppd', (int) $matches[1]);
                                }
                            })
                            ->helperText('Otomatis di-generate saat disimpan.'),

                        Hidden::make('kode_klasifikasi_sppd')
                            ->default('KP.650'),

                        TextInput::make('nomor_urut_sppd')
                            ->label('No. Urut SPPD')
                            ->numeric()
                            ->default(function () {
                                return SuratTugas::getNextNomorUrutSppd(now()->year);
                            })
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set) {
                                self::updateNomorSppd($get, $set);
                            }),

                        Select::make('tingkat_perjalanan_dinas')
                            ->label('Tingkat Perjalanan Dinas')
                            ->options([
                                'A' => 'Tingkat A',
                                'B' => 'Tingkat B',
                                'C' => 'Tingkat C',
                            ])
                            ->default('C'),

                        TextInput::make('alat_angkutan')
                            ->label('Alat Angkutan')
                            ->default('Kendaraan Pribadi')
                            ->maxLength(255),

                        TextInput::make('mak')
                            ->label('Pembebanan Anggaran (MAK)')
                            ->default('054.01.GG.2902.006.005.A.524113')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Textarea::make('maksud_perjalanan')
                            ->label('Maksud Perjalanan Dinas')
                            ->default(fn (Get $get) => $get('keperluan'))
                            ->columnSpanFull(),

                        TextInput::make('tempat_berangkat')
                            ->label('Tempat Berangkat')
                            ->default('Demak')
                            ->maxLength(255),

                        TextInput::make('tempat_tujuan')
                            ->label('Tempat Tujuan')
                            ->placeholder('Kosongkan untuk mengikuti Tempat Tugas')
                            ->maxLength(255),
                    ])->columns(2)->visible(fn (Get $get) => $get('is_sppd')),
                ]),

                Section::make('Pejabat Penandatangan (Snapshot)')
                    ->columnSpanFull()
                    ->description('Data ini tersimpan di surat dan tidak akan berubah meski pengaturan sistem diganti.')
                    ->schema([
                        TextInput::make('signer_city')
                            ->label('Kota Penetapan')
                            ->default(fn () => app(SystemSettings::class)->cert_city)
                            ->readOnly(),
                        TextInput::make('signer_name')
                            ->label('Nama Pejabat')
                            ->default(fn () => app(SystemSettings::class)->cert_signer_name)
                            ->readOnly(),
                        TextInput::make('signer_nip')
                            ->label('NIP')
                            ->default(fn () => app(SystemSettings::class)->cert_signer_nip)
                            ->readOnly(),
                        Textarea::make('signer_title')
                            ->label('Jabatan Pejabat')
                            ->rows(3)
                            ->default(fn () => app(SystemSettings::class)->cert_signer_title)
                            ->readOnly()
                            ->columnSpanFull(),

                        // Hidden signature path
                        Hidden::make('signer_signature_path')
                            ->default(fn () => app(SystemSettings::class)->cert_signer_signature_path),
                    ])
                    ->collapsed() // Collapsed by default so it doesn't clutter
                    ->columns(3),

            ]);

    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nomor_surat')
                    ->searchable()
                    ->sortable()
                    ->wrap() // Allow wrapping for long numbers
                    ->width('18%'), // Explicit width suggestion
                TextColumn::make('survey.name')
                    ->label('Nama Survei')
                    ->searchable()
                    ->sortable()
                    ->limit(40) // Limit characters
                    ->tooltip(function (TextColumn $column): ?string {
                        return $column->getState();
                    })
                    ->wrap(), // Wrap if still long within limit
                TextColumn::make('user.name')
                    ->label('Pegawai')
                    ->searchable()
                    ->sortable()
                    ->limit(25)
                    ->description(fn (SuratTugas $record): ?string => $record->lampiran_users_count > 0 ? "{$record->lampiran_users_count} petugas terlampir" : null)
                    ->tooltip(function (TextColumn $column): ?string {
                        return $column->getState();
                    }),
                TextColumn::make('tanggal')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable()
                    ->description(function (SuratTugas $record): ?string {
                        if (! $record->waktu_mulai && ! $record->waktu_selesai) {
                            return null;
                        }
                        $periode = SuratTugasResource::formatPeriodeTugas($record->waktu_mulai, $record->waktu_selesai);

                        return "Tugas: {$periode}";
                    })
                    ->tooltip(function (SuratTugas $record): ?string {
                        if (! $record->waktu_mulai && ! $record->waktu_selesai) {
                            return null;
                        }

                        return 'Pelaksanaan Tugas: '.SuratTugasResource::formatPeriodeTugas($record->waktu_mulai, $record->waktu_selesai);
                    }),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    })
                    ->description(fn (SuratTugas $record): ?string => filled($record->overlap_reason) ? '⚠️ Beririsan (klik detail)' : null)
                    ->tooltip(fn (SuratTugas $record): ?string => filled($record->overlap_reason) ? 'Klik untuk melihat detail perbandingan survei & rentang tanggal beririsan' : null)
                    ->disabledClick(fn (SuratTugas $record): bool => blank($record->overlap_reason))
                    ->action(
                        Action::make('viewOverlapDetail')
                            ->modalHeading('Detail Irisan Jadwal Surat Tugas')
                            ->modalDescription('Perbandingan kegiatan dan rentang tanggal pelaksanaan yang saling beririsan.')
                            ->modalWidth('2xl')
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel('Tutup')
                            ->modalContent(fn (SuratTugas $record) => view(
                                'filament.resources.surat-tugas-resource.overlap-detail-modal',
                                [
                                    'record' => $record->loadMissing(['survey', 'user', 'lampiranUsers']),
                                    'overlaps' => $record->getOverlapDetails(),
                                ]
                            ))
                            ->disabled(fn (?SuratTugas $record): bool => $record ? blank($record->overlap_reason) : false)
                    )
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tahun')
                    ->label('Tahun')
                    ->options(function (): array {
                        $driver = (new SuratTugas)->getConnection()->getDriverName();
                        $expr = $driver === 'sqlite'
                            ? "CAST(strftime('%Y', tanggal) AS INTEGER) as year"
                            : 'YEAR(tanggal) as year';

                        $years = SuratTugas::query()
                            ->selectRaw($expr)
                            ->whereNotNull('tanggal')
                            ->distinct()
                            ->orderByDesc('year')
                            ->pluck('year')
                            ->map(fn ($y) => (int) $y)
                            ->all();

                        if (! in_array(now()->year, $years, true)) {
                            array_unshift($years, now()->year);
                        }

                        return array_combine($years, array_map('strval', $years));
                    })
                    ->default((string) now()->year)
                    ->placeholder('Semua Tahun')
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->forYear((int) $data['value']);
                    }),
                SelectFilter::make('survey_id')
                    ->label('Filter Kegiatan / Pelatihan')
                    ->relationship('survey', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Survey $record) => $record->selector_label)
                    ->searchable()
                    ->preload(),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'approved' => 'Approved',
                        'rejected' => 'Rejected',
                    ]),
                Filter::make('beririsan')
                    ->label('Hanya yang Beririsan')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('overlap_reason')->where('overlap_reason', '!=', '')),
            ])
            ->recordActions([
                Action::make('preview')
                    ->label('Preview')
                    ->icon('heroicon-o-eye')
                    ->visible(false)
                    ->color('info')
                    ->url(fn (SuratTugas $record) => route('surat-tugas.preview', $record->id))
                    ->openUrlInNewTab(),

                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(function (SuratTugas $record) {
                        return $record->status === 'pending' && auth()->user()->hasAnyRole(['super_admin', 'Kepala', 'Kasubag']);
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Persetujuan & Penerbitan TTE Surat Tugas')
                    ->modalDescription('Apakah Anda yakin menyetujui Surat Tugas ini? Tindakan ini akan mengesahkan dokumen secara elektronik.')
                    ->action(function (SuratTugas $record) {
                        $updateData = ['status' => 'approved'];
                        if (empty($record->hash)) {
                            $updateData['hash'] = Str::random(32);
                        }
                        $record->update($updateData);

                        Notification::make()
                            ->title('Surat Tugas Berhasil Disetujui')
                            ->body('Dokumen telah disahkan secara elektronik.')
                            ->success()
                            ->send();
                    }),
                Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color(fn (SuratTugas $record) => $record->status === 'approved' ? 'danger' : 'gray')
                    ->action(fn (SuratTugas $record) => app(SuratTugasPdfService::class)->downloadPdf($record)),

                Action::make('generate_sppd')
                    ->label('Buat SPPD')
                    ->icon('heroicon-o-plus-circle')
                    ->color('primary')
                    ->visible(fn (SuratTugas $record) => $record->sppd === null && auth()->user()->hasAnyRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'Pegawai']))
                    ->schema([
                        TextInput::make('nomor_sppd')
                            ->label('Nomor SPPD')
                            ->required()
                            ->maxLength(255)
                            ->unique(table: 'sppds', column: 'nomor_sppd', ignoreRecord: false)
                            ->default(function (SuratTugas $record) {
                                $year = Carbon::parse($record->tanggal)->year;
                                $nextUrut = SuratTugas::getNextNomorUrutSppd($year);

                                return SppdService::formatNomorSppd($nextUrut, 'KP.650', $year);
                            })
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                if (preg_match('/(?:B-)?0*(\d+)\//', $state, $matches)) {
                                    $set('nomor_urut_sppd', (int) $matches[1]);
                                }
                            }),
                        TextInput::make('nomor_urut_sppd')
                            ->label('No. Urut SPPD')
                            ->numeric()
                            ->required()
                            ->default(function (SuratTugas $record) {
                                return SuratTugas::getNextNomorUrutSppd(Carbon::parse($record->tanggal)->year);
                            })
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                if (blank($state)) {
                                    return;
                                }
                                $klasifikasi = $get('kode_klasifikasi_sppd') ?? 'KP.650';
                                $year = (int) ($get('tahun_sppd') ?? now()->year);
                                $set('nomor_sppd', SppdService::formatNomorSppd($state, $klasifikasi, $year));
                            }),
                        Hidden::make('kode_klasifikasi_sppd')->default('KP.650'),
                        Hidden::make('tahun_sppd')->default(fn (SuratTugas $record) => Carbon::parse($record->tanggal)->year),
                        Select::make('tingkat_perjalanan_dinas')
                            ->label('Tingkat Perjalanan Dinas')
                            ->options([
                                'A' => 'Tingkat A',
                                'B' => 'Tingkat B',
                                'C' => 'Tingkat C',
                            ])
                            ->default('C')
                            ->required(),
                        TextInput::make('alat_angkutan')
                            ->label('Alat Angkutan')
                            ->default('Kendaraan Pribadi')
                            ->maxLength(255)
                            ->required(),
                        TextInput::make('mak')
                            ->label('Pembebanan Anggaran (MAK)')
                            ->default('054.01.GG.2902.006.005.A.524113')
                            ->maxLength(255)
                            ->required(),
                        TextInput::make('biaya_transport')
                            ->label('Biaya Transport (Rp)')
                            ->numeric()
                            ->default(170000)
                            ->required(),
                        Textarea::make('maksud_perjalanan')
                            ->label('Maksud Perjalanan Dinas')
                            ->default(fn (SuratTugas $record) => "Transport lokal dalam rangka {$record->keperluan}")
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('tempat_berangkat')
                            ->label('Tempat Berangkat')
                            ->default('Demak')
                            ->maxLength(255)
                            ->required(),
                        TextInput::make('tempat_tujuan')
                            ->label('Tempat Tujuan')
                            ->default(fn (SuratTugas $record) => $record->tempat_tugas)
                            ->maxLength(255)
                            ->required(),
                    ])
                    ->action(function (SuratTugas $record, array $data) {
                        app(SppdService::class)->createSppd($record, $data);
                        Notification::make()->title('SPPD Berhasil Dibuat')->success()->send();
                    }),
                Action::make('word_sppd')
                    ->label('Cetak SPPD')
                    ->icon('heroicon-o-document-text')
                    ->color('success')
                    ->visible(fn (SuratTugas $record) => $record->sppd !== null)
                    ->action(fn (SuratTugas $record) => app(SppdService::class)->downloadWord($record)),
                Action::make('generate_lpd')
                    ->label('Buat LPD')
                    ->icon('heroicon-o-document-plus')
                    ->color('info')
                    ->visible(fn (SuratTugas $record) => LaporanPerjalananDinas::canCreateLpd($record)
                        && (auth()->user()?->can('Create:LaporanPerjalananDinas') ?? false))
                    ->url(fn (SuratTugas $record) => LaporanPerjalananDinasResource::getUrl('create', ['surat_tugas_id' => $record->id])),
                Action::make('view_lpd')
                    ->label(function (SuratTugas $record) {
                        $count = $record->laporan_perjalanan_dinas_count ?? $record->laporanPerjalananDinas->count();
                        $max = LaporanPerjalananDinas::getMaxLpdCount($record);
                        if ($max > 1) {
                            return "Lihat LPD ({$count}/{$max})";
                        }

                        return 'Lihat LPD';
                    })
                    ->icon('heroicon-o-document-check')
                    ->color('success')
                    ->visible(fn (SuratTugas $record) => ($record->laporan_perjalanan_dinas_count ?? $record->laporanPerjalananDinas->count()) > 0)
                    ->url(function (SuratTugas $record) {
                        $lpds = $record->laporanPerjalananDinas;
                        if ($lpds->count() === 1) {
                            return LaporanPerjalananDinasResource::getUrl('edit', ['record' => $lpds->first()->id]);
                        }

                        return LaporanPerjalananDinasResource::getUrl('index', [
                            'tableFilters' => [
                                'survey' => ['value' => $record->survey_id],
                            ],
                        ]);
                    }),
                EditAction::make(),
                Action::make('activities')
                    ->label('History')
                    ->icon('heroicon-o-clock')
                    ->color('info')
                    ->url(fn ($record) => SuratTugasResource::getUrl('activities', ['record' => $record])),
            ])
            ->headerActions([
                ExportAction::make()
                    ->exports([
                        ExcelExport::make()
                            ->fromTable()
                            ->withFilename('Surat_Tugas_'.date('Y-m-d'))
                            ->withColumns([
                                Column::make('nomor_surat'),
                                Column::make('user.name')->heading('Pegawai'),
                                Column::make('jabatan')->heading('Jabatan'),
                                Column::make('survey.name')->heading('Survei'),
                                Column::make('tanggal'),
                                Column::make('keperluan'),
                                Column::make('tempat_tugas'),
                                Column::make('waktu_mulai'),
                                Column::make('waktu_selesai'),
                            ]),
                    ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('approveBulk')
                        ->label('Approve Selected')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn () => auth()->user()->hasAnyRole(['super_admin', 'Kepala', 'Kasubag']))
                        ->requiresConfirmation()
                        ->action(function (Collection $records) {
                            $count = 0;
                            foreach ($records as $record) {
                                if ($record->status !== 'approved') {
                                    $updateData = ['status' => 'approved'];
                                    if (empty($record->hash)) {
                                        $updateData['hash'] = Str::random(32);
                                    }
                                    $record->update($updateData);
                                    $count++;
                                }
                            }

                            Notification::make()
                                ->title('Berhasil Disetujui')
                                ->body("{$count} surat tugas telah di-approve & disahkan secara elektronik.")
                                ->success()
                                ->send();
                        }),
                    BulkAction::make('generateSppdBulk')
                        ->label('Buat SPPD')
                        ->icon('heroicon-o-document-plus')
                        ->color('primary')
                        ->visible(fn () => auth()->user()->hasAnyRole(['super_admin', 'Kepala', 'Kasubag', 'Operator', 'Ketua Tim', 'Pegawai']))
                        ->schema([
                            TextInput::make('nomor_urut_sppd_mulai')
                                ->label('Nomor Urut Mulai')
                                ->numeric()
                                ->required()
                                ->default(function () {
                                    return SuratTugas::getNextNomorUrutSppd(now()->year);
                                })
                                ->helperText('Nomor urut akan di-increment otomatis untuk setiap SPPD dari angka ini.'),
                            TextInput::make('format_nomor_sppd')
                                ->label('Format Nomor SPPD')
                                ->required()
                                ->default(fn () => SppdService::formatNomorSppdTemplate('KP.650', now()->year))
                                ->helperText(fn () => 'Gunakan {urut} di mana nomor urut akan disisipkan (contoh: '.SppdService::formatNomorSppdTemplate('KP.650', now()->year).')'),
                            Select::make('tingkat_perjalanan_dinas')
                                ->label('Tingkat Perjalanan Dinas')
                                ->options([
                                    'A' => 'Tingkat A',
                                    'B' => 'Tingkat B',
                                    'C' => 'Tingkat C',
                                ])
                                ->default('C')
                                ->required(),
                            TextInput::make('alat_angkutan')
                                ->label('Alat Angkutan')
                                ->default('Kendaraan Pribadi')
                                ->maxLength(255)
                                ->required(),
                            TextInput::make('mak')
                                ->label('Pembebanan Anggaran (MAK)')
                                ->default('054.01.GG.2902.006.005.A.524113')
                                ->maxLength(255)
                                ->required(),
                            TextInput::make('biaya_transport')
                                ->label('Biaya Transport (Rp)')
                                ->numeric()
                                ->default(170000)
                                ->required(),
                            Textarea::make('maksud_perjalanan')
                                ->label('Maksud Perjalanan Dinas (Opsional, kosongkan untuk default otomatis)')
                                ->columnSpanFull(),
                            TextInput::make('tempat_berangkat')
                                ->label('Tempat Berangkat')
                                ->default('Demak')
                                ->maxLength(255)
                                ->required(),
                            TextInput::make('tempat_tujuan')
                                ->label('Tempat Tujuan (Kosongkan jika mengikuti Surat Tugas)')
                                ->maxLength(255),
                        ])
                        ->action(function (Collection $records, array $data) {
                            $count = app(SppdService::class)->generateBulkSppd($records, $data);

                            Notification::make()
                                ->title('Berhasil!')
                                ->body("{$count} SPPD baru telah di-generate.")
                                ->success()
                                ->send();
                        }),
                    BulkAction::make('syncPejabatBulk')
                        ->label('Update Pejabat Terpilih')
                        ->icon('heroicon-o-arrow-path')
                        ->color('warning')
                        ->visible(fn () => auth()->user()->hasAnyRole(['super_admin', 'Kepala', 'Kasubag']))
                        ->requiresConfirmation()
                        ->action(function (Collection $records) {
                            $settings = app(SystemSettings::class);
                            $records->each(function ($record) use ($settings) {
                                $record->update([
                                    'signer_name' => $settings->cert_signer_name,
                                    'signer_nip' => $settings->cert_signer_nip,
                                    'signer_title' => $settings->cert_signer_title,
                                    'signer_city' => $settings->cert_city,
                                    'signer_signature_path' => $settings->cert_signer_signature_path,
                                ]);
                            });

                            Notification::make()
                                ->title('Berhasil!')
                                ->body("Data pejabat pada {$records->count()} surat tugas telah diperbarui ke pengaturan terbaru.")
                                ->success()
                                ->send();
                        }),
                    ExportBulkAction::make(),
                    BulkAction::make('downloadBulk')
                        ->label('Download Semua (ZIP)')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('success')
                        ->action(function (Collection $records, LivewireComponent $livewire) {
                            $settings = app(SystemSettings::class);
                            $templatePath = $settings->surat_tugas_template_path;

                            if (! $templatePath || ! file_exists(storage_path('app/public/'.$templatePath))) {
                                Notification::make()
                                    ->title('Template belum diupload di Pengaturan Sistem')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            static::dispatchBulkExport($records, BulkExportTask::TYPE_WORD, $livewire);
                        }),
                    BulkAction::make('downloadPdfBulk')
                        ->label('Download PDF (Gabungan)')
                        ->icon('heroicon-o-document-arrow-down')
                        ->color('danger')
                        ->modalHeading(function (Collection $records) {
                            $pendingCount = $records->where('status', '!=', 'approved')->count();
                            if ($pendingCount > 0) {
                                return "⚠️ {$pendingCount} surat tugas belum di-approve";
                            }

                            return 'Download PDF';
                        })
                        ->modalDescription(function (Collection $records) {
                            $pendingCount = $records->where('status', '!=', 'approved')->count();
                            if ($pendingCount > 0) {
                                return "Ada {$pendingCount} surat tugas yang belum di-approve. PDF yang belum approved tidak akan memiliki QR Code. Tetap download?";
                            }

                            return "Download {$records->count()} surat tugas sebagai satu file PDF gabungan?";
                        })
                        ->requiresConfirmation()
                        ->action(function (Collection $records, LivewireComponent $livewire) {
                            static::dispatchBulkExport($records, BulkExportTask::TYPE_PDF, $livewire);
                        }),
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort(fn (Builder $query, string $direction): Builder => $query->orderByYearAndNumber($direction), 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['user.profile', 'survey', 'sppd', 'laporanPerjalananDinas'])
            ->withCount(['laporanPerjalananDinas', 'lampiranUsers']);

        /** @var User $user */
        $user = auth()->user();

        if ($user && ! $user->hasRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'viewer'])) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuratTugas::route('/'),
            'create' => CreateSuratTugas::route('/create'),
            'create-bulk' => CreateBulkSuratTugas::route('/create-bulk'),
            'manage-blocked-numbers' => ManageBlockedNumbers::route('/manage-blocked-numbers'),
            'edit' => EditSuratTugas::route('/{record}/edit'),
            'activities' => ListSuratTugasActivities::route('/{record}/activities'),
        ];
    }

    protected static function updateNomorSurat(Get $get, Set $set): void
    {
        $nomor = SuratTugasNumberingService::formatNomorSurat(
            $get('nomor_urut') ?? 0,
            $get('kode_klasifikasi') ?? 'KP.650',
            $get('tanggal') ? Carbon::parse($get('tanggal'))->year : now()->year
        );
        $set('nomor_surat', $nomor);
    }

    public static function formatPeriodeTugas($mulai, $selesai): string
    {
        return SuratTugasPdfService::formatPeriodeTugas($mulai, $selesai);
    }

    protected static function updateNomorSppd(Get $get, Set $set): void
    {
        $urut = $get('nomor_urut_sppd');
        if (blank($urut)) {
            return;
        }

        $nomor = SppdService::formatNomorSppd(
            $urut,
            $get('kode_klasifikasi_sppd') ?? 'KP.650',
            $get('tanggal') ? Carbon::parse($get('tanggal'))->year : now()->year
        );
        $set('nomor_sppd', $nomor);
    }

    public static function terbilang($angka): string
    {
        return SppdService::terbilang($angka);
    }

    private static function dispatchBulkExport(Collection $records, string $type, LivewireComponent $livewire): void
    {
        if ($records->isEmpty()) {
            return;
        }

        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $ids = $records->pluck('id')->values()->all();

        $task = BulkExportTask::create([
            'user_id' => (int) $userId,
            'type' => $type,
            'status' => BulkExportTask::STATUS_QUEUED,
            'total_records' => count($ids),
            'processed_records' => 0,
            'progress_percent' => 0,
            'current_stage' => 'Menunggu worker antrean...',
            'record_ids' => $ids,
        ]);

        GenerateBulkSuratTugasZip::dispatch($ids, $type, (int) $userId, $task->id);

        $livewire->dispatch('bulk-export-started', taskId: $task->id);
    }
}
