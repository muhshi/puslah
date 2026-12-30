# Functional Bugfixes, Performance, Orphan DB Cleanup & Menu Reorganization Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix all remaining functional bugs (role case-sensitivity, CertificateController auth, time-dependent LeaveAndRecapTest, hourly `inspire` cron), optimize index usage and drop orphan `pulse_*` tables safely, and reorganize the DINAMIT Filament sidebar menu by priority with consistent `heroicon-o-*` icons.

**Architecture:** Keep `PhotoStamp` access untouched as explicitly requested by the owner. Replace `whereYear()` queries with index-friendly `whereBetween()` date ranges, drop unused `pulse_*` tables via a dedicated non-destructive migration (never `migrate:fresh`), and register explicit `navigationGroups()` in `AdminPanelProvider` while assigning deterministic `$navigationSort` and unique outline icons across every active Filament Resource and Page (demoting prototype `Leaderboard` from prime top-level navigation).

**Tech Stack:** Laravel 13, Filament 5, Livewire 4, Filament Shield 4, Pest 4 / PHPUnit, MySQL 8 / SQLite (tests).

---

## File Structure

- `app/Filament/Resources/SuratTugasResource.php` — Fix `'kepala', 'kasubag'` → `'Kepala', 'Kasubag'` role casing; update navigation group/sort/icon.
- `app/Http/Controllers/CertificateController.php` — Replace `$user->roles[0]->name === 'super_admin'` with `$user->hasRole('super_admin')`.
- `tests/Feature/LeaveAndRecapTest.php` — Set `created_at` explicitly via `forceFill()` / `timestamps = false` so tests are deterministic regardless of current date.
- `routes/console.php` — Remove `->hourly()` schedule from `inspire` command.
- `app/Models/SuratTugas.php` & `app/Models/Sppd.php` — Replace `whereYear('tanggal', $year)` with `whereBetween('tanggal', ["{$year}-01-01", "{$year}-12-31"])` to utilize `idx_surat_tugas_tanggal_nomor_urut`.
- `app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php` — Scope Pending/Approved tab badges to `SuratTugasResource::getEloquentQuery()` and current year.
- `database/migrations/2026_12_30_110000_drop_orphan_pulse_tables.php` — Safe additive migration dropping `pulse_values`, `pulse_entries`, `pulse_aggregates` if they exist.
- `app/Providers/Filament/AdminPanelProvider.php` — Register explicit `->navigationGroups([...])` order with `Pengaturan & Akses` collapsed by default, and configure `FilamentShieldPlugin` navigation metadata.
- Navigation updates across Resources & Pages:
  - `app/Filament/Pages/Dashboard.php`
  - `app/Filament/Pages/MySurveys.php`
  - `app/Filament/Pages/Leaderboard.php`
  - `app/Filament/Pages/AttendanceRecap.php`
  - `app/Filament/Pages/PhotoStamp.php` (navigation group/sort only — **DO NOT modify `canAccess()`**)
  - `app/Filament/Pages/SystemSettingsPage.php`
  - `app/Filament/Resources/SurveyResource.php`
  - `app/Filament/Resources/SurveyUserResource.php`
  - `app/Filament/Resources/PelatihanResource.php`
  - `app/Filament/Resources/SuratTugasResource.php`
  - `app/Filament/Resources/LaporanPerjalananDinasResource.php`
  - `app/Filament/Resources/DailyActivityResource.php`
  - `app/Filament/Resources/LaporanLemburResource.php`
  - `app/Filament/Resources/AttendanceResource.php`
  - `app/Filament/Resources/LeaveResource.php`
  - `app/Filament/Resources/AttendanceRuleResource.php`
  - `app/Filament/Resources/UserProfileResource.php`
  - `app/Filament/Resources/UserResource.php`
  - `app/Filament/Resources/CertificateTemplateResource.php`
- Tests:
  - `tests/Feature/CertificateAuthorizationTest.php` (new)
  - `tests/Feature/LeaveAndRecapTest.php` (fix)
  - `tests/Feature/NavigationStructureTest.php` (new)

