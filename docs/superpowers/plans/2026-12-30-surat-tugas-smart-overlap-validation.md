# Surat Tugas Smart Overlap Validation & Audit Trail Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make Surat Tugas date-overlap validation practical for BPS field operations (especially multi-month surveys like Ubinan Subround vs KSA Padi) without compromising financial audit controls: automatically downgrade overlaps involving long-duration assignments (≥ 30 days) to a soft warning, empower `Ketua Tim` (in addition to `super_admin`/`Kepala`/`Kasubag`) to bypass short-duration overlaps with a mandatory `overlap_reason`, and surface overlapping assignments visibly on the Surat Tugas approval table.

**Architecture:** Add a nullable `overlap_reason` column (`text`) to `surat_tugas` via an additive migration (never `migrate:fresh`). Introduce duration-aware overlap classification in `App\Models\SuratTugas` (`LONG_DURATION_THRESHOLD_DAYS = 30`, `isDurationLong()`, `isLongDuration()`, `classifyOverlap()`, `classifyLampiranOverlap()`, `formatSoftOverlapNote()`, `canBypassOverlap()`) that inspects ALL overlapping records so a blocking short-duration conflict is never masked by a long-duration soft overlap. Wire shared form fields (`abaikan_validasi` + conditional required `overlap_reason`) via `SuratTugasFormFactory`, persist `overlap_reason` (either user-provided reason or auto-generated note for ≥ 30-day soft overlaps), show a yellow Filament warning notification when soft overlaps occur, and display a `⚠️ Beririsan` indicator + tooltip + `Beririsan` filter in `SuratTugasResource::table()` for approvers.

**Tech Stack:** Laravel 13, Filament 5, Livewire 4, Spatie Permission, Spatie Activitylog, Pest 4 / PHPUnit.

---

## File Structure

- `database/migrations/2026_12_30_153000_add_overlap_reason_to_surat_tugas_table.php` (create) — Additive migration adding nullable `text('overlap_reason')` after `status` on `surat_tugas`.
- `app/Models/SuratTugas.php` — Add `overlap_reason` to `$fillable`; add `LONG_DURATION_THRESHOLD_DAYS = 30`, `BYPASS_ROLES = ['super_admin', 'Kepala', 'Kasubag', 'Ketua Tim']`, `canBypassOverlap(?User $user)`, `isDurationLong()`, `isLongDuration()`, `classifyOverlap()`, `classifyLampiranOverlap()`, and `formatSoftOverlapNote()`. Keep existing `getOverlap()`, `hasOverlap()`, `getFirstLampiranOverlap()`, `validateLampiranOverlaps()` 100% backward-compatible (respecting blocking vs all overlaps cleanly).
- `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php` — Add reusable `makeOverlapBypassFields()` returning `Toggle::make('abaikan_validasi')` (visible to `super_admin`, `Kepala`, `Kasubag`, `Ketua Tim`) + `Textarea::make('overlap_reason')` (visible & required when `abaikan_validasi` is true); update `getBlockedNumberFormSchema()` and `createSuratTugasFromBlocked()` to use smart overlap classification and persist `overlap_reason`.
- `app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php` — Use `SuratTugasFormFactory::makeOverlapBypassFields()`; classify overlaps per user & lampiran inside `create()`; block only on blocking overlaps (unless `abaikan_validasi` + non-empty `overlap_reason`); auto-fill `overlap_reason` on soft overlaps (≥ 30 days) and send a yellow warning notification summarizing soft-overlapped employees; save `overlap_reason` on `SuratTugas::create()`.
- `app/Filament/Resources/SuratTugasResource.php` — Use `SuratTugasFormFactory::makeOverlapBypassFields()` in form; show `⚠️ Beririsan` indicator + `overlap_reason` tooltip on `status` column and add `Beririsan` table filter for approvers (`Kepala`/`Kasubag`).
- `app/Filament/Resources/SuratTugasResource/Pages/CreateSuratTugas.php` & `EditSuratTugas.php` — Use `classifyOverlap()` / `classifyLampiranOverlap()`, require `overlap_reason` when `abaikan_validasi` is enabled, persist `overlap_reason`, and send soft-warning notification when a ≥ 30-day soft overlap occurs.
- `app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php` — Use `SuratTugasFormFactory::makeOverlapBypassFields()`, smart overlap classification, and persist `overlap_reason` in bulk create.
- `tests/Feature/SuratTugasSmartOverlapTest.php` (create) — Comprehensive TDD suite covering ≥ 30-day auto soft-overlap (both directions: long existing + short new, and short existing + long new), mixed overlap where a short blocking ST is NOT masked by a long soft ST, `< 30-day` blocking for Operator, `Ketua Tim` bypass requiring `overlap_reason`, persistence of `overlap_reason` + Activitylog recording, and `SuratTugasResource` table indicator.

