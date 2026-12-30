# P0 Security Hardening & 2027 Year-Rollover Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Patch all P0 security vulnerabilities (LFI/path traversal, IDOR, public PII preview, token/password leakage in logs/API, dependency CVEs, production `APP_DEBUG=true`) and resolve all 2027 year-rollover defects in Surat Tugas & SPPD numbering before January 1, 2027.

**Architecture:** Harden HTTP download and preview endpoints with strict directory whitelists, canonical `realpath()` containment, and role/ownership authorization; sanitize `User` serialization and Spatie Activitylog exclusions; refactor SPPD numbering to remove the hardcoded `SE2026` segment in favor of an optional `SystemSettings::$sppd_middle_code` setting; add year-aware filtering, year+sequence sorting, blocked-number year validation, and row-level locking on bulk Surat Tugas creation.

**Tech Stack:** Laravel 13, Filament 5, Livewire 4, Spatie Laravel Settings, Spatie Activitylog, Spatie Permission / Filament Shield, Pest 4 / PHPUnit.

---

## File Structure

- `app/Http/Controllers/FileDownloadController.php` — Harden `downloadStorageFile()` against double-encoded path traversal & non-public disk access; add authorization checks to `downloadLpdPhotosZip()` and `downloadLemburPhotosZip()`.
- `routes/web.php` — Require `auth` middleware and authorization on `/surat-tugas/preview/{id?}`.
- `routes/api.php` — Add `throttle:5,1` rate limiting on `POST /api/login`.
- `app/Models/User.php` — Hide `sipetra_token`, `sipetra_refresh_token`, `telegram_auth_token`; exclude sensitive attributes from `LogsActivity`; restore `Laravel\Sanctum\HasApiTokens` so `/api/login` works.
- `app/Models/SuratTugas.php` — Add `scopeOrderByYearAndNumber()` and `scopeForYear()` helpers.
- `app/Settings/SystemSettings.php` — Add nullable `?string $sppd_middle_code` (default `null`).
- `database/settings/2026_12_30_100000_add_sppd_middle_code_to_system_settings.php` — Spatie Settings migration adding `system.sppd_middle_code = null`.
- `app/Filament/Pages/SystemSettingsPage.php` — Expose optional `Kode Kegiatan SPPD (Opsional)` field in Pejabat & Persuratan tab.
- `app/Services/SppdService.php` — Remove hardcoded `/SE2026`, read optional `$settings->sppd_middle_code` dynamically, and expose `formatNomorSppdTemplate()`.
- `app/Imports/SuratTugasImport.php` — Delegate SPPD number formatting to `SppdService::formatNomorSppd()`.
- `app/Filament/Resources/SuratTugasResource.php` — Add Year filter (defaulting to current year), switch default sort to `orderByYearAndNumber('desc')`, guard approved records against accidental `nomor_surat` mutation on date edit, and replace all 4 hardcoded `SE2026` strings with `SppdService`.
- `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php` — Default blocked-number form `tanggal` to matching year and reject mismatched year in `createSuratTugasFromBlocked()`.
- `app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php` — Validate that `tanggal` year matches each blocked record's `year` in bulk create.
- `app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php` — Recompute occupied numbers inside `DB::transaction()` with `lockForUpdate()` to prevent concurrent duplicate numbering.
- `.env.example` — Clear committed static `APP_KEY` and set `APP_TIMEZONE=Asia/Jakarta`.
- Tests:
  - `tests/Feature/FileDownloadSecurityTest.php` (new)
  - `tests/Feature/SuratTugasPreviewSecurityTest.php` (new)
  - `tests/Feature/UserSecurityAndSanctumTest.php` (new)
  - `tests/Feature/SuratTugas2027RolloverTest.php` (new)
  - `tests/Feature/SppdNumberingFormatTest.php` (new)
  - `tests/Feature/SuratTugasPdfTest.php` (update existing preview test to authenticate)

---

### Task 1: Patch LFI / Path Traversal & IDOR in `FileDownloadController`

**Files:**
- Modify: `app/Http/Controllers/FileDownloadController.php:1-84`
- Create: `tests/Feature/FileDownloadSecurityTest.php`

- [ ] **Step 1: Write failing security tests for path traversal, disk escape, and LPD/Lembur IDOR**

