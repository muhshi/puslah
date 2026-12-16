# Bulk Surat Tugas PDF Progress Modal, Speed Optimization & Worker Reliability Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix the dead queue worker blocking bulk Surat Tugas exports, speed up merged PDF generation with parallel rendering + `qpdf`, add a Canva/Silsilah-style minimizable progress modal (to bottom-right floating pill) with stalled-worker fallback, and surface ready files via auto-download + prominent table-top alert banner instead of hiding them in the notification bell.

**Architecture:** Track every bulk export in a persistent `bulk_export_tasks` database table (`App\Models\BulkExportTask`) updated atomically during job execution by `App\Services\SuratTugasBulkExportService`. A global Livewire component (`App\Livewire\BulkExportProgressTray`) injected into `AdminPanelProvider` renders the minimizable modal and bottom-right floating pill across all admin pages, triggers automatic file download upon completion, and exposes a synchronous fallback if the queue worker stalls. A header widget (`BulkExportReadyBannerWidget`) on `ListSuratTugas` shows a persistent, dismissible alert banner directly above the table.

**Tech Stack:** Laravel 13, Filament v5, Livewire v4, Alpine.js, Tailwind CSS v4, DomPDF (`barryvdh/laravel-dompdf`), `qpdf` (primary PDF merger/encryptor) + Ghostscript `gs` (fallback), `symfony/process`, Pest PHP 4, Docker Compose.

**Spec:** User request from 2026-12-16 diagnostics session (4 requirements: root-cause fix, faster processing, minimizable modal to bottom-right pill, clear auto-download/modal/above-table alert instead of bell icon).

## Global Constraints

- **Database Safety (User Rule):** NEVER run `migrate:fresh`, `drop`, `truncate`, or delete database tables/rows in migrations or production commands. Only additive non-destructive migrations (`php artisan migrate`).
- **Browser Testing (User Rule):** Do NOT use browser subagent for testing; verify backend, Livewire, and controller behavior with Pest tests and let the user inspect UI in their browser.
- **Asset Build:** `deploy.sh` does not run `npm run build` on the server; `npm run build` must be run locally and updated `public/build/*` committed before pushing.
- **No New Composer/NPM Packages Required:** Use existing Laravel/Filament/Livewire/Symfony Process stack plus `qpdf` OS package in `Dockerfile` (with `gs` fallback when `qpdf` is absent, e.g. on local Windows dev/test).
- **Host Compatibility:** Tests run locally on Windows (`sqlite :memory:`, `QUEUE_CONNECTION=sync`); production runs in Debian-based FrankenPHP Docker containers (`puslah-franken`, `puslah-worker`). Any parallel subprocess or `qpdf`/`gs` logic must degrade gracefully on Windows/testing when binaries or CLI workers are unavailable.

## Review Focus

- **Unauthorized download / IDOR on `/bulk-exports/{uuid}/download`:** A different authenticated user must receive HTTP 403 when attempting to download another user's `BulkExportTask`, and uncompleted tasks must return 404. (Pinned in Task 2)
- **Stalled queue worker (`puslah-worker` exited/unreachable):** If a task remains `queued` beyond 10 seconds, the UI must flag the stalled queue and allow the user to trigger synchronous fallback execution (for `<= 30` records) without losing selected `record_ids`. (Pinned in Task 5)
- **Partial/corrupt record during bulk PDF generation:** If one `SuratTugas` record fails to render or is missing, the remaining records must still merge cleanly, temp files must always be deleted in `finally`, and `processed_records` must still reach completion or mark `failed` with a clear `error_message` when zero PDFs succeed. (Pinned in Task 3)
- **Record ordering & missing `hash`:** Bulk merged PDFs must preserve the exact order of `$recordIds` passed by the user (not arbitrary DB `WHERE IN` order) and pre-fill missing `hash` values without failing on concurrent or draft records. (Pinned in Task 3)
- **Duplicate auto-download on page refresh / navigation:** Reloading or navigating between Filament pages after a file has already auto-downloaded must not re-trigger endless auto-downloads, while still keeping the download button and table banner accessible until dismissed. (Pinned in Task 5 & Task 6)

---

### Task 1: Docker Worker Reliability, `qpdf`, and Queue `retry_after` Configuration

**Files:**
- Modify: `Dockerfile:9-23`
- Modify: `docker-compose.yml:1-92`
- Modify: `config/queue.php:37-44`

**Interfaces:**
- Consumes: Existing `puslah-redis`, `puslah-worker`, `puslah-franken`, `puslah-scheduler`, `puslah-telegram-bot` services.
- Produces: Healthy-dependency startup order for `puslah-worker`, `--sleep=1` fast polling, `1024m` worker memory limit, `qpdf` binary in container, and `retry_after = 660` (> `$timeout = 600`).

- [ ] **Step 1: Write a failing config assertion test in `tests/Feature/BulkExportConfigTest.php`**

```php
<?php

it('sets database queue retry_after higher than bulk export timeout', function () {
    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThanOrEqual(660);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/BulkExportConfigTest.php`
Expected: FAIL asserting `90` is greater than or equal to `660`.

- [ ] **Step 3: Update `config/queue.php` database `retry_after` default**

