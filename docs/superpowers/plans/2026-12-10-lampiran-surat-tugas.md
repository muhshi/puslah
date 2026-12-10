# Lampiran Surat Tugas Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mengganti alur manual user dummy `Terlampir` pada Surat Tugas agar daftar petugas lampiran dapat dipilih langsung dari database (multi-select User), divalidasi bentrok tanggal lintas kegiatan, ditampilkan pada halaman verifikasi QR, dan otomatis dicetak sebagai halaman lampiran tabel pada PDF Surat Tugas.

**Architecture:** Menambahkan tabel pivot `surat_tugas_lampiran` (`surat_tugas_id`, `user_id`, `urutan`) pada relasi `belongsToMany` di `SuratTugas` dan `User`. Saat user `Terlampir`/`Lampiran` dipilih sebagai `user_id` di form Surat Tugas, field multi-select `lampiran_user_ids` muncul, memvalidasi bentrok tanggal tiap petugas lintas semua kegiatan (`SuratTugas::getOverlap`), dan menyimpan urutan pilihan ke pivot. `SuratTugasPdfService`, `GenerateBulkSuratTugasZip`, dan route preview berbagi satu builder view-data agar halaman lampiran 4-kolom (`NO`, `NAMA`, `JABATAN`, `BERTUGAS SEBAGAI`) selalu ter-render konsisten mengikuti layout resmi BPS Demak.

**Tech Stack:** Laravel 12, Filament v4/v5 (`Filament\Schemas`, `Filament\Forms`, `Filament\Tables`), Livewire, Barryvdh DomPDF, SQLite (`:memory:` untuk PHPUnit), PHPUnit 11.

**Spec:** Inline — disepakati melalui sesi `/grill-me` (10 Desember 2026) beserta referensi visual layout resmi BPS Kabupaten Demak.

## Global Constraints

- **Database safety:** Dilarang menjalankan `migrate:fresh`, `truncate`, atau menghapus tabel/data; gunakan migrasi aditif (`Schema::create` / `dropIfExists` pada `down()`).
- **Trigger workflow:** Tetap memilih user dummy bernama `Terlampir` atau `Lampiran` (case-insensitive) sebagai `user_id`; input petugas lampiran hanya berupa multi-select `User` dari database (tanpa input manual per baris).
- **Layout PDF Lampiran (sesuai contoh resmi):**
  - Halaman 1 Surat Tugas tidak diubah (`Kepada -> Nama: Terlampir`, `Jabatan: <$surat->jabatan>`, footer QR tetap di posisi `fixed`).
  - Halaman 2+ (`page-break-before: always`) hanya muncul jika `lampiranUsers` tidak kosong.
  - Header rata kiri atas (bukan kanan atas):
    - `Lampiran Surat Tugas : {{ $surat->keperluan }}`
    - `Nomor : {{ $surat->nomor_surat }}`
    - `Tanggal : {{ $surat->tanggal->translatedFormat('d F Y') }}`
  - Tabel 4 kolom ber-border penuh: `NO` | `N A M A` | `JABATAN` | `BERTUGAS SEBAGAI`, disertai baris nomor kolom `(1)` | `(2)` | `(3)` | `(4)`.
  - Isi kolom: `(1)` nomor urut `1..N`, `(2)` `$member->profile?->full_name ?: $member->name`, `(3)` `$member->profile?->jabatan ?: '-'`, `(4)` `$surat->jabatan ?: 'Petugas Lapangan'`.
  - Tidak ada blok tanda tangan tambahan di bawah tabel lampiran; footer QR elektronik `position: fixed` pada halaman 1 otomatis tampil di margin bawah halaman lampiran.
- **Overlap & LPD rules:** Validasi bentrok tanggal (`SuratTugas::getOverlap`) wajib mengecek lintas semua survei/kegiatan untuk `user_id` utama maupun seluruh `lampiran_user_ids` (kecuali `abaikan_validasi = true` oleh Admin/Kepala/Kasubag). Alur LPD tidak berubah (Surat Tugas `Terlampir` tidak dimunculkan di menu LPD petugas).
- **QR Verification:** Halaman publik `/surat-tugas/verify/{hash}` menampilkan daftar petugas lampiran bila `lampiranUsers` ada.
- **Workflow selesai fitur:** Setelah seluruh tes terverifikasi lulus, commit & push serta perbarui Changelog di `README.md`.

## Review Focus

