<?php

namespace Tests\Feature;

use App\Filament\Pages\AttendanceRecap;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Leaderboard;
use App\Filament\Pages\MySurveys;
use App\Filament\Pages\PhotoStamp;
use App\Filament\Pages\SystemSettingsPage;
use App\Filament\Resources\AttendanceResource;
use App\Filament\Resources\AttendanceRuleResource;
use App\Filament\Resources\CertificateTemplateResource;
use App\Filament\Resources\DailyActivityResource;
use App\Filament\Resources\LaporanLemburResource;
use App\Filament\Resources\LaporanPerjalananDinasResource;
use App\Filament\Resources\LeaveResource;
use App\Filament\Resources\PelatihanResource;
use App\Filament\Resources\SuratTugasResource;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\SurveyUserResource;
use App\Filament\Resources\UserProfileResource;
use App\Filament\Resources\UserResource;
use App\Models\User;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NavigationStructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_navigation_uses_clean_groups_sort_order_and_unique_outline_icons(): void
    {
        $items = [
            Dashboard::class => [null, 1, 'heroicon-o-home'],
            MySurveys::class => [null, 2, 'heroicon-o-briefcase'],
            SurveyResource::class => ['Kegiatan & Survei', 1, 'heroicon-o-clipboard-document-list'],
            SurveyUserResource::class => ['Kegiatan & Survei', 2, 'heroicon-o-user-plus'],
            PelatihanResource::class => ['Kegiatan & Survei', 3, 'heroicon-o-academic-cap'],
            SuratTugasResource::class => ['Surat & Laporan', 1, 'heroicon-o-document-text'],
            LaporanPerjalananDinasResource::class => ['Surat & Laporan', 2, 'heroicon-o-document-chart-bar'],
            DailyActivityResource::class => ['Surat & Laporan', 3, 'heroicon-o-check-badge'],
            LaporanLemburResource::class => ['Surat & Laporan', 4, 'heroicon-o-clock'],
            AttendanceResource::class => ['Presensi & Izin', 1, 'heroicon-o-finger-print'],
            AttendanceRecap::class => ['Presensi & Izin', 2, 'heroicon-o-chart-bar-square'],
            LeaveResource::class => ['Presensi & Izin', 3, 'heroicon-o-calendar-days'],
            UserProfileResource::class => ['Pengaturan & Akses', 1, 'heroicon-o-identification'],
            UserResource::class => ['Pengaturan & Akses', 2, 'heroicon-o-users'],
            AttendanceRuleResource::class => ['Pengaturan & Akses', 4, 'heroicon-o-adjustments-horizontal'],
            CertificateTemplateResource::class => ['Pengaturan & Akses', 5, 'heroicon-o-photo'],
            PhotoStamp::class => ['Pengaturan & Akses', 6, 'heroicon-o-camera'],
            Leaderboard::class => ['Pengaturan & Akses', 7, 'heroicon-o-trophy'],
            SystemSettingsPage::class => ['Pengaturan & Akses', 8, 'heroicon-o-cog-6-tooth'],
        ];

        $icons = [];
        foreach ($items as $class => [$expectedGroup, $expectedSort, $expectedIcon]) {
            $this->assertSame($expectedGroup, $class::getNavigationGroup(), "Wrong group for {$class}");
            $this->assertSame($expectedSort, $class::getNavigationSort(), "Wrong sort for {$class}");
            $icon = (string) $class::getNavigationIcon();
            $this->assertSame($expectedIcon, $icon, "Wrong icon for {$class}");
            $this->assertStringStartsWith('heroicon-o-', $icon, "Icon must be outline style for {$class}");
            $icons[] = $icon;
        }

        $panel = Filament::getPanel('admin');
        /** @var FilamentShieldPlugin $shield */
        $shield = $panel->getPlugin('filament-shield');
        $shieldIcon = (string) $shield->getNavigationIcon();
        $this->assertSame('Pengaturan & Akses', $shield->getNavigationGroup());
        $this->assertSame('Hak Akses (Roles)', $shield->getNavigationLabel());
        $this->assertSame('heroicon-o-shield-check', $shieldIcon);
        $this->assertSame(3, $shield->getNavigationSort());
        $icons[] = $shieldIcon;

        $this->assertCount(count($icons), array_unique($icons), 'Navigation icons must be unique');
    }

    public function test_admin_panel_registers_navigation_groups_in_priority_order_with_settings_collapsed(): void
    {
        $panel = Filament::getPanel('admin');
        $groups = array_values($panel->getNavigationGroups());

        $this->assertCount(4, $groups);

        $labels = array_map(
            fn (NavigationGroup|string $group): string => $group instanceof NavigationGroup ? (string) $group->getLabel() : $group,
            $groups
        );

        $this->assertSame([
            'Kegiatan & Survei',
            'Surat & Laporan',
            'Presensi & Izin',
            'Pengaturan & Akses',
        ], $labels);

        $this->assertInstanceOf(NavigationGroup::class, $groups[3]);
        $this->assertTrue($groups[3]->isCollapsed(), 'Pengaturan & Akses should be collapsed by default');
    }

    public function test_photo_stamp_still_grants_access_to_designated_owner_email(): void
    {
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);

        $owner = User::factory()->create([
            'email' => 'abdul.muhshi@bps.go.id',
        ]);

        $regularUser = User::factory()->create([
            'email' => 'pegawai.biasa@bps.go.id',
        ]);

        $this->actingAs($owner);
        $this->assertTrue(PhotoStamp::canAccess(), 'PhotoStamp must still grant access to abdul.muhshi@bps.go.id');

        $this->actingAs($regularUser);
        $this->assertFalse(PhotoStamp::canAccess(), 'PhotoStamp should deny access to regular users without admin role');
    }
}