Change line 42 in `config/queue.php`:
`'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 660),`

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/BulkExportConfigTest.php`
Expected: PASS.

- [ ] **Step 5: Add `qpdf` to `Dockerfile` and harden `docker-compose.yml`**

In `Dockerfile`: add `qpdf \` after `ghostscript \` in the `apt-get install -y` block.
In `docker-compose.yml`:
1. Add `healthcheck` to `puslah-redis`:
   ```yaml
   healthcheck:
     test: ["CMD", "redis-cli", "ping"]
     interval: 5s
     timeout: 3s
     retries: 10
     start_period: 5s
   ```
2. Update `depends_on` on `puslah-franken`, `puslah-worker`, `puslah-scheduler`, `puslah-telegram-bot` to wait for `puslah-redis: condition: service_healthy`.
3. Update `puslah-worker` `mem_limit: 1024m`, `mem_reservation: 256m`, and `command: php artisan queue:work --sleep=1 --tries=3 --timeout=600 --max-jobs=500`.

- [ ] **Step 6: Commit**

```bash
git add Dockerfile docker-compose.yml config/queue.php tests/Feature/BulkExportConfigTest.php
git commit -m "fix(queue): harden worker dependencies, add qpdf, and raise database retry_after"
```

---

### Task 2: `BulkExportTask` Migration, Model, and Authorized Download Endpoint

**Files:**
- Create: `database/migrations/2026_12_16_100000_create_bulk_export_tasks_table.php`
- Create: `app/Models/BulkExportTask.php`
- Create: `app/Http/Controllers/BulkExportController.php`
- Modify: `routes/web.php:96-107`
- Test: `tests/Feature/BulkExportDownloadTest.php`

**Interfaces:**
- Produces:
  - `App\Models\BulkExportTask` with constants `STATUS_QUEUED`, `STATUS_PROCESSING`, `STATUS_MERGING`, `STATUS_COMPLETED`, `STATUS_FAILED`, `TYPE_PDF`, `TYPE_WORD`
  - Methods on `BulkExportTask`: `user(): BelongsTo`, `isActive(): bool`, `isStalled(int $seconds = 10): bool`, `getDownloadUrlAttribute(): ?string`, `getFormattedFileSizeAttribute(): ?string`
  - Route `bulk-exports.download` (`GET /bulk-exports/{bulkExport:uuid}/download`) -> `BulkExportController@download`

- [ ] **Step 1: Write the failing feature tests in `tests/Feature/BulkExportDownloadTest.php`**

```php
<?php

use App\Models\BulkExportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    Storage::fake('public');
});

it('allows owner to download completed bulk export file with attachment header', function () {
    $user = User::factory()->create();
    Storage::disk('public')->put('exports/test-gabung.pdf', '%PDF-1.4 fake');

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/test-gabung.pdf',
        'file_name' => 'Surat_Tugas_PDF_Bulk_Test.pdf',
        'file_size' => 13,
        'record_ids' => [1, 2],
        'completed_at' => now(),
    ]);

    $response = $this->actingAs($user)->get(route('bulk-exports.download', $task->uuid));

    $response->assertOk();
    $response->assertHeader('content-disposition', 'attachment; filename=Surat_Tugas_PDF_Bulk_Test.pdf');
});

it('forbids other non-admin users from downloading another users export task', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Storage::disk('public')->put('exports/secret.pdf', '%PDF-1.4 secret');

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 1,
        'processed_records' => 1,
        'progress_percent' => 100,
        'file_path' => 'exports/secret.pdf',
        'file_name' => 'secret.pdf',
        'record_ids' => [1],
    ]);

    $this->actingAs($other)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertForbidden();
});

it('returns 404 when bulk export task is not yet completed', function () {
    $user = User::factory()->create();

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 4,
        'processed_records' => 1,
        'progress_percent' => 25,
        'record_ids' => [1, 2, 3, 4],
    ]);

    $this->actingAs($user)
        ->get(route('bulk-exports.download', $task->uuid))
        ->assertNotFound();
});