Create `tests/Feature/FileDownloadSecurityTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\LaporanLembur;
use App\Models\LaporanPerjalananDinas;
use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FileDownloadSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_blocks_double_encoded_path_traversal_attempt(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        $response = $this->actingAs($user)->get('/download/file?path=%252e%252e%252f.env');

        $this->assertTrue(in_array($response->getStatusCode(), [400, 403, 404], true));
    }

    public function test_blocks_non_whitelisted_directory_and_non_public_disk(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        Storage::disk('public')->put('exports/secret.pdf', 'pdf-bytes');

        $this->actingAs($user)
            ->get('/download/file?path=exports/secret.pdf')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/download/file?path=laporan-foto/test.jpg&disk=local')
            ->assertForbidden();
    }

    public function test_allows_whitelisted_public_photo_download(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        Storage::disk('public')->put('laporan-foto/sample.jpg', 'image-bytes');

        $this->actingAs($user)
            ->get('/download/file?path=laporan-foto/sample.jpg&name=foto.jpg')
            ->assertOk();
    }

    public function test_blocks_other_user_from_downloading_lpd_photos_zip(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $intruder->assignRole('Mitra');

        $st = SuratTugas::create([
            'user_id' => $owner->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Uji',
            'tanggal' => '2026-12-30',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);

        $lpd = LaporanPerjalananDinas::create([
            'surat_tugas_id' => $st->id,
            'nomor_surat_tugas' => $st->nomor_surat,
            'tanggal_kunjungan' => '2026-12-30',
            'lokasi_kunjungan' => 'Demak',
            'hasil_kunjungan' => 'Selesai',
        ]);

        $this->actingAs($intruder)
            ->get(route('lpd.download-photos-zip', $lpd))
            ->assertForbidden();
    }

    public function test_blocks_other_user_from_downloading_lembur_photos_zip(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $intruder->assignRole('Mitra');

        $lembur = LaporanLembur::create([
            'user_id' => $owner->id,
            'tanggal' => '2026-12-30',
            'jam_mulai' => '17:00',
            'jam_selesai' => '19:00',
            'pekerjaan' => 'Olah data',
        ]);

        $this->actingAs($intruder)
            ->get(route('laporan-lembur.download-photos-zip', $lembur))
            ->assertForbidden();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/FileDownloadSecurityTest.php`
Expected: FAIL (`exports/secret.pdf` returns 200 instead of 403, LPD/Lembur ZIP returns 404 instead of 403).

- [ ] **Step 3: Harden `app/Http/Controllers/FileDownloadController.php`**

Replace `app/Http/Controllers/FileDownloadController.php` with:

