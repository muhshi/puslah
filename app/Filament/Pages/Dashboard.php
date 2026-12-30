<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\StatsOverviewWidget;
use App\Filament\Widgets\SuratTugasChartWidget;
use App\Filament\Widgets\LatestSuratTugasWidget;
use App\Filament\Widgets\CalendarWidget;
use App\Filament\Widgets\SurveyChartWidget;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class Dashboard extends BaseDashboard
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-home';
    protected static string | \UnitEnum | null $navigationGroup = null;
    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.dashboard';
    #[Url] public ?string $dateFrom = null;
    #[Url] public ?string $dateUntil = null;

    protected function isAdmin(): bool
    {
        // Check for super_admin or roles that should see the dashboard
        return Auth::user()?->hasAnyRole(['super_admin', 'Kepala', 'Kasubag']) ?? false;
    }

    protected function isPegawai(): bool
    {
        return Auth::user()?->hasRole('Pegawai BPS') ?? false;
    }

    public function getWidgets(): array
    {
        return [
            StatsOverviewWidget::class,
            CalendarWidget::class,
            SuratTugasChartWidget::class,
            SurveyChartWidget::class,
            LatestSuratTugasWidget::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 2;
    }
    public function getViewData(): array
    {
        return [
            'isAdmin' => $this->isAdmin(),
            'isPegawai' => $this->isPegawai(),
        ];
    }
}
