# Telegram Attachment Caption & Atomic Save Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mencegah kegagalan simpan lampiran Telegram akibat caption > 255 karakter (`SQLSTATE[22001]`), menjaga konsistensi data dengan `DB::transaction`, serta memastikan loading bubble tidak menggantung saat error.

**Architecture:**
- Tambahkan migrasi non-destructive yang melebarkan `daily_activity_attachments.caption` dari `VARCHAR(255)` menjadi `TEXT`.
- Bungkus proses penulisan `DailyActivity` + `DailyActivityAttachment` di `DailyActivityTelegramHandler::handlePhotoMessage` dan `handleDocumentMessage` dalam `DB::transaction()`, batasi `file_name` & `mime_type` sesuai panjang kolom, dan tangani exception dengan meng-edit `$loadingMsgId`.
- Verifikasi dengan feature test (caption > 300 karakter, nama file panjang, dan rollback saat error), update `README.md`, commit, push, dan deploy via `deploy.sh`.

**Tech Stack:** Laravel 13, PHP 8.4, MySQL / SQLite, Nutgram, Pest PHP 4.

## Global Constraints

- Dilarang menjalankan `migrate:fresh`, `drop`, `truncate`, atau operasi destruktif database apa pun.
- Setiap penghapusan baris DB atau file di server produksi wajib mendapat konfirmasi eksplisit disertai peringatan jelas ke user.
- Deploy ke server produksi (`ssh bpsdemak@10.133.21.24`) menggunakan `bash deploy.sh`.

## Review Focus

- **Caption foto/dokumen Telegram > 255 karakter (hingga 1.024 karakter):** Kolom `caption` bertipe `TEXT` sehingga tersimpan penuh tanpa error `SQLSTATE[22001]`.
- **Nama file dokumen > 255 karakter atau `mime_type` > 64 karakter:** `Str::limit` memotong aman sebelum insert agar tidak gagal karena batas kolom.
- **Kegagalan insert lampiran tidak meninggalkan `DailyActivity` yatim:** `DB::transaction()` melakukan rollback otomatis dan tidak mengisi cache `tg_recent_activity_{user_id}` bila insert lampiran gagal.
- **Loading bubble di-edit saat error:** Exception selama pemrosesan foto/dokumen meng-edit `$loadingMsgId` menjadi pesan error, bukan meninggalkan pesan loading menggantung.
- **Migrasi aman di produksi & test SQLite:** Menggunakan `$table->text('caption')->nullable()->change()` tanpa `down()` destruktif.

---

### Task 1: Non-destructive Migration for `daily_activity_attachments.caption`

**Files:**
- Create: `database/migrations/2026_12_15_090000_widen_caption_column_on_daily_activity_attachments_table.php`

- [ ] **Step 1: Create the migration**

Widen `caption` from `VARCHAR(255)` to `TEXT` nullable on `daily_activity_attachments` via `Schema::table(...)` and `$table->text('caption')->nullable()->change();`. Leave `down()` non-destructive (empty no-op) so rollback never truncates existing captions.

- [ ] **Step 2: Run migration locally on testing/dev check**

Verify migration file syntax (`php -l`).

---

### Task 2: Atomic DB Transaction, Column Guards, & Loading Error Handling in `DailyActivityTelegramHandler`

**Files:**
- Modify: `app/Telegram/Handlers/DailyActivityTelegramHandler.php`
- Modify: `tests/Feature/DailyActivityTelegramResilienceTest.php`

**Interfaces:**
- Uses `DB::transaction()` around activity + attachment persistence in `handlePhotoMessage` and `handleDocumentMessage`.
- Uses `Str::limit($fileName, 240, '')` and `Str::limit($mimeType, 64, '')` before `DailyActivityAttachment::create()`.

- [ ] **Step 1: Write failing tests in `tests/Feature/DailyActivityTelegramResilienceTest.php`**

Add tests:
1. `test_photo_with_long_caption_over_255_chars_saves_attachment_and_edits_loading_message`:
   - Send a photo update (`MessageType::PHOTO`) with a 400-char caption, mocking `Nutgram::getFile`/`downloadFile` (or creating temp file via FakeNutgram/Mockery) and `DailyActivityAiService`.
   - Assert `DailyActivity` and `DailyActivityAttachment` are saved with full 400-char `caption`, and `editMessageText` was called on the loading message ID.
2. `test_document_with_long_caption_and_long_filename_truncates_filename_safely_and_saves`:
   - Send a document update with 350-char caption and 300-char filename.
   - Assert `DailyActivityAttachment` saves with full caption and `strlen($attachment->file_name) <= 240`.
3. `test_failed_photo_attachment_rolls_back_daily_activity_and_edits_loading_message`:
   - Force `DailyActivityAttachment::creating` listener to throw `\RuntimeException('Simulated DB error')`.
   - Assert `DailyActivity::count() === 0` (rolled back) and `editMessageText` displays error notice on loading message.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/pestphp/pest/bin/pest tests/Feature/DailyActivityTelegramResilienceTest.php`
Expected: FAIL because `DailyActivity` is not rolled back on exception and `file_name` isn't truncated / error doesn't edit `$loadingMsgId`.

- [ ] **Step 3: Implement transaction & error handling in `DailyActivityTelegramHandler.php`**

- Wrap activity + attachment creation in `DB::transaction(...)` in both `handlePhotoMessage` and `handleDocumentMessage`.
- Put `Cache::put("tg_recent_activity_{$user->id}", ...)` after `DB::transaction(...)` succeeds.
- Cap `file_name` to 240 chars and `mime_type` to 64 chars.
- Catch `Throwable` around processing after `$loadingMsgId` is created, log sanitized error, and call `editOrSendSafeMessage` with friendly error text so the loading bubble is updated cleanly.

- [ ] **Step 4: Run all tests to verify pass**

Run: `php vendor/pestphp/pest/bin/pest tests/Unit/SafePollingTest.php tests/Feature/DailyActivityTelegramResilienceTest.php tests/Feature/DailyActivityTelegramWadahTest.php tests/Feature/DailyActivityDateRangeTest.php`
Expected: ALL PASS.

---

### Task 3: Changelog, Commit, Push, Deploy, & Duplicate Recovery

**Files:**
- Modify: `README.md`

- [ ] **Step 1: Update `README.md` Changelog for `2026-12-15`**
- [ ] **Step 2: Commit & push (`git add .`, `git commit`, `git push`)**
- [ ] **Step 3: Deploy via `ssh bpsdemak@10.133.21.24 "cd /home/bpsdemak/apps/puslah && bash deploy.sh"`**
- [ ] **Step 4: Non-destructively attach the saved photo to `DailyActivity` ID `133` and ask explicit confirmation with warning before deleting duplicate `ID 132` and its `.jpg` file.**