---

### Task 1: Additive Migration & Smart Overlap Domain Logic in `SuratTugas`

**Files:**
- Create: `database/migrations/2026_12_30_153000_add_overlap_reason_to_surat_tugas_table.php`
- Modify: `app/Models/SuratTugas.php`
- Create: `tests/Feature/SuratTugasSmartOverlapTest.php`

- [ ] **Step 1: Write failing tests in `tests/Feature/SuratTugasSmartOverlapTest.php`**

Create `tests/Feature/SuratTugasSmartOverlapTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Pages\CreateBulkSuratTugas;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasSmartOverlapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'Kepala', 'Kasubag', 'Ketua Tim', 'Operator', 'Mitra', 'Organik'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function createSt(User $user, Survey $survey, string $mulai, string $selesai, int $urut = 1): SuratTugas
    {
        $pad = str_pad((string) $urut, 4, '0', STR_PAD_LEFT);

        return SuratTugas::create([
            'user_id' => $user->id,
            'survey_id' => $survey->id,
            'nomor_surat' => "B-{$pad}/33210/KP.650/2026",
            'nomor_urut' => $urut,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => $survey->name,
            'tanggal' => $mulai,
            'waktu_mulai' => $mulai,
            'waktu_selesai' => $selesai,
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
    }

    public function test_long_duration_overlap_is_classified_as_soft_in_both_directions(): void
    {
        $user = User::factory()->create(['name' => 'MURIAN']);
        $ubinan = Survey::create(['name' => 'Ubinan Subround 3 2026']);
        $ksa = Survey::create(['name' => 'KSA Padi Desember 2026']);

        // Existing ST is 122 days (>= 30 days)
        $ubinanSt = $this->createSt($user, $ubinan, '2026-09-01', '2026-12-31', 4451);

        $result = SuratTugas::classifyOverlap($user->id, $ksa->id, '2026-12-21', '2026-12-31');
        $this->assertNull($result['blocking']);
        $this->assertNotNull($result['soft']);
        $this->assertSame($ubinanSt->id, $result['soft']->id);

        // Reverse direction: existing ST is 11 days (< 30), incoming is 122 days (>= 30)
        $user2 = User::factory()->create(['name' => 'PETUGAS 2']);
        $ksaSt = $this->createSt($user2, $ksa, '2026-12-21', '2026-12-31', 4452);

        $reverse = SuratTugas::classifyOverlap($user2->id, $ubinan->id, '2026-09-01', '2026-12-31');
        $this->assertNull($reverse['blocking']);
        $this->assertNotNull($reverse['soft']);
        $this->assertSame($ksaSt->id, $reverse['soft']->id);
    }

    public function test_short_blocking_overlap_is_not_masked_by_long_soft_overlap(): void
    {
        $user = User::factory()->create(['name' => 'MURIAN']);
        $ubinan = Survey::create(['name' => 'Ubinan Subround 3']);
        $pelatihan = Survey::create(['name' => 'Pelatihan Susenas']);
        $ksa = Survey::create(['name' => 'KSA Padi']);

        // Created first: long-duration soft ST
        $this->createSt($user, $ubinan, '2026-09-01', '2026-12-31', 1);
        // Created second: short-duration blocking ST
        $pelatihanSt = $this->createSt($user, $pelatihan, '2026-12-22', '2026-12-24', 2);

        $result = SuratTugas::classifyOverlap($user->id, $ksa->id, '2026-12-21', '2026-12-31');
        $this->assertNotNull($result['blocking']);
        $this->assertSame($pelatihanSt->id, $result['blocking']->id);
    }

    public function test_operator_can_create_ksa_overlapping_with_ubinan_and_records_auto_overlap_reason(): void
    {
        $operator = User::factory()->create(['name' => 'Operator Tim Produksi']);
        $operator->assignRole('Operator');

        $pegawai = User::factory()->create(['name' => 'MURIAN']);
        $pegawai->assignRole('Organik');

        $ubinan = Survey::create(['name' => 'Ubinan Subround 3', 'is_active' => true]);
        $ksa = Survey::create(['name' => 'KSA Padi Desember 2026', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $ksa->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $ubinan, '2026-09-01', '2026-12-31', 4451);

        $this->actingAs($operator);

        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $ksa->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas KSA',
                'keperluan' => 'KSA Padi Desember 2026',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-21',
                'waktu_mulai' => '2026-12-21',
                'waktu_selesai' => '2026-12-31',
                'nomor_urut_mulai' => 4452,
            ])
            ->call('create')
            ->assertRedirect();

        $created = SuratTugas::where('survey_id', $ksa->id)->where('user_id', $pegawai->id)->first();
        $this->assertNotNull($created);
        $this->assertNotNull($created->overlap_reason);
        $this->assertStringContainsString('B-4451/33210/KP.650/2026', $created->overlap_reason);
    }

    public function test_ketua_tim_can_bypass_short_overlap_only_with_mandatory_overlap_reason(): void
    {
        $ketuaTim = User::factory()->create(['name' => 'Ketua Tim Produksi']);
        $ketuaTim->assignRole('Ketua Tim');

        $pegawai = User::factory()->create(['name' => 'BUDI']);
        $pegawai->assignRole('Organik');

        $surveiA = Survey::create(['name' => 'Survei A', 'is_active' => true]);
        $surveiB = Survey::create(['name' => 'Survei B', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $surveiB->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $surveiA, '2026-12-10', '2026-12-15', 100);

        $this->actingAs($ketuaTim);

        // Without overlap_reason when abaikan_validasi=true -> validation error
        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas',
                'keperluan' => 'Survei B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-14',
                'nomor_urut_mulai' => 101,
                'abaikan_validasi' => true,
                'overlap_reason' => '',
            ])
            ->call('create')
            ->assertHasFormErrors(['overlap_reason']);

        // With overlap_reason -> succeeds and persists overlap_reason
        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas',
                'keperluan' => 'Survei B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-14',
                'nomor_urut_mulai' => 101,
                'abaikan_validasi' => true,
                'overlap_reason' => 'Jadwal lapangan berbeda hari dengan Survei A',
            ])
            ->call('create')
            ->assertRedirect();

        $created = SuratTugas::where('survey_id', $surveiB->id)->where('user_id', $pegawai->id)->first();
        $this->assertNotNull($created);
        $this->assertSame('Jadwal lapangan berbeda hari dengan Survei A', $created->overlap_reason);
    }

    public function test_operator_is_still_blocked_on_short_duration_overlap(): void
    {
        $operator = User::factory()->create(['name' => 'Operator']);
        $operator->assignRole('Operator');

        $pegawai = User::factory()->create(['name' => 'SITI']);
        $pegawai->assignRole('Organik');

        $surveiA = Survey::create(['name' => 'Pelatihan A', 'is_active' => true]);
        $surveiB = Survey::create(['name' => 'Pelatihan B', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $surveiB->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $surveiA, '2026-12-10', '2026-12-12', 200);

        $this->actingAs($operator);

        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Peserta',
                'keperluan' => 'Pelatihan B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-13',
                'nomor_urut_mulai' => 201,
            ])
            ->call('create')
            ->assertNoRedirect();

        $this->assertDatabaseMissing('surat_tugas', [
            'survey_id' => $surveiB->id,
            'user_id' => $pegawai->id,
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasSmartOverlapTest.php`
Expected: FAIL (`classifyOverlap` undefined, `overlap_reason` column missing).