it('detects stalled queued tasks after threshold seconds', function () {
    $user = User::factory()->create();

    $fresh = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 5,
        'record_ids' => [1, 2, 3, 4, 5],
    ]);

    $stalled = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 5,
        'record_ids' => [1, 2, 3, 4, 5],
    ]);
    $stalled->forceFill(['created_at' => now()->subSeconds(15)])->saveQuietly();

    expect($fresh->isStalled(10))->toBeFalse();
    expect($stalled->isStalled(10))->toBeTrue();
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/BulkExportDownloadTest.php`
Expected: FAIL with `Class "App\Models\BulkExportTask" not found`.

- [ ] **Step 3: Create migration `database/migrations/2026_12_16_100000_create_bulk_export_tasks_table.php`**

Additive `Schema::create('bulk_export_tasks', ...)` with:
- `id()`, `uuid` (string 36, unique), `foreignId('user_id')->constrained()->cascadeOnDelete()`
- `type` (string 16), `status` (string 24, default `'queued'`)
- `total_records` (unsignedInteger), `processed_records` (unsignedInteger, default 0), `progress_percent` (unsignedTinyInteger, default 0)
- `current_stage` (nullable string 255)
- `file_path` (nullable string 500), `file_name` (nullable string 255), `file_size` (nullable unsignedBigInteger)
- `error_message` (nullable text), `record_ids` (json)
- `is_dismissed` (boolean, default false), `auto_downloaded_at` (nullable timestamp), `started_at` (nullable timestamp), `completed_at` (nullable timestamp)
- `timestamps()`, index `['user_id', 'status']`, index `['user_id', 'is_dismissed', 'created_at']`.

- [ ] **Step 4: Create `app/Models/BulkExportTask.php`**

Implement status/type constants, `$fillable`, `$casts` (`record_ids => array`, `is_dismissed => boolean`, `auto_downloaded_at => datetime`, `started_at => datetime`, `completed_at => datetime`), `booted()` auto-generating `uuid` if empty, `user(): BelongsTo`, `isActive(): bool`, `isStalled(int $seconds = 10): bool`, `getDownloadUrlAttribute(): ?string`, and `getFormattedFileSizeAttribute(): ?string`.

- [ ] **Step 5: Create `app/Http/Controllers/BulkExportController.php` and register route in `routes/web.php`**

In `BulkExportController::download(BulkExportTask $bulkExport)`:
- Authorize `auth()->id() === (int) $bulkExport->user_id || auth()->user()?->hasRole('super_admin')`, else `abort(403)`.
- Require `$bulkExport->status === BulkExportTask::STATUS_COMPLETED && $bulkExport->file_path && Storage::disk('public')->exists($bulkExport->file_path)`, else `abort(404)`.
- Return `response()->download(Storage::disk('public')->path($bulkExport->file_path), $bulkExport->file_name ?? basename($bulkExport->file_path), ['Cache-Control' => 'no-store, no-cache, must-revalidate'])`.

In `routes/web.php` inside `Route::middleware(['auth'])->group(...)`:
`Route::get('/bulk-exports/{bulkExport:uuid}/download', [\App\Http\Controllers\BulkExportController::class, 'download'])->name('bulk-exports.download');`

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/BulkExportDownloadTest.php`
Expected: PASS (4 tests).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_12_16_100000_create_bulk_export_tasks_table.php app/Models/BulkExportTask.php app/Http/Controllers/BulkExportController.php routes/web.php tests/Feature/BulkExportDownloadTest.php
git commit -m "feat(export): add BulkExportTask model, migration, and authorized download route"
```

---

### Task 3: Fast Parallel & `qpdf`-Powered `SuratTugasBulkExportService` + Batch Sub-Command

**Files:**
- Create: `app/Services/SuratTugasBulkExportService.php`
- Create: `app/Console/Commands/RenderSuratTugasPdfBatch.php`
- Modify: `app/Jobs/GenerateBulkSuratTugasZip.php:1-255`
- Test: `tests/Feature/SuratTugasBulkExportServiceTest.php`

**Interfaces:**
- Consumes: `App\Models\BulkExportTask`, `App\Models\SuratTugas`, `App\Services\SuratTugasPdfService`, `App\Settings\SystemSettings`
- Produces:
  - `SuratTugasBulkExportService::execute(array $recordIds, string $type, int $userId, ?BulkExportTask $task = null): BulkExportTask`
  - `SuratTugasBulkExportService::renderSinglePdfToFile(SuratTugas $record, string $tempPath): bool`
  - `SuratTugasBulkExportService::mergePdfFiles(array $inputPaths, string $outputPath, ?string $ownerPassword = null): void`
  - Artisan command `app:render-surat-tugas-pdf-batch {taskId} {manifestPath}` for parallel child-process rendering
  - `GenerateBulkSuratTugasZip::__construct(array $recordIds, string $type, int $userId, ?int $exportTaskId = null)` with `failed(Throwable $exception): void`

- [ ] **Step 1: Write failing feature tests in `tests/Feature/SuratTugasBulkExportServiceTest.php`**

```php
<?php

use App\Jobs\GenerateBulkSuratTugasZip;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Services\SuratTugasBulkExportService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
    Storage::fake('public');
});

function makeSuratTugasForBulk(User $user, Survey $survey, int $urut, string $status = 'approved'): SuratTugas
{
    return SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $user->id,
        'nomor_surat' => sprintf('B-%04d/33210/KP.650/2026', $urut),
        'nomor_urut' => $urut,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas Lapangan',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Pendataan Lapangan',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala BPS',
        'signer_nip' => '197512091999011001',
        'signer_title' => 'Kepala BPS Kabupaten Demak',
        'signer_city' => 'Demak',
        'status' => $status,
        'hash' => null,
    ]);
}

it('renders and merges pdfs in requested order, populates missing hashes, and marks task completed', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Bulk',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st1 = makeSuratTugasForBulk($owner, $survey, 1, 'approved');
    $st2 = makeSuratTugasForBulk($owner, $survey, 2, 'pending');

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 2,
        'record_ids' => [$st2->id, $st1->id],
    ]);

    $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('mergePdfFiles')
        ->once()
        ->withArgs(function (array $inputs, string $outputPath) {
            expect(count($inputs))->toBe(2);
            foreach ($inputs as $file) {
                expect(file_exists($file))->toBeTrue();
            }
            file_put_contents($outputPath, '%PDF-1.4 merged-ok');

            return true;
        });

    $result = $service->execute([$st2->id, $st1->id], BulkExportTask::TYPE_PDF, $owner->id, $task);

    expect($result->status)->toBe(BulkExportTask::STATUS_COMPLETED);
    expect($result->progress_percent)->toBe(100);
    expect($result->processed_records)->toBe(2);
    expect($result->file_path)->toStartWith('exports/');
    expect($result->file_size)->toBe(strlen('%PDF-1.4 merged-ok'));
    expect($st1->fresh()->hash)->not->toBeEmpty();
    expect($st2->fresh()->hash)->not->toBeEmpty();
});

