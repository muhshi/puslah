# Telegram Feedback Resilience & Loading Indicator Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Memastikan bot Telegram Bukti Dukung Harian DINAMIT selalu memberi feedback (bebas silent failure akibat koneksi MySQL putus maupun error parse Markdown) dan menampilkan indikator loading (`typing...` + pesan `"⏳ Memproses..."` yang di-edit menjadi hasil akhir).

**Architecture:**
- Perkuat `App\Telegram\SafePolling` agar memeriksa/me-reconnect koneksi database sebelum memproses update dan mengirim pesan fallback ke user jika terjadi exception tak terduga.
- Tambahkan helper pengiriman pesan aman (`sendSafeMessage`, `editOrSendSafeMessage`, `escapeMd`) dan helper loading (`startLoadingState`, `sendChatActionSafe`) di `App\Telegram\Handlers\DailyActivityTelegramHandler` agar seluruh teks dinamis aman untuk Markdown dan menampilkan progress sebelum hasil final dikirim.
- Verifikasi dengan unit test (`tests/Unit/SafePollingTest.php`) dan feature test (`tests/Feature/DailyActivityTelegramResilienceTest.php`, `tests/Feature/DailyActivityTelegramWadahTest.php`), lalu deploy ke server produksi menggunakan `deploy.sh`.

**Tech Stack:** Laravel 13, PHP 8.4, Nutgram (`nutgram/nutgram`), Carbon 3, Illuminate DB/Cache, Pest PHP 4.

## Global Constraints

- Dilarang menjalankan `migrate:fresh`, `drop`, `truncate`, atau operasi destruktif database apa pun.
- Jangan memodifikasi/menghapus logika `SafePolling` yang sudah ada di commit `a8eb49f` (polling timeout 10s, `isPollingOperationTimeout`, `sanitizeErrorMessage`).
- Untuk test SQLite `:memory:`, pengecekan koneksi DB di `SafePolling` hanya boleh memanggil `DB::reconnect()` ketika `SELECT 1` gagal, agar tidak me-reset database in-memory saat testing.
- `rememberBotActivityMessage` tetap wajib menyimpan mapping `tg_msg_act_{chatId}_{messageId}` dari pesan hasil edit (`editMessageText`) agar fitur *reply `#hashtag`* tetap bekerja.
- Deploy ke server produksi (`ssh bpsdemak@10.133.21.24`) wajib dilakukan setelah commit & push dan pembaruan Changelog di `README.md`, menggunakan `bash deploy.sh`.

## Review Focus