1. **Legacy `Terlampir` Surat Tugas (tanpa baris di `surat_tugas_lampiran`):** Render PDF hanya menghasilkan 1 halaman tanpa halaman lampiran kosong, halaman verifikasi QR tidak error, dan `EditSuratTugas` tetap dapat dibuka & disimpan ulang tanpa error validasi wajib.
2. **Lampiran multi-halaman (>35–40 petugas):** `<thead>` (baris judul kolom + baris `(1)-(4)`) harus mengulang di halaman berikutnya (`display: table-header-group`), baris tabel tidak terpotong di tengah (`page-break-inside: avoid`), dan margin bawah cukup agar tabel tidak bertabrakan dengan footer QR `position: fixed`.
3. **Bentrok tanggal lintas kegiatan pada `user_id` vs `lampiran_user_ids`:** User yang sudah punya ST reguler di Kegiatan A pada 10–12 Mei harus ditolak saat akan dimasukkan ke Lampiran ST Kegiatan B pada 11–13 Mei (dan sebaliknya: user di Lampiran ST Kegiatan A harus ditolak di ST reguler maupun Lampiran ST Kegiatan B), sementara edit ST yang sama tidak bentrok dengan dirinya sendiri (`$excludeId`), dan `abaikan_validasi` melewati cek tersebut.
4. **User tanpa `UserProfile` atau `jabatan` kosong:** PDF lampiran dan halaman verifikasi QR harus tetap aman menampilkan `$member->name` dan `'-'` tanpa null-pointer error.
5. **Urutan seleksi & eksklusi user dummy:** Urutan baris di tabel lampiran mengikuti urutan pilihan (`urutan`), dan user dummy `Terlampir`/`Lampiran` tidak pernah muncul sebagai opsi anggota lampiran maupun memicu false-positive overlap saat menjadi `user_id` induk.

---

### Task 1: Migrasi `surat_tugas_lampiran` & Relasi Model

**Files:**
- Create: `database/migrations/2026_12_10_100000_create_surat_tugas_lampiran_table.php`
- Modify: `app/Models/SuratTugas.php:60-95`
- Modify: `app/Models/User.php:82-91`
- Test: `tests/Feature/SuratTugasLampiranModelTest.php`