- [ ] **Step 3: Create additive migration `database/migrations/2026_12_30_153000_add_overlap_reason_to_surat_tugas_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surat_tugas', function (Blueprint $table) {
            if (! Schema::hasColumn('surat_tugas', 'overlap_reason')) {
                $table->text('overlap_reason')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('surat_tugas', function (Blueprint $table) {
            if (Schema::hasColumn('surat_tugas', 'overlap_reason')) {
                $table->dropColumn('overlap_reason');
            }
        });
    }
};
```

- [ ] **Step 4: Add smart overlap helpers to `app/Models/SuratTugas.php`**

1. Add `'overlap_reason'` to `$fillable`.
2. Add constants & helpers:
```php
    public const LONG_DURATION_THRESHOLD_DAYS = 30;

    /** @var array<int, string> */
    public const OVERLAP_BYPASS_ROLES = ['super_admin', 'Kepala', 'Kasubag', 'Ketua Tim'];

    public static function canBypassOverlap(?User $user): bool
    {
        return $user?->hasAnyRole(self::OVERLAP_BYPASS_ROLES) ?? false;
    }

    public static function isDurationLong(mixed $waktuMulai, mixed $waktuSelesai): bool
    {
        if (! $waktuMulai || ! $waktuSelesai) {
            return false;
        }

        $start = Carbon::parse($waktuMulai)->startOfDay();
        $end = Carbon::parse($waktuSelesai)->startOfDay();
        $days = (int) $start->diffInDays($end, true) + 1;

        return $days >= self::LONG_DURATION_THRESHOLD_DAYS;
    }

    public function isLongDuration(): bool
    {
        return self::isDurationLong($this->waktu_mulai, $this->waktu_selesai);
    }

    /**
     * Classify overlapping Surat Tugas into blocking (both < 30 days) vs soft (either >= 30 days).
     *
     * @return array{blocking: ?self, soft: ?self}
     */
    public static function classifyOverlap(
        int $userId,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): array {
        if (! $waktuMulai || ! $waktuSelesai) {
            return ['blocking' => null, 'soft' => null];
        }

        if (self::isTerlampirUser(User::find($userId))) {
            return ['blocking' => null, 'soft' => null];
        }

        $query = self::with('survey')
            ->where(function ($query) use ($userId) {
                $query->where('user_id', $userId)
                    ->orWhereHas('lampiranUsers', fn ($lq) => $lq->where('users.id', $userId));
            });

        $overlaps = self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->get();
        if ($overlaps->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $incomingIsLong = self::isDurationLong($waktuMulai, $waktuSelesai);
        $blocking = null;
        $soft = null;

        foreach ($overlaps as $candidate) {
            if ($incomingIsLong || $candidate->isLongDuration()) {
                $soft ??= $candidate;
            } else {
                $blocking ??= $candidate;
            }
        }

        return ['blocking' => $blocking, 'soft' => $soft];
    }

    /**
     * Classify overlapping Surat Tugas across lampiran members.
     *
     * @param  array<int, mixed>  $userIds
     * @return array{blocking: ?array{user: User, overlap: self}, soft: ?array{user: User, overlap: self}}
     */
    public static function classifyLampiranOverlap(
        array $userIds,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): array {
        if (! $waktuMulai || ! $waktuSelesai) {
            return ['blocking' => null, 'soft' => null];
        }

        $cleanIds = collect($userIds)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $users = User::whereIn('id', $cleanIds->all())->get()->keyBy('id');
        $eligibleIds = $cleanIds
            ->filter(function (int $id) use ($users): bool {
                $user = $users->get($id);

                return $user !== null && ! self::isTerlampirUser($user);
            })
            ->values();

        if ($eligibleIds->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $eligibleIdList = $eligibleIds->all();
        $query = self::with([
            'survey',
            'lampiranUsers' => fn ($lq) => $lq->select('users.id'),
        ])->where(function ($q) use ($eligibleIdList) {
            $q->whereIn('user_id', $eligibleIdList)
                ->orWhereHas('lampiranUsers', fn ($lq) => $lq->whereIn('users.id', $eligibleIdList));
        });

        $overlaps = self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->get();
        if ($overlaps->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $incomingIsLong = self::isDurationLong($waktuMulai, $waktuSelesai);
        $blocking = null;
        $soft = null;

        foreach ($eligibleIds as $userId) {
            $userOverlaps = $overlaps->filter(fn (self $st): bool => (int) $st->user_id === $userId
                || $st->lampiranUsers->contains('id', $userId));

            foreach ($userOverlaps as $candidate) {
                $match = ['user' => $users->get($userId), 'overlap' => $candidate];
                if ($incomingIsLong || $candidate->isLongDuration()) {
                    $soft ??= $match;
                } else {
                    $blocking ??= $match;
                }
            }
        }

        return ['blocking' => $blocking, 'soft' => $soft];
    }

    public static function formatSoftOverlapNote(self $overlap): string
    {
        $surveyName = $overlap->survey?->name ?? $overlap->keperluan ?? 'Kegiatan';
        $nomor = $overlap->nomor_surat ?: "#{$overlap->id}";
        $tglMulai = $overlap->waktu_mulai ? Carbon::parse($overlap->waktu_mulai)->translatedFormat('d M Y') : '-';
        $tglSelesai = $overlap->waktu_selesai ? Carbon::parse($overlap->waktu_selesai)->translatedFormat('d M Y') : '-';

        return "Beririsan otomatis (periode panjang >= " . self::LONG_DURATION_THRESHOLD_DAYS . " hari) dengan {$nomor} - {$surveyName} ({$tglMulai} s/d {$tglSelesai})";
    }
```