---

### Task 1: Fix Functional Bugs (Role Casing, Certificate Auth, Failing Tests, Hourly `inspire`)

**Files:**
- Modify: `app/Filament/Resources/SuratTugasResource.php:664`
- Modify: `app/Http/Controllers/CertificateController.php:48-65`
- Modify: `tests/Feature/LeaveAndRecapTest.php:120-190`
- Modify: `routes/console.php:7-9`
- Create: `tests/Feature/CertificateAuthorizationTest.php`

- [ ] **Step 1: Write failing test for multi-role & zero-role `CertificateController` authorization**

Create `tests/Feature/CertificateAuthorizationTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CertificateAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_without_roles_gets_403_instead_of_crash_on_others_certificate(): void
    {
        $owner = User::factory()->create();
        $noRoleUser = User::factory()->create();

        $survey = Survey::create(['name' => 'Survei Uji', 'is_active' => true]);
        $template = CertificateTemplate::create([
            'name' => 'Default',
            'active' => true,
            'paper' => 'a4',
            'orientation' => 'landscape',
        ]);

        $cert = Certificate::create([
            'user_id' => $owner->id,
            'survey_id' => $survey->id,
            'template_id' => $template->id,
            'certificate_no' => 'BPS-DMK/0001/2026',
            'issued_at' => now(),
        ]);

        $this->actingAs($noRoleUser)
            ->get(route('certificates.preview', $cert))
            ->assertForbidden();
    }

    public function test_super_admin_with_multiple_roles_can_preview_certificate(): void
    {
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(['Organik', 'super_admin']);

        $survey = Survey::create(['name' => 'Survei Uji', 'is_active' => true]);
        $template = CertificateTemplate::create([
            'name' => 'Default',
            'active' => true,
            'paper' => 'a4',
            'orientation' => 'landscape',
        ]);

        $cert = Certificate::create([
            'user_id' => $owner->id,
            'survey_id' => $survey->id,
            'template_id' => $template->id,
            'certificate_no' => 'BPS-DMK/0002/2026',
            'issued_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('certificates.preview', $cert))
            ->assertOk();
    }
}
```

- [ ] **Step 2: Run failing tests (`CertificateAuthorizationTest` & `LeaveAndRecapTest`)**

Run: `php artisan test tests/Feature/CertificateAuthorizationTest.php tests/Feature/LeaveAndRecapTest.php`
Expected: FAIL (`Undefined array key 0` / 403 on multi-role admin, and 2 failures in `LeaveAndRecapTest`).

- [ ] **Step 3: Apply the 4 targeted functional fixes**

1. In `app/Http/Controllers/CertificateController.php`, replace lines 50 and 60:
```php
        if (! ($user->hasRole('super_admin') || $certificate->user_id === $user->id)) {
            abort(403);
        }
```
2. In `app/Filament/Resources/SuratTugasResource.php:664`, change:
```php
->visible(fn () => auth()->user()->hasAnyRole(['super_admin', 'Kepala', 'Kasubag']))
```
3. In `tests/Feature/LeaveAndRecapTest.php`, use `forceFill(['created_at' => '2026-10-02 07:45:00'])->saveQuietly()` (or `Carbon::setTestNow('2026-10-05 08:00:00')` / `forceFill`) when seeding the 3 October `Attendance` records so `created_at` is actually stored as October 2026.
4. In `routes/console.php:7-9`, remove `->hourly()`:
```php
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
```

- [ ] **Step 4: Run tests to verify all pass**

Run: `php artisan test tests/Feature/CertificateAuthorizationTest.php tests/Feature/LeaveAndRecapTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/CertificateController.php app/Filament/Resources/SuratTugasResource.php tests/Feature/LeaveAndRecapTest.php tests/Feature/CertificateAuthorizationTest.php routes/console.php
git commit -m "fix: resolve role casing bug, CertificateController multi-role auth, LeaveAndRecapTest date, and hourly inspire cron"
```

---

### Task 2: Optimize `whereYear` Queries to Index-Friendly `whereBetween` & Scope Tab Badges