- **Teks user / AI / nama file mengandung `_`, `*`, `` ` ``, atau `[`:** Pesan balasan harus meng-escape karakter Markdown dan bila Telegram API masih menolak entity parsing, helper otomatis mengirim ulang tanpa `parse_mode` agar feedback tidak pernah hilang.
- **Koneksi MySQL terputus pada daemon CLI idle:** `SafePolling::fire()` melakukan ping `SELECT 1` dan `DB::reconnect()` sebelum `processUpdate()`, dan jika handler tetap melempar exception, bot mengirim pesan kendala sementara ke `chat_id` terkait.
- **Mapping `reply_to_message` setelah `editMessageText`:** Saat pesan loading di-edit menjadi balasan akhir aktivitas, `message_id` pesan yang di-edit tetap dicatat di Cache agar reply `#hashtag` menautkan wadah ke aktivitas yang benar.
- **Album foto (`media_group_id`) tidak spam bubble loading:** Foto ke-1..N pada album tidak mengirim N pesan loading terpisah; cukup `ChatAction::UPLOAD_PHOTO` sebelum lock album lalu satu pesan konfirmasi yang di-edit per foto dalam lock.
- **Kompatibilitas command cepat & state interaktif:** Command cepat (`/today`, `/rekap`, `/kipapp`, `/wadah`, `/belum`) memakai `ChatAction::TYPING` tanpa bubble loading sementara, dan input state buat wadah / reply `#hashtag` tetap langsung diproses sebelum loading AI.

---

### Task 1: `SafePolling` DB Connection Recovery & Error Feedback Fallback

**Files:**
- Modify: `app/Telegram/SafePolling.php`
- Test: `tests/Unit/SafePollingTest.php`

**Interfaces:**
- Produces in `App\Telegram\SafePolling`:
  - `protected function ensureDatabaseConnection(): void`
  - `protected function notifyUpdateProcessingError(Nutgram $bot, Update $update): void`
  - Updated `protected function fire(Nutgram $bot, array $updates = []): void`

- [ ] **Step 1: Write failing tests in `tests/Unit/SafePollingTest.php`**

Add two tests to `tests/Unit/SafePollingTest.php`:
1. `test_fire_reconnects_database_when_connection_ping_fails_before_processing_update`:
   - Mock `DB` / connection or subclass `SafePolling` exposing `fire()` and `ensureDatabaseConnection()` where `DB::shouldReceive('connection->select')->once()->andThrow(new \RuntimeException('MySQL server has gone away'))` and `DB::shouldReceive('reconnect')->once()`, verifying `$bot->processUpdate($update)` still runs cleanly.
2. `test_fire_sends_fallback_feedback_to_chat_when_update_handler_throws`:
   - Use `Nutgram::fake()` (`app(Nutgram::class)`), register a failing handler for `onMessage` that throws `\RuntimeException('Boom')`, construct an `Update` with `chat.id = 123456`, call `fire($bot, [$update])`, and assert `sendMessage` was sent to `chat_id = 123456` containing `'kendala sementara'`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/pestphp/pest/bin/pest tests/Unit/SafePollingTest.php`
Expected: FAIL because `ensureDatabaseConnection` / fallback `sendMessage` behavior does not exist yet.

- [ ] **Step 3: Implement `ensureDatabaseConnection` and `notifyUpdateProcessingError` in `app/Telegram/SafePolling.php`**

- `ensureDatabaseConnection(): void`: try `DB::connection()->select('SELECT 1')`; on `Throwable`, call `DB::reconnect()` (wrapped in `try/catch` + `Log::warning` with sanitized message if reconnect also fails).
- In `fire(Nutgram $bot, array $updates = [])`:
  - Call `$this->ensureDatabaseConnection()` before `$bot->processUpdate($update)`.
  - In `catch (Throwable $e)`: sanitize error message before printing/logging, then call `$this->notifyUpdateProcessingError($bot, $update)`.
- `notifyUpdateProcessingError(Nutgram $bot, Update $update): void`: get `$chatId = $update->getChat()?->id`; if present, try `$bot->sendMessage(text: "⚠️ Maaf, terjadi kendala sementara saat memproses pesan Anda. Silakan coba kirim ulang beberapa saat lagi.", chat_id: $chatId)` inside `try/catch` so notification errors never break the polling loop.

- [ ] **Step 4: Run tests to verify pass**

Run: `php vendor/pestphp/pest/bin/pest tests/Unit/SafePollingTest.php`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Telegram/SafePolling.php tests/Unit/SafePollingTest.php
git commit -m "fix(telegram): pulihkan koneksi DB dan kirim feedback fallback saat update error"
```

---

### Task 2: Safe Markdown Escaping & Plain-Text Fallback Helper in `DailyActivityTelegramHandler`

**Files:**
- Modify: `app/Telegram/Handlers/DailyActivityTelegramHandler.php`
- Create: `tests/Feature/DailyActivityTelegramResilienceTest.php`

**Interfaces:**
- Produces in `App\Telegram\Handlers\DailyActivityTelegramHandler`:
  - `protected function escapeMd(?string $text): string`
  - `protected function escapeInlineCode(?string $text): string`
  - `protected function sendSafeMessage(Nutgram $bot, string $text, int|string $chatId, ?string $parseMode = 'Markdown', mixed $replyMarkup = null): mixed`
  - `protected function editOrSendSafeMessage(Nutgram $bot, int|string $chatId, ?int $messageId, string $text, ?string $parseMode = 'Markdown', mixed $replyMarkup = null): mixed`

- [ ] **Step 1: Write failing tests in `tests/Feature/DailyActivityTelegramResilienceTest.php`**

Write feature tests using `FakeNutgram` (`Nutgram::class`) and `RefreshDatabase`:
1. `test_text_message_with_unbalanced_markdown_characters_escapes_content_and_replies`:
   - Mock `DailyActivityAiService::formalize` returning `'Melakukan sinkronisasi data_sakernas [tahap_1] dan file *rekap.'`.
   - Send message `'input data_sakernas_2026 [draft'`.
   - Assert `DailyActivity` created and Telegram reply body contains escaped underscores/asterisks/brackets (`data\_sakernas` etc.).
2. `test_send_safe_message_retries_without_parse_mode_when_telegram_rejects_entities`:
   - Queue a 400 error response (`$bot->willReceive(['description' => "Bad Request: can't parse entities"], false)` or via mock) on the first `sendMessage`/`editMessageText`, followed by success `200` on retry, and verify the retry request omits `parse_mode` and still delivers the reply.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/pestphp/pest/bin/pest tests/Feature/DailyActivityTelegramResilienceTest.php`
Expected: FAIL because `escapeMd` / `sendSafeMessage` are not implemented yet.

- [ ] **Step 3: Implement helpers and apply escaping across `DailyActivityTelegramHandler.php`**

- Add `escapeMd(?string $text): string` calling `$this->wadahService()->escapeMarkdown((string) $text)` and `escapeInlineCode(?string $text): string` replacing backticks `` ` `` with `'` for content wrapped inside `` `...` ``.
- Add `sendSafeMessage(...)` and `editOrSendSafeMessage(...)`:
  - If `parse_mode` is `'Markdown'` and Telegram throws an exception containing `'parse entities'` or `'Bad Request'`, retry sending/editing with `parse_mode: null` and stripped Markdown formatting (`str_replace(['\\_', '\\*', '\\`', '\\['], ['_', '*', '`', '['], $text)`).
  - If `editMessageText` fails because message cannot be edited (and not `'message is not modified'`), fall back to `sendSafeMessage(...)`.
- Escape dynamic values (`$user->name`, `$rawText`, `$formalContent`, `$stNo`, `$stTujuan`, `$wadahNames`, `$originalFileName`, `$rawTranscript`, `$officeCoords['name']`) in `handleStart`, `handleToday`, `handleRekap`, `handleStempel`, `handleTextMessage`, `handlePhotoMessage`, `handleDocumentMessage`, `handleVoiceMessage`, and `handleAiPolishCallback`.
- Route final replies through `sendSafeMessage(...)` / `editOrSendSafeMessage(...)`.

- [ ] **Step 4: Run tests to verify pass**

Run: `php vendor/pestphp/pest/bin/pest tests/Feature/DailyActivityTelegramResilienceTest.php tests/Feature/DailyActivityTelegramWadahTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Telegram/Handlers/DailyActivityTelegramHandler.php tests/Feature/DailyActivityTelegramResilienceTest.php
git commit -m "fix(telegram): escape markdown dinamis dan tambah fallback plain-text saat kirim pesan"
```

---

### Task 3: Loading Indicator (`sendChatAction` + `"⏳ Memproses..."` + `editMessageText`)

**Files:**
- Modify: `app/Telegram/Handlers/DailyActivityTelegramHandler.php`
- Modify: `tests/Feature/DailyActivityTelegramResilienceTest.php`

**Interfaces:**
- Consumes: `sendSafeMessage`, `editOrSendSafeMessage` from Task 2
- Produces in `App\Telegram\Handlers\DailyActivityTelegramHandler`:
  - `protected function sendChatActionSafe(Nutgram $bot, int|string $chatId, ChatAction $action): void`
  - `protected function startLoadingState(Nutgram $bot, int|string $chatId, ChatAction $action, string $loadingText): ?int`
  - `protected function resolveMessageId(mixed $messageOrResult, ?int $fallbackId = null): ?int`

- [ ] **Step 1: Write failing tests in `tests/Feature/DailyActivityTelegramResilienceTest.php`**

Add tests asserting loading behavior:
1. `test_text_message_sends_typing_action_and_loading_placeholder_then_edits_into_final_reply`:
   - Mock `DailyActivityAiService::formalize`.
   - Use `$bot->willReceivePartial(['message_id' => 6101])`.
   - Send text `'Koordinasi persiapan pendataan susenas'`.
   - Inspect `$bot->getRequestHistory()` and assert sequence includes `sendChatAction` (`action = typing`), `sendMessage` (`⏳` / `Memproses`), and `editMessageText` (`message_id = 6101` with `✅ *Kegiatan Berhasil Dicatat & Dipoles AI!*`).
   - Assert `Cache::get('tg_msg_act_111222333_6101')` equals the created `$activity->id`.
2. `test_commands_send_typing_chat_action`:
   - Send `/today` and assert `sendChatAction` (`typing`) and `sendMessage` appear in request history.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/pestphp/pest/bin/pest tests/Feature/DailyActivityTelegramResilienceTest.php`
Expected: FAIL because loading indicator calls are not yet implemented.

- [ ] **Step 3: Implement loading helpers and wire them into `DailyActivityTelegramHandler.php`**

- `sendChatActionSafe`: best-effort `$bot->sendChatAction(action: $action, chat_id: $chatId)` inside `try/catch`.
- `startLoadingState`: calls `sendChatActionSafe`, sends loading message via `sendSafeMessage`, returns `$msg?->message_id`.
- Wire into:
  - `handleTextMessage` (after `handlePendingWadahCreateInput` and `isHashtagOnlyReply` fast paths): `startLoadingState(..., ChatAction::TYPING, "⏳ _Memproses catatan & memoles laporan..._")`, then `editOrSendSafeMessage` for multi-day range, recent-activity merge, and new activity creation. Store `rememberBotActivityMessage` using resolved `message_id`.
  - `handlePhotoMessage`: `sendChatActionSafe(..., ChatAction::UPLOAD_PHOTO)` early; for single photo (`empty($mediaGroupId)`), `startLoadingState(..., ChatAction::UPLOAD_PHOTO, "⏳ _Mengunduh foto, membaca GPS & memoles laporan..._")` before download/EXIF/watermark/AI, then `editOrSendSafeMessage` into final message; for albums (`!empty($mediaGroupId)`), preserve single-message album behavior inside `$albumLock`.
  - `handleDocumentMessage`: `sendChatActionSafe(..., ChatAction::UPLOAD_DOCUMENT)` early; for single document (`empty($mediaGroupId)`), `startLoadingState(..., ChatAction::UPLOAD_DOCUMENT, "⏳ _Mengunduh dokumen & mencatat bukti dukung..._")`, then `editOrSendSafeMessage`.
  - `handleVoiceMessage`: replace standalone `"🎙️ *Mendengarkan..."` with `$loadingMsgId` and `editOrSendSafeMessage` into final voice confirmation.
  - `handleAiPolishCallback`: `startLoadingState(..., ChatAction::TYPING, "⏳ _Memoles ulang narasi dengan Gemini AI..._")` and `editOrSendSafeMessage` into final result.
  - `handleToday`, `handleRekap`, `handleWadah`, `handleKipapp`, `handleBelum`: call `sendChatActionSafe($bot, $bot->chatId(), ChatAction::TYPING)` at start.

- [ ] **Step 4: Run full relevant test suite**

Run: `php vendor/pestphp/pest/bin/pest tests/Unit/SafePollingTest.php tests/Feature/DailyActivityTelegramWadahTest.php tests/Feature/DailyActivityTelegramResilienceTest.php`
Expected: ALL PASS.

- [ ] **Step 5: Commit, update `README.md` Changelog, push & deploy**

- Update `README.md` Changelog for `2026-12-08`.
- `git add .`, `git commit`, `git push`.
- Run `ssh bpsdemak@10.133.21.24 "cd /home/bpsdemak/apps/puslah && bash deploy.sh"` and verify container status + `docker logs --tail 20 puslah-telegram-bot`.
