# Telegram Wadah KIPAPP Remote Control Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mengakomodasi pengelolaan Wadah KIPAPP dan alokasi bukti dukung harian sepenuhnya lewat bot Telegram: alokasi 1-klik saat lupa `#hashtag`, reply `#hashtag` ke pesan bot, daftar kegiatan yang belum masuk wadah (`/belum`), pembuatan wadah baru langsung dari Telegram (`/wadah`), dan tarik laporan wadah + tanggal + link siap copas per bulan (`/kipapp` dan ringkasan bulanan).

**Architecture:**
- Pisahkan logika bisnis dan formatting Wadah KIPAPP untuk Telegram ke service baru `App\Services\TelegramWadahService` agar teruji rapi dan tidak mempergemuk `DailyActivityTelegramHandler`.
- `DailyActivityTelegramHandler` menangani routing command (`/wadah`, `/kipapp`, `/belum`), callback tombol inline (`wadah_assign:*`, `wadah_new:*`, `wadah_pick_act:*`, `wadah_kipapp_month:*`), state 2-langkah pembuatan wadah di `Cache`, dan deteksi *reply* pesan bot berisi `#hashtag`.
- `SendMonthlyActivitySummaryCommand` dan `/rekap` memakai `TelegramWadahService::buildMonthlyWadahSummary()` sebagai satu sumber kebenaran agar rincian wadah dan tanggal selalu konsisten dengan web.

**Tech Stack:** Laravel 13, PHP 8.4, Nutgram (`nutgram/laravel`, `nutgram/nutgram`), Carbon 3, Illuminate Cache, Pest PHP 4.

## Global Constraints

- Seluruh query `SharedWorkReport` dan `DailyActivity` di bot Telegram wajib di-scope ketat ke `user_id` milik `getAuthenticatedUser($bot)` (berdasarkan `telegram_chat_id`).
- Dilarang menjalankan `migrate:fresh` atau operasi destruktif database.
- `callback_data` pada tombol inline Telegram wajib <= 64 byte (format ringkas ID numerik, contoh `wadah_assign:{activityId}:{reportId}`).
- Tautan publik dan judul wadah di pesan Telegram harus aman terhadap parsing Markdown (tidak boleh merusak parse mode `Markdown`, URL dibungkus backtick `` `https://...` `` agar mudah 1-tap copy).
- Deploy ke server produksi (`ssh bpsdemak@10.133.21.24`) menggunakan script standar `deploy.sh` tanpa mengubah konfigurasi server di luar repo.

## Review Focus

- **Reply `#hashtag` hanya berisi tag vs catatan kegiatan baru:** User yang me-reply pesan bot hanya dengan `#wilkerstat` atau `#wilkerstat #inovasi` harus menautkan wadah ke kegiatan asal dan membalas konfirmasi, bukan membuat `DailyActivity` baru.
- **Lupa `#hashtag` pada album foto (Media Group):** Foto ke-1 s.d. ke-N pada satu `media_group_id` mengedit pesan konfirmasi yang sama; tombol cepat wadah harus terpasang di pesan konfirmasi tanpa hilang atau menduplikasi entri.
- **Batas `callback_data` 64 byte & otorisasi lintas user:** Callback `wadah_assign:{activityId}:{reportId}` harus memverifikasi `activity->user_id === $user->id` dan `report->user_id === $user->id` sehingga user lain tidak bisa menautkan data orang lain.
- **Pembuatan wadah baru dengan hashtag duplikat/tanpa hashtag:** `/wadah baru Pengolahan Data` tanpa `#tag` otomatis membuat `tag_slug` unik untuk user tersebut, dan `#tag` dengan karakter non-alfanumerik dinormalisasi dengan `Str::slug()`.
- **Performa & akurasi `/kipapp` lintas bulan:** `/kipapp 11-2026` harus memfilter tanggal kegiatan hanya pada rentang bulan November 2026 (bukan seluruh tanggal sepanjang waktu pada `SharedWorkReport`), sekaligus memisahkan kegiatan bulan tersebut yang belum punya wadah.

---

### Task 1: `TelegramWadahService` (Core Operations, Keyboard Builder & Monthly Breakdown)

**Files:**
- Create: `app/Services/TelegramWadahService.php`
- Test: `tests/Feature/DailyActivityTelegramWadahTest.php`