it('marks task failed when merge produces no output or throws', function () {
    $owner = User::factory()->create();
    $survey = Survey::create([
        'name' => 'Survei Gagal',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);
    $st = makeSuratTugasForBulk($owner, $survey, 10);

    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [$st->id],
    ]);

    $service = Mockery::mock(SuratTugasBulkExportService::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('mergePdfFiles')->once()->andThrow(new RuntimeException('Merge binary failed'));

    $result = $service->execute([$st->id], BulkExportTask::TYPE_PDF, $owner->id, $task);

    expect($result->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($result->error_message)->toContain('Merge binary failed');
});

it('updates linked BulkExportTask to failed inside job failed handler', function () {
    $owner = User::factory()->create();
    $task = BulkExportTask::create([
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 3,
        'record_ids' => [1, 2, 3],
    ]);

    $job = new GenerateBulkSuratTugasZip([1, 2, 3], 'pdf', $owner->id, $task->id);
    $job->failed(new RuntimeException('Job exceeded timeout'));

    expect($task->fresh()->status)->toBe(BulkExportTask::STATUS_FAILED);
    expect($task->fresh()->error_message)->toContain('Job exceeded timeout');
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasBulkExportServiceTest.php`
Expected: FAIL with `Class "App\Services\SuratTugasBulkExportService" not found`.

- [ ] **Step 3: Implement `app/Services/SuratTugasBulkExportService.php` and `app/Console/Commands/RenderSuratTugasPdfBatch.php`**

Key design decisions inside `SuratTugasBulkExportService`:
1. `execute(array $recordIds, string $type, int $userId, ?BulkExportTask $task = null): BulkExportTask`:
   - Creates `$task` if `null`, sets `status = processing`, `started_at = now()`, `current_stage = 'Menyiapkan dokumen...'`.
   - Preserves exact `$recordIds` order using `array_flip($recordIds)` when loading `SuratTugas` with `['survey', 'user.profile', 'lampiranUsers.profile', 'lampiranUsers.roles']`.
   - Pre-generates any missing `hash` values upfront so DomPDF rendering never executes per-record writes.
   - Pre-warms `logo_bps_static_base64` cache once before rendering.
   - For `pdf`:
     - When `count($orderedIds) >= 6` and `$this->canUseParallelWorkers()` (`PHP_SAPI === 'cli'`, `!app()->runningUnitTests()`, `function_exists('proc_open')`, Linux/Unix or `PHP_BINARY` valid):
       - Splits `$orderedIds` into `min(3, max(2, intdiv(count($orderedIds), 3)))` balanced batches, writes a temp JSON manifest per batch mapping `id => tempPdfPath`, and spawns `Symfony\Component\Process\Process` running `[PHP_BINARY, base_path('artisan'), 'app:render-surat-tugas-pdf-batch', (string) $task->id, $manifestPath]`.
       - Polls running processes every `150ms`, recalculating `progress_percent` from DB `processed_records` (`5 + floor(($processed / $total) * 80)`).
       - If any subprocess fails non-zero, falls back gracefully or collects rendered temp paths in exact `$orderedIds` order.
     - Otherwise (small batches `< 6` or HTTP fallback or unit tests):
       - Loops sequentially through ordered records, renders via `renderSinglePdfToFile()`, increments `processed_records` + `progress_percent` (`5..85%`) + `current_stage = "Merender PDF ({$processed}/{$total})..."` after each item!
     - Calls `$this->mergePdfFiles($orderedTempFiles, $outputPath, $settings->pdf_master_password)` after setting `status = merging`, `progress_percent = 90`, `current_stage = 'Menggabungkan halaman PDF...'`.
   - For `word`: preserves existing `TemplateProcessor` ZIP generation while updating `processed_records` and `progress_percent` per chunk/record (`5..95%`).
   - In `try ... finally`: always deletes `$tempFiles` and manifest files; verifies `$outputPath` exists and is non-empty, records `file_path`, `file_name`, `file_size`, `progress_percent = 100`, `status = completed`, `completed_at = now()`.
   - Also sends backup database notification (`->sendToDatabase($user)`) WITHOUT blocking or failing the task if notification dispatch throws.
   - On `Throwable $e`: marks task `status = failed`, `error_message = $e->getMessage()`, logs full trace, and returns `$task` (in `execute`, or rethrows only when invoked from Queue Job if needed — wait: returning `$task` with `failed` status lets UI display the exact error immediately without silent infinite retries; in `GenerateBulkSuratTugasZip::handle()` if `$task->status === 'failed'`, log it rather than retrying 3x on deterministic errors, or mark job failed cleanly).
2. `mergePdfFiles(array $inputPaths, string $outputPath, ?string $ownerPassword = null): void`:
   - Checks if `qpdf` is available (`$this->hasBinary('qpdf')`):
     - Builds arg array: `['qpdf', '--empty', '--pages', ...$inputPaths, '--']`
     - If `!empty($ownerPassword)`: appends `['--encrypt', '', $ownerPassword, '128', '--print=full', '--modify=none', '--']`
     - Appends `[$outputPath]`, runs via `Symfony\Component\Process\Process` (timeout 180s). Throws `RuntimeException` if `!$process->isSuccessful()`.
   - Otherwise falls back to `gs` using `Process` (`['gs', '-dBATCH', '-dNOPAUSE', '-q', '-sDEVICE=pdfwrite', '-dAutoRotatePages=/None', '-dDetectDuplicateImages=true', '-dCompressFonts=true', ...$ownerFlags, "-sOutputFile={$outputPath}", ...$inputPaths]`).
   - Verifies `file_exists($outputPath) && filesize($outputPath) > 0`.

- [ ] **Step 4: Refactor `app/Jobs/GenerateBulkSuratTugasZip.php`**

Update constructor signature to `public function __construct(array $recordIds, string $type, int $userId, ?int $exportTaskId = null)`, set `public $failOnTimeout = true;`, delegate `handle()` to `app(SuratTugasBulkExportService::class)->execute(...)`, and add `failed(Throwable $exception): void` to mark `BulkExportTask` as `failed`.

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test tests/Feature/SuratTugasBulkExportServiceTest.php tests/Feature/SuratTugasPdfTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/SuratTugasBulkExportService.php app/Console/Commands/RenderSuratTugasPdfBatch.php app/Jobs/GenerateBulkSuratTugasZip.php tests/Feature/SuratTugasBulkExportServiceTest.php
git commit -m "feat(export): add fast parallel/qpdf SuratTugasBulkExportService with progress tracking"
```

---

### Task 4: Wire `SuratTugasResource` Bulk Actions (`downloadPdfBulk` & `downloadBulk`) to `BulkExportTask`

**Files:**
- Modify: `app/Filament/Resources/SuratTugasResource.php:758-815`
- Test: `tests/Feature/SuratTugasBulkExportDispatchTest.php`

**Interfaces:**
- Consumes: `App\Models\BulkExportTask`, `App\Jobs\GenerateBulkSuratTugasZip`
- Produces: Dispatched `BulkExportTask` record + `GenerateBulkSuratTugasZip` job with `$exportTaskId`, and Livewire event `bulk-export-started` (`taskId`) emitted immediately to open the progress modal.

- [ ] **Step 1: Write failing feature test in `tests/Feature/SuratTugasBulkExportDispatchTest.php`**

```php
<?php

use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Jobs\GenerateBulkSuratTugasZip;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
    $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    foreach (['view_any_surat::tugas', 'view_surat::tugas'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $role->syncPermissions(['view_any_surat::tugas', 'view_surat::tugas']);
});

it('creates BulkExportTask, queues job with task id, and dispatches bulk-export-started event', function () {
    Queue::fake();

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);

    $survey = Survey::create([
        'name' => 'Survei Dispatch',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    $st = SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $admin->id,
        'nomor_surat' => 'B-0001/33210/KP.650/2026',
        'nomor_urut' => 1,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Survei',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala',
        'signer_nip' => '1975',
        'signer_title' => 'Kepala BPS',
        'signer_city' => 'Demak',
        'status' => 'approved',
    ]);

    Livewire::test(ListSuratTugas::class)
        ->selectTableRecords([$st->id])
        ->callAction(TestAction::make('downloadPdfBulk')->table()->bulk())
        ->assertDispatched('bulk-export-started');

    $task = BulkExportTask::first();
    expect($task)->not->toBeNull();
    expect($task->user_id)->toBe($admin->id);
    expect($task->type)->toBe(BulkExportTask::TYPE_PDF);
    expect($task->total_records)->toBe(1);
    expect($task->record_ids)->toBe([$st->id]);

    Queue::assertPushed(GenerateBulkSuratTugasZip::class);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/SuratTugasBulkExportDispatchTest.php`
Expected: FAIL because `BulkExportTask` is not created and `bulk-export-started` is not dispatched.

- [ ] **Step 3: Update `downloadBulk` and `downloadPdfBulk` in `app/Filament/Resources/SuratTugasResource.php`**

Extract a private static helper `dispatchBulkExport(Collection $records, string $type, \Livewire\Component $livewire): void` on `SuratTugasResource`:
1. Guard empty `$records` (`if ($records->isEmpty()) return;`).
2. Extract `$ids = $records->pluck('id')->values()->all();`.
3. Create `BulkExportTask` (`user_id => auth()->id()`, `type => $type`, `status => BulkExportTask::STATUS_QUEUED`, `total_records => count($ids)`, `processed_records => 0`, `progress_percent => 0`, `current_stage => 'Menunggu worker antrean...'`, `record_ids => $ids`).
4. Dispatch `GenerateBulkSuratTugasZip::dispatch($ids, $type, auth()->id(), $task->id);`.
5. Call `$livewire->dispatch('bulk-export-started', taskId: $task->id);`.
6. Use `dispatchBulkExport($records, BulkExportTask::TYPE_WORD, $livewire)` in `downloadBulk` (after template check) and `dispatchBulkExport($records, BulkExportTask::TYPE_PDF, $livewire)` in `downloadPdfBulk`, removing the old bell-icon notification copy.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/SuratTugasBulkExportDispatchTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Filament/Resources/SuratTugasResource.php tests/Feature/SuratTugasBulkExportDispatchTest.php
git commit -m "feat(surat-tugas): track bulk PDF/ZIP exports and emit bulk-export-started event"
```

---

### Task 5: Global Minimizable Progress Modal & Floating Bottom-Right Pill (`BulkExportProgressTray`)

**Files:**
- Create: `app/Livewire/BulkExportProgressTray.php`
- Create: `resources/views/livewire/bulk-export-progress-tray.blade.php`
- Create: `resources/views/filament/bulk-export-tray-hook.blade.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php:94-96`
- Test: `tests/Feature/BulkExportProgressTrayTest.php`

**Interfaces:**
- Consumes: `App\Models\BulkExportTask`, `App\Services\SuratTugasBulkExportService`
- Produces:
  - Livewire component `App\Livewire\BulkExportProgressTray` (`bulk-export-progress-tray`)
  - Methods: `onExportStarted(int $taskId)`, `toggleMinimize()`, `setMinimized(bool $state)`, `runFallbackNow()`, `markAutoDownloaded(string $uuid)`, `dismissTask(?int $taskId = null)`
  - Events emitted: `bulk-export-ready` (browser event with `uuid`, `url`, `fileName`), `bulk-export-updated` (Livewire event for banner widget sync)
  - Global render hook in `AdminPanelProvider` (`panels::body.end`)

- [ ] **Step 1: Write failing Livewire tests in `tests/Feature/BulkExportProgressTrayTest.php`**

```php
<?php

use App\Livewire\BulkExportProgressTray;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Services\SuratTugasBulkExportService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
});

it('loads active export task, expands modal on start event, and toggles minimize state', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_PROCESSING,
        'total_records' => 8,
        'processed_records' => 3,
        'progress_percent' => 38,
        'current_stage' => 'Merender PDF (3/8)...',
        'record_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->dispatch('bulk-export-started', taskId: $task->id)
        ->assertSet('activeTaskId', $task->id)
        ->assertSet('minimized', false)
        ->assertSee('3 / 8')
        ->call('toggleMinimize')
        ->assertSet('minimized', true)
        ->call('toggleMinimize')
        ->assertSet('minimized', false);
});

