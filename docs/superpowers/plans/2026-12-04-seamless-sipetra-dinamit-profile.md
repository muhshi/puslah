# Seamless Profile Sync & Complete Profile UI (SIPETRA ↔ DINAMIT) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make user/employee profile management between SIPETRA (SSOT) and DINAMIT (`d:\Coding\puslah`) seamless—including when admins edit other employees—and complete all missing/broken fields in SIPETRA and DINAMIT profile views.

**Architecture:** SIPETRA remains the Single Source of Truth (SSOT) for identity, employment, contact, and bank data. We fix visibility/missing-field bugs across SIPETRA's admin `UserForm`, self-service `EditProfile`, `UserProfileModal`, and `/api/user`, then introduce a unified `SipetraProfileSyncService` in DINAMIT fed by three channels: (1) real-time webhook on SIPETRA save, (2) 1-click/bulk admin sync & scheduled `sipetra:sync-profiles` command via `db_sipetra`, and (3) complete OAuth `/api/user` mapping on SSO login.

**Tech Stack:** Laravel 12/13, Filament v4/v5, Livewire 3/4, Pest / PHPUnit (SQLite `:memory:` in tests).

## Global Constraints

- Never run `migrate:fresh`, drop, truncate, or delete any database tables/records in live/local databases.
- Tests must run on SQLite `:memory:` (`phpunit.xml`).
- Preserve existing comments and docstrings unrelated to changes.
- Gender values in DINAMIT `user_profiles.gender` are `VARCHAR(1)` (`'L'` / `'P'`), while SIPETRA data may contain `'LK'` / `'PR'` or `'L'` / `'P'`; always normalize before writing to `user_profiles`.
- Webhook calls from SIPETRA to DINAMIT must be best-effort (short timeout, never throw or block SIPETRA form saves when DINAMIT is unreachable).

## Review Focus