```php
<?php

namespace App\Http\Controllers;

use App\Models\LaporanLembur;
use App\Models\LaporanPerjalananDinas;
use App\Services\LemburExportService;
use App\Services\LpdExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FileDownloadController extends Controller
{
    /** @var array<int, string> */
    private const ALLOWED_PUBLIC_PREFIXES = [
        'laporan-foto/',
        'lembur_photos/',
    ];

    /**
     * Download whitelisted public storage file with strict containment checks.
     */
    public function downloadStorageFile(Request $request): BinaryFileResponse
    {
        $disk = (string) $request->query('disk', 'public');
        if ($disk !== 'public') {
            abort(403, 'Akses disk tidak diizinkan.');
        }

        $rawPath = (string) $request->query('path', '');
        $name = $request->query('name');

        if ($rawPath === '' || str_contains($rawPath, "\0")) {
            abort(400, 'Path file tidak valid.');
        }

        // Normalize and decode repeatedly until stable to defeat double-encoding
        $decoded = $rawPath;
        for ($i = 0; $i < 3; $i++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        $cleanPath = str_replace('\\', '/', $decoded);
        $cleanPath = ltrim($cleanPath, '/');

        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr($cleanPath, 8);
        }
        if (str_starts_with($cleanPath, 'public/')) {
            $cleanPath = substr($cleanPath, 7);
        }
        $cleanPath = ltrim($cleanPath, '/');

        if ($cleanPath === '' || str_contains($cleanPath, '..') || str_contains($cleanPath, "\0")) {
            abort(400, 'Path file tidak valid.');
        }

        $allowed = false;
        foreach (self::ALLOWED_PUBLIC_PREFIXES as $prefix) {
            if (str_starts_with($cleanPath, $prefix)) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            abort(403, 'Direktori file tidak diizinkan.');
        }

        $storage = Storage::disk('public');
        if (! $storage->exists($cleanPath)) {
            abort(404, 'File tidak ditemukan di server.');
        }

        $baseRoot = realpath($storage->path(''));
        $fullPath = realpath($storage->path($cleanPath));

        if (! $baseRoot || ! $fullPath || ! str_starts_with($fullPath, $baseRoot . DIRECTORY_SEPARATOR)) {
            abort(403, 'Akses file ditolak.');
        }

        $filename = $name ? basename((string) $name) : basename($cleanPath);

        return response()->download($fullPath, $filename);
    }

    /**
     * Download all photos for a Laporan Perjalanan Dinas as ZIP.
     */
    public function downloadLpdPhotosZip(LaporanPerjalananDinas $record, LpdExportService $service): BinaryFileResponse
    {
        $user = auth()->user();
        $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'viewer']) ?? false;
        $record->loadMissing('suratTugas');
        $isOwner = $record->suratTugas && (int) $record->suratTugas->user_id === (int) $user?->id;

        if (! $isPrivileged && ! $isOwner) {
            abort(403, 'Anda tidak memiliki akses ke foto laporan perjalanan dinas ini.');
        }

        $response = $service->downloadPhotosZip($record);
        if (! $response) {
            abort(404, 'Tidak ada foto yang dapat didownload.');
        }

        return $response;
    }

    /**
     * Download all photos for a Laporan Lembur as ZIP.
     */
    public function downloadLemburPhotosZip(LaporanLembur $record, LemburExportService $service): BinaryFileResponse
    {
        $user = auth()->user();
        $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala']) ?? false;
        $isOwner = (int) $record->user_id === (int) $user?->id;

        if (! $isPrivileged && ! $isOwner) {
            abort(403, 'Anda tidak memiliki akses ke foto laporan lembur ini.');
        }

        $response = $service->downloadPhotosZip($record);
        if (! $response) {
            abort(404, 'Tidak ada foto yang dapat didownload.');
        }

        return $response;
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test tests/Feature/FileDownloadSecurityTest.php`
Expected: PASS (5 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/FileDownloadController.php tests/Feature/FileDownloadSecurityTest.php
git commit -m "fix(security): block path traversal/LFI and enforce IDOR auth on file downloads"
```

---

### Task 2: Protect Public `/surat-tugas/preview/{id?}` Endpoint

**Files:**
- Modify: `routes/web.php:73-90`
- Modify: `tests/Feature/SuratTugasPdfTest.php:204-230`
- Create: `tests/Feature/SuratTugasPreviewSecurityTest.php`

- [ ] **Step 1: Write failing security tests for `/surat-tugas/preview/{id?}`**

Create `tests/Feature/SuratTugasPreviewSecurityTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasPreviewSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    private function makeSuratTugas(User $owner): SuratTugas
    {
        return SuratTugas::create([
            'user_id' => $owner->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Pengawasan',
            'tanggal' => '2026-12-30',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);
    }

    public function test_guest_cannot_access_surat_tugas_preview(): void
    {
        $owner = User::factory()->create();
        $st = $this->makeSuratTugas($owner);

        $this->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertRedirect(route('login'));
    }

    public function test_unrelated_user_cannot_preview_others_surat_tugas(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $other->assignRole('Mitra');
        $st = $this->makeSuratTugas($owner);

        $this->actingAs($other)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertForbidden();
    }

    public function test_owner_and_super_admin_can_preview_surat_tugas(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $st = $this->makeSuratTugas($owner);

        $this->actingAs($owner)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertOk();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasPreviewSecurityTest.php`
Expected: FAIL (guest receives 200 instead of redirect to login).

- [ ] **Step 3: Add `auth` middleware and authorization check to `/surat-tugas/preview/{id?}` in `routes/web.php`**

Replace lines 73-90 of `routes/web.php`:

```php
// Preview route for authorized users only
Route::get('/surat-tugas/preview/{id?}', function ($id = null) {
    $user = Auth::user();
    $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'viewer']) ?? false;

    $query = \App\Models\SuratTugas::with(['user.profile', 'survey', 'lampiranUsers.profile', 'lampiranUsers.roles']);

    if ($id) {
        $surat = $query->findOrFail($id);
    } else {
        abort_unless($isPrivileged, 403);
        $surat = $query->latest()->first();
        if (! $surat) {
            return 'No Surat Tugas found. Create one first.';
        }
    }

    $isOwner = (int) $surat->user_id === (int) $user?->id
        || $surat->lampiranUsers->contains('id', $user?->id);

    abort_unless($isPrivileged || $isOwner, 403);

    $viewData = app(\App\Services\SuratTugasPdfService::class)->buildViewData($surat, true);

    return view('surat-tugas.pdf_table_layout', $viewData);
})->middleware(['auth'])->name('surat-tugas.preview');
```

- [ ] **Step 4: Update `tests/Feature/SuratTugasPdfTest.php` to authenticate as `super_admin` in `test_preview_route_returns_200_and_includes_lampiran_data`**

In `tests/Feature/SuratTugasPdfTest.php`, create/authenticate an authorized user before calling `route('surat-tugas.preview')`:

```php
        $admin = User::factory()->create();
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');

        $response = $this->actingAs($admin)->get(route('surat-tugas.preview', ['id' => $suratTugas->id]));
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test tests/Feature/SuratTugasPreviewSecurityTest.php tests/Feature/SuratTugasPdfTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add routes/web.php tests/Feature/SuratTugasPreviewSecurityTest.php tests/Feature/SuratTugasPdfTest.php
git commit -m "fix(security): require authentication and ownership check on surat-tugas preview route"
```

---

### Task 3: Sanitize `User` Secrets in Activity Log & JSON, Fix Sanctum Token Trait & Throttle API Login

**Files:**
- Modify: `app/Models/User.php:1-56`
- Modify: `routes/api.php:13`
- Create: `tests/Feature/UserSecurityAndSanctumTest.php`

- [ ] **Step 1: Write failing tests for hidden tokens, activitylog secret redaction, Sanctum login, and login throttling**

Create `tests/Feature/UserSecurityAndSanctumTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class UserSecurityAndSanctumTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_serialization_hides_oauth_and_telegram_tokens(): void
    {
        $user = User::factory()->create([
            'sipetra_token' => 'secret-sipetra-access',
            'sipetra_refresh_token' => 'secret-sipetra-refresh',
            'telegram_auth_token' => 'secret-telegram-token',
        ]);

        $array = $user->toArray();

        $this->assertArrayNotHasKey('password', $array);
        $this->assertArrayNotHasKey('remember_token', $array);
        $this->assertArrayNotHasKey('sipetra_token', $array);
        $this->assertArrayNotHasKey('sipetra_refresh_token', $array);
        $this->assertArrayNotHasKey('telegram_auth_token', $array);
    }

    public function test_activity_log_excludes_user_passwords_and_tokens(): void
    {
        $user = User::factory()->create([
            'sipetra_token' => 'tok-1',
            'sipetra_refresh_token' => 'ref-1',
            'telegram_auth_token' => 'tg-1',
        ]);

        $user->update([
            'name' => 'Nama Baru',
            'password' => Hash::make('NewSecret123!'),
            'sipetra_token' => 'tok-2',
            'sipetra_refresh_token' => 'ref-2',
            'telegram_auth_token' => 'tg-2',
        ]);

        $activities = Activity::where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->get();

        foreach ($activities as $activity) {
            $props = json_encode($activity->properties->toArray());
            $this->assertStringNotContainsString('sipetra_token', $props);
            $this->assertStringNotContainsString('sipetra_refresh_token', $props);
            $this->assertStringNotContainsString('telegram_auth_token', $props);
            $this->assertStringNotContainsString('remember_token', $props);
            $this->assertStringNotContainsString('"password"', $props);
        }
    }

    public function test_api_login_issues_sanctum_token_and_rate_limits_bruteforce(): void
    {
        $user = User::factory()->create([
            'email' => 'api@bpsdemak.com',
            'password' => Hash::make('SecretPass123!'),
            'sipetra_token' => 'must-not-leak',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'api@bpsdemak.com',
            'password' => 'SecretPass123!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['access_token', 'token_type', 'user']]);

        $this->assertArrayNotHasKey('sipetra_token', $response->json('data.user'));

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'api@bpsdemak.com',
                'password' => 'wrong-password',
            ]);
        }

        $this->postJson('/api/login', [
            'email' => 'api@bpsdemak.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/UserSecurityAndSanctumTest.php`
Expected: FAIL (`sipetra_token` present in array & activity log, `createToken()` undefined method).

- [ ] **Step 3: Update `app/Models/User.php` and `routes/api.php`**

In `app/Models/User.php`:
- Import `use Laravel\Sanctum\HasApiTokens;` and add `HasApiTokens` to `use` traits on `User`.
- Replace `getActivitylogOptions()` with:

```php
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'sipetra_id', 'telegram_chat_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
```

- Update `$hidden` to:

```php
    protected $hidden = [
        'password',
        'remember_token',
        'sipetra_token',
        'sipetra_refresh_token',
        'telegram_auth_token',
    ];
```

In `routes/api.php`, add throttle middleware on login:

```php
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test tests/Feature/UserSecurityAndSanctumTest.php`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Models/User.php routes/api.php tests/Feature/UserSecurityAndSanctumTest.php
git commit -m "fix(security): hide user tokens, exclude secrets from activitylog, restore Sanctum trait, throttle API login"
```

---

### Task 4: Fix Surat Tugas 2027 Year-Rollover (Sort, Year Filter, Approved Lock, Blocked Year Validation, Bulk Lock)

**Files:**
- Modify: `app/Models/SuratTugas.php`
- Modify: `app/Filament/Resources/SuratTugasResource.php:195-218,395-430,800-806`
- Modify: `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php:106-114,380-430`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php:350-435`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php:585-670`
- Create: `tests/Feature/SuratTugas2027RolloverTest.php`

- [ ] **Step 1: Write failing tests for 2027 numbering reset, cross-year sorting, blocked-number year validation, and legacy accessibility**

Create `tests/Feature/SuratTugas2027RolloverTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\BlockedSuratTugasNumber;
use App\Models\SuratTugas;
use App\Models\User;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SuratTugas2027RolloverTest extends TestCase
{
    use RefreshDatabase;

    private function createSt(User $user, int $urut, string $tanggal, string $status = 'approved'): SuratTugas
    {
        $year = (int) substr($tanggal, 0, 4);
        $pad = str_pad((string) $urut, 4, '0', STR_PAD_LEFT);

        return SuratTugas::create([
            'user_id' => $user->id,
            'nomor_surat' => "B-{$pad}/33210/KP.650/{$year}",
            'nomor_urut' => $urut,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Tugas',
            'tanggal' => $tanggal,
            'status' => $status,
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);
    }

    public function test_next_nomor_urut_resets_to_1_in_2027_and_keeps_2026_accessible(): void
    {
        $user = User::factory()->create();
        $st2026 = $this->createSt($user, 950, '2026-12-30');

        $this->assertSame(1, SuratTugas::getNextNomorUrut(2027));
        $this->assertSame(951, SuratTugas::getNextNomorUrut(2026));

        $st2027 = $this->createSt($user, 1, '2027-01-02');
        $this->assertSame(2, SuratTugas::getNextNomorUrut(2027));
        $this->assertNotNull(SuratTugas::find($st2026->id));
        $this->assertNotNull(SuratTugas::find($st2027->id));
    }

    public function test_order_by_year_and_number_places_2027_0001_above_2026_0950(): void
    {
        $user = User::factory()->create();
        $st2026 = $this->createSt($user, 950, '2026-12-30');
        $st2027First = $this->createSt($user, 1, '2027-01-02');
        $st2027Second = $this->createSt($user, 2, '2027-01-02');

        $orderedIds = SuratTugas::query()
            ->orderByYearAndNumber('desc')
            ->pluck('id')
            ->all();

        $this->assertSame([$st2027Second->id, $st2027First->id, $st2026->id], $orderedIds);
    }

    public function test_blocked_number_from_2026_rejects_2027_tanggal_to_prevent_sequence_corruption(): void
    {
        $user = User::factory()->create();
        $blocked = BlockedSuratTugasNumber::create([
            'nomor_urut' => 850,
            'year' => 2026,
            'keterangan' => 'Sisa 2026',
            'blocked_by' => $user->id,
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Tahun tanggal surat');

        SuratTugasFormFactory::createSuratTugasFromBlocked($blocked, [
            'user_id' => $user->id,
            'jabatan' => 'Statistisi',
            'keperluan' => 'Tes',
            'tanggal' => '2027-01-02',
            'waktu_mulai' => '2027-01-02',
            'waktu_selesai' => '2027-01-02',
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugas2027RolloverTest.php`
Expected: FAIL (`orderByYearAndNumber` undefined, blocked number doesn't throw year mismatch exception).

- [ ] **Step 3: Add `scopeForYear` & `scopeOrderByYearAndNumber` to `app/Models/SuratTugas.php`**

Add to `app/Models/SuratTugas.php`:

```php
    public function scopeForYear(\Illuminate\Database\Eloquent\Builder $query, int $year): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereBetween('tanggal', ["{$year}-01-01", "{$year}-12-31"]);
    }

    public function scopeOrderByYearAndNumber(\Illuminate\Database\Eloquent\Builder $query, string $direction = 'desc'): \Illuminate\Database\Eloquent\Builder
    {
        $dir = strtolower($direction) === 'asc' ? 'asc' : 'desc';
        $driver = $query->getConnection()->getDriverName();
        $yearExpr = $driver === 'sqlite' ? "CAST(strftime('%Y', tanggal) AS INTEGER)" : 'YEAR(tanggal)';

        return $query->orderByRaw("{$yearExpr} {$dir}")->orderBy('nomor_urut', $dir);
    }
```

- [ ] **Step 4: Add Year Filter, fix default sort, and protect approved ST numbers in `app/Filament/Resources/SuratTugasResource.php`**

1. In `DatePicker::make('tanggal')->afterStateUpdated(...)`: do NOT overwrite `nomor_urut`/`nomor_surat` if `$record && $record->status === 'approved'`.
2. In `table()->filters([...])`, add as the first filter:

```php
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
```

3. Replace `->defaultSort('nomor_urut', 'desc')` at line 803 with:

```php
            ->defaultSort(fn (Builder $query, string $direction): Builder => $query->orderByYearAndNumber($direction), 'desc');
```

- [ ] **Step 5: Validate matching year in `SuratTugasFormFactory.php` and `ManageBlockedNumbers.php`, and lock sequence inside `CreateBulkSuratTugas.php`**

In `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php`:
- In `getBlockedNumberFormSchema()`, set `DatePicker::make('tanggal')->default(fn () => ($record && $record->year !== now()->year) ? Carbon::create($record->year, 12, 31) : now())`.
- Inside `createSuratTugasFromBlocked()`, at the top of `DB::transaction(...)`:

```php
            $tanggalYear = Carbon::parse($data['tanggal'])->year;
            if ($tanggalYear !== (int) $record->year) {
                throw new Exception("Tahun tanggal surat ({$tanggalYear}) harus sama dengan tahun nomor terblokir ({$record->year}).");
            }
```

In `app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php`:
- Inside `buatSuratTugasBulk` `DB::transaction(...)` loop, right after `$record = $records[$index];`:

```php
$tanggalYear = Carbon::parse($data['tanggal'])->year;
if ($tanggalYear !== (int) $record->year) {
    throw new Exception("Tahun tanggal surat ({$tanggalYear}) harus sama dengan tahun nomor terblokir #{$record->nomor_urut} ({$record->year}).");
}
```

In `app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php`:
- Move `$usedNumbers` calculation **inside** `DB::transaction(...)` using a row lock query on the target year:

```php
                $usedNumbers = array_flip(array_unique(array_merge(
                    SuratTugas::forYear($year)->lockForUpdate()->pluck('nomor_urut')->filter()->all(),
                    \App\Models\BlockedSuratTugasNumber::where('year', $year)->lockForUpdate()->pluck('nomor_urut')->all()
                )));
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/SuratTugas2027RolloverTest.php tests/Feature/SuratTugasBulkLampiranTest.php tests/Feature/SuratTugasOverlapTest.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Models/SuratTugas.php app/Filament/Resources/SuratTugasResource.php app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php tests/Feature/SuratTugas2027RolloverTest.php
git commit -m "fix(surat-tugas): harden 2027 year rollover sorting, year filter, blocked year validation, and bulk lock"
```

---

### Task 5: Remove Hardcoded `/SE2026` from SPPD Numbering & Make Middle Code Optional in `SystemSettings`

**Files:**
- Modify: `app/Settings/SystemSettings.php`
- Create: `database/settings/2026_12_30_100000_add_sppd_middle_code_to_system_settings.php`
- Modify: `app/Filament/Pages/SystemSettingsPage.php`
- Modify: `app/Services/SppdService.php:50-70`
- Modify: `app/Filament/Resources/SuratTugasResource.php:260-285,485-530,680-695`
- Modify: `app/Imports/SuratTugasImport.php:210-222`
- Create: `tests/Feature/SppdNumberingFormatTest.php`

- [ ] **Step 1: Write failing tests for SPPD format with empty vs custom `sppd_middle_code`**

Create `tests/Feature/SppdNumberingFormatTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Services\SppdService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SppdNumberingFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_formats_sppd_without_middle_code_by_default(): void
    {
        $settings = app(SystemSettings::class);
        $settings->surat_prefix = 'B';
        $settings->office_code = '33210';
        $settings->sppd_middle_code = null;
        $settings->save();

        $this->assertSame(
            'B-0001/33210/KP.650/2027',
            SppdService::formatNomorSppd(1, 'KP.650', 2027)
        );
        $this->assertSame(
            'B-{urut}/33210/KP.650/2027',
            SppdService::formatNomorSppdTemplate('KP.650', 2027)
        );
    }

    public function test_formats_sppd_with_optional_middle_code_when_configured(): void
    {
        $settings = app(SystemSettings::class);
        $settings->surat_prefix = 'B';
        $settings->office_code = '33210';
        $settings->sppd_middle_code = 'ST2033';
        $settings->save();

        $this->assertSame(
            'B-0012/33210/ST2033/KP.650/2033',
            SppdService::formatNomorSppd(12, 'KP.650', 2033)
        );
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SppdNumberingFormatTest.php`
Expected: FAIL (`SE2026` still hardcoded, `sppd_middle_code` property missing).

- [ ] **Step 3: Add `sppd_middle_code` to `SystemSettings`, Settings Migration, and `SystemSettingsPage`**

1. In `app/Settings/SystemSettings.php`, add `public ?string $sppd_middle_code;` and `'sppd_middle_code' => null,` in `defaults()`.
2. Create `database/settings/2026_12_30_100000_add_sppd_middle_code_to_system_settings.php`:

```php
<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('system.sppd_middle_code', null);
    }
};
```

3. In `app/Filament/Pages/SystemSettingsPage.php`:
   - In `mount()`, add `'sppd_middle_code' => $s->sppd_middle_code,`.
   - In `Fieldset::make('Identitas & Format Nomor Surat')`, add:

```php
TextInput::make('sppd_middle_code')
    ->label('Kode Kegiatan Khusus SPPD (Opsional)')
    ->prefixIcon('heroicon-m-tag')
    ->placeholder('Kosongkan jika tidak ada (misal: SE2026)')
    ->helperText('Jika kosong, format SPPD menjadi B-0001/33210/KP.650/2027.')
    ->maxLength(30),
```

- [ ] **Step 4: Refactor `SppdService`, `SuratTugasResource`, and `SuratTugasImport` to eliminate all hardcoded `SE2026`**

In `app/Services/SppdService.php`:

```php
    public static function formatNomorSppd(int|string $nomorUrut, ?string $klasifikasi = 'KP.650', ?int $year = null): string
    {
        $urut = str_pad((string) $nomorUrut, 4, '0', STR_PAD_LEFT);

        return str_replace('{urut}', $urut, self::formatNomorSppdTemplate($klasifikasi, $year));
    }

    public static function formatNomorSppdTemplate(?string $klasifikasi = 'KP.650', ?int $year = null): string
    {
        $settings = app(SystemSettings::class);
        $prefix = $settings->surat_prefix ?? 'B';
        $office = $settings->office_code ?? '33210';
        $middle = trim((string) ($settings->sppd_middle_code ?? ''), "/ \t\n\r\0\x0B");
        $klasifikasi = $klasifikasi ?: 'KP.650';
        $year = $year ?: now()->year;

        $segments = array_filter([
            "{$prefix}-{urut}",
            $office,
            $middle !== '' ? $middle : null,
            $klasifikasi,
            (string) $year,
        ]);

        return implode('/', $segments);
    }
```

Replace the 4 hardcoded `SE2026` occurrences in `app/Filament/Resources/SuratTugasResource.php` (lines 270, 498, 524, 687) with `SppdService::formatNomorSppd(...)` / `SppdService::formatNomorSppdTemplate('KP.650', now()->year)`, and replace line 218 of `app/Imports/SuratTugasImport.php` with `SppdService::formatNomorSppd($nomorUrutSppdFinal, $klasifikasiSppd, $this->year)`.

- [ ] **Step 5: Run migration (non-destructive) and tests**

Run: `php artisan migrate && php artisan test tests/Feature/SppdNumberingFormatTest.php`
Expected: PASS (2 tests) and `grep -rn "SE2026" app/` shows zero numbering hardcodes.

- [ ] **Step 6: Commit**

```bash
git add app/Settings/SystemSettings.php database/settings/2026_12_30_100000_add_sppd_middle_code_to_system_settings.php app/Filament/Pages/SystemSettingsPage.php app/Services/SppdService.php app/Filament/Resources/SuratTugasResource.php app/Imports/SuratTugasImport.php tests/Feature/SppdNumberingFormatTest.php
git commit -m "feat(sppd): remove hardcoded SE2026 and make SPPD middle code optional via SystemSettings"
```

---

### Task 6: Clean Tracked Junk/Sensitive Files, Harden `.env.example` & Production `APP_DEBUG`

**Files:**
- Modify: `.env.example`
- Modify: `.gitignore`
- Remove from Git index: `pegawai.json`, `B-0003_33210_KP.650_2026.pdf`, `temp_client_repo.php`, `.rnd`, `template surat tugas.fld/`, `app/Filament/Resources/ClientResource.php.disabled`

- [ ] **Step 1: Untrack junk/sensitive files and prevent re-commit**

```bash
git rm --cached pegawai.json B-0003_33210_KP.650_2026.pdf temp_client_repo.php .rnd
git rm -r --cached "template surat tugas.fld"
git rm app/Filament/Resources/ClientResource.php.disabled
```

Append to `.gitignore`:
```gitignore
pegawai.json
temp_client_repo.php
.rnd
/*.pdf
template surat tugas.fld/
```

- [ ] **Step 2: Clean `.env.example`**

Update `.env.example`:
- `APP_KEY=` (remove hardcoded base64 key)
- `APP_TIMEZONE=Asia/Jakarta`
- `APP_LOCALE=id`

- [ ] **Step 3: Production `.env` verification checklist (SSH `bpsdemak@10.133.21.24` during deploy)**

When deploying to production:
1. Change `APP_DEBUG=true` → `APP_DEBUG=false` in `/home/bpsdemak/apps/puslah/.env`.
2. Run `docker exec puslah-franken php artisan migrate --force` (additive only, NEVER `migrate:fresh`).
3. Run `docker exec puslah-franken php artisan optimize:clear && docker exec puslah-franken php artisan config:cache && docker exec puslah-franken php artisan route:cache && docker exec puslah-franken php artisan view:cache`.

- [ ] **Step 4: Commit**

```bash
git add .gitignore .env.example
git commit -m "chore(security): untrack sensitive/junk files and sanitize .env.example"
```

---

### Task 7: Patch Composer Security Advisories (`composer update`)

**Files:**
- Modify: `composer.lock`

- [ ] **Step 1: Update dependencies within current semver constraints**

Run: `composer update --with-all-dependencies --no-interaction`

- [ ] **Step 2: Re-run `composer audit` and full test suite**

Run: `composer audit --no-interaction && php artisan test --compact`
Expected: Critical/High advisories on `livewire/livewire`, `filament/*`, `symfony/*`, `laravel/framework` resolved; all tests passing.

- [ ] **Step 3: Commit**

```bash
git add composer.lock
git commit -m "chore(security): update composer dependencies to patch security advisories"
```