it('dispatches bulk-export-ready browser event once when task completes and records auto_downloaded_at', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 4,
        'processed_records' => 4,
        'progress_percent' => 100,
        'file_path' => 'exports/done.pdf',
        'file_name' => 'done.pdf',
        'file_size' => 2048,
        'record_ids' => [1, 2, 3, 4],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->assertDispatched('bulk-export-ready', uuid: $task->uuid)
        ->call('markAutoDownloaded', $task->uuid);

    expect($task->fresh()->auto_downloaded_at)->not->toBeNull();
});

it('allows synchronous fallback execution when queued task is stalled', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $survey = Survey::create([
        'name' => 'Survei Fallback',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);
    $st = SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $user->id,
        'nomor_surat' => 'B-0001/33210/KP.650/2026',
        'nomor_urut' => 1,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Survei',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala',
        'signer_nip' => '1975',
        'signer_title' => 'Kepala BPS',
        'signer_city' => 'Demak',
        'status' => 'approved',
    ]);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_QUEUED,
        'total_records' => 1,
        'record_ids' => [$st->id],
    ]);
    $task->forceFill(['created_at' => now()->subSeconds(15)])->saveQuietly();

    $mockService = Mockery::mock(SuratTugasBulkExportService::class);
    $mockService->shouldReceive('execute')
        ->once()
        ->andReturnUsing(function ($ids, $type, $uid, $t) {
            $t->update([
                'status' => BulkExportTask::STATUS_COMPLETED,
                'processed_records' => 1,
                'progress_percent' => 100,
                'file_path' => 'exports/fallback.pdf',
                'file_name' => 'fallback.pdf',
                'completed_at' => now(),
            ]);

            return $t->fresh();
        });
    app()->instance(SuratTugasBulkExportService::class, $mockService);

    Livewire::test(BulkExportProgressTray::class)
        ->call('runFallbackNow')
        ->assertDispatched('bulk-export-ready');

    expect($task->fresh()->status)->toBe(BulkExportTask::STATUS_COMPLETED);
});

