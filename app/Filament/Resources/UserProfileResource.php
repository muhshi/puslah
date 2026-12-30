<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserProfileResource\Pages\CreateUserProfile;
use App\Filament\Resources\UserProfileResource\Pages\EditUserProfile;
use App\Filament\Resources\UserProfileResource\Pages\ListUserProfiles;
use App\Models\UserProfile;
use App\Services\SipetraProfileSyncService;
use App\Services\SipetraUserDataService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UserProfileResource extends Resource
{
    protected static ?string $model = UserProfile::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static string|\UnitEnum|null $navigationGroup = 'Pengaturan & Akses';

    protected static ?string $navigationLabel = 'Profil Pengguna';

    protected static ?int $navigationSort = 1;

    public static function getSipetraUserEditUrl(?UserProfile $record): string
    {
        $base = rtrim((string) config('services.sipetra.base_url', 'https://bpsdemak.com'), '/');
        $sipetraId = $record?->user?->sipetra_id;

        return $sipetraId
            ? "{$base}/admin/users/{$sipetraId}/edit"
            : "{$base}/admin/users";
    }

    public static function form(Schema $schema): Schema
    {
        $isSsotLinked = fn (?UserProfile $record): bool => filled($record?->user?->sipetra_id);

        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Profil Pengguna')
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Identitas & Kepegawaian')
                            ->icon('heroicon-o-identification')
                            ->schema([
                                Section::make('Foto & Identitas Utama')
                                    ->description('Data identitas utama dan kepegawaian yang disinkronkan dari SIPETRA (SSOT).')
                                    ->schema([
                                        FileUpload::make('avatar_path')
                                            ->label('Foto Profil')
                                            ->avatar()
                                            ->image()
                                            ->directory('avatars')
                                            ->disk('public')
                                            ->visibility('public')
                                            ->imageEditor()
                                            ->maxSize(2048)
                                            ->downloadable()
                                            ->openable()
                                            ->disabled($isSsotLinked)
                                            ->columnSpanFull()
                                            ->helperText('JPG/PNG, maks 2MB'),
                                        Select::make('user_id')
                                            ->label('Akun User')
                                            ->relationship('user', 'name')
                                            ->disabled(fn (?UserProfile $record): bool => $record !== null)
                                            ->required(),
                                        TextInput::make('full_name')
                                            ->label('Nama Lengkap')
                                            ->disabled($isSsotLinked)
                                            ->required(),
                                        TextInput::make('nickname')
                                            ->label('Nama Panggilan (Lokal DINAMIT)'),
                                        Select::make('employment_status')
                                            ->label('Status Kepegawaian')
                                            ->options([
                                                'aktif' => 'Aktif',
                                                'nonaktif' => 'Nonaktif',
                                            ])
                                            ->default('aktif')
                                            ->disabled($isSsotLinked)
                                            ->required(),
                                    ])
                                    ->columns(2),

                                Section::make('Data Kepegawaian BPS')
                                    ->schema([
                                        TextInput::make('nip')
                                            ->label('NIP Baru (18 Digit)')
                                            ->maxLength(50)
                                            ->disabled($isSsotLinked)
                                            ->helperText('Khusus Pegawai BPS'),
                                        TextInput::make('old_nip')
                                            ->label('NIP Lama (9 Digit)')
                                            ->maxLength(50)
                                            ->disabled($isSsotLinked),
                                        TextInput::make('jabatan')
                                            ->label('Jabatan')
                                            ->disabled($isSsotLinked)
                                            ->maxLength(100),
                                        TextInput::make('pangkat_golongan')
                                            ->label('Pangkat/Golongan')
                                            ->maxLength(100)
                                            ->disabled($isSsotLinked)
                                            ->helperText('Contoh: Penata Muda Tingkat 1 / IIIb'),
                                    ])
                                    ->columns(2),
                            ]),

                        Tab::make('Biodata & Kontak')
                            ->icon('heroicon-o-phone')
                            ->schema([
                                Section::make('Data Pribadi & Alamat')
                                    ->schema([
                                        TextInput::make('birth_place')
                                            ->label('Tempat Lahir')
                                            ->disabled($isSsotLinked),
                                        DatePicker::make('birth_date')
                                            ->label('Tanggal Lahir')
                                            ->disabled($isSsotLinked),
                                        Select::make('gender')
                                            ->label('Jenis Kelamin')
                                            ->options([
                                                'L' => 'Laki-laki',
                                                'P' => 'Perempuan',
                                            ])
                                            ->disabled($isSsotLinked),
                                        TextInput::make('phone')
                                            ->label('No. HP / WA')
                                            ->disabled($isSsotLinked)
                                            ->tel(),
                                        Textarea::make('address')
                                            ->label('Alamat')
                                            ->disabled($isSsotLinked)
                                            ->rows(3)
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2),
                            ]),

                        Tab::make('Integrasi SIPETRA (SSOT)')
                            ->icon('heroicon-o-arrow-path')
                            ->schema([
                                Section::make('Status Tautan & Data Live SIPETRA')
                                    ->description('Data identitas, kepegawaian, kontak, NIK, dan rekening bank bersumber dari SIPETRA. Gunakan tombol "Kelola di SIPETRA (SSOT)" di kanan atas untuk mengedit data pegawai ini di SIPETRA.')
                                    ->schema([
                                        Placeholder::make('sipetra_email')
                                            ->label('Email Akun')
                                            ->content(fn (?UserProfile $record): string => $record?->user?->email ?: '-'),
                                        Placeholder::make('sipetra_id_info')
                                            ->label('SIPETRA ID')
                                            ->content(fn (?UserProfile $record): string => $record?->user?->sipetra_id ? (string) $record->user->sipetra_id : 'Belum terhubung SSO'),
                                        Placeholder::make('sipetra_bank_nik')
                                            ->label('NIK & Rekening Bank (Live SIPETRA)')
                                            ->content(function (?UserProfile $record): string {
                                                if (! $record?->user) {
                                                    return '-';
                                                }
                                                $rows = app(SipetraUserDataService::class)->fetchForUsers(collect([$record->user]));
                                                $row = $rows[$record->user->id] ?? null;
                                                if (! $row) {
                                                    return 'Tidak tersedia / koneksi SIPETRA tidak aktif';
                                                }
                                                $nik = $row->nik ?: '-';
                                                $bank = trim(($row->nama_bank ?? '').' '.($row->nomor_rekening ?? ''));
                                                $pemilik = $row->nama_pemilik_rekening ? " (a.n. {$row->nama_pemilik_rekening})" : '';

                                                return "NIK: {$nik} | Bank: ".($bank !== '' ? $bank.$pemilik : '-');
                                            })
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('avatar_url')
                    ->label('Foto')
                    ->getStateUsing(fn (UserProfile $record): ?string => $record->user?->getFilamentAvatarUrl())
                    ->imageHeight(48)
                    ->imageWidth(48)
                    ->circular(),

                TextColumn::make('full_name')
                    ->label('Nama Lengkap')
                    ->searchable(),

                TextColumn::make('user.email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('nickname')
                    ->label('Panggilan')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('gender')
                    ->label('JK')
                    ->formatStateUsing(fn (?string $state) => match ($state) {
                        'L' => 'Laki-laki',
                        'P' => 'Perempuan',
                        default => '-',
                    })
                    ->toggleable(),

                TextColumn::make('phone')
                    ->label('HP/WA')
                    ->searchable(),

                TextColumn::make('employment_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state) => $state === 'aktif' ? 'success' : 'gray'),

                TextColumn::make('jabatan')
                    ->label('Jabatan')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('nip')
                    ->label('NIP')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('old_nip')
                    ->label('NIP Lama')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('pangkat_golongan')
                    ->label('Pangkat')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('birth_place')
                    ->label('Tempat Lahir')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('birth_date')
                    ->label('Tanggal Lahir')
                    ->date('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('sync_sipetra')
                    ->label('Sync')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->tooltip('Tarik data terbaru pegawai ini dari SIPETRA')
                    ->action(function (UserProfile $record): void {
                        if (! $record->user) {
                            return;
                        }
                        $synced = app(SipetraProfileSyncService::class)->syncUserFromDatabase($record->user);
                        if ($synced) {
                            Notification::make()->title('Profil disinkronkan dari SIPETRA')->success()->send();
                        } else {
                            Notification::make()->title('Data pegawai tidak ditemukan di SIPETRA atau koneksi tidak tersedia')->warning()->send();
                        }
                    }),
                Action::make('sipetra')
                    ->label('SIPETRA')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->tooltip('Edit pegawai ini di Admin SIPETRA')
                    ->url(fn (UserProfile $record): string => self::getSipetraUserEditUrl($record))
                    ->openUrlInNewTab(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user']);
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
            'index' => ListUserProfiles::route('/'),
            'create' => CreateUserProfile::route('/create'),
            'edit' => EditUserProfile::route('/{record}/edit'),
        ];
    }
}