**Files:**
- Modify: `app/Models/SuratTugas.php` (`getSkippedNumbers`, `getNextNomorUrut`, `getNextNomorUrutSppd`, `getOccupiedNumbers`, `getSkippedNumbersByMonth`)
- Modify: `app/Models/Sppd.php` (`getSkippedNumbers`, `getSkippedNumbersByMonth`)
- Modify: `app/Models/BlockedSuratTugasNumber.php` (`blockRange`)
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php:34-46`

- [ ] **Step 1: Replace `whereYear('tanggal', $year)` with `forYear($year)` / `whereBetween` across numbering queries**

In `app/Models/SuratTugas.php`:
- Replace `self::whereYear('tanggal', $year)` with `self::forYear($year)` in:
  - `getSkippedNumbers()`
  - `getNextNomorUrut()`
  - `getOccupiedNumbers()`
  - `getSkippedNumbersByMonth()`
- In `getNextNomorUrutSppd(int $year)`:
```php
    public static function getNextNomorUrutSppd(int $year): int
    {
        $maxUsed = Sppd::whereHas('suratTugas', function ($q) use ($year) {
            $q->forYear($year);
        })->max('nomor_urut_sppd') ?? 0;

        return $maxUsed + 1;
    }
```

In `app/Models/Sppd.php`:
- Replace `$q->whereYear('tanggal', $year)` with `$q->forYear($year)`.
- Replace `->whereYear('surat_tugas.tanggal', $year)` with `->whereBetween('surat_tugas.tanggal', ["{$year}-01-01", "{$year}-12-31"])`.

In `app/Models/BlockedSuratTugasNumber.php`:
- Replace `SuratTugas::whereYear('tanggal', $year)` with `SuratTugas::forYear($year)`.

In `app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php`:
- Scope tab badge queries to the authenticated user's base query (`SuratTugasResource::getEloquentQuery()`):

```php
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('Semua'),
            'pending' => Tab::make('Pending')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'pending'))
                ->badge(fn () => SuratTugasResource::getEloquentQuery()->where('status', 'pending')->count())
                ->badgeColor('warning'),
            'approved' => Tab::make('Approved')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'approved'))
                ->badge(fn () => SuratTugasResource::getEloquentQuery()->where('status', 'approved')->count())
                ->badgeColor('success'),
        ];
    }