it('dismisses task cleanly so tray hides', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 2,
        'processed_records' => 2,
        'progress_percent' => 100,
        'file_path' => 'exports/a.pdf',
        'file_name' => 'a.pdf',
        'record_ids' => [1, 2],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportProgressTray::class)
        ->call('dismissTask', $task->id)
        ->assertSet('activeTaskId', null);

    expect($task->fresh()->is_dismissed)->toBeTrue();
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/BulkExportProgressTrayTest.php`
Expected: FAIL with `Class "App\Livewire\BulkExportProgressTray" not found`.

- [ ] **Step 3: Implement `app/Livewire/BulkExportProgressTray.php`**

Behavior:
- `#[On('bulk-export-started')]` sets `$this->activeTaskId = $taskId`, `$this->minimized = false`, `$this->dispatchedReadyForUuid = null`, and syncs state.
- `mount()` & `getTaskProperty()` load the latest non-dismissed `BulkExportTask` for `auth()->id()` created within the last 24 hours (prioritizing active tasks first, then latest completed/failed).
- `refreshProgress()` (called by `wire:poll.1000ms` ONLY when task is active) checks if status transitioned to `completed`:
  - Dispatches `bulk-export-ready` (`uuid`, `url`, `fileName`) once if `$task->auto_downloaded_at === null` and `$this->dispatchedReadyForUuid !== $task->uuid`.
  - Dispatches Livewire event `bulk-export-updated` (`taskId: $task->id`) so `BulkExportReadyBannerWidget` refreshes immediately!
