<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\CalendarWidget;
use App\Http\Middleware\EnsureProfileComplete;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Saade\FilamentFullCalendar\FilamentFullCalendarPlugin;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login(Login::class)
            ->databaseNotifications()
            ->authGuard('web')
            ->userMenuItems([
                'profile' => MenuItem::make()
                    ->label('Profil & Password (SIPETRA)')
                    ->url(fn (): string => rtrim(config('services.sipetra.base_url', 'https://bpsdemak.com'), '/') . '/account')
                    ->icon('heroicon-o-user-circle')
                    ->openUrlInNewTab(),
                MenuItem::make()
                    ->label('Sinkronkan Profil dari SIPETRA')
                    ->url(fn (): string => route('sipetra.login'))
                    ->icon('heroicon-o-arrow-path'),
                // Menambahkan kembali item menu Logout
                'logout' => MenuItem::make()->label('Log out'),
            ])
            ->colors([
                'primary' => Color::generateV3Palette('#005596'), // BPS Blue
                'gray' => Color::Slate,
                'info' => Color::generateV3Palette('#0284C7'),    // Institutional Sky
                'success' => Color::generateV3Palette('#2E8B57'), // Accessible BPS Green
                'warning' => Color::generateV3Palette('#D97706'), // Accessible Amber
                'danger' => Color::Rose,
            ])
            ->font('Plus Jakarta Sans')
            ->brandName('DINAMIT')
            ->brandLogo(fn () => view('filament.brand-logo', [
                'appName' => 'DINAMIT',
                'subtitle' => 'BPS Kabupaten Demak',
            ]))
            ->brandLogoHeight('2.25rem')
            ->favicon(fn () => asset('images/logo_bps.png'))
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16.5rem')
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->navigationGroups([
                NavigationGroup::make('Kegiatan & Survei'),
                NavigationGroup::make('Surat & Laporan'),
                NavigationGroup::make('Presensi & Izin'),
                NavigationGroup::make('Pengaturan & Akses')
                    ->collapsed(),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
                CalendarWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                //EnsureProfileComplete::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->renderHook('panels::head.end', fn (): string => '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="" />')
            ->renderHook('panels::head.end', function (): string {
                $scriptUrl = trim((string) config('services.umami.script_url', ''));
                $websiteId = trim((string) config('services.umami.website_id', ''));

                if ($scriptUrl === '' || $websiteId === '') {
                    return '';
                }

                return '<script defer src="'.e($scriptUrl).'" data-website-id="'.e($websiteId).'"></script>';
            })
            ->renderHook('panels::body.end', fn() => view('filament.fallback-scripts'))
            ->renderHook('panels::body.end', fn () => view('filament.bulk-export-tray-hook'))
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup('Pengaturan & Akses')
                    ->navigationLabel('Hak Akses (Roles)')
                    ->navigationIcon('heroicon-o-shield-check')
                    ->navigationSort(3)
                    ->gridColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ])
                    ->sectionColumnSpan(1)
                    ->checkboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ])
                    ->resourceCheckboxListColumns([
                        'default' => 1,
                        'sm' => 2,
                    ]),
                FilamentFullCalendarPlugin::make(),
            ]);
    }
}
