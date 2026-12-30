<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Utilities\Get;
use App\Models\Survey;
use Filament\Notifications\Notification;
use Carbon\Carbon;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Actions\Action;
use App\Models\DailyActivity;
use Throwable;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Radio;
use Exception;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\HtmlString;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Filament\Support\Enums\Width;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\EditAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\BulkAction;
use Illuminate\Database\Eloquent\Collection;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\LaporanPerjalananDinasResource\Pages\ListLaporanPerjalananDinas;
use App\Filament\Resources\LaporanPerjalananDinasResource\Pages\CreateLaporanPerjalananDinas;
use App\Filament\Resources\LaporanPerjalananDinasResource\Pages\EditLaporanPerjalananDinas;
use App\Filament\Resources\LaporanPerjalananDinasResource\Pages\ListLaporanPerjalananDinasActivities;
use App\Filament\Resources\LaporanPerjalananDinasResource\Pages;
use App\Models\LaporanPerjalananDinas;
use App\Models\SuratTugas;
use App\Models\User;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use PhpOffice\PhpWord\TemplateProcessor;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use App\Services\LpdExportService;
use App\Services\LpdAiService;

class LaporanPerjalananDinasResource extends Resource
{
    protected static ?string $model = LaporanPerjalananDinas::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-document-chart-bar';
    protected static string | \UnitEnum | null $navigationGroup = 'Surat & Laporan';
    protected static ?string $navigationLabel = 'Laporan Dinas';
    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;