- Also triggers `bulk-export-ready` on initial `mount()` if a recently completed un-downloaded task (`auto_downloaded_at === null`) is found.
- `runFallbackNow()` validates task belongs to `auth()->id()`, is `queued`, and `total_records <= 30`, then executes `SuratTugasBulkExportService::execute(...)` synchronously and triggers `bulk-export-ready` + `bulk-export-updated`.
- `markAutoDownloaded(string $uuid)` sets `auto_downloaded_at = now()` on the user's matching task.
- `dismissTask(?int $taskId = null)` marks `is_dismissed = true` and clears `activeTaskId`.

- [ ] **Step 4: Create Blade view `resources/views/livewire/bulk-export-progress-tray.blade.php` and hook `resources/views/filament/bulk-export-tray-hook.blade.php`**

UI requirements in `bulk-export-progress-tray.blade.php`:
- Wrap with Alpine `x-data` syncing `minimized` to `sessionStorage` (`bulk_export_tray_minimized`) and listening to `bulk-export-ready.window` to trigger hidden `<a download>` click once per `uuid` (guarded by `localStorage.getItem('bulk_export_dl_' + uuid)` + `$wire.markAutoDownloaded(uuid)`).
- Conditional `wire:poll.1000ms="refreshProgress"` ONLY when `$task && $task->isActive()`.
- **Expanded Modal (`!$minimized`):**
  - Backdrop + centered card (`max-w-md w-full rounded-2xl bg-white dark:bg-gray-900 shadow-2xl ring-1 ring-gray-950/10 dark:ring-white/10 p-6`).
  - Header with status icon, title (`"Download PDF Gabungan"` / `"Download ZIP Word"`), **Minimize button** (`—` / `Minimize ke Pojok` calling `toggleMinimize`), and Close (`×`) button when completed/failed.
  - Progress bar (`0%`–`100%`), counter (`{{ $task->processed_records }} / {{ $task->total_records }} surat tugas`), stage description (`{{ $task->current_stage }}`).
  - Stalled worker warning (`$task->isStalled(10)`): amber alert explaining queue worker isn't responding yet + **"Proses Langsung Sekarang"** button (`wire:click="runFallbackNow"`, shown when `total_records <= 30`) with `wire:loading` spinner.
  - Completed state: green success box, file name & size (`{{ $task->formatted_file_size }}`), text `"Unduhan otomatis dimulai. Jika belum terunduh, klik tombol di bawah."`, prominent **"Download File"** `<a href="{{ $task->download_url }}" download>` button, and **"Tutup"**.
  - Failed state: red danger box showing `$task->error_message` and **"Tutup"**.
- **Minimized Floating Pill (`$minimized`, fixed bottom-right `fixed bottom-5 right-5 z-50`):**
  - Compact floating card (`w-80 rounded-xl shadow-xl ring-1 ...`) showing status spinner/icon, title, percentage & counter (`{{ $task->progress_percent }}% · {{ $task->processed_records }}/{{ $task->total_records }}`), mini progress bar, **Expand** button, and when completed a direct **"Download"** link + **"×"** close button.

Hook `resources/views/filament/bulk-export-tray-hook.blade.php`:
```blade
@if(auth()->check())
    @livewire('bulk-export-progress-tray')
@endif
```
Register in `app/Providers/Filament/AdminPanelProvider.php` via `->renderHook('panels::body.end', fn () => view('filament.bulk-export-tray-hook'))`.

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test tests/Feature/BulkExportProgressTrayTest.php`
Expected: PASS (4 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Livewire/BulkExportProgressTray.php resources/views/livewire/bulk-export-progress-tray.blade.php resources/views/filament/bulk-export-tray-hook.blade.php app/Providers/Filament/AdminPanelProvider.php tests/Feature/BulkExportProgressTrayTest.php
git commit -m "feat(ui): add global minimizable bulk export progress modal, floating pill, and auto-download"
```

---

### Task 6: Prominent Alert Banner Above `ListSuratTugas` Table (`BulkExportReadyBannerWidget`)

**Files:**
- Create: `app/Filament/Resources/SuratTugasResource/Widgets/BulkExportReadyBannerWidget.php`
- Create: `resources/views/filament/resources/surat-tugas-resource/widgets/bulk-export-ready-banner.blade.php`
- Modify: `app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php:136-141`
- Test: `tests/Feature/BulkExportBannerWidgetTest.php`

**Interfaces:**
- Consumes: `App\Models\BulkExportTask`, event `bulk-export-updated` / `bulk-export-started`
- Produces: `BulkExportReadyBannerWidget` rendered at top of `ListSuratTugas::getHeaderWidgets()` above the table whenever the user has a non-dismissed completed or failed `BulkExportTask` from the last 24 hours.

- [ ] **Step 1: Write failing widget test in `tests/Feature/BulkExportBannerWidgetTest.php`**