```

- [ ] **Step 2: Run related tests**

Run: `php artisan test tests/Feature/SuratTugas2027RolloverTest.php tests/Feature/SuratTugasOverlapTest.php`
Expected: PASS.

- [ ] **Step 3: Commit**

```bash
git add app/Models/SuratTugas.php app/Models/Sppd.php app/Models/BlockedSuratTugasNumber.php app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php
git commit -m "perf(surat-tugas): replace whereYear with index-friendly date ranges and scope list tab badges"
```

---

### Task 3: Drop Orphan Laravel Pulse Tables Safely

> **Database Safety Note:** `laravel/pulse` was removed in commit `08ddbc8`, leaving 3 unused tables (`pulse_values`, `pulse_entries`, `pulse_aggregates`) in MySQL. This migration ONLY drops those 3 orphan telemetry tables via `Schema::dropIfExists()` — it NEVER touches user/business tables and NEVER uses `migrate:fresh`.

**Files:**
- Create: `database/migrations/2026_12_30_110000_drop_orphan_pulse_tables.php`

- [ ] **Step 1: Create additive cleanup migration**

Create `database/migrations/2026_12_30_110000_drop_orphan_pulse_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('pulse_values');
        Schema::dropIfExists('pulse_entries');
        Schema::dropIfExists('pulse_aggregates');
    }

    public function down(): void
    {
        // Intentionally left empty: laravel/pulse package is no longer installed.
    }
};
```

- [ ] **Step 2: Verify with `--pretend`, run `php artisan migrate`, and run tests**

Run: `php artisan migrate --pretend && php artisan migrate && php artisan test tests/Feature/SuratTugas2027RolloverTest.php`
Expected: Only `drop table if exists pulse_*` executes; tests pass cleanly.

- [ ] **Step 3: Commit**

```bash
git add database/migrations/2026_12_30_110000_drop_orphan_pulse_tables.php
git commit -m "chore(db): drop orphan laravel/pulse tables via additive migration"
```

---

### Task 4: Reorganize DINAMIT Filament Sidebar Menu, Groups & Icons

**Target Sidebar Order (most used on top, settings collapsed at bottom, 100% unique `heroicon-o-*` icons):**

| Group | Item | Sort | Icon |
| --- | --- | --- | --- |
| *(Top-level)* | Dashboard | 1 | `heroicon-o-home` |
| *(Top-level)* | Survei Saya (`MySurveys`) | 2 | `heroicon-o-briefcase` |
| **Kegiatan & Survei** | Kegiatan (`SurveyResource`) | 1 | `heroicon-o-clipboard-document-list` |
| **Kegiatan & Survei** | Peserta Kegiatan (`SurveyUserResource`) | 2 | `heroicon-o-user-plus` |
| **Kegiatan & Survei** | Pelatihan (`PelatihanResource`) | 3 | `heroicon-o-academic-cap` |
| **Surat & Laporan** | Surat Tugas (`SuratTugasResource`) | 1 | `heroicon-o-document-text` |
| **Surat & Laporan** | Laporan Dinas (`LaporanPerjalananDinasResource`) | 2 | `heroicon-o-document-chart-bar` |
| **Surat & Laporan** | Bukti Dukung Harian (`DailyActivityResource`) | 3 | `heroicon-o-check-badge` |
| **Surat & Laporan** | Laporan Lembur (`LaporanLemburResource`) | 4 | `heroicon-o-clock` |
| **Presensi & Izin** | Presensi (`AttendanceResource`) | 1 | `heroicon-o-finger-print` |
| **Presensi & Izin** | Rekap Presensi (`AttendanceRecap`) | 2 | `heroicon-o-chart-bar-square` |
| **Presensi & Izin** | Izin (`LeaveResource`) | 3 | `heroicon-o-calendar-days` |
| **Pengaturan & Akses** *(collapsed)* | Profil Pengguna (`UserProfileResource`) | 1 | `heroicon-o-identification` |
| **Pengaturan & Akses** *(collapsed)* | Manajemen User (`UserResource`) | 2 | `heroicon-o-users` |
| **Pengaturan & Akses** *(collapsed)* | Hak Akses / Roles (`FilamentShieldPlugin`) | 3 | `heroicon-o-shield-check` |
| **Pengaturan & Akses** *(collapsed)* | Aturan Presensi (`AttendanceRuleResource`) | 4 | `heroicon-o-adjustments-horizontal` |
| **Pengaturan & Akses** *(collapsed)* | Template Sertifikat (`CertificateTemplateResource`) | 5 | `heroicon-o-photo` |
| **Pengaturan & Akses** *(collapsed)* | Stempel Foto (`PhotoStamp`) *(owner-only `canAccess()` kept untouched)* | 6 | `heroicon-o-camera` |
| **Pengaturan & Akses** *(collapsed)* | Leaderboard (Prototype) (`Leaderboard`) *(demoted out of prime top-level until scoring covers non-ST workloads)* | 7 | `heroicon-o-trophy` |
| **Pengaturan & Akses** *(collapsed)* | Pengaturan Sistem (`SystemSettingsPage`) | 8 | `heroicon-o-cog-6-tooth` |

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Modify: All 18 Resource & Page files listed in the table above (navigation properties ONLY — preserve `PhotoStamp::canAccess()` verbatim).
- Create: `tests/Feature/NavigationStructureTest.php`

- [ ] **Step 1: Write failing test asserting group order, unique outline icons, and menu placement**

Create `tests/Feature/NavigationStructureTest.php`:

```php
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
use Tests\TestCase;