---

### Task 2: Wire Shared Bypass Fields, Smart Validation & Approver Indicator Across Filament Pages

**Files:**
- Modify: `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/CreateBulkSuratTugas.php`
- Modify: `app/Filament/Resources/SuratTugasResource.php`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/CreateSuratTugas.php`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/EditSuratTugas.php`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/ManageBlockedNumbers.php`

- [ ] **Step 1: Add `makeOverlapBypassFields()` in `SuratTugasFormFactory.php`**

```php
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
```

- [ ] **Step 2: Update `CreateBulkSuratTugas.php`, `CreateSuratTugas.php`, `EditSuratTugas.php`, `ManageBlockedNumbers.php`, and `SuratTugasFormFactory::createSuratTugasFromBlocked()`**

1. Replace the old `Toggle::make('abaikan_validasi')` blocks with `...SuratTugasFormFactory::makeOverlapBypassFields()`.
2. In `CreateBulkSuratTugas::create()`:
   - Check `abaikan_validasi` ONLY if `SuratTugas::canBypassOverlap(auth()->user())` (defense in depth!).
   - If `$abaikanValidasi` and `blank(trim((string) ($data['overlap_reason'] ?? '')))`, fail with validation message asking for `Alasan Tumpang Tindih`.
   - For lampiran & each `$userId`: call `SuratTugas::classifyLampiranOverlap(...)` / `SuratTugas::classifyOverlap(...)`.
   - If `! $abaikanValidasi && $result['blocking'] !== null` → throw `Overlap:` exception (same error message format).
   - Determine `$recordOverlapReason`:
     - If `$abaikanValidasi && filled($manualReason)` (and either blocking or soft overlap exists, or bypass toggled) → `$manualReason`.
     - Else if `$result['soft'] !== null` → `SuratTugas::formatSoftOverlapNote($result['soft'])`, and push employee summary into `$softWarnings[]`.
     - Else → `null`.
   - Save `'overlap_reason' => $recordOverlapReason` on `SuratTugas::create(...)`.
   - After commit, if `! empty($softWarnings)`, send an additional Filament `Notification::make()->warning()` showing which employees have soft overlaps with long-duration STs.
3. Apply the same clean classification + `overlap_reason` persistence in `CreateSuratTugas`, `EditSuratTugas`, `ManageBlockedNumbers`, and `SuratTugasFormFactory::createSuratTugasFromBlocked()`.

- [ ] **Step 3: Add `⚠️ Beririsan` Indicator, Tooltip & Filter in `SuratTugasResource::table()`**

In `app/Filament/Resources/SuratTugasResource.php`:
- On `TextColumn::make('status')`:
```php
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'warning',
                    })
                    ->description(fn (SuratTugas $record): ?string => filled($record->overlap_reason) ? '⚠️ Beririsan' : null)
                    ->tooltip(fn (SuratTugas $record): ?string => filled($record->overlap_reason) ? "Catatan Beririsan: {$record->overlap_reason}" : null)
                    ->sortable(),
```
- In `table()->filters([...])`, add:
```php
                \Filament\Tables\Filters\Filter::make('beririsan')
                    ->label('Hanya yang Beririsan')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('overlap_reason')->where('overlap_reason', '!=', '')),
```

- [ ] **Step 4: Run full test suite**

Run: `php artisan test tests/Feature/SuratTugasSmartOverlapTest.php tests/Feature/SuratTugasOverlapTest.php && php artisan test --compact`
Expected: ALL tests PASS (zero regressions).

- [ ] **Step 5: Run additive migration, update `README.md` Changelog, commit, push, and deploy via `deploy.sh`**