```php
<?php

use App\Filament\Resources\SuratTugasResource\Widgets\BulkExportReadyBannerWidget;
use App\Models\BulkExportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders prominent download banner for completed non-dismissed export and hides on dismiss', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $task = BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 8,
        'processed_records' => 8,
        'progress_percent' => 100,
        'file_path' => 'exports/gabung-8.pdf',
        'file_name' => 'Surat_Tugas_PDF_Bulk_20261216.pdf',
        'file_size' => 102400,
        'record_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
        'completed_at' => now(),
    ]);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertSee('File PDF Gabungan Siap Didownload')
        ->assertSee('8 Surat Tugas')
        ->assertSee(route('bulk-exports.download', $task->uuid))
        ->call('dismiss', $task->id)
        ->assertDontSee('File PDF Gabungan Siap Didownload');

    expect($task->fresh()->is_dismissed)->toBeTrue();
});

it('does not show another users completed export banner', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    BulkExportTask::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'type' => BulkExportTask::TYPE_PDF,
        'status' => BulkExportTask::STATUS_COMPLETED,
        'total_records' => 5,
        'processed_records' => 5,
        'progress_percent' => 100,
        'file_path' => 'exports/owner.pdf',
        'file_name' => 'owner.pdf',
        'record_ids' => [1, 2, 3, 4, 5],
        'completed_at' => now(),
    ]);

    $this->actingAs($other);

    Livewire::test(BulkExportReadyBannerWidget::class)
        ->assertDontSee('File PDF Gabungan Siap Didownload');
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/BulkExportBannerWidgetTest.php`
Expected: FAIL with `Class "App\Filament\Resources\SuratTugasResource\Widgets\BulkExportReadyBannerWidget" not found`.

- [ ] **Step 3: Create `BulkExportReadyBannerWidget` and its Blade view, and register in `ListSuratTugas`**

In `BulkExportReadyBannerWidget`:
- `$columnSpan = 'full'`, listens to `#[On('bulk-export-updated')]` and `#[On('bulk-export-started')]`.
- Queries `BulkExportTask::where('user_id', auth()->id())->where('is_dismissed', false)->whereIn('status', [STATUS_COMPLETED, STATUS_FAILED])->where('created_at', '>=', now()->subDay())->latest()->first()`.
- `dismiss(int $taskId)` checks ownership and sets `is_dismissed = true`.
- `canView(): bool` returns `auth()->check()` (view renders nothing when no matching task exists, keeping the layout clean with zero extra margin).
- In `ListSuratTugas::getHeaderWidgets()`: put `BulkExportReadyBannerWidget::class` before `SkippedNumbersInfoWidget::class` (or check visual placement right above table — note `SkippedNumbersInfoWidget` is above the table too; placing `BulkExportReadyBannerWidget` right above/below `SkippedNumbersInfoWidget` or in `getHeaderWidgets()` makes it immediately visible above the table!).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test tests/Feature/BulkExportBannerWidgetTest.php`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Filament/Resources/SuratTugasResource/Widgets/BulkExportReadyBannerWidget.php resources/views/filament/resources/surat-tugas-resource/widgets/bulk-export-ready-banner.blade.php app/Filament/Resources/SuratTugasResource/Pages/ListSuratTugas.php tests/Feature/BulkExportBannerWidgetTest.php
git commit -m "feat(surat-tugas): add prominent alert banner above table when bulk export is ready"
```

---

### Task 7: Export File Hygiene, Frontend Build, Full Test Suite & Verification

**Files:**
- Modify: `routes/console.php` (cleanup old temp/export files on disk without deleting DB rows)
- Rebuild: `public/build/*` via `npm run build`
- Modify: `README.md` (Changelog entry per project workflow rule)

**Interfaces:**
- Consumes: All tasks above.
- Produces: Compiled Tailwind/Vite bundle in `public/build/`, scheduled disk cleanup for files > 7 days old in `storage/app/public/exports/`, passing full test suite, and updated `README.md` changelog.

- [ ] **Step 1: Add disk-only cleanup command for stale export files (> 7 days) in `routes/console.php`**

Add a daily scheduled closure/command (`app:clean-old-exports`) that removes files older than 7 days in `storage/app/public/exports` (filesystem cleanup only — no DB row deletion/truncation).

- [ ] **Step 2: Build frontend Vite assets**

Run: `npm run build`
Expected: Vite compiles `resources/css/filament/admin/theme.css` cleanly including classes from `app/Livewire/BulkExportProgressTray.php` and `resources/views/livewire/bulk-export-progress-tray.blade.php`.

- [ ] **Step 3: Run full test suite**

Run: `php artisan test`
Expected: All existing tests + all new BulkExport tests PASS with 0 failures.

- [ ] **Step 4: Update `README.md` Changelog, commit & push**

Per project rule:
- Update `README.md` Changelog section with today's date (`2026-12-16`) and summary of changes.
- Commit and push to `main`.

- [ ] **Step 5: Production Deployment & Recovery Check (with user confirmation for clearing/processing the 6 old queued jobs)**

Deploy to `bpsdemak@10.133.21.24`:
- Run `bash ~/apps/puslah/deploy.sh --build` (rebuilds Docker image with `qpdf`, starts `puslah-worker` with `puslah-redis` healthcheck, runs additive `php artisan migrate --force`).
- Verify `docker ps --filter 'name=puslah'` shows `puslah-worker` Up, `puslah-redis` healthy, and `docker exec puslah-worker which qpdf` outputs `/usr/bin/qpdf`.
- Ask user whether to let the 6 old pending jobs (`#3`–`#8`) process normally or delete them before starting worker (never delete DB rows without explicit user confirmation!).