- `identity_type` in SIPETRA `User` is cast to `App\Enums\IdentityType`, so Filament `$get('identity_type')` can be either an enum instance or a string; visibility closures must handle both.
- `SipetraUserDataService` and `SipetraProfileSyncService` must gracefully handle missing `sipetra` DB connection or missing fields without crashing Filament pages.
- `UserProfileModal` avatar upload must validate image type/size and clean up previous local avatar files without deleting external URLs.
- `EditUser::afterSave()` in SIPETRA must still persist `EmployeeProfile` updates even when optional fields are cleared to `null`.
- DINAMIT `UserProfileResource` "Kelola di SIPETRA" links must target `/admin/users/{sipetra_id}/edit` for the selected employee rather than `/account` (the logged-in admin's own modal).

---

### Task 1: Fix & Enrich SIPETRA `/api/user` Payload (`UserApiController`)

**Files:**
- Modify: `d:\Coding\sipetra\app\Http\Controllers\Api\UserApiController.php:25-82`
- Test: `d:\Coding\sipetra\tests\Feature\UserProfileApiTest.php`

**Interfaces:**
- Produces: `GET /api/user` JSON response containing `nip`, `nip_baru`, `nik`, `phone_number`, `address`, `jenis_kelamin`, `tempat_lahir`, `tanggal_lahir`, `pendidikan`, `is_active`, and `employee.status_pegawai` (fixing `status_aktif` typo).

- [ ] **Step 1: Write failing test in `d:\Coding\sipetra\tests\Feature\UserProfileApiTest.php`**

Add test asserting `/api/user` returns `nip`, `nip_baru`, `nik`, `jenis_kelamin`, `tempat_lahir`, `tanggal_lahir`, `pendidikan`, `is_active`, `address`, `bank_account`, and `employee.status_pegawai` when scopes `['identity_pegawai:read', 'identity_mitra:read', 'contact:read', 'employee:read', 'roles:read']` are granted.

- [ ] **Step 2: Run test to verify it fails**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserProfileApiTest.php`
Expected: FAIL (missing `jenis_kelamin`, `tempat_lahir`, `tanggal_lahir`, `pendidikan`, `status_pegawai`).

- [ ] **Step 3: Update `UserApiController::show()` in `d:\Coding\sipetra\app\Http\Controllers\Api\UserApiController.php`**

Include `is_active` in base data; include `nik` for `identity_pegawai:read` as well; include `jenis_kelamin`, `tempat_lahir`, `tanggal_lahir` (`Y-m-d`), and `pendidikan` under `contact:read`; fix `$profile?->status_pegawai` in `employee:read`.

- [ ] **Step 4: Run test to verify it passes**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserProfileApiTest.php`
Expected: PASS.

---

### Task 2: Fix Admin Edit User Form & EmployeeProfile Persistence in SIPETRA

**Files:**
- Modify: `d:\Coding\sipetra\app\Filament\Resources\Users\Schemas\UserForm.php:70-198`
- Modify: `d:\Coding\sipetra\app\Filament\Resources\Users\Pages\EditUser.php:20-59`
- Create: `d:\Coding\sipetra\tests\Feature\UserResourceProfileTest.php`

**Interfaces:**
- Produces: Complete `UserForm` with `nip` (NIP Lama), `nip_baru` (NIP Baru 18 digit), enum-safe `visible()` closures, `nik` visible for all types, `jenis_kelamin` normalizing `'LK'`/`'PR'` <-> `'L'`/`'P'`, Mitra contract fields (`period`, `contract_start`, `contract_end`), and full `employeeProfile` fields (`tmt_cpns`, `tmt_pns`, `tmt_golongan`, `tmt_jabatan`, `kd_gol`, `kd_jab`, `status_pegawai`, `agama`, `mk_tahun`, `mk_bulan`, `no_ijazah`, `tgl_ijazah`).

- [ ] **Step 1: Write failing test in `d:\Coding\sipetra\tests\Feature\UserResourceProfileTest.php`**

Test via `Livewire::test(EditUser::class, ['record' => $pegawai->getRouteKey()])` that `nip`, `nip_baru`, `nik`, `golongan`, `jabatan`, and `employeeProfile.status_pegawai` / `kd_gol` / `no_ijazah` are visible, pre-filled, and saved back to DB (including clearing `no_ijazah` to null). Also test Mitra `period` / `contract_start` / `contract_end` / `sobat_id`.

- [ ] **Step 2: Run test to verify it fails**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserResourceProfileTest.php`
Expected: FAIL (`nip_baru`, `kd_gol`, `no_ijazah`, `period` missing or hidden).

- [ ] **Step 3: Update `UserForm.php` and `EditUser.php`**

Add `nip_baru`, enum-safe `IdentityType` visibility helper closure, `nik` for all types, normalized `jenis_kelamin`, Mitra contract section, and complete `employeeProfile` fields + `mutateFormDataBeforeFill` / `afterSave` handling.

- [ ] **Step 4: Run test to verify it passes**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserResourceProfileTest.php`
Expected: PASS.

---

### Task 3: Complete SIPETRA Self-Service `UserProfileModal` & Filament `EditProfile`

**Files:**
- Modify: `d:\Coding\sipetra\app\Livewire\Account\UserProfileModal.php`
- Modify: `d:\Coding\sipetra\resources\views\livewire\account\user-profile-modal.blade.php`
- Modify: `d:\Coding\sipetra\app\Filament\Pages\EditProfile.php`
- Modify: `d:\Coding\sipetra\tests\Feature\UserProfileSelfServiceTest.php`

**Interfaces:**
- Produces: Complete self-service profile view/edit in `UserProfileModal` (avatar upload, `jenis_kelamin`, `nik`, `tempat_lahir`, `tanggal_lahir`, `pendidikan`, `phone`, `alamat`, bank fields; plus read-only `golongan`, `employeeProfile` details for Pegawai and contract details for Mitra) and aligned `EditProfile` Filament page (`tanggal_lahir`, `jenis_kelamin`, `pendidikan`, `nik`, hydrated `employeeProfile`).

- [ ] **Step 1: Write failing tests in `d:\Coding\sipetra\tests\Feature\UserProfileSelfServiceTest.php`**

Add tests for:
1. Pegawai view mode in `UserProfileModal` displays `golongan`, `jenis_kelamin`, `nik`, and `employeeProfile` (`status_pegawai`, `agama`, `masa_kerja`).
2. User can update `jenis_kelamin`, `nik`, `tempat_lahir`, `tanggal_lahir`, `pendidikan`, and upload `avatar` via `UserProfileModal`.
3. `EditProfile` Filament page renders and saves `tanggal_lahir`, `jenis_kelamin`, `pendidikan`, `nik`.

- [ ] **Step 2: Run tests to verify they fail**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserProfileSelfServiceTest.php`
Expected: FAIL on new assertions.

- [ ] **Step 3: Implement updates in `UserProfileModal.php`, `user-profile-modal.blade.php`, and `EditProfile.php`**

Add `WithFileUploads`, `$avatar`, `$jenis_kelamin`, `$nik` in `UserProfileModal`, complete view/edit sections in Blade, and add missing fields + `mutateFormDataBeforeFill` in `EditProfile.php`.

- [ ] **Step 4: Run tests to verify they pass**

Run in `d:\Coding\sipetra`: `php artisan test tests/Feature/UserProfileSelfServiceTest.php`
Expected: PASS.

---

### Task 4: Create `SipetraProfileSyncService` & Upgrade `SsoController::callback()` in DINAMIT

**Files:**
- Create: `d:\Coding\puslah\app\Services\SipetraProfileSyncService.php`
- Modify: `d:\Coding\puslah\app\Http\Controllers\Auth\SsoController.php:86-164`
- Create: `d:\Coding\puslah\tests\Feature\SipetraProfileSyncTest.php`

**Interfaces:**
- Produces:
  - `SipetraProfileSyncService::syncFromOAuthPayload(User $user, array $rawData, ?string $avatarUrl = null): UserProfile`
  - `SipetraProfileSyncService::syncFromSipetraRow(User $user, object $sipetraRow): UserProfile`
  - `SipetraProfileSyncService::syncAllFromDatabase(?array $userIds = null): array{synced: int, created: int, skipped: int, errors: int}`
  - `SipetraProfileSyncService::normalizeGender(?string $gender): ?string`

- [ ] **Step 1: Write failing tests in `d:\Coding\puslah\tests\Feature\SipetraProfileSyncTest.php`**

Test:
1. `syncFromOAuthPayload()` updates `full_name`, `nip` (preferring `nip_baru` even when `nip` already exists), `old_nip`, `jabatan`, `pangkat_golongan`, `phone`, `address`, `birth_place`, `birth_date`, `gender` (`'LK'` -> `'L'`, `'PR'` -> `'P'`), `employment_status` (`is_active`).
2. `syncFromSipetraRow()` & `syncAllFromDatabase()` query `DB::connection('sipetra')->table('users')`, match by `sipetra_id` or case-insensitive `email`, update `users.sipetra_id`/`name` and `user_profiles.*`.
3. `syncAllFromDatabase()` gracefully returns zero counts if `sipetra` connection fails.

- [ ] **Step 2: Run tests to verify they fail**

Run in `d:\Coding\puslah`: `php artisan test tests/Feature/SipetraProfileSyncTest.php`
Expected: FAIL (`SipetraProfileSyncService` not found).

- [ ] **Step 3: Implement `SipetraProfileSyncService.php` and refactor `SsoController::callback()` to use it**

- [ ] **Step 4: Run tests to verify they pass**

Run in `d:\Coding\puslah`: `php artisan test tests/Feature/SipetraProfileSyncTest.php`
Expected: PASS.

---

### Task 5: Real-Time Webhook + `sipetra:sync-profiles` Command & Schedule

**Files:**
- Create: `d:\Coding\puslah\app\Console\Commands\SyncProfilesFromSipetra.php`
- Create: `d:\Coding\puslah\app\Http\Controllers\Api\SipetraWebhookController.php`
- Modify: `d:\Coding\puslah\routes\api.php` (or `routes/web.php` if `api.php` not registered — check `bootstrap/app.php`)
- Modify: `d:\Coding\puslah\routes\console.php`
- Modify: `d:\Coding\puslah\config\services.php`
- Create: `d:\Coding\sipetra\app\Services\DinamitWebhookService.php`
- Modify: `d:\Coding\sipetra\config\services.php`
- Modify: `d:\Coding\sipetra\app\Filament\Resources\Users\Pages\EditUser.php`
- Modify: `d:\Coding\sipetra\app\Filament\Pages\EditProfile.php`
- Modify: `d:\Coding\sipetra\app\Livewire\Account\UserProfileModal.php`
- Test: `d:\Coding\puslah\tests\Feature\SipetraWebhookAndCommandTest.php`
- Test: `d:\Coding\sipetra\tests\Feature\DinamitWebhookServiceTest.php`

**Interfaces:**
- Produces:
  - DINAMIT Artisan command: `php artisan sipetra:sync-profiles {--user=}`
  - DINAMIT Webhook endpoint: `POST /api/webhooks/sipetra/user-updated` (header `X-Sipetra-Webhook-Secret`)
  - SIPETRA `DinamitWebhookService::notifyUserUpdated(User $user): void`

- [ ] **Step 1: Write failing tests for DINAMIT webhook/command & SIPETRA webhook dispatcher**

- [ ] **Step 2: Run tests to verify they fail**

- [ ] **Step 3: Implement DINAMIT command, schedule, webhook controller, and SIPETRA `DinamitWebhookService` + hooks**

- [ ] **Step 4: Run tests to verify they pass**

---

### Task 6: Upgrade DINAMIT `UserProfileResource` & `UserResource` UI

**Files:**
- Modify: `d:\Coding\puslah\app\Filament\Resources\UserProfileResource.php`
- Modify: `d:\Coding\puslah\app\Filament\Resources\UserProfileResource\Pages\ListUserProfiles.php`
- Modify: `d:\Coding\puslah\app\Filament\Resources\UserProfileResource\Pages\EditUserProfile.php`
- Create: `d:\Coding\puslah\tests\Feature\UserProfileResourceTest.php`

**Interfaces:**
- Produces:
  - `UserProfileResource` form with SSOT notice, read-only synced fields (when `user.sipetra_id` is set), `old_nip`, `employment_status` Select, and live SIPETRA details (`email`, `sipetra_id`, `nik`, bank account).
  - Table `ImageColumn` safely rendering both `public` disk paths and `http(s)://` URLs.
  - Row action & header action *"Kelola di SIPETRA"* targeting `/admin/users/{sipetra_id}/edit`.
  - Row action *"Sync SIPETRA"* and `ListUserProfiles` header action *"Sync Semua dari SIPETRA"*.

- [ ] **Step 1: Write failing tests in `d:\Coding\puslah\tests\Feature\UserProfileResourceTest.php`**

- [ ] **Step 2: Run tests to verify they fail**

- [ ] **Step 3: Update `UserProfileResource.php`, `ListUserProfiles.php`, `EditUserProfile.php`**

- [ ] **Step 4: Run tests to verify they pass, then run full test suites in both repos**

Run in `d:\Coding\sipetra`: `php artisan test`
Run in `d:\Coding\puslah`: `php artisan test`
