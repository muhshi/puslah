<?php

namespace App\Filament\Pages;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Grid;
use App\Models\User;
use Carbon\Carbon;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class Leaderboard extends Page implements HasForms
{
    use HasPageShield;
    use InteractsWithForms;

    public ?array $filter = [
        'month' => null,
        'year' => null,
    ];

    public int $pegawaiLimit = 12;
    public int $mitraLimit = 12;
    public int $totalPegawai = 0;
    public int $totalMitra = 0;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-trophy';

    protected string $view = 'filament.pages.leaderboard';

    protected static string | \UnitEnum | null $navigationGroup = 'Pengaturan & Akses';

    protected static ?string $navigationLabel = 'Leaderboard (Prototype)';

    protected static ?string $title = 'Leaderboard Tugas';

    protected static ?int $navigationSort = 7;

    public Collection $pegawaiData;
    public Collection $mitraData;
    public string $currentMonthName;

    public function mount(): void
    {
        $this->filter['month'] = now()->month;
        $this->filter['year'] = now()->year;
        $this->updateData();
    }

    public function loadMorePegawai(): void
    {
        $this->pegawaiLimit += 12;
        $this->updateData();
    }

    public function loadMoreMitra(): void
    {
        $this->mitraLimit += 12;
        $this->updateData();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(2)->schema([
                    Select::make('month')
                        ->label('Pilih Bulan')
                        ->options([
                            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
                        ])
                        ->placeholder('Semua Bulan')
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(fn () => $this->updateData()),
                    Select::make('year')
                        ->label('Pilih Tahun')
                        ->options(function () {
                            $years = range(now()->year, 2024);
                            return array_combine($years, $years);
                        })
                        ->native(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn () => $this->updateData()),
                ])
            ])
            ->statePath('filter');
    }

    public function updateData(): void
    {
        $month = $this->filter['month'] ?? null;
        $year = $this->filter['year'];

        if ($month) {
            $date = Carbon::create($year, $month, 1);
            $this->currentMonthName = $date->locale('id')->translatedFormat('F Y');
        } else {
            $this->currentMonthName = 'Tahun ' . $year;
        }
        
        $pegawaiQuery = $this->getBaseQuery('Organik', $month, $year);
        $this->totalPegawai = $pegawaiQuery->count();
        $this->pegawaiData = $this->formatData($pegawaiQuery->take($this->pegawaiLimit)->get());

        $mitraQuery = $this->getBaseQuery('Mitra', $month, $year);
        $this->totalMitra = $mitraQuery->count();
        $this->mitraData = $this->formatData($mitraQuery->take($this->mitraLimit)->get());
    }

    protected function getBaseQuery(string $roleName, ?int $month, int $year)
    {
        if ($month) {
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = Carbon::create($year, $month, 1)->endOfMonth();
        } else {
            $start = Carbon::create($year, 1, 1)->startOfYear();
            $end = Carbon::create($year, 1, 1)->endOfYear();
        }

        return User::role($roleName)
            ->with(['profile'])
            ->withCount(['suratTugas' => function ($query) use ($start, $end) {
                $query->whereBetween('tanggal', [$start, $end]);
            }])
            ->orderBy('surat_tugas_count', 'desc');
    }

    protected function formatData($users): Collection
    {
        return $users->map(function ($user) {
            $avatar = $user->profile?->avatar_path;
            if (!$avatar) {
                $gender = $user->profile?->gender ?? 'L';
                $avatar = $gender === 'P' ? 'avatars/default_female.png' : 'avatars/default_male.png';
            }

            return (object) [
                'id' => $user->id,
                'name' => $user->name,
                'jabatan' => $user->profile?->jabatan ?? 'Pegawai',
                'avatar' => $avatar,
                'count' => $user->surat_tugas_count,
                'initials' => collect(explode(' ', $user->name))
                    ->map(fn ($n) => mb_substr($n, 0, 1))
                    ->take(2)
                    ->join(''),
            ];
        });
    }
}