        return $schema
            ->columns(1)
            ->components([
                Section::make('Pilih Pegawai, Survey & Surat Tugas')
                    ->columnSpanFull()
                    ->schema([
                    Select::make('user_id_temp')
                        ->label('Pegawai / Petugas')
                        ->searchable()
                        ->preload()
                        ->live()
                        ->visible(fn () => Auth::user()?->hasRole('super_admin') ?? false)
                        ->default(function () {
                            $stId = request()->query('surat_tugas_id');
                            if ($stId) {
                                return SuratTugas::find($stId)?->user_id;
                            }
                            return Auth::id();
                        })
                        ->formatStateUsing(fn (?LaporanPerjalananDinas $record) => $record?->suratTugas?->user_id ?? Auth::id())
                        ->options(function (?LaporanPerjalananDinas $record) {
                            return \App\Models\User::where('name', 'not like', '%Terlampir%')
                                ->whereHas('suratTugas')
                                ->pluck('name', 'id');
                        })
                        ->afterStateUpdated(function (Set $set) {
                            $set('survey_id_temp', null);
                            $set('surat_tugas_id', null);
                            $set('nomor_surat_tugas', '');
                            $set('tujuan', '');
                            $set('tanggal_kunjungan', null);
                        })
                        ->helperText('Super Admin: Default terisi akun Anda. Pilih pegawai lain jika ingin membuat LPD pegawai tersebut.'),

                    Select::make('survey_id_temp')
                        ->label('Survey')
                        ->searchable()
                        ->preload()
                        ->live()
                        ->default(function () {
                            $stId = request()->query('surat_tugas_id');
                            if ($stId) {
                                return SuratTugas::find($stId)?->survey_id;
                            }
                            return null;
                        })
                        ->formatStateUsing(fn (?LaporanPerjalananDinas $record) => $record?->suratTugas?->survey_id)
                        ->options(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;
                            $userId = $isSuperAdmin ? ($get('user_id_temp') ?? Auth::id()) : Auth::id();

                            $query = Survey::whereHas('suratTugas', function ($q) use ($userId) {
                                if ($userId) {
                                    $q->where('user_id', $userId);
                                } else {
                                    $q->whereHas('user', fn($u) => $u->where('name', 'not like', '%Terlampir%'));
                                }
                            });

                            return $query->pluck('name', 'id');
                        })
                        ->afterStateUpdated(function (Set $set, Get $get, $state) {
                            if ($state) {
                                $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;
                                $userId = $isSuperAdmin ? ($get('user_id_temp') ?? Auth::id()) : Auth::id();

                                $stQuery = SuratTugas::where('survey_id', $state);
                                if ($userId) {
                                    $stQuery->where('user_id', $userId);
                                }

                                $stList = $stQuery->get();
                                $st = $stList->first(fn ($item) => LaporanPerjalananDinas::canCreateLpd($item)) ?? $stList->first();

                                if ($st) {
                                    $set('surat_tugas_id', $st->id);
                                    $set('nomor_surat_tugas', $st->nomor_surat);
                                    $set('tujuan', $st->keperluan);
                                    $initialDate = LaporanPerjalananDinas::determineAvailableDate($st);
                                    $set('tanggal_kunjungan', $initialDate);

                                    if (!LaporanPerjalananDinas::canCreateLpd($st)) {
                                        $max = LaporanPerjalananDinas::getMaxLpdCount($st);
                                        $msg = $max === 1
                                            ? 'Surat Tugas ini memiliki rentang 1 hari dan laporannya sudah dibuat.'
                                            : "Semua kuota ({$max} hari) pada Surat Tugas ini sudah terisi LPD.";

                                        Notification::make()
                                            ->warning()
                                            ->title('Surat Tugas Sudah Selesai LPD')
                                            ->body($msg)
                                            ->send();
                                    }
                                } else {
                                    $set('surat_tugas_id', null);
                                    $set('nomor_surat_tugas', '');
                                    $set('tujuan', '');
                                    $set('tanggal_kunjungan', null);
                                }
                            } else {
                                $set('surat_tugas_id', null);
                                $set('nomor_surat_tugas', '');
                                $set('tujuan', '');
                                $set('tanggal_kunjungan', null);
                            }
                        })
                        ->helperText('Pilih survey untuk menyaring Surat Tugas'),

                    Select::make('surat_tugas_id')
                        ->label('Surat Tugas')
                        ->searchable()
                        ->live()
                        ->default(fn () => request()->query('surat_tugas_id'))
                        ->afterStateUpdated(function (Set $set, $state) {
                            if ($state) {
                                $st = SuratTugas::find($state);
                                if ($st) {
                                    $set('nomor_surat_tugas', $st->nomor_surat);
                                    $set('tujuan', $st->keperluan);
                                    $initialDate = LaporanPerjalananDinas::determineAvailableDate($st);
                                    $set('tanggal_kunjungan', $initialDate);

                                    if (!LaporanPerjalananDinas::canCreateLpd($st)) {
                                        $max = LaporanPerjalananDinas::getMaxLpdCount($st);
                                        $msg = $max === 1
                                            ? 'Surat Tugas ini memiliki rentang 1 hari dan laporannya sudah dibuat.'
                                            : "Semua kuota ({$max} hari) pada Surat Tugas ini sudah terisi LPD.";

                                        Notification::make()
                                            ->warning()
                                            ->title('Surat Tugas Sudah Selesai LPD')
                                            ->body($msg)
                                            ->send();
                                    }
                                }
                            } else {
                                $set('nomor_surat_tugas', '');
                                $set('tujuan', '');
                                $set('tanggal_kunjungan', null);
                            }
                        })
                        ->options(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;
                            $userId = $isSuperAdmin ? ($get('user_id_temp') ?? Auth::id()) : Auth::id();
                            $surveyId = $get('survey_id_temp');

                            $query = SuratTugas::with(['user', 'survey', 'laporanPerjalananDinas']);

                            if ($userId) {
                                $query->where('user_id', $userId);
                            } else {
                                $query->whereHas('user', fn($u) => $u->where('name', 'not like', '%Terlampir%'));
                            }

                            if ($surveyId) {
                                $query->where('survey_id', $surveyId);
                            }

                            return $query->get()->mapWithKeys(function ($st) use ($userId, $record) {
                                // Format tanggal/periode keberangkatan
                                $tglStr = '';
                                if ($st->waktu_mulai && $st->waktu_selesai) {
                                    $start = Carbon::parse($st->waktu_mulai);
                                    $end = Carbon::parse($st->waktu_selesai);
                                    if ($start->isSameDay($end)) {
                                        $tglStr = ' (' . $start->translatedFormat('d M Y') . ')';
                                    } else {
                                        $tglStr = ' (' . $start->translatedFormat('d M') . ' - ' . $end->translatedFormat('d M Y') . ')';
                                    }
                                } elseif ($st->tanggal) {
                                    $tglStr = ' (' . Carbon::parse($st->tanggal)->translatedFormat('d M Y') . ')';
                                }

                                $survey = $st->survey ? " [{$st->survey->name}]" : '';
                                $user = $st->user ? " - {$st->user->name}" : '';

                                $max = LaporanPerjalananDinas::getMaxLpdCount($st);
                                $currentLpdCount = $st->laporanPerjalananDinas
                                    ->when($record?->id, fn ($col) => $col->where('id', '!=', $record->id))
                                    ->count();

                                $lpdNote = " [{$currentLpdCount}/{$max} LPD]";

                                $statusNote = '';
                                if ($currentLpdCount >= $max) {
                                    $statusNote = ' ⚠️ (Sudah Selesai/Penuh)';
                                } elseif ($userId && !LaporanPerjalananDinas::determineAvailableDate($st, $record?->id)) {
                                    $statusNote = ' ⚠️ (Semua tgl bentrok LPD)';
                                }

                                return [$st->id => "{$st->nomor_surat}{$tglStr}{$survey}{$user}{$lpdNote}{$statusNote}"];
                            });
                        })
                        ->rules([
                            fn (?LaporanPerjalananDinas $record) => function (string $attribute, $value, Closure $fail) use ($record) {
                                if (!$value) {
                                    return;
                                }
                                $st = SuratTugas::find($value);
                                if (!$st) {
                                    return;
                                }
                                if (!LaporanPerjalananDinas::canCreateLpd($st, $record?->id)) {
                                    $max = LaporanPerjalananDinas::getMaxLpdCount($st);
                                    $currentCount = $st->laporanPerjalananDinas()
                                        ->when($record?->id, fn ($q) => $q->where('id', '!=', $record->id))
                                        ->count();

                                    if ($currentCount >= $max) {
                                        if ($max === 1) {
                                            $fail("Surat Tugas ini hanya memiliki rentang 1 hari dan sudah memiliki 1 laporan LPD. Tidak dapat menambah laporan lagi.");
                                        } else {
                                            $fail("Surat Tugas ini memiliki rentang {$max} hari dan sudah mencapai batas maksimal {$max} laporan LPD.");
                                        }
                                    } else {
                                        $fail("Semua tanggal pada rentang Surat Tugas ini sudah terisi oleh kegiatan LPD pegawai ini.");
                                    }
                                }
                            },
                        ])
                        ->required(),
                ])->columns($isSuperAdmin ? 3 : 2),