**Interfaces:**
- Produces:
  - Table `surat_tugas_lampiran` (`id`, `surat_tugas_id` FK cascade, `user_id` FK cascade, `urutan` unsignedInteger default `0`, `timestamps`, unique `['surat_tugas_id', 'user_id']`)
  - `SuratTugas::isTerlampirUser(?User $user): bool`
  - `SuratTugas::isTerlampirUserId(mixed $userId): bool`
  - `SuratTugas::lampiranUsers(): BelongsToMany`
  - `SuratTugas::syncLampiranUsers(array $userIds): void`
  - `User::lampiranSuratTugas(): BelongsToMany`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/SuratTugasLampiranModelTest.php` asserting:
- `SuratTugas::isTerlampirUser()` returns `true` for user names `'Terlampir'`, `'Petugas Terlampir'`, `'Lampiran'`, `'lampiran 1'`, and `false` for `'Budi Santoso'` or `null`.
- `SuratTugas::isTerlampirUserId()` matches by user ID and returns `false` for `null` or missing ID.
- `$surat->syncLampiranUsers([$u3->id, $u1->id, $u2->id])` persists pivot rows with sequential `urutan` (`1, 2, 3`) and deduplicates repeated IDs, and `$surat->lampiranUsers` returns them in exact `[$u3->id, $u1->id, $u2->id]` order.
- `$u1->lampiranSuratTugas` returns the parent `SuratTugas`.
- Legacy `SuratTugas` with no pivot rows returns empty `lampiranUsers` collection without errors.

```php
<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SuratTugasLampiranModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_identifies_terlampir_and_lampiran_users_case_insensitively(): void
    {
        $terlampir = User::factory()->create(['name' => 'Terlampir']);
        $lampiran = User::factory()->create(['name' => 'Petugas Lampiran']);
        $regular = User::factory()->create(['name' => 'Budi Santoso']);

        $this->assertTrue(SuratTugas::isTerlampirUser($terlampir));
        $this->assertTrue(SuratTugas::isTerlampirUser($lampiran));
        $this->assertFalse(SuratTugas::isTerlampirUser($regular));
        $this->assertFalse(SuratTugas::isTerlampirUser(null));

        $this->assertTrue(SuratTugas::isTerlampirUserId($terlampir->id));
        $this->assertFalse(SuratTugas::isTerlampirUserId($regular->id));
        $this->assertFalse(SuratTugas::isTerlampirUserId(null));
    }

    public function test_it_syncs_and_orders_lampiran_users_and_handles_legacy_empty_records(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $u1 = User::factory()->create(['name' => 'Andi']);
        $u2 = User::factory()->create(['name' => 'Budi']);
        $u3 = User::factory()->create(['name' => 'Citra']);
        $survey = Survey::create(['name' => 'Susenas 2026']);

        $surat = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas 2026',
            'tanggal' => '2026-03-01',
            'waktu_mulai' => '2026-03-01',
            'waktu_selesai' => '2026-03-10',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        $this->assertCount(0, $surat->lampiranUsers);

        $surat->syncLampiranUsers([$u3->id, $u1->id, $u2->id, $u1->id]);

        $this->assertSame(
            [$u3->id, $u1->id, $u2->id],
            $surat->fresh()->lampiranUsers->pluck('id')->all()
        );
        $this->assertTrue($u1->fresh()->lampiranSuratTugas->contains('id', $surat->id));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasLampiranModelTest.php`
Expected: FAIL with undefined method `SuratTugas::isTerlampirUser`.

- [ ] **Step 3: Create migration `database/migrations/2026_12_10_100000_create_surat_tugas_lampiran_table.php`**

Create `surat_tugas_lampiran` with `id()`, `foreignId('surat_tugas_id')->constrained('surat_tugas')->cascadeOnDelete()`, `foreignId('user_id')->constrained('users')->cascadeOnDelete()`, `unsignedInteger('urutan')->default(0)`, `timestamps()`, and `unique(['surat_tugas_id', 'user_id'])`. `down()` drops if exists.

- [ ] **Step 4: Implement `SuratTugas` and `User` relationships and helpers**

In `app/Models/SuratTugas.php`:
- Import `Illuminate\Database\Eloquent\Relations\BelongsToMany`.
- Add `lampiranUsers(): BelongsToMany` referencing `surat_tugas_lampiran` with `->withPivot('urutan')->withTimestamps()->orderBy('surat_tugas_lampiran.urutan')->orderBy('surat_tugas_lampiran.id')`.
- Add `public static function isTerlampirUser(?User $user): bool` checking `stripos($user->name, 'terlampir') !== false || stripos($user->name, 'lampiran') !== false`.
- Add `public static function isTerlampirUserId(mixed $userId): bool` returning `false` if blank, else `self::isTerlampirUser(User::find($userId))`.
- Add `public function syncLampiranUsers(array $userIds): void` filtering unique positive integers (excluding `Terlampir`/`Lampiran` dummy user IDs if accidentally passed) and calling `$this->lampiranUsers()->sync(...)` keyed by `user_id => ['urutan' => $index + 1]`.

In `app/Models/User.php`:
- Add `lampiranSuratTugas(): BelongsToMany` referencing `surat_tugas_lampiran` with `->withPivot('urutan')->withTimestamps()`.

- [ ] **Step 5: Run tests to verify pass**

Run: `php artisan test tests/Feature/SuratTugasLampiranModelTest.php`
Expected: PASS (2 tests passing).

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_12_10_100000_create_surat_tugas_lampiran_table.php app/Models/SuratTugas.php app/Models/User.php tests/Feature/SuratTugasLampiranModelTest.php
git commit -m "feat(surat-tugas): add surat_tugas_lampiran table and model relations"
```

---

### Task 2: Validasi Bentrok Lintas Kegiatan & Filter Peserta

**Files:**
- Modify: `app/Models/SuratTugas.php:260-314`
- Modify: `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php:170-200`
- Test: `tests/Feature/SuratTugasOverlapTest.php`

**Interfaces:**
- Consumes: `SuratTugas::isTerlampirUser()`, `SuratTugas::lampiranUsers()`, `User::lampiranSuratTugas()`
- Produces:
  - `SuratTugas::getOverlap(int $userId, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): ?self` (lintas kegiatan, memeriksa `user_id` maupun `lampiranUsers`)
  - `SuratTugas::getFirstLampiranOverlap(array $userIds, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): ?array{user: User, overlap: SuratTugas}`
  - `SuratTugas::validateLampiranOverlaps(array $userIds, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): void` (throws `ValidationException` dengan key `'lampiran_user_ids'`)
  - `SuratTugasFormFactory::getLampiranParticipantOptions(?int $surveyId, ?int $excludeSuratTugasId = null): array<int, string>`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/SuratTugasOverlapTest.php` testing:
1. Cross-survey overlap on `user_id` (`Survey A` 10–15 Mei vs `Survey B` 12–14 Mei) returns the overlapping `SuratTugas`, while non-overlapping dates (16–20 Mei) return `null`.
2. User inside `lampiranUsers` of `Survey A` (10–15 Mei) triggers `getOverlap()` when checked for a regular ST or another lampiran ST in `Survey B` (12–14 Mei).
3. Updating the same `SuratTugas` (`$excludeId = $st->id`) does NOT report overlap against itself.
4. `SuratTugas::validateLampiranOverlaps()` throws `ValidationException` for `'lampiran_user_ids'` when any selected user overlaps, and skips dummy `Terlampir`/`Lampiran` user.
5. `SuratTugasFormFactory::getLampiranParticipantOptions($survey->id)` excludes `Terlampir`/`Lampiran` users and excludes users already assigned to `$survey` via either `user_id` or `lampiranUsers` when `!$survey->is_multiple`, while keeping users assigned to `$excludeSuratTugasId` when editing.
6. Run existing `PelatihanUiTest` to verify nothing breaks.

```php
<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SuratTugasOverlapTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_overlap_checks_across_all_surveys_and_lampiran_members(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitraA = User::factory()->create(['name' => 'Mitra A']);
        $mitraB = User::factory()->create(['name' => 'Mitra B']);
        $surveyA = Survey::create(['name' => 'Susenas']);
        $surveyB = Survey::create(['name' => 'Sakernas']);

        $stLampiran = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $surveyA->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
        $stLampiran->syncLampiranUsers([$mitraA->id]);

        // Cross-survey overlap against lampiran member
        $overlap = SuratTugas::getOverlap($mitraA->id, $surveyB->id, '2026-05-12', '2026-05-14');
        $this->assertNotNull($overlap);
        $this->assertSame($stLampiran->id, $overlap->id);

        // Editing same ST excludes itself
        $this->assertNull(SuratTugas::getOverlap($mitraA->id, $surveyA->id, '2026-05-10', '2026-05-15', $stLampiran->id));

        // Non-overlapping dates pass
        $this->assertNull(SuratTugas::getOverlap($mitraA->id, $surveyB->id, '2026-05-16', '2026-05-20'));

        // Terlampir dummy user is never considered overlapping
        $this->assertNull(SuratTugas::getOverlap($dummy->id, $surveyB->id, '2026-05-12', '2026-05-14'));

        // validateLampiranOverlaps throws ValidationException on lampiran_user_ids
        $this->expectException(ValidationException::class);
        SuratTugas::validateLampiranOverlaps([$mitraB->id, $mitraA->id], $surveyB->id, '2026-05-12', '2026-05-14');
    }

    public function test_lampiran_participant_options_exclude_dummy_and_already_assigned_users(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra1 = User::factory()->create(['name' => 'Mitra 1']);
        $mitra2 = User::factory()->create(['name' => 'Mitra 2']);
        $survey = Survey::create(['name' => 'Susenas', 'is_multiple' => false]);

        foreach ([$dummy, $mitra1, $mitra2] as $u) {
            SurveyUser::create(['survey_id' => $survey->id, 'user_id' => $u->id]);
        }

        $st = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
        $st->syncLampiranUsers([$mitra1->id]);

        $options = SuratTugasFormFactory::getLampiranParticipantOptions($survey->id);
        $this->assertArrayNotHasKey($dummy->id, $options);
        $this->assertArrayNotHasKey($mitra1->id, $options);
        $this->assertArrayHasKey($mitra2->id, $options);

        // When editing $st itself, $mitra1 remains selectable
        $editOptions = SuratTugasFormFactory::getLampiranParticipantOptions($survey->id, $st->id);
        $this->assertArrayHasKey($mitra1->id, $editOptions);
        $this->assertArrayHasKey($mitra2->id, $editOptions);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasOverlapTest.php`
Expected: FAIL because `getOverlap` still filters by `$surveyId` and doesn't check `lampiranUsers`, and `validateLampiranOverlaps` / `getLampiranParticipantOptions` don't exist yet.

- [ ] **Step 3: Implement cross-survey & lampiran overlap validation in `app/Models/SuratTugas.php`**

- Update `getOverlap(int $userId, ?int $surveyId, $waktuMulai, $waktuSelesai, ?int $excludeId = null): ?self`:
  - Return `null` if `!$waktuMulai || !$waktuSelesai`.
  - Check `self::isTerlampirUser(User::find($userId))` -> return `null`.
  - Query across all surveys (do NOT filter by `$surveyId`) with `->where(fn ($q) => $q->where('user_id', $userId)->orWhereHas('lampiranUsers', fn ($lq) => $lq->where('users.id', $userId)))`, excluding `$excludeId`, and overlapping date condition `waktu_mulai <= $selesai` AND `waktu_selesai >= $mulai`.
- Add `getFirstLampiranOverlap(array $userIds, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): ?array` returning `['user' => $user, 'overlap' => $overlap]` for the first conflicting member (batch-loading `User::whereIn('id', $userIds)->get()->keyBy('id')` to avoid N+1).
- Add `validateLampiranOverlaps(array $userIds, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): void` calling `getFirstLampiranOverlap(...)` and throwing `ValidationException::withMessages(['lampiran_user_ids' => self::formatOverlapMessage($userName, $overlap)])`.

- [ ] **Step 4: Implement `getLampiranParticipantOptions` & update `getSurveyParticipantOptions` in `SuratTugasFormFactory.php`**

- In `getSurveyParticipantOptions`: when `$enforceSingleConstraint && $survey && !$survey->is_multiple`, also exclude users who are already in `lampiranSuratTugas` for `$surveyId` (`->whereDoesntHave('user.lampiranSuratTugas', fn ($lq) => $lq->where('surat_tugas.survey_id', $surveyId))`) unless `includeTerlampir` matches dummy user.
- Add `getLampiranParticipantOptions(?int $surveyId, ?int $excludeSuratTugasId = null): array`:
  - When `$surveyId` is present: query `SurveyUser::where('survey_id', $surveyId)` excluding `Terlampir`/`Lampiran` users (`whereHas('user', ...)` checking `LOWER(name) NOT LIKE '%terlampir%' AND LOWER(name) NOT LIKE '%lampiran%'`). If `!$survey->is_multiple`, exclude users who already have ST on `$surveyId` via `suratTugas` or `lampiranSuratTugas` (excluding `$excludeSuratTugasId`). Format labels via `formatParticipantLabel($su, $survey)`.
  - When `$surveyId` is `null`: query `User::with('profile')` excluding `Terlampir`/`Lampiran` names, returning `[$user->id => "{$user->name} ({$jabatan})"]`.

- [ ] **Step 5: Run tests to verify pass**

Run: `php artisan test tests/Feature/SuratTugasOverlapTest.php tests/Feature/PelatihanUiTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Models/SuratTugas.php app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php tests/Feature/SuratTugasOverlapTest.php
git commit -m "feat(surat-tugas): enforce cross-survey overlap validation for lampiran members"
```

---

### Task 3: Form Filament, Tabel, Create/Edit, & Blocked Numbers untuk Lampiran

**Files:**
- Modify: `app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php:51-129,259-305`
- Modify: `app/Filament/Resources/SuratTugasResource.php:71-147,369-378,807-821`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/CreateSuratTugas.php:43-92`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/EditSuratTugas.php:30-120`
- Test: `tests/Feature/SuratTugasLampiranFormTest.php`

**Interfaces:**
- Consumes: `SuratTugas::isTerlampirUserId()`, `SuratTugas::syncLampiranUsers()`, `SuratTugas::validateLampiranOverlaps()`, `SuratTugas::getFirstLampiranOverlap()`, `SuratTugasFormFactory::getLampiranParticipantOptions()`
- Produces:
  - `SuratTugasFormFactory::makeLampiranUsersField(): Select` (shared by `SuratTugasResource::form` and `getBlockedNumberFormSchema`)
  - Form field `lampiran_user_ids` (multi-select, visible saat `SuratTugas::isTerlampirUserId($get('user_id'))`, required pada create / ketika user `Terlampir` baru dipilih)
  - Table column `user.name` menampilkan deskripsi jumlah petugas lampiran (misal `34 petugas terlampir`) bila `lampiran_users_count > 0`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/SuratTugasLampiranFormTest.php` testing via Livewire (`CreateSuratTugas`, `EditSuratTugas`, `ListSuratTugas`):
1. Creating a Surat Tugas with `user_id` = `Terlampir`, `jabatan` = `'Petugas Lapangan'`, and `lampiran_user_ids` = `[$u2->id, $u1->id]` persists the `SuratTugas` and syncs `lampiran_user_ids` in order `[$u2->id, $u1->id]`.
2. Creating a Surat Tugas with `user_id` = `Terlampir` fails validation if one of `lampiran_user_ids` overlaps dates with an existing ST in another survey (unless `abaikan_validasi` is `true`).
3. Editing that Surat Tugas in `EditSuratTugas` pre-fills `lampiran_user_ids`, allows updating members (`[$u1->id, $u3->id]`), and clears `lampiranUsers` if `user_id` is switched to a regular employee.
4. Editing a legacy `Terlampir` Surat Tugas that has 0 `lampiranUsers` succeeds without requiring `lampiran_user_ids`.
5. `SuratTugasFormFactory::createSuratTugasFromBlocked()` syncs `lampiran_user_ids` and enforces overlap check when `user_id` is `Terlampir`.
6. `ListSuratTugas` renders and shows lampiran count description on `Terlampir` rows.

```php
<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Pages\CreateSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\EditSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\BlockedSuratTugasNumber;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasLampiranFormTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Gate::before(fn () => true);

        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->admin->assignRole('super_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    public function test_create_and_edit_surat_tugas_with_lampiran_users_and_overlap_guard(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra1 = User::factory()->create(['name' => 'Mitra Satu']);
        $mitra2 = User::factory()->create(['name' => 'Mitra Dua']);
        $mitra3 = User::factory()->create(['name' => 'Mitra Tiga']);

        $survey1 = Survey::create(['name' => 'Susenas Maret', 'is_active' => true]);
        $survey2 = Survey::create(['name' => 'Sakernas Agustus', 'is_active' => true]);

        foreach ([$dummy, $mitra1, $mitra2, $mitra3] as $u) {
            SurveyUser::create(['survey_id' => $survey1->id, 'user_id' => $u->id]);
            SurveyUser::create(['survey_id' => $survey2->id, 'user_id' => $u->id]);
        }

        // Create via Livewire CreateSuratTugas
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey1->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra2->id, $mitra1->id],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Pemutakhiran Rumah Tangga Susenas',
                'tempat_tugas' => 'Kabupaten Demak',
                'tanggal' => '2026-03-01',
                'waktu_mulai' => '2026-03-01',
                'waktu_selesai' => '2026-03-10',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $st = SuratTugas::where('user_id', $dummy->id)->firstOrFail();
        $this->assertSame([$mitra2->id, $mitra1->id], $st->lampiranUsers->pluck('id')->all());

        // Cross-survey overlap blocked in CreateSuratTugas
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey2->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra1->id, $mitra3->id],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Sakernas',
                'tanggal' => '2026-03-05',
                'waktu_mulai' => '2026-03-05',
                'waktu_selesai' => '2026-03-12',
            ])
            ->call('create')
            ->assertHasFormErrors(['lampiran_user_ids']);

        // Edit pre-fills and updates lampiran_user_ids
        Livewire::test(EditSuratTugas::class, ['record' => $st->getRouteKey()])
            ->assertFormSet([
                'lampiran_user_ids' => [$mitra2->id, $mitra1->id],
            ])
            ->fillForm([
                'lampiran_user_ids' => [$mitra1->id, $mitra3->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$mitra1->id, $mitra3->id], $st->fresh()->lampiranUsers->pluck('id')->all());

        // ListSuratTugas renders with lampiran count
        Livewire::test(ListSuratTugas::class)->assertSuccessful();
    }

    public function test_legacy_terlampir_without_pivot_can_be_edited_and_blocked_number_supports_lampiran(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra = User::factory()->create(['name' => 'Mitra Empat']);
        $survey = Survey::create(['name' => 'Survey Legacy', 'is_active' => true]);

        $legacySt = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0010/33210/KP.650/2026',
            'nomor_urut' => 10,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Lama',
            'tanggal' => '2026-04-01',
            'waktu_mulai' => '2026-04-01',
            'waktu_selesai' => '2026-04-02',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        Livewire::test(EditSuratTugas::class, ['record' => $legacySt->getRouteKey()])
            ->fillForm(['keperluan' => 'Diperbarui'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Diperbarui', $legacySt->fresh()->keperluan);

        $blocked = BlockedSuratTugasNumber::create([
            'year' => 2026,
            'nomor_urut' => 11,
            'blocked_by' => $this->admin->id,
        ]);

        $fromBlocked = SuratTugasFormFactory::createSuratTugasFromBlocked($blocked, [
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'lampiran_user_ids' => [$mitra->id],
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Dari Nomor Blokir',
            'tanggal' => '2026-04-10',
            'waktu_mulai' => '2026-04-10',
            'waktu_selesai' => '2026-04-12',
        ]);

        $this->assertSame([$mitra->id], $fromBlocked->lampiranUsers->pluck('id')->all());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasLampiranFormTest.php`
Expected: FAIL because `lampiran_user_ids` form field & persistence logic do not exist yet.

- [ ] **Step 3: Add `makeLampiranUsersField()` and blocked-number support in `SuratTugasFormFactory.php`**

- Implement `SuratTugasFormFactory::makeLampiranUsersField(): Select`:
  - `Select::make('lampiran_user_ids')` with label `'Daftar Petugas Lampiran'`, `->multiple()`, `->searchable()`, `->preload()`.
  - `->options(fn (Get $get, ?SuratTugas $record) => self::getLampiranParticipantOptions($get('survey_id') ? (int) $get('survey_id') : null, $record?->id))`
  - `->visible(fn (Get $get) => SuratTugas::isTerlampirUserId($get('user_id')))`
  - `->required(fn (Get $get, ?SuratTugas $record) => SuratTugas::isTerlampirUserId($get('user_id')) && ($record === null || $record->lampiranUsers()->exists()))` (memastikan ST Terlampir baru wajib punya minimal 1 petugas, sementara ST lama tanpa pivot tetap bisa diedit).
  - `->helperText('Pilih petugas yang akan dicantumkan di halaman lampiran Surat Tugas.')`.
- Reset `lampiran_user_ids` to `[]` inside `survey_id` `afterStateUpdated` in `getBlockedNumberFormSchema` and `SuratTugasResource::form`.
- Include `self::makeLampiranUsersField()` right after `user_id` in `getBlockedNumberFormSchema`.
- In `createSuratTugasFromBlocked`: extract `$lampiranIds = $data['lampiran_user_ids'] ?? []`; when `SuratTugas::isTerlampirUserId($data['user_id'])` and `!$abaikanValidasi`, call `SuratTugas::getFirstLampiranOverlap(...)` and throw `new Exception("Overlap: ...")` if found; after `SuratTugas::create(...)`, call `$suratTugas->syncLampiranUsers($lampiranIds)`.

- [ ] **Step 4: Wire `SuratTugasResource.php`, `CreateSuratTugas.php`, and `EditSuratTugas.php`**

- In `SuratTugasResource::form`: add `SuratTugasFormFactory::makeLampiranUsersField()` right after `user_id`, and reset `$set('lampiran_user_ids', [])` when `survey_id` changes or when `user_id` changes to a non-terlampir user.
- In `SuratTugasResource::table`: update `user.name` column `->description(fn (SuratTugas $record) => $record->lampiran_users_count > 0 ? "{$record->lampiran_users_count} petugas terlampir" : null)`.
- In `SuratTugasResource::getEloquentQuery()`: add `'lampiranUsers'` to `withCount(['laporanPerjalananDinas', 'lampiranUsers'])`.
- In `CreateSuratTugas`:
  - Add `public array $lampiranUserIds = [];`.
  - In `mutateFormDataBeforeCreate`: validate `SuratTugas::validateLampiranOverlaps(...)` when `!$abaikanValidasi && SuratTugas::isTerlampirUserId($data['user_id'])`, store `$this->lampiranUserIds = $data['lampiran_user_ids'] ?? []`, and `unset($data['lampiran_user_ids'])`.
  - In `afterCreate`: if `SuratTugas::isTerlampirUserId($this->record->user_id)` and `!empty($this->lampiranUserIds)`, call `$this->record->syncLampiranUsers($this->lampiranUserIds)`.
- In `EditSuratTugas`:
  - Add `public array $lampiranUserIds = [];`.
  - In `mutateFormDataBeforeFill`: set `$data['lampiran_user_ids'] = $this->record->lampiranUsers()->pluck('users.id')->all();`.
  - In `mutateFormDataBeforeSave`: validate `SuratTugas::validateLampiranOverlaps(..., $this->record->id)` when `!$abaikanValidasi && SuratTugas::isTerlampirUserId($data['user_id'])`, store `$this->lampiranUserIds = $data['lampiran_user_ids'] ?? []`, and `unset($data['lampiran_user_ids'])`.
  - Add `afterSave()`: if `SuratTugas::isTerlampirUserId($this->record->user_id)`, call `$this->record->syncLampiranUsers($this->lampiranUserIds)`; else call `$this->record->syncLampiranUsers([])`.

- [ ] **Step 5: Run tests to verify pass**

Run: `php artisan test tests/Feature/SuratTugasLampiranFormTest.php tests/Feature/PelatihanUiTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Filament/Resources/SuratTugasResource/Support/SuratTugasFormFactory.php app/Filament/Resources/SuratTugasResource.php app/Filament/Resources/SuratTugasResource/Pages/CreateSuratTugas.php app/Filament/Resources/SuratTugasResource/Pages/EditSuratTugas.php tests/Feature/SuratTugasLampiranFormTest.php
git commit -m "feat(surat-tugas): add lampiran multi-select form, table count, and persistence"
```

---

### Task 4: Layout PDF Lampiran, Shared Builder Data, Bulk PDF, & Route Preview

**Files:**
- Modify: `app/Services/SuratTugasPdfService.php:48-96`
- Modify: `app/Jobs/GenerateBulkSuratTugasZip.php:88,211-264`
- Modify: `routes/web.php:66-115`
- Modify: `resources/views/surat-tugas/pdf_table_layout.blade.php:8-115,268-294`
- Test: `tests/Feature/SuratTugasPdfTest.php`

**Interfaces:**
- Consumes: `SuratTugas::lampiranUsers`, `UserProfile::full_name`, `UserProfile::jabatan`
- Produces:
  - `SuratTugasPdfService::buildViewData(SuratTugas $record, bool $isPreview = false): array` (eager-loads `['user.profile', 'survey', 'lampiranUsers.profile']`, ensures `hash`, builds `logoBase64`, `qrBase64`, `periode`, `is_preview`)
  - `resources/views/surat-tugas/pdf_table_layout.blade.php` halaman lampiran 4-kolom sesuai contoh resmi BPS Demak

- [ ] **Step 1: Write the failing test**

Extend `tests/Feature/SuratTugasPdfTest.php` with tests asserting:
1. Regular ST without `lampiranUsers` renders 1 page (`get_page_count() === 1`) and HTML view does not contain `Lampiran Surat Tugas`.
2. ST with `lampiranUsers` (including one member with `UserProfile->jabatan = 'Mitra Statistik'` and one member without `jabatan` in profile) renders `>= 2` pages without DomPDF warnings, and rendered Blade view contains `Lampiran Surat Tugas`, `$surat->keperluan`, `$surat->nomor_surat`, formatted `Tanggal`, table headers `NO`, `N A M A`, `JABATAN`, `BERTUGAS SEBAGAI`, `(1)`, `(2)`, `(3)`, `(4)`, member names, and fallback `'-'` for empty profile jabatan.
3. Multi-page lampiran with 45 `lampiranUsers` renders `>= 3` pages without DomPDF warnings.
4. `routes/web.php` preview route `/surat-tugas/preview/{id}` returns HTTP 200 and includes lampiran data.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasPdfTest.php`
Expected: FAIL because `buildViewData` and the Lampiran section in `pdf_table_layout.blade.php` are not implemented yet.

- [ ] **Step 3: Refactor `SuratTugasPdfService`, `GenerateBulkSuratTugasZip`, and `routes/web.php` to use `buildViewData`**

- In `app/Services/SuratTugasPdfService.php`:
  - Add `public function buildViewData(SuratTugas $record, bool $isPreview = false): array`:
    - `$record->loadMissing(['user.profile', 'survey', 'lampiranUsers.profile']);`
    - Ensure `$record->hash` exists, load cached `logoBase64`, build `qrBase64` when `$record->status === 'approved' || $isPreview`, compute `periode`.
    - Return `['surat' => $record, 'logoBase64' => $logoBase64, 'qrBase64' => $qrBase64, 'periode' => $periode, 'is_preview' => $isPreview]`.
  - Update `renderPdf()` to call `$this->buildViewData($record, $isPreview)` and load `surat-tugas.pdf_table_layout`.
- In `app/Jobs/GenerateBulkSuratTugasZip.php`:
  - Update chunk query (`line 88`) to `with(['survey', 'user.profile', 'lampiranUsers.profile'])`.
  - Update `processPdf()` to reuse `app(SuratTugasPdfService::class)->buildViewData($record, false)` instead of duplicating logo/QR/periode logic.
- In `routes/web.php`:
  - Update `/surat-tugas/preview/{id?}` to use `app(\App\Services\SuratTugasPdfService::class)->buildViewData($surat, true)` and render `view('surat-tugas.pdf_table_layout', $viewData)`.

- [ ] **Step 4: Implement Halaman Lampiran di `resources/views/surat-tugas/pdf_table_layout.blade.php`**

- Keep `@page` bottom margin `2.0cm` (`56.7pt`) so fixed footer (`bottom: -38pt`) never collides with multi-page table rows.
- Keep existing Page 1 markup intact inside `.preview-container` (or render `.preview-container` wrapper around both pages when `$is_preview`).
- Add styles for `.lampiran-page` (`page-break-before: always;`), `.lampiran-meta` (left-aligned label/colon/value table: `Lampiran Surat Tugas`, `Nomor`, `Tanggal`), and `.lampiran-table`:
  - `width: 100%; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 10pt;`
  - `.lampiran-table thead { display: table-header-group; }`
  - `.lampiran-table tr { page-break-inside: avoid; }`
  - `.lampiran-table th, .lampiran-table td { border: 1px solid #000; padding: 3pt 5pt; vertical-align: middle; }`
  - Column widths: `NO` (`32pt`, right/center), `N A M A` (auto, left), `JABATAN` (`125pt`, center), `BERTUGAS SEBAGAI` (`130pt`, center).
  - Header row 1: bold centered `NO`, `N A M A`, `JABATAN`, `BERTUGAS SEBAGAI`.
  - Header row 2: centered `font-size: 8.5pt` `(1)`, `(2)`, `(3)`, `(4)`.
- Render `@if($surat->lampiranUsers->isNotEmpty())` after Page 1 content, looping `$surat->lampiranUsers as $index => $member`:
  - No: `{{ $index + 1 }}`
  - Nama: `{{ $member->profile?->full_name ?: $member->name }}`
  - Jabatan: `{{ $member->profile?->jabatan ?: '-' }}`
  - Bertugas Sebagai: `{{ $surat->jabatan ?: 'Petugas Lapangan' }}`
- Do NOT render any TTD block below the lampiran table; fixed footer at the bottom of `<body>` applies to all pages automatically.

- [ ] **Step 5: Run tests to verify pass**

Run: `php artisan test tests/Feature/SuratTugasPdfTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/SuratTugasPdfService.php app/Jobs/GenerateBulkSuratTugasZip.php routes/web.php resources/views/surat-tugas/pdf_table_layout.blade.php tests/Feature/SuratTugasPdfTest.php
git commit -m "feat(surat-tugas): render lampiran table page in PDF and preview"
```

---

### Task 5: Halaman Verifikasi QR (`/surat-tugas/verify/{hash}`) & Final Verification

**Files:**
- Modify: `routes/web.php:57-63`
- Modify: `resources/views/surat-tugas/verify.blade.php:135-197`
- Test: `tests/Feature/SuratTugasVerifyTest.php`

**Interfaces:**
- Consumes: `SuratTugas::lampiranUsers` with `profile`
- Produces: Seksi daftar petugas terlampir pada `resources/views/surat-tugas/verify.blade.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/SuratTugasVerifyTest.php` asserting:
1. `GET /surat-tugas/verify/{hash}` for a `Terlampir` ST with 2 lampiran users returns HTTP 200 and contains each member's `full_name` (or `name` fallback), `jabatan` (or `'-'` fallback), `$surat->jabatan` (`Petugas Lapangan`), and total count badge.
2. `GET /surat-tugas/verify/{hash}` for a legacy/regular ST without lampiran renders HTTP 200 without rendering the lampiran list block.
3. `GET /surat-tugas/verify/{hash}/pdf` returns HTTP 200 with `%PDF-` payload.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasVerifyTest.php`
Expected: FAIL because `/surat-tugas/verify/{hash}` view does not display lampiran member names yet.

- [ ] **Step 3: Update `routes/web.php` and `resources/views/surat-tugas/verify.blade.php`**

- In `routes/web.php:58`: eager-load `['user.profile', 'survey', 'lampiranUsers.profile']` on `SuratTugas::with(...)`.
- In `resources/views/surat-tugas/verify.blade.php`:
  - After the Pegawai Ditugaskan card (`@if ($surat->lampiranUsers->isNotEmpty())`), render a clean Tailwind card titled `Daftar Petugas Terlampir ({{ $surat->lampiranUsers->count() }} Orang)` with a responsive table showing `No`, `Nama`, `Jabatan` (`$member->profile?->jabatan ?: '-'`), and `Bertugas Sebagai` (`$surat->jabatan ?: 'Petugas Lapangan'`).

- [ ] **Step 4: Run full relevant test suite**

Run: `php artisan test tests/Feature/SuratTugasLampiranModelTest.php tests/Feature/SuratTugasOverlapTest.php tests/Feature/SuratTugasLampiranFormTest.php tests/Feature/SuratTugasPdfTest.php tests/Feature/SuratTugasVerifyTest.php tests/Feature/SuratTugasNumberingTest.php tests/Feature/PelatihanUiTest.php`
Expected: All tests PASS.

- [ ] **Step 5: Update `README.md` Changelog & Commit + Push**

- Tambahkan entri Changelog di `README.md` dengan tanggal implementasi dan ringkasan perubahan fitur Lampiran Surat Tugas.
- Run final test verification: `php artisan test`
- Commit and push changes:

```bash
git add routes/web.php resources/views/surat-tugas/verify.blade.php tests/Feature/SuratTugasVerifyTest.php README.md
git commit -m "feat(surat-tugas): show lampiran members on QR verification page"
git push
```