**Interfaces:**
- Produces:
  - `TelegramWadahService::listUserWadah(User $user): Collection`
  - `TelegramWadahService::createWadah(User $user, string $title, ?string $rawTag = null): SharedWorkReport`
  - `TelegramWadahService::parseCreateCommandArgs(string $input): array{title: string, tag: ?string}`
  - `TelegramWadahService::assignWadahToActivity(User $user, int $activityId, int $reportId): ?array`
  - `TelegramWadahService::attachHashtagsToActivity(User $user, int $activityId, Collection $reports): DailyActivity`
  - `TelegramWadahService::getUnassignedActivities(User $user, int $limit = 8): Collection`
  - `TelegramWadahService::buildMonthlyWadahSummary(User $user, Carbon $month): array`
  - `TelegramWadahService::buildWadahQuickKeyboard(User $user, int $activityId, array $selectedReportIds = []): InlineKeyboardMarkup`
  - `TelegramWadahService::formatWadahListMessage(User $user): string`
  - `TelegramWadahService::formatMonthlyWadahMessage(User $user, Carbon $month): string`
  - `TelegramWadahService::formatUnassignedMessage(User $user): array{text: string, keyboard: ?InlineKeyboardMarkup}`
  - `TelegramWadahService::escapeMarkdown(string $text): string`

- [ ] **Step 1: Write the failing tests for `TelegramWadahService`**

Create `tests/Feature/DailyActivityTelegramWadahTest.php` testing:
1. `createWadah` auto-generates clean `tag_slug` when omitted, strips `#`, and isolates per user.
2. `assignWadahToActivity` links `SharedWorkReport` to `DailyActivity` via pivot + `shared_work_report_id` and rejects cross-user IDs (`null`).
3. `buildMonthlyWadahSummary` filters dates strictly to the requested month (e.g. Oct vs Nov), lists formatted dates + public URLs, and counts unassigned activities in that month.
4. `buildWadahQuickKeyboard` produces valid `InlineKeyboardMarkup` with `callback_data` <= 64 bytes.

- [ ] **Step 2: Run tests to verify failure**

Run: `php -d memory_limit=512M vendor/bin/pest tests/Feature/DailyActivityTelegramWadahTest.php`
Expected: FAIL because `App\Services\TelegramWadahService` does not exist.

- [ ] **Step 3: Implement `App\Services\TelegramWadahService`**

Implement all methods in `app/Services/TelegramWadahService.php`, reusing `SharedWorkReport::activitiesQuery()`, `Carbon`, `Str::slug()`, and Nutgram `InlineKeyboardMarkup` / `InlineKeyboardButton`.

- [ ] **Step 4: Run tests to verify pass**

Run: `php -d memory_limit=512M vendor/bin/pest tests/Feature/DailyActivityTelegramWadahTest.php`
Expected: PASS.

---

### Task 2: Bot Commands (`/wadah`, `/kipapp`, `/belum`), Inline Callbacks, Interactive Create & Reply `#hashtag`

**Files:**
- Modify: `routes/telegram.php`
- Modify: `app/Telegram/Handlers/DailyActivityTelegramHandler.php`
- Modify: `app/Console/Commands/RunTelegramSafePollingCommand.php`
- Test: `tests/Feature/DailyActivityTelegramWadahTest.php`

**Interfaces:**
- Consumes: `App\Services\TelegramWadahService`
- Produces:
  - `DailyActivityTelegramHandler::handleWadah(Nutgram $bot, ?string $args = null): void`
  - `DailyActivityTelegramHandler::handleKipapp(Nutgram $bot, ?string $monthArg = null): void`
  - `DailyActivityTelegramHandler::handleBelum(Nutgram $bot): void`
  - `DailyActivityTelegramHandler::handleWadahAssignCallback(Nutgram $bot): void`
  - `DailyActivityTelegramHandler::handleWadahNewCallback(Nutgram $bot): void`
  - `DailyActivityTelegramHandler::handleWadahPickActivityCallback(Nutgram $bot): void`
  - `DailyActivityTelegramHandler::handleKipappMonthCallback(Nutgram $bot): void`
  - `DailyActivityTelegramHandler::parseMonthArgument(?string $arg): Carbon`

- [ ] **Step 1: Write failing tests for command handlers, reply `#hashtag`, interactive create state, and callbacks**