                Section::make('Data Laporan')
                    ->columnSpanFull()
                    ->schema([
                    TextInput::make('nomor_surat_tugas')
                        ->label('Nomor Surat Tugas')
                        ->disabled()
                        ->dehydrated()
                        ->default(function () {
                            $stId = request()->query('surat_tugas_id');
                            return $stId ? SuratTugas::find($stId)?->nomor_surat : null;
                        })
                        ->required(),

                    TextInput::make('tujuan')
                        ->label('Tujuan/Keperluan')
                        ->default(function () {
                            $stId = request()->query('surat_tugas_id');
                            return $stId ? SuratTugas::find($stId)?->keperluan : null;
                        })
                        ->required()
                        ->maxLength(255),

                    DatePicker::make('tanggal_kunjungan')
                        ->label('Tanggal Kunjungan')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->closeOnDateSelection()
                        ->minDate(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $stId = $get('surat_tugas_id') ?? request()->query('surat_tugas_id');
                            if (!$stId && $record) {
                                $stId = $record->surat_tugas_id;
                            }
                            if ($stId) {
                                $st = SuratTugas::with('survey')->find($stId);
                                if ($st) {
                                    $range = LaporanPerjalananDinas::getDateRangeForSuratTugas($st);
                                    return $range['start']?->toDateString();
                                }
                            }
                            return null;
                        })
                        ->maxDate(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $stId = $get('surat_tugas_id') ?? request()->query('surat_tugas_id');
                            if (!$stId && $record) {
                                $stId = $record->surat_tugas_id;
                            }
                            if ($stId) {
                                $st = SuratTugas::with('survey')->find($stId);
                                if ($st) {
                                    $range = LaporanPerjalananDinas::getDateRangeForSuratTugas($st);
                                    return $range['end']?->toDateString();
                                }
                            }
                            return null;
                        })
                        ->disabledDates(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $stId = $get('surat_tugas_id') ?? request()->query('surat_tugas_id');
                            $userId = null;
                            if ($stId) {
                                $userId = SuratTugas::find($stId)?->user_id;
                            }
                            if (!$userId) {
                                $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;
                                $userId = $isSuperAdmin ? ($get('user_id_temp') ?? Auth::id()) : Auth::id();
                            }

                            if (!$userId) {
                                return [];
                            }

                            return LaporanPerjalananDinas::getExistingDatesForUser($userId, $record?->id);
                        })
                        ->rules([
                            fn (Get $get, ?LaporanPerjalananDinas $record) => function (string $attribute, $value, Closure $fail) use ($get, $record) {
                                if (!$value) {
                                    return;
                                }

                                $stId = $get('surat_tugas_id') ?? request()->query('surat_tugas_id');
                                if (!$stId && $record) {
                                    $stId = $record->surat_tugas_id;
                                }

                                $st = $stId ? SuratTugas::with(['survey', 'user'])->find($stId) : null;
                                $userId = $st?->user_id;

                                if (!$userId) {
                                    $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;
                                    $userId = $isSuperAdmin ? ($get('user_id_temp') ?? Auth::id()) : Auth::id();
                                }

                                if (!$userId) {
                                    return;
                                }

                                // 1. Validasi tanggal harus berada di dalam rentang surat tugas
                                if ($st) {
                                    $range = LaporanPerjalananDinas::getDateRangeForSuratTugas($st);
                                    $dateVal = Carbon::parse($value)->startOfDay();

                                    if ($range['start'] && $dateVal->lt($range['start'])) {
                                        $fail("Tanggal kunjungan tidak boleh sebelum rentang surat tugas (" . $range['start']->translatedFormat('d F Y') . ").");
                                        return;
                                    }
                                    if ($range['end'] && $dateVal->gt($range['end'])) {
                                        $fail("Tanggal kunjungan tidak boleh setelah rentang surat tugas (" . $range['end']->translatedFormat('d F Y') . ").");
                                        return;
                                    }
                                }

                                // 2. Validasi duplikasi tanggal pada pegawai yang sama
                                $conflict = LaporanPerjalananDinas::getDuplicateForUser($userId, $value, $record?->id);
                                if ($conflict) {
                                    $userName = $st?->user?->name ?? \App\Models\User::find($userId)?->name ?? 'Pegawai';
                                    $tglFormatted = Carbon::parse($value)->translatedFormat('d F Y');
                                    $fail("Pegawai {$userName} sudah memiliki kegiatan LPD pada tanggal {$tglFormatted} (Surat Tugas: {$conflict->nomor_surat_tugas}). Satu tanggal hanya diperbolehkan untuk 1 kegiatan LPD.");
                                }
                            },
                        ])
                        ->default(function (Get $get) {
                            $stId = request()->query('surat_tugas_id') ?? $get('surat_tugas_id');
                            if ($stId) {
                                $st = SuratTugas::find($stId);
                                if ($st) {
                                    return LaporanPerjalananDinas::determineAvailableDate($st);
                                }
                            }
                            return null;
                        })
                        ->helperText(function (Get $get, ?LaporanPerjalananDinas $record) {
                            $stId = $get('surat_tugas_id') ?? request()->query('surat_tugas_id');
                            if (!$stId && $record) {
                                $stId = $record->surat_tugas_id;
                            }
                            if ($stId) {
                                $st = SuratTugas::with('survey')->find($stId);
                                if ($st) {
                                    $range = LaporanPerjalananDinas::getDateRangeForSuratTugas($st);
                                    if ($range['start'] && $range['end']) {
                                        $startStr = $range['start']->translatedFormat('d M Y');
                                        $endStr = $range['end']->translatedFormat('d M Y');
                                        $rentang = ($startStr === $endStr) ? $startStr : "{$startStr} s/d {$endStr}";
                                        $max = LaporanPerjalananDinas::getMaxLpdCount($st);
                                        $count = $st->laporanPerjalananDinas()->when($record?->id, fn ($q) => $q->where('id', '!=', $record->id))->count();
                                        return "Rentang surat tugas: {$rentang} ({$max} hari). LPD terisi: {$count}/{$max}. Satu tanggal hanya boleh untuk 1 LPD.";
                                    }
                                }
                            }
                            return 'Pilih tanggal kunjungan sesuai rentang tugas. Tanggal yang sudah memiliki LPD otomatis dinonaktifkan di kalender.';
                        })
                        ->required(),

                    RichEditor::make('uraian_kegiatan')
                        ->label('Uraian Kegiatan')
                        ->helperText('Gunakan format teks kronologis per jam. Klik "📥 Tarik Bukti Dukung Hari Ini" untuk mengimpor catatan lapangan harian Anda secara otomatis.')
                        ->hintActions([
                            Action::make('import_from_daily_activity')
                                ->label('📥 Tarik Bukti Dukung Hari Ini')
                                ->icon('heroicon-m-arrow-down-tray')
                                ->color('success')
                                ->action(function (Set $set, Get $get, LpdAiService $aiService) {
                                    $stId = $get('surat_tugas_id');
                                    $tgl = $get('tanggal_kunjungan');
                                    $userId = $get('user_id_temp') ?: Auth::id();

                                    if (!$stId || !$tgl) {
                                        Notification::make()
                                            ->warning()
                                            ->title('Lengkapi Pilihan Surat Tugas & Tanggal')
                                            ->body('Silakan pilih Surat Tugas dan Tanggal Kunjungan terlebih dahulu untuk menarik bukti dukung yang relevan.')
                                            ->send();
                                        return;
                                    }

                                    $st = SuratTugas::find($stId);
                                    $user = User::find($userId);

                                    $acts = DailyActivity::where('user_id', $userId)
                                        ->whereDate('activity_date', $tgl)
                                        ->where('surat_tugas_id', $stId)
                                        ->with('attachments')
                                        ->get();

                                    if ($acts->isEmpty()) {
                                        Notification::make()
                                            ->warning()
                                            ->title('Bukti Dukung Belum Tersedia')
                                            ->body('Tidak ditemukan catatan bukti dukung harian untuk Surat Tugas ini pada tanggal kunjungan terpilih.')
                                            ->send();
                                        return;
                                    }

                                    try {
                                        $actDate = Carbon::parse($tgl);
                                        $gen = $aiService->generateChronologicalFromActivities($acts, $st, $user, $actDate);

                                        $set('uraian_kegiatan', $gen['narasi']);
                                        if (!empty($gen['nama_pejabat']) && (empty($get('nama_pejabat')) || $get('nama_pejabat') === '-')) {
                                            $set('nama_pejabat', $gen['nama_pejabat']);
                                        }
                                        if (!empty($gen['desa_pejabat']) && empty($get('desa_pejabat'))) {
                                            $set('desa_pejabat', $gen['desa_pejabat']);
                                        }

                                        $totalPhotos = $acts->flatMap->attachments->count();
                                        Notification::make()
                                            ->success()
                                            ->title('Bukti Dukung Berhasil Ditarik! ✨')
                                            ->body("Telah disintesis dari {$acts->count()} catatan harian dan {$totalPhotos} foto dokumentasi menjadi narasi kronologis standar BPS.")
                                            ->send();
                                    } catch (Throwable $e) {
                                        Notification::make()
                                            ->danger()
                                            ->title('Gagal Menyintesis Bukti Dukung')
                                            ->body($e->getMessage())
                                            ->send();
                                    }
                                }),

                            Action::make('ai_generate')
                                ->label('✨ Bantu Tulis AI')
                                ->icon('heroicon-m-sparkles')
                                ->color('primary')
                                ->modalHeading('Asisten Penulisan Narasi LPD (AI Gemini)')
                                ->modalDescription('Cukup masukkan catatan singkat atau poin-poin kegiatan lapangan Anda. AI akan menyusunnya menjadi narasi resmi standar BPS berdasarkan contoh laporan dinas yang ada.')
                                ->modalSubmitActionLabel('Buat Narasi')
                                ->fillForm(fn (Get $get) => [
                                    'poin_kegiatan' => trim(strip_tags($get('uraian_kegiatan') ?? '')),
                                    'mode_pengisian' => 'replace',
                                ])
                                ->schema([
                                    Textarea::make('poin_kegiatan')
                                        ->label('Catatan Singkat / Poin Lapangan')
                                        ->placeholder('Contoh: jam 8 jalan ke morodemak jam 9 ketemu sekdes pak mufna\'am, lanjut briefing taskforce, cek RT dan wawancara warga yang terlewat, istirahat, lanjut lagi sampai sore balik kantor.')
                                        ->rows(4)
                                        ->required()
                                        ->helperText('Tulis kata kunci atau poin kegiatan. AI akan menyusunnya menjadi paragraf narasi dinas yang rapi dan mengalir lengkap dengan estimasi jam, istirahat, dan waktu tiba di kantor.'),
                                    Radio::make('mode_pengisian')
                                        ->label('Metode Pengisian')
                                        ->options([
                                            'replace' => 'Ganti teks Uraian Kegiatan',
                                            'append' => 'Tambahkan di bawah teks yang ada saat ini',
                                        ])
                                        ->default('replace')
                                        ->visible(fn (Get $get) => !empty(trim(strip_tags($get('uraian_kegiatan') ?? ''))))
                                        ->inline(),
                                ])
                                ->action(function (Set $set, Get $get, array $data, LpdAiService $aiService, Action $action) {
                                    try {
                                        $result = $aiService->generateNarasi([
                                            'surat_tugas_id' => $get('surat_tugas_id'),
                                            'tujuan' => $get('tujuan'),
                                            'tanggal_kunjungan' => $get('tanggal_kunjungan'),
                                            'nama_pejabat' => $get('nama_pejabat'),
                                            'desa_pejabat' => $get('desa_pejabat'),
                                            'user_id' => $get('user_id_temp') ?? Auth::id(),
                                            'catatan' => $data['poin_kegiatan'],
                                            'gaya' => 'paragraf',
                                        ]);

                                        if (($data['mode_pengisian'] ?? 'replace') === 'append') {
                                            $existing = $get('uraian_kegiatan') ?? '';
                                            $set('uraian_kegiatan', $existing . '<p></p>' . $result['narasi']);
                                        } else {
                                            $set('uraian_kegiatan', $result['narasi']);
                                        }

                                        if (!empty($result['nama_pejabat']) && empty($get('nama_pejabat'))) {
                                            $set('nama_pejabat', $result['nama_pejabat']);
                                        }
                                        if (!empty($result['desa_pejabat']) && empty($get('desa_pejabat'))) {
                                            $set('desa_pejabat', $result['desa_pejabat']);
                                        }

                                        Notification::make()
                                            ->title('Berhasil membuat narasi LPD dengan AI')
                                            ->success()
                                            ->send();
                                    } catch (Exception $e) {
                                        Notification::make()
                                            ->title('Gagal memproses AI')
                                            ->body($e->getMessage() . '. Catatan Anda tidak hilang dan tetap ada di jendela ini.')
                                            ->danger()
                                            ->persistent()
                                            ->send();

                                        $action->halt();
                                    }
                                }),
                        ])
                        ->required()
                        ->toolbarButtons([
                            'bold',
                            'italic',
                            'underline',
                            'strike',
                            'bulletList',
                            'orderedList',
                            'h2',
                            'h3',
                            'redo',
                            'undo',
                        ])
                        ->columnSpanFull(),

                    TextInput::make('nama_pejabat')
                        ->label('Nama Pejabat yang Dikunjungi')
                        ->maxLength(255),

                    TextInput::make('desa_pejabat')
                        ->label('Desa/Lokasi Pejabat')
                        ->maxLength(255),
                ])->columns(2),

                Section::make('Dokumentasi Foto')
                    ->columnSpanFull()
                    ->schema([
                    Repeater::make('fotos')
                        ->relationship('fotos')
                        ->schema([
                            FileUpload::make('file_path')
                                ->label('Foto')
                                ->image()
                                ->imageResizeMode('cover')
                                ->imageResizeTargetWidth('1280')
                                ->imageResizeTargetHeight('1280')
                                ->imageResizeUpscale(false)
                                ->directory('laporan-foto')
                                ->disk('public')
                                ->visibility('public')
                                ->maxSize(5120)
                                ->downloadable()
                                ->openable()
                                ->hintAction(
                                    Action::make('download_hint')
                                        ->label('Download Foto')
                                        ->icon('heroicon-o-arrow-down-tray')
                                        ->color('success')
                                        ->visible(fn ($state) => !empty($state))
                                        ->url(function ($state) {
                                            $path = is_array($state) ? (array_values($state)[0] ?? null) : $state;
                                            return $path ? url('/download/file?path=' . urlencode($path)) : null;
                                        }, shouldOpenInNewTab: false)
                                )
                                ->required(),

                            TextEntry::make('foto_actions')
                                ->hiddenLabel()
                                ->visible(fn (Get $get) => !empty($get('file_path')))
                                ->state(function (Get $get) {
                                    $path = $get('file_path');
                                    $val = is_array($path) ? (array_values($path)[0] ?? null) : $path;
                                    if (!$val) return null;
                                    $downloadUrl = e(url('/download/file?path=' . urlencode($val)));
                                    $viewUrl = e(Storage::disk('public')->url($val));

                                    return new HtmlString("
                                        <div class=\"flex items-center gap-2 -mt-2 mb-1\">
                                            <a href=\"{$downloadUrl}\" class=\"inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-white bg-emerald-600 hover:bg-emerald-500 rounded-lg shadow-sm transition\">
                                                <svg class=\"w-4 h-4\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3\"/></svg>
                                                Download Foto Ini
                                            </a>
                                            <a href=\"{$viewUrl}\" target=\"_blank\" class=\"inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-gray-700 dark:text-gray-200 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 rounded-lg transition\">
                                                <svg class=\"w-4 h-4\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14\"/></svg>
                                                Buka Tab Baru
                                            </a>
                                        </div>
                                    ");
                                }),

                            Textarea::make('keterangan')
                                ->label('Keterangan Foto')
                                ->rows(2),
                        ])
                        ->extraItemActions([
                            Action::make('downloadItem')
                                ->label('Download')
                                ->icon('heroicon-o-arrow-down-tray')
                                ->tooltip('Download Foto')
                                ->color('success')
                                ->visible(function (array $arguments, Repeater $component) {
                                    $itemData = $component->getRawItemState($arguments['item']);
                                    return !empty($itemData['file_path']);
                                })
                                ->url(function (array $arguments, Repeater $component) {
                                    $itemData = $component->getRawItemState($arguments['item']);
                                    $path = $itemData['file_path'] ?? null;
                                    $val = is_array($path) ? (array_values($path)[0] ?? null) : $path;
                                    return $val ? url('/download/file?path=' . urlencode($val)) : null;
                                }, shouldOpenInNewTab: false),
                        ])
                        ->reorderable('urutan')
                        ->collapsible()
                        ->itemLabel(fn(array $state): ?string => $state['keterangan'] ?? 'Foto')
                        ->defaultItems(0)
                        ->addActionLabel('Tambah Foto')
                        ->columnSpanFull(),
                ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function ($query) {
                $query->with(['suratTugas.survey', 'suratTugas.user']);

                $isSuperAdmin = Auth::user()?->hasRole('super_admin') ?? false;

                if (!$isSuperAdmin) {
                    $query->whereHas('suratTugas', function ($q) {
                        $q->where('user_id', Auth::id());
                    });
                }
            })
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('nomor_surat_tugas')
                    ->label('Nomor Surat')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('suratTugas.survey.name')
                    ->label('Survey')
                    ->wrap()
                    ->limit(50)
                    ->searchable(),
                TextColumn::make('suratTugas.user.name')
                    ->label('Nama Petugas')
                    ->searchable(),
                TextColumn::make('tanggal')
                    ->label('Tanggal Kunjungan')
                    ->getStateUsing(function (LaporanPerjalananDinas $record) {
                        $start = $record->suratTugas?->waktu_mulai;
                        $end = $record->suratTugas?->waktu_selesai;

                        if (!$start || !$end) {
                            return $record->tanggal_kunjungan?->format('d M Y');
                        }

                        $startDate = $start->format('d M Y');
                        $endDate = $end->format('d M Y');

                        if ($startDate === $endDate) {
                            return $startDate;
                        }

                        return $startDate . ' - ' . $endDate;
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query
                            ->join('surat_tugas', 'laporan_perjalanan_dinas.surat_tugas_id', '=', 'surat_tugas.id')
                            ->orderBy('surat_tugas.waktu_mulai', $direction)
                            ->select('laporan_perjalanan_dinas.*');
                    }),
                TextColumn::make('fotos_count')
                    ->counts('fotos')
                    ->label('Foto')
                    ->badge()
                    ->color(fn(int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->action(
                        Action::make('columnPhotos')
                            ->modalHeading(fn(LaporanPerjalananDinas $record) => 'Dokumentasi Foto (' . $record->nomor_surat_tugas . ')')
                            ->modalWidth(Width::FiveExtraLarge)
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel('Tutup')
                            ->modalContent(fn(LaporanPerjalananDinas $record) => view('filament.resources.laporan-perjalanan-dinas.photos-modal', [
                                'record' => $record,
                                'fotos' => $record->fotos()->orderBy('urutan')->get(),
                            ]))
                    ),
            ])
            ->filters([
                SelectFilter::make('survey')
                    ->relationship('suratTugas.survey', 'name')
                    ->label('Kegiatan')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('user')
                    ->relationship('suratTugas.user', 'name')
                    ->label('Nama Petugas')
                    ->searchable()
                    ->preload()
                    ->visible(fn () => Auth::user()?->hasRole('super_admin') ?? false),
            ])
            ->recordActions([
                Action::make('downloadWord')
                    ->label('Word')
                    ->icon('heroicon-o-document-text')
                    ->action(fn(LaporanPerjalananDinas $record) => app(LpdExportService::class)->downloadWord($record)),

                Action::make('photos')
                    ->label('Foto')
                    ->icon('heroicon-o-camera')
                    ->color('warning')
                    ->visible(fn(LaporanPerjalananDinas $record) => $record->fotos()->exists())
                    ->modalHeading(fn(LaporanPerjalananDinas $record) => 'Dokumentasi Foto (' . $record->nomor_surat_tugas . ')')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(fn(LaporanPerjalananDinas $record) => view('filament.resources.laporan-perjalanan-dinas.photos-modal', [
                        'record' => $record,
                        'fotos' => $record->fotos()->orderBy('urutan')->get(),
                    ])),

                EditAction::make(),
                Action::make('activities')
                    ->label('History')
                    ->icon('heroicon-o-clock')
                    ->color('info')
                    ->url(fn ($record) => LaporanPerjalananDinasResource::getUrl('activities', ['record' => $record])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('downloadBulk')
                        ->label('Download Semua (ZIP)')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('success')
                        ->action(fn(Collection $records) => app(LpdExportService::class)->downloadBulkZip($records)),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function processWordDocument(LaporanPerjalananDinas $record, $isBulk = false): ?array
    {
        return app(LpdExportService::class)->processWordDocument($record, $isBulk);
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
            'index' => ListLaporanPerjalananDinas::route('/'),
            'create' => CreateLaporanPerjalananDinas::route('/create'),
            'edit' => EditLaporanPerjalananDinas::route('/{record}/edit'),
            'activities' => ListLaporanPerjalananDinasActivities::route('/{record}/activities'),
        ];
    }
}