class NavigationStructureTest extends TestCase
{
    public function test_active_navigation_uses_clean_groups_and_unique_outline_icons(): void
    {
        $items = [
            Dashboard::class => [null, 'heroicon-o-home'],
            MySurveys::class => [null, 'heroicon-o-briefcase'],
            SurveyResource::class => ['Kegiatan & Survei', 'heroicon-o-clipboard-document-list'],
            SurveyUserResource::class => ['Kegiatan & Survei', 'heroicon-o-user-plus'],
            PelatihanResource::class => ['Kegiatan & Survei', 'heroicon-o-academic-cap'],
            SuratTugasResource::class => ['Surat & Laporan', 'heroicon-o-document-text'],
            LaporanPerjalananDinasResource::class => ['Surat & Laporan', 'heroicon-o-document-chart-bar'],
            DailyActivityResource::class => ['Surat & Laporan', 'heroicon-o-check-badge'],
            LaporanLemburResource::class => ['Surat & Laporan', 'heroicon-o-clock'],
            AttendanceResource::class => ['Presensi & Izin', 'heroicon-o-finger-print'],
            AttendanceRecap::class => ['Presensi & Izin', 'heroicon-o-chart-bar-square'],
            LeaveResource::class => ['Presensi & Izin', 'heroicon-o-calendar-days'],
            UserProfileResource::class => ['Pengaturan & Akses', 'heroicon-o-identification'],
            UserResource::class => ['Pengaturan & Akses', 'heroicon-o-users'],
            AttendanceRuleResource::class => ['Pengaturan & Akses', 'heroicon-o-adjustments-horizontal'],
            CertificateTemplateResource::class => ['Pengaturan & Akses', 'heroicon-o-photo'],
            PhotoStamp::class => ['Pengaturan & Akses', 'heroicon-o-camera'],
            Leaderboard::class => ['Pengaturan & Akses', 'heroicon-o-trophy'],
            SystemSettingsPage::class => ['Pengaturan & Akses', 'heroicon-o-cog-6-tooth'],
        ];

        $icons = [];
        foreach ($items as $class => [$expectedGroup, $expectedIcon]) {
            $this->assertSame($expectedGroup, $class::getNavigationGroup(), "Wrong group for {$class}");
            $icon = (string) $class::getNavigationIcon();
            $this->assertSame($expectedIcon, $icon, "Wrong icon for {$class}");
            $this->assertStringStartsWith('heroicon-o-', $icon, "Icon must be outline style for {$class}");
            $icons[] = $icon;
        }

        $this->assertCount(count($icons), array_unique($icons), 'Navigation icons must be unique');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/NavigationStructureTest.php`
Expected: FAIL (old groups and duplicate icons).

- [ ] **Step 3: Configure `navigationGroups()` & Shield navigation in `AdminPanelProvider.php` and update all 18 Resource/Page navigation properties**

In `app/Providers/Filament/AdminPanelProvider.php`:
- Import `use Filament\Navigation\NavigationGroup;`
- Add to `$panel`:

```php
            ->navigationGroups([
                NavigationGroup::make('Kegiatan & Survei'),
                NavigationGroup::make('Surat & Laporan'),
                NavigationGroup::make('Presensi & Izin'),
                NavigationGroup::make('Pengaturan & Akses')
                    ->collapsed(),
            ])
```

- Update `FilamentShieldPlugin::make()` chain to include:

```php
                FilamentShieldPlugin::make()
                    ->navigationGroup('Pengaturan & Akses')
                    ->navigationLabel('Hak Akses (Roles)')
                    ->navigationIcon('heroicon-o-shield-check')
                    ->navigationSort(3)
```

- Update `$navigationGroup`, `$navigationIcon`, `$navigationSort`, and `$navigationLabel` on each of the 18 Resources/Pages to match the table above (leaving `PhotoStamp::canAccess()` completely unchanged).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test tests/Feature/NavigationStructureTest.php && php artisan test --compact`
Expected: ALL tests PASS.

- [ ] **Step 5: Commit & Update `README.md` Changelog**

```bash
git add app/Providers/Filament/AdminPanelProvider.php app/Filament/ tests/Feature/NavigationStructureTest.php README.md
git commit -m "feat(ui): reorganize DINAMIT sidebar menu groups, priority order, and outline icons"
```