Add tests to `tests/Feature/DailyActivityTelegramWadahTest.php` using `Nutgram::fake()` to test:
1. Sending text without `#hashtag` attaches `InlineKeyboardMarkup` with `wadah_assign:{actId}:{repId}` and caches `tg_msg_act_{chatId}_{msgId}`.
2. Replying to a bot confirmation message with `#wilkerstat` attaches the user's wadah to the existing activity without creating a duplicate `DailyActivity`.
3. `/wadah baru Pengolahan Wilkerstat #wilkerstat` creates the wadah and responds with the public URL; interactive state (`tg_wadah_create_state_{userId}`) creates the wadah and auto-assigns pending `activity_id` when user replies with the title.
4. Callback `wadah_assign:{actId}:{repId}` attaches the wadah (and blocks another user's activity/wadah).
5. `/kipapp` and `/kipapp 11-2026` return the month's wadah list, dates, and public URLs; `/belum` lists unassigned activities.

- [ ] **Step 2: Run tests to verify failure**

Run: `php -d memory_limit=512M vendor/bin/pest tests/Feature/DailyActivityTelegramWadahTest.php`
Expected: FAIL on missing handlers/routes.

- [ ] **Step 3: Register routes and implement handlers**

- Register `/wadah`, `/wadah {args}`, `/kipapp`, `/kipapp {monthArg}`, `/belum`, and callback routes (`wadah_assign:{activityId}:{reportId}`, `wadah_new:{activityId}`, `wadah_pick_act:{activityId}`, `wadah_kipapp_month:{ym}`) in `routes/telegram.php`.
- Update `DailyActivityTelegramHandler`:
  - Helper `rememberBotActivityMessage(int|string $chatId, mixed $sentMessage, int $activityId): void` to store `tg_msg_act_{chatId}_{msgId}` for 7 days.
  - Helper `buildActivityReplyMarkup(User $user, DailyActivity $activity): ?InlineKeyboardMarkup` when activity has no wadah yet (attached to `handleTextMessage`, `handlePhotoMessage`, `handleDocumentMessage`, `handleVoiceMessage`).
  - Handle interactive `tg_wadah_create_state_{$user->id}` and reply `#hashtag` at top of `handleTextMessage()`.
  - Update `handleRekap()` to add a compact monthly wadah summary + `📁 Rincian Wadah Bulan Ini` inline button, and update `handleHelp()`.
- Register Telegram command menu in `RunTelegramSafePollingCommand` safely on startup (non-fatal try/catch).

- [ ] **Step 4: Run tests to verify pass**

Run: `php -d memory_limit=512M vendor/bin/pest tests/Feature/DailyActivityTelegramWadahTest.php tests/Feature/DailyActivityDateRangeTest.php`
Expected: PASS.

---

### Task 3: Monthly Recap Command Integration, Full Test Verification, Changelog, Push & SSH Deploy

**Files:**
- Modify: `app/Console/Commands/SendMonthlyActivitySummaryCommand.php`
- Modify: `README.md`
- Test: `tests/Feature/DailyActivityTelegramWadahTest.php`

**Interfaces:**
- Consumes: `TelegramWadahService::buildMonthlyWadahSummary()`

- [ ] **Step 1: Write test for `SendMonthlyActivitySummaryCommand` dry-run output including Wadah KIPAPP summary**

Add a test in `DailyActivityTelegramWadahTest.php` verifying `daily-activity:send-monthly-recap --dry-run` outputs the user's monthly Wadah KIPAPP summary & link.

- [ ] **Step 2: Update `SendMonthlyActivitySummaryCommand.php` to include monthly wadah breakdown**

Use `TelegramWadahService::buildMonthlyWadahSummary()` so monthly auto-recap also lists active wadah, dates, public link, and unassigned count (even when 100% of workdays are filled if requested or alongside missing days). Wait: preserve existing skip behavior when 100% complete OR check existing behavior — keep existing skip behavior when 0 missing days AND 0 unassigned, or include wadah summary in the message whenever recap is sent!

- [ ] **Step 3: Run full relevant test suite & `git diff --check`**

Run: `php -d memory_limit=512M vendor/bin/pest tests/Feature/DailyActivityTelegramWadahTest.php tests/Feature/DailyActivityDateRangeTest.php tests/Feature/PelatihanDocumentsTest.php tests/Feature/PelatihanUiTest.php`
Expected: All PASS.

- [ ] **Step 4: Update `README.md` Changelog, commit & push**

Update `README.md` Changelog under `2026-12-03`, then `git add .`, `git commit`, `git push`.

- [ ] **Step 5: Deploy via SSH and verify container & Telegram bot status**

Run: `ssh bpsdemak@10.133.21.24 "bash ~/apps/puslah/deploy.sh"`
Verify: `docker ps --filter "name=puslah"` and `docker logs --tail 30 puslah-telegram-bot` show healthy running state without errors.
