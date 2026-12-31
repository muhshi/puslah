# Puslah — Sistem Manajemen Kepegawaian & Survei

Aplikasi internal **BPS Kabupaten Demak** berbasis Laravel + FilamentPHP untuk mengelola kepegawaian, surat tugas, sertifikat, survei, dan absensi.

## Tech Stack

- **Backend:** Laravel 13, PHP 8.4+
- **Admin Panel:** FilamentPHP v5 (Livewire v4, Tailwind CSS v4)
- **Database:** MySQL / PostgreSQL
- **PDF:** barryvdh/laravel-dompdf, SimpleSoftwareIO/QrCode
- **Settings:** spatie/laravel-settings
- **Auth & RBAC:** filament-shield (Spatie Permission)
- **Calendar:** saade/filament-fullcalendar
- **Maps:** dotswan/filament-map-picker
- **Import/Export:** Maatwebsite/Excel

## Fitur Utama

| Modul | Deskripsi |
|---|---|
| **Surat Tugas** | Pembuatan single & bulk, approval workflow, PDF dengan footer & QR verifikasi, proteksi PDF (read-only), download ZIP |
| **Survei & Penugasan** | Pembuatan survei, assignment petugas, auto-deactivate expired, copy survey |
| **Sertifikat** | Generate sertifikat dengan template, approval, download |
| **Dashboard** | Statistik overview, chart survei bulanan, kalender kegiatan (FullCalendar) |
| **Import Pegawai/Mitra** | Import massal via Excel dengan validasi |
| **Pengaturan Sistem** | Lokasi kantor, jam kerja, template surat (.docx), penandatangan, proteksi PDF |
| **Landing Page** | Halaman publik untuk informasi dan formulir pengunjung |

## Instalasi

```bash
# Clone repository
git clone https://github.com/muhshi/puslah.git
cd puslah

# Install dependencies
composer install
npm install && npm run build

# Setup environment
cp .env.example .env
php artisan key:generate
php artisan passport:keys

# Konfigurasi database di .env lalu:
php artisan migrate
php artisan db:seed

# Jalankan
php artisan serve --port=8080
# Atau gunakan shortcut (menjalankan server, queue, dan vite sekaligus)
composer dev
```

## Changelog

### 2026-12-31
- **Modal Detail Perbandingan Irisan Jadwal Surat Tugas (`SuratTugas`, `SuratTugasResource`, `overlap-detail-modal.blade.php`):**
  - Menambahkan helper `SuratTugas::getDurationDays()` dan `SuratTugas::getOverlapDetails()` untuk menghitung seluruh Surat Tugas lain yang sedang beririsan (baik penugasan langsung maupun anggota lampiran) lengkap dengan rentang tanggal irisan eksak (`overlap_periode`, `overlap_days`) dan penanda durasi periode panjang (`>= 30` hari).
  - Menjadikan kolom `status` pada tabel Surat Tugas dapat diklik khusus pada baris yang memiliki catatan `overlap_reason` (`⚠️ Beririsan (klik detail)`) untuk membuka modal **Detail Irisan Jadwal Surat Tugas** berisi perbandingan ST ini vs seluruh ST lawan yang beririsan (tautan ke ST terkait, rentang masing-masing, tanggal saling beririsan, daftar petugas lampiran yang bentrok, serta alasan tumpang tindih tersimpan).

### 2026-12-30
- **Penguatan Keamanan P0 (`FileDownloadController`, `routes/web.php`, `routes/api.php`, `User`, `composer.lock`):**
  - **Patch LFI / Path Traversal & IDOR (`FileDownloadController`):** Membatasi `downloadStorageFile()` hanya pada disk `public` dan direktori ter-whitelist (`laporan-foto/`, `lembur_photos/`) dengan iterasi `rawurldecode` dan verifikasi `realpath()` terhadap root storage; menambahkan pengecekan role & kepemilikan pada `downloadLpdPhotosZip()` dan `downloadLemburPhotosZip()`.
  - **Proteksi Route Preview Surat Tugas (`routes/web.php`):** Menambahkan middleware `auth` serta validasi role/kepemilikan/anggota lampiran pada `/surat-tugas/preview/{id?}` agar data PII pegawai tidak terekspos ke publik.
  - **Sanitasi Kredensial `User` & Rate Limiting API (`User`, `routes/api.php`):** Menyembunyikan `sipetra_token`, `sipetra_refresh_token`, dan `telegram_auth_token` di `$hidden`, membatasi `LogsActivity` dengan `logOnly(['name', 'email', 'sipetra_id', 'telegram_chat_id'])` agar password/token tidak masuk tabel `activity_log`, mengaktifkan trait `Laravel\Sanctum\HasApiTokens`, serta menambahkan `throttle:5,1` pada `POST /api/login`.
  - **Pembersihan Repo & Patch Advisory Dependensi (`.gitignore`, `.env.example`, `composer.json`, `composer.lock`):** Menghapus pelacakan berkas sensitif/sampah (`pegawai.json`, contoh PDF, `temp_client_repo.php`, `.rnd`, `template surat tugas.fld/`, `ClientResource.php.disabled`), mengosongkan `APP_KEY` di `.env.example`, mengunci constraint `nutgram/nutgram: ^4.53` & `nutgram/laravel: ^1.8`, serta memperbarui paket Composer sehingga **104 security advisories turun menjadi 0**.
- **Kesiapan Pergantian Tahun 2027 Surat Tugas & SPPD (`SuratTugas`, `SuratTugasResource`, `SppdService`, `SystemSettings`, `CreateBulkSuratTugas`, `ManageBlockedNumbers`):**
  - Menambahkan `SelectFilter` **Tahun** (default tahun berjalan dengan opsi **Semua Tahun** agar arsip 2025/2026 tetap mudah diakses) serta mengurutkan tabel berdasarkan tahun dan nomor urut (`orderByYearAndNumber('desc')`) sehingga nomor `0001/2027` tampil di baris teratas.
  - Menghapus hardcode `/SE2026` di 6 lokasi penomoran SPPD dan menjadikannya pengaturan opsional `sppd_middle_code` di `SystemSettings` & `SystemSettingsPage` (default kosong: `B-0001/33210/KP.650/2027`).
  - Menambahkan proteksi agar tanggal pada Surat Tugas berstatus `approved` tidak menimpa `nomor_surat` lama, memvalidasi kesesuaian tahun pada pemakaian nomor terblokir (`SuratTugasFormFactory`, `ManageBlockedNumbers`), serta mengunci pembacaan nomor terpakai dengan `lockForUpdate()` di dalam transaksi `CreateBulkSuratTugas`.
- **Perbaikan Bug Fungsional, Optimasi Query, & Pembersihan Tabel Yatim (`CertificateController`, `SuratTugas`, `Sppd`, `ListSuratTugas`, `routes/console.php`, `LeaveAndRecapTest`):**
  - Memperbaiki pengecekan role pada `syncPejabatBulk` (`Kepala`/`Kasubag`), mengganti `$user->roles[0]->name` menjadi `$user->hasRole('super_admin')` di `CertificateController`, menghapus penjadwalan `inspire` per jam, serta memperbaiki 2 tes berbasis tanggal di `LeaveAndRecapTest`.
  - Mengganti query `whereYear('tanggal', $year)` menjadi range `whereBetween` (`scopeForYear`) agar index `idx_surat_tugas_tanggal_nomor_urut` aktif digunakan, melakukan scoping badge tab `ListSuratTugas`, serta menambahkan migrasi aditif `2026_12_30_110000_drop_orphan_pulse_tables` untuk membuang tabel yatim `pulse_*`.
- **Perapihan Menu Sidebar DINAMIT (`AdminPanelProvider` & 19 Resource/Page Filament):**
  - Mendaftarkan urutan grup eksplisit: Top-level (`Dashboard`, `Survei Saya`), **Kegiatan & Survei**, **Surat & Laporan**, **Presensi & Izin**, dan **Pengaturan & Akses** (*collapsed* default di paling bawah, termasuk `Hak Akses (Roles)` & `Leaderboard (Prototype)`), dengan 20 ikon unik bergaya `heroicon-o-*` dan mempertahankan akses khusus `PhotoStamp`.
- **Upgrade Tampilan Institusional BPS Tri-Color Clean (`theme.css`, `brand-logo.blade.php`, `AdminPanelProvider`, `public/build/`):**
  - Menerapkan sistem desain portabel *zero-plugin* berbasis Vite/Tailwind v4 (`BPS Tri-Color Clean`): sidebar terang bersih dengan pita identitas vertikal tri-warna resmi BPS 4px (Biru `#005596`, Hijau `#6CBE45`, Oranye `#F2911B`), menu aktif Biru BPS ber-aksen Oranye, garis aksen atas tri-warna pada kartu statistik, `tabular-nums`, radius konsentris, serta dukungan Light & Dark mode penuh.
  - Mengaktifkan `sidebarCollapsibleOnDesktop()`, `maxContentWidth(Width::ScreenTwoExtraLarge)`, tipografi `Plus Jakarta Sans`, dan lockup logo resmi BPS + label `DINAMIT / BPS Kabupaten Demak` yang otomatis menyembunyikan teks saat sidebar dilipat.
- **Validasi Cerdas Bentrok Tanggal & Audit Trail Surat Tugas (`SuratTugas`, `SuratTugasFormFactory`, `CreateBulkSuratTugas`, `SuratTugasResource`, `2026_12_30_153000_add_overlap_reason_to_surat_tugas_table`):**
  - Menambahkan kolom nullable `overlap_reason` pada tabel `surat_tugas` (migrasi aditif non-destructive) serta memperbaiki `SuratTugas::getActivitylogOptions()` menjadi `logFillable()->logOnlyDirty()` agar catatan tumpang tindih dan perubahan ST terekam rapi di `activity_log`.
  - **Deteksi Otomatis Periode Panjang (`>= 30` hari):** Menambahkan `SuratTugas::classifyOverlap()` dan `classifyLampiranOverlap()` — jika ST lama atau ST baru berdurasi `>= 30` hari (mis. Ubinan Subround), sistem tidak memblokir keras dan otomatis mencatat alasan pada `overlap_reason` disertai notifikasi peringatan kuning (tanpa menyembunyikan bentrok pendek `< 30` hari bila pegawai memiliki keduanya).
  - **Bypass Wajib Alasan untuk `Ketua Tim`:** Memperluas akses toggle `Izinkan Tumpang Tindih Tanggal` ke `super_admin`, `Kepala`, `Kasubag`, dan `Ketua Tim` (dengan validasi server-side & wajib mengisi `Alasan Tumpang Tindih`) di form satuan, kolektif, maupun nomor terblokir.
  - **Indikator Pimpinan di Tabel Surat Tugas (`SuratTugasResource`):** Menampilkan label `⚠️ Beririsan` + tooltip alasan pada kolom status serta filter `Hanya yang Beririsan` agar `Kepala`/`Kasubag` dapat meninjau ST beririsan sebelum persetujuan.
- **Integrasi Umami Analytics & Pembersihan Scheduler Backup (`AdminPanelProvider`, `config/services.php`, `routes/console.php`, `.env.example`, `docs/backup-gdrive-rclone-todo.md`):**
  - Menambahkan render hook `panels::head.end` opsional untuk skrip pelacakan Umami (`UMAMI_SCRIPT_URL` & `UMAMI_WEBSITE_ID` via `config('services.umami')`) yang hanya dirender bila dikonfigurasi.
  - Menghapus `backup:clean` & `backup:run` yang gagal di container (karena tanpa `mysqldump`) dari `routes/console.php` karena pencadangan database harian ditangani di host server oleh `/home/bpsdemak/scripts/daily-backup.sh` (harian) dan `/home/bpsdemak/scripts/monthly-demakai-backup.sh` (bulanan, simpan 2 terbaru), serta menambahkan dokumentasi rencana integrasi off-site Google Drive (`rclone` + webhook n8n) di `docs/backup-gdrive-rclone-todo.md`.

### 2026-12-16
- **Peningkatan Kecepatan, Pelacakan Progres Real-Time, & UI Unduh Ekspor Massal Surat Tugas (`SuratTugasBulkExportService`, `BulkExportTask`, `BulkExportProgressTray`, `BulkExportReadyBannerWidget`):**
  - **Ketahanan Worker & Konfigurasi Queue (`Dockerfile`, `docker-compose.yml`, `config/queue.php`):** Menambahkan paket `qpdf` pada image container, memperbarui `docker-compose.yml` agar `puslah-worker` menunggu kesiapan `puslah-redis` (*healthy*), serta menaikkan `retry_after` koneksi queue `database` menjadi `660` detik (default `DB_QUEUE_RETRY_AFTER`) agar job ekspor besar tidak ter-retry prematur.
  - **Model Pelacakan & Unduhan Terotorisasi (`BulkExportTask`, `BulkExportController`, `routes/web.php`):** Menambahkan migrasi non-destructive `2026_12_16_100000_create_bulk_export_tasks_table`, model `BulkExportTask`, dan rute unduh terotorisasi `bulk-exports.download` (`/bulk-exports/{bulkExport:uuid}/download`) yang memverifikasi pemilik tugas atau `super_admin`.
  - **Pipeline Ekspor Paralel & Gabung PDF Cepat (`SuratTugasBulkExportService`, `RenderSuratTugasPdfBatch`, `GenerateBulkSuratTugasZip`, `SuratTugasResource`):** Memecah pemrosesan PDF massal menjadi batch paralel via command `app:render-surat-tugas-pdf-batch`, menggabungkan & mengenkripsi PDF secara cepat dengan `qpdf` (AES-256 + `--warning-exit-0`, fallback Ghostscript), memperbarui progres persentase secara ter-throttle, serta mengintegrasikan tracking tugas pada aksi ekspor PDF & Word ZIP di `SuratTugasResource`.
  - **Modal Progres Global, Floating Pill, & Banner Siap Unduh (`BulkExportProgressTray`, `BulkExportReadyBannerWidget`, `AdminPanelProvider`, `ListSuratTugas`):** Menambahkan `BulkExportProgressTray` pada hook `panels::body.end` dengan modal progres yang dapat diminimalkan ke *floating pill*, pemicu unduh otomatis saat selesai, serta fallback sinkron untuk tugas antrean macet (`<= 30` data), didampingi banner `BulkExportReadyBannerWidget` di halaman `ListSuratTugas`.
  - **Kebersihan Berkas Ekspor & Build Aset (`routes/console.php`, `public/build/`):** Menambahkan command terjadwal harian `app:clean-old-exports` untuk menghapus berkas berumur lebih dari 7 hari langsung di `storage/app/public/exports` tanpa menghapus baris database, serta membuild ulang aset Vite/Tailwind di `public/build/`.

### 2026-12-15
- **Perbaikan Caption Panjang & Transaksi Atomik Lampiran Telegram (`2026_12_15_090000_widen_caption_column_on_daily_activity_attachments_table`, `DailyActivityTelegramHandler`):**
  - Melebarkan kolom `daily_activity_attachments.caption` dari `VARCHAR(255)` menjadi `TEXT` (migrasi non-destructive) agar caption foto/dokumen Telegram hingga 1.024 karakter tersimpan utuh tanpa error `SQLSTATE[22001]`.
  - Membungkus penyimpanan `DailyActivity` dan `DailyActivityAttachment` pada `handlePhotoMessage` dan `handleDocumentMessage` dalam `DB::transaction()` agar kegagalan simpan lampiran tidak meninggalkan entri kegiatan tanpa foto, membatasi panjang `file_name`/`file_path`/`mime_type` dengan aman, mengekstrak `downloadTelegramFile()`, serta meng-edit pesan loading menjadi pemberitahuan error jika terjadi kegagalan.

### 2026-12-13
- **Tombol Expand Semua Wadah KIPAPP di Bot Telegram (`TelegramWadahService`, `DailyActivityTelegramHandler`, `routes/telegram.php`):**
  - `TelegramWadahService::buildWadahQuickKeyboard()` tetap menampilkan 6 wadah terbaru pada awalnya, lalu menampilkan tombol `📋 Tampilkan Semua (+N)` (`wadah_more:{activityId}:1`) bila jumlah wadah aktif user lebih dari 6, serta tombol `🔼 Ringkas (6 Wadah)` (`wadah_more:{activityId}:0`) saat mode tampil semua aktif.
  - Menambahkan handler `handleWadahMoreCallback` di `DailyActivityTelegramHandler` + rute callback `wadah_more:{activityId}:{expand}` di `routes/telegram.php`, serta mempertahankan status *expanded* ketika user menekan tombol pilih wadah (`wadah_assign`).

### 2026-12-10
- **Lampiran Petugas pada Surat Tugas (`SuratTugas`, `SuratTugasFormFactory`, `SuratTugasPdfService`, `verify.blade.php`):**
  - **Skema & Relasi Multi-Petugas (`surat_tugas_lampiran`, `SuratTugas`, `User`):** Menambahkan tabel pivot `surat_tugas_lampiran` (dengan kolom `urutan`), relasi `lampiranUsers()` / `lampiranSuratTugas()`, helper `isTerlampirUser()` / `isTerlampirUserId()`, serta `syncLampiranUsers()` untuk sinkronisasi anggota terlampir secara terurut tanpa menyertakan akun placeholder.
  - **Validasi Bentrok Jadwal Lintas Survei (`SuratTugas::getOverlap()`, `SuratTugasFormFactory`):** Memperluas deteksi bentrok tanggal penugasan ke seluruh survei (tanpa dibatasi `survey_id`) baik untuk pegawai utama (`user_id`) maupun anggota terlampir pada `surat_tugas_lampiran`, serta menyaring opsi pilihan petugas agar mengecualikan akun placeholder dan petugas yang sedang bentrok.
  - **Form & Tabel Filament (`SuratTugasFormFactory`, `SuratTugasResource`, `CreateSuratTugas`, `EditSuratTugas`, `CreateBulkSuratTugas`):** Menambahkan field multi-pilih **Daftar Petugas Lampiran** (`lampiran_user_ids`) saat pegawai dipilih bertipe `Terlampir`/`Lampiran` di form satuan maupun modal otomatis di halaman **Buat Kolektif** dengan pemisahan dua kolom **Pegawai Mitra** & **Pegawai Organik** (masing-masing punya **Pilih semua** & pencarian) + **Bertugas Sebagai** + tombol langsung **Ubah Daftar Lampiran**, persistensi pivot saat create/edit, deduplikasi penomoran, pengecekan bentrok dalam batch & lintas survei, serta badge jumlah petugas pada kolom tabel `Pegawai`.
  - **Filter Survei Kolektif (`SuratTugasFormFactory::getActiveSurveyOptions`):** Mengecualikan survei non-multiple yang seluruh pesertanya sudah memiliki Surat Tugas maupun tercantum pada `surat_tugas_lampiran`.
  - **Render Lampiran PDF, Preview, Bulk ZIP, & Verifikasi QR (`SuratTugasPdfService`, `pdf_table_layout.blade.php`, `GenerateBulkSuratTugasZip`, `routes/web.php`, `verify.blade.php`):** Memusatkan penyusunan view data pada `SuratTugasPdfService::buildViewData()`, menambahkan halaman **Lampiran Surat Tugas** 4 kolom (`NO`, `N A M A`, `JABATAN` otomatis `Pegawai Organik` untuk role Organik / `Mitra Statistik` untuk role Mitra, `BERTUGAS SEBAGAI`) pada PDF dan preview dengan pemisah halaman rapi untuk lampiran multi-halaman, serta menampilkan kartu **Daftar Petugas Terlampir** beserta jumlah petugas pada halaman verifikasi QR `/surat-tugas/verify/{hash}`.

### 2026-12-08
- **Ketahanan Feedback & Indikator Loading Bot Telegram Bukti Dukung Harian (`SafePolling`, `DailyActivityTelegramHandler`):**
  - **Pemulihan Koneksi Database & Fallback Error (`SafePolling`):** Menambahkan pengecekan/reconnect koneksi database (`SELECT 1` → `DB::reconnect()`) sebelum memproses setiap update pada daemon long-polling agar terhindar dari `MySQL server has gone away`, serta mengirim notifikasi kendala sementara ke pengguna bila terjadi exception tak terduga.
  - **Proteksi Markdown & Fallback Plain-Text (`DailyActivityTelegramHandler`):** Menambahkan `escapeMd()`/`escapeInlineCode()` pada teks catatan, narasi AI, nama berkas, wadah, dan Surat Tugas serta helper `sendSafeMessage()`/`editOrSendSafeMessage()` yang otomatis mengirim ulang tanpa `parse_mode` jika Telegram menolak entity Markdown.
  - **Indikator Loading Saat Proses:** Menambahkan pesan loading sementara (`⏳ _Memproses..._`) + `sendChatAction` (`typing`, `upload_photo`, `upload_document`) pada pesan teks, foto tunggal, dokumen tunggal, voice note, dan callback poles AI yang langsung di-edit menjadi balasan final (`editMessageText`), serta `ChatAction::TYPING` pada perintah `/today`, `/rekap`, `/kipapp`, dan `/belum`.

### 2026-12-07
- **Perbaikan Layout Full-Width Form Surat Tugas, Laporan Perjalanan Dinas, & Laporan Lembur (`SuratTugasResource`, `CreateBulkSuratTugas`, `LaporanPerjalananDinasResource`, `LaporanLemburResource`):**
  - Menambahkan `->columns(1)` pada `Schema` dan `->columnSpanFull()` pada setiap `Section` di form `SuratTugasResource`, `CreateBulkSuratTugas`, `LaporanPerjalananDinasResource`, dan `LaporanLemburResource` agar section kembali tampil melebar penuh (tidak terpecah menjadi 2 kolom menyamping di Filament v5).
- **Perapian Polling & Keamanan Log Bot Telegram (`SafePolling`, `config/nutgram.php`):**
  - Menambahkan `force_ip_resolve => 'v4'` pada konfigurasi client Guzzle di `config/nutgram.php` agar polling tidak mencoba IPv6 yang gagal terlebih dahulu.
  - Menangani `cURL error 28: Operation timed out` pada `GuzzleException` di `SafePolling` sebagai timeout long-polling normal (tanpa spam warning `Guzzle network glitch`) serta menyamarkan token bot (`bot***`) pada seluruh pesan error log.

### 2026-12-04
- **Sinkronisasi Profil Seamless SIPETRA ↔ DINAMIT & Perapian Tampilan Profil (`SipetraProfileSyncService`, `SsoController`, `SipetraWebhookController`, `SyncProfilesFromSipetra`, `UserProfileResource`):**
  - Menambahkan `SipetraProfileSyncService` untuk menyinkronkan profil secara penuh dari payload OAuth `/api/user` maupun langsung dari `db_sipetra` (`full_name`, `nip_baru` → `nip`, `nip` → `old_nip`, `jabatan`, `golongan` → `pangkat_golongan`, `phone`, `address`, `birth_place`, `birth_date`, `gender` dengan normalisasi `LK`/`PR` → `L`/`P`, `is_active` → `employment_status`, dan `avatar_path`), serta menyederhanakan `SsoController::callback()` untuk memakainya.
  - Menambahkan jalur sinkronisasi otomatis tanpa menunggu pegawai login ulang: webhook real-time `POST /api/webhooks/sipetra/user-updated` (`SipetraWebhookController`, diverifikasi dengan header `X-Sipetra-Webhook-Secret`), command `php artisan sipetra:sync-profiles {--user=}`, serta jadwal otomatis setiap 30 menit di `routes/console.php`.
  - Memperbarui `UserProfileResource`, `ListUserProfiles`, dan `EditUserProfile`: field SSOT SIPETRA kini read-only untuk akun tertaut SSO (mencegah dual-edit), menampilkan `old_nip`, info `email`/`sipetra_id`/NIK & rekening live dari SIPETRA, memperbaiki rendering avatar URL eksternal, menambahkan tombol **Sync** satuan/massal, serta mengarahkan tombol *"Kelola di SIPETRA"* langsung ke `/admin/users/{sipetra_id}/edit`.

### 2026-12-03
- **Penyesuaian Branding DINAMIT & Tautan Langsung Bukti Dukung Harian di Bot Telegram (`DailyActivityTelegramHandler`, `ListDailyActivities`, `routes/telegram.php`):**
  - Mengganti seluruh teks pesan bot Telegram dan tes koneksi dari *Puslah* / *halaman Profil* menjadi **DINAMIT** dengan arahan langsung ke menu **Bukti Dukung Harian**, dilengkapi tombol & URL langsung menuju `/admin/daily-activities`.
- **Remote Penuh Wadah KIPAPP & Laporan Bulanan via Bot Telegram (`TelegramWadahService`, `DailyActivityTelegramHandler`, `routes/telegram.php`, `SendMonthlyActivitySummaryCommand`):**
  - **Alokasi Wadah 1-Klik Saat Lupa Hashtag & Mode Reply:** Pesan balasan bot untuk teks, foto/album, dokumen, maupun voice note yang belum ber-wadah kini menyertakan tombol inline pilih wadah (`wadah_assign:{activityId}:{reportId}`) dan `➕ Buat Wadah Baru` (`wadah_new:{activityId}`), serta mendukung *reply* pesan konfirmasi bot dengan `#hashtag` untuk menautkan wadah ke kegiatan asal tanpa membuat entri ganda.
  - **Perintah `/wadah`, `/belum`, & `/batal`:** Pengguna dapat melihat daftar wadah + tautan publik siap salin, membuat wadah langsung via `/wadah baru Nama Wadah #hashtag` atau alur interaktif 2 langkah, dan mengalokasikan kegiatan lama yang belum ber-wadah melalui `/belum` (`wadah_pick_act:*`).
  - **Laporan Bulanan per Wadah (`/kipapp`) & Rekap Otomatis:** Menambahkan perintah `/kipapp` (mendukung argumen bulan seperti `/kipapp 11-2026` serta tombol navigasi antar-bulan `wadah_kipapp_month:*`) yang menampilkan daftar wadah aktif di bulan terkait, tanggal-tanggal kegiatan, tautan publik siap copas, dan jumlah kegiatan yang belum masuk wadah — terintegrasi pula ke `/rekap`, `/help`, `RunTelegramSafePollingCommand` (`registerMyCommands`), dan `SendMonthlyActivitySummaryCommand`.

### 2026-12-02
- **Opsi Pelatihan di Kantor (`is_in_office`) pada Modul Pelatihan (`PelatihanResource`, `PelatihanSpjDataBuilder`, SPJ Excel & PDF):**
  - Menambahkan kolom & toggle **Pelatihan di Kantor BPS** (`is_in_office`) pada form create/edit dan aksi copy `PelatihanResource` beserta migrasi non-destructive `2026_12_02_113000_add_is_in_office_to_surveys_table`.
  - Saat aktif, peserta ber-role `Organik` otomatis ditetapkan transport `Rp 0` dan uang harian `Rp 0` (`PelatihanSpjDataBuilder`), serta dikecualikan dari `Bukti Penerimaan Uang` (Excel & PDF), `Pernyataan Pengeluaran Riil`, dan `Surat Pernyataan Tidak Menggunakan Kendaraan Dinas`.
  - Peserta `Organik` tetap tercatat pada `Daftar Hadir`, `Daftar Hadir INDA`, `Lampiran LPD`, dan `Tanda Terima ATK` (`LampiranLpdSheet`, `TandaTerimaAtkSheet`, `bundel_spj_pelatihan.blade.php`), sementara peserta `Mitra` tetap menerima hak transport/uang harian dan dokumen SPJ-nya secara penuh.
- **Perbaikan Pencarian Bukti Dukung Harian & Telegram `#st` (`DailyActivityResource`, `DailyActivityTelegramHandler`):**
  - Memperbaiki error SQL `Unknown column 'nomor_surat_tugas'` saat mencari di tabel Bukti Dukung Harian maupun lewat tag `#st...` di Telegram dengan mengarahkan query ke kolom `nomor_surat` pada tabel `surat_tugas`, serta mengaktifkan pencarian kolom uraian kegiatan (`final_content`, `raw_content`).
- **Peningkatan Modal Wadah KIPAPP & Form Foto Bukti (`SharedWorkReport`, `shared-reports-modal.blade.php`, `DailyActivityResource`):**
  - Memperbarui tampilan modal `Wadah KIPAPP 📁` dengan kartu daftar wadah ber-CSS terisolasi (termasuk dark mode), kolom pencarian cepat (nama wadah / `#hashtag` / tanggal), daftar tanggal kegiatan per wadah (`SharedWorkReport::getActivityDates()`), serta tombol **Salin Link** langsung 1-klik (dengan fallback HTTP LAN).
  - Mengubah panel **Foto Dokumentasi & Bukti Visual** pada form create/edit `DailyActivityResource` menjadi `columnSpanFull()`.

### 2026-11-26
- **Bundel SPJ 1 PDF per Kelas & Perapian Rekap Excel (`bundel_spj_pelatihan.blade.php`, `PelatihanSpjExport`, `PelatihanUndanganService`):**
  - Menambahkan aksi **Cetak Bundel SPJ Kelas (PDF)** di tabel dan halaman edit `PelatihanResource` yang menggabungkan Daftar Hadir, Daftar Hadir INDA, Bukti Penerimaan Uang, Lampiran LPD, Tanda Terima ATK, serta Pernyataan Pengeluaran Riil & Surat Pernyataan Tidak Menggunakan Kendaraan Dinas per individu dalam 1 file PDF utuh A4 Portrait per kelas (langsung PDF untuk 1 kelas, atau pilihan kelas tertentu / ZIP 1 PDF per kelas bila multi-kelas).
  - Menyederhanakan `PelatihanSpjExport` (Excel) fokus pada rekap (**4 sheet** standar / **5 sheet** dengan ATK) dengan menghapus sheet duplikat pernyataan riil & kendaraan serta menambahkan `applyPrintSetup()` (`A4`, `FitToWidth = 1`, Landscape otomatis pada tabel lebar) di `SpjSheetHelper`.
  - Memperbarui header subkolom tanggal multi-hari pada `Tanda Tangan Kehadiran` di PDF (`bundel_spj_pelatihan.blade.php`, `daftar_hadir_pelatihan.blade.php`) dan Excel (`DaftarHadirSheet`, `DaftarHadirIndaSheet`) menjadi format tanggal Indonesia penuh 2 baris (`24 November` / `2026`) agar lebih jelas dan tetap muat proporsional, serta mengganti simbol panah `→` menjadi `-` pada kolom `Asal - Tujuan` di `bundel_spj_pelatihan.blade.php` agar tidak berubah menjadi tanda tanya (`?`) saat dirender DomPDF.
  - Menetapkan konstanta `Survey::DEFAULT_PELATIHAN_DIPA` dan auto-hydrasi (`afterStateHydrated`) pada form `PelatihanResource` agar kolom Program, Kegiatan DIPA, KRO, RO, Komponen, MAK, dan tarif translok otomatis terisi nilai default baik saat **Buat** maupun **Edit** data pelatihan lama yang masih kosong (kecuali diubah user).
  - Menampilkan email dan kecamatan pada pilihan **Tambah Peserta (Banyak)** & tabel peserta di `ParticipantsRelationManager` agar nama mitra yang identik mudah dibedakan, menghapus tombol `CreateAction` tambah peserta tunggal agar fokus pada **Tambah Peserta (Banyak)** dan import massal, serta memperbarui template Excel `PelatihanKelasTemplateExport` (1 sheet *Pembagian Kelas* dengan kolom urut `No` tanpa ekspos sheet direktori user/credential) yang bisa diunduh langsung dari modal **Import Pembagian Kelas**. Saat import, peserta dicocokkan berdasarkan Email/Nama unik dan otomatis diperbarui tanpa duplikasi apabila sebelumnya sudah ditambahkan lewat web.
- **Perbaikan Logo BPS & QR Code Tidak Muncul di PDF (`config/dompdf.php`):**
  - Menambahkan protokol `'data://' => ['rules' => []]` (beserta `'artifactPathValidation' => null`) ke `allowed_protocols` pada `config/dompdf.php` agar DomPDF 3.x mengizinkan rendering gambar `data:image/png;base64,...` (Logo BPS) dan `data:image/svg+xml;base64,...` (QR Code verifikasi) pada PDF Surat Tugas maupun dokumen PDF lainnya, disertai test regresi `SuratTugasPdfTest`.
- **Perbaikan Validasi `unique()` SPPD di Surat Tugas (`SuratTugasResource`):**
  - Menambahkan `ignoreRecord: false` pada `TextInput::make('nomor_sppd')->unique(...)` di aksi modal **Buat SPPD** (`generate_sppd`) dan form resource agar Filament 5 tidak menyisipkan klausa `surat_tugas.id <> ...` ke query tabel `sppds`.
- **Penghapusan Gelar Akademik Pejabat & PDF Pernyataan Riil / Tidak Kendaraan Dinas:**
  - **Normalisasi Nama Pejabat Tanpa Gelar (`OfficialSettingsSyncService`, `SystemSettingsPage`, `PelatihanSpjDataBuilder`):** Menambahkan `stripAcademicTitles()` agar nama **Kepala BPS**, **PPK**, **Bendahara**, dan **Kasubag Umum / Penanggung Jawab** tersimpan dan tercetak bersih tanpa gelar (mis. `Khomarudin`, `Sulaeman`, `Khusnul Khotimah`), beserta dukungan `pangkat_golongan` penyelenggara pada SPJ.
  - **2 Dokumen PDF Resmi Pelatihan (`pernyataan_riil_pelatihan.blade.php`, `pernyataan_tidak_kendaraan_pelatihan.blade.php`, `PelatihanUndanganService`, `PelatihanResource`):** Menambahkan generator PDF siap cetak per individu/peserta (1 halaman per peserta tanpa kata *Terlampir*, menggunakan Surat Tugas & asal masing-masing peserta) untuk **Pernyataan Pengeluaran Riil** dan **Surat Pernyataan Tidak Menggunakan Kendaraan Dinas** lengkap dengan menu cetak di aksi baris maupun halaman edit `PelatihanResource`, serta memperbaiki pengisian kolom tanda tangan zig-zag pada `LampiranRiilSheet`.
- **Peningkatan Ketahanan Parser Undangan Word (`PelatihanUndanganService.php`):**
  - Menjaga subjek `hal` agar tidak menduplikasi kata *"Pelatihan"* saat nama kegiatan sudah diawali `"Pelatihan ..."`.
  - Menambahkan penjagaan variabel template (`getVariables()`) untuk `${kelas_block}` dan `${no}` sehingga template Word kustom tanpa blok kelas berulang atau baris dinamis tetap diproses dengan aman tanpa error.

### 2026-11-25
- **Default DIPA SPKRT & Pembersihan Template Undangan Pelatihan:**
  - **Nilai Default Anggaran DIPA (`PelatihanResource.php`, `PelatihanSpjDataBuilder.php`):** Mengisi otomatis nilai default Program (`054.01.GG`), Kegiatan (`2903`), KRO (`2903.BMA`), RO (`2903.BMA.007`), Komponen (`2903.BMA.009.051A`), dan MAK (`524113`).
  - **Penghapusan Field `link_materi` & Dokumentasi Placeholder (`template_undangan_pelatihan.docx`, `PelatihanUndanganService.php`, `SystemSettingsPage.php`):** Menghapus input *Tautan Materi / Bahan Tayang* dan baris tautannya dari template Word bawaan (sekaligus memperbaiki escaping XML `&amp;` di jadwal bawaan), serta menampilkan daftar lengkap variabel `${...}` pada pengaturan upload template undangan.
- **Sentralisasi Pejabat Pelatihan (Kasubag Umum, PPK, Bendahara) & Full-Span DIPA:**
  - **Penambahan Kasubag Umum / Penanggung Jawab di Pengaturan Sistem (`SystemSettings`, `SystemSettingsPage`, `OfficialSettingsSyncService`):** Menambahkan dropdown & sinkronisasi profil pegawai untuk **Kasubag Umum / Penanggung Jawab** (`kasubag_umum_user_id`, `kasubag_umum_name`, `kasubag_umum_nip`, `kasubag_umum_title`) di tab *Pejabat & Persuratan*.
  - **Penyederhanaan Form Pelatihan (`PelatihanResource`, `PelatihanSpjDataBuilder`):** Menghapus input manual PPK, Bendahara, dan Penanggung Jawab dari form Pelatihan karena seluruh pejabat SPJ kini diambil langsung dari *Pengaturan Sistem*, sekaligus mengubah section **Anggaran DIPA & Translok** dan **Perlengkapan ATK (Opsional)** menjadi `columnSpanFull()`.
- **Integrasi Pelatihan ke Surat Tugas (`SuratTugasResource`, `SuratTugasFormFactory`, `PelatihanResource`):**
  - Menyatukan pemanggilan **Kegiatan & Pelatihan** di form pembuatan/edit Surat Tugas satuan, kolektif (`CreateBulkSuratTugas`), nomor terblokir (`ManageBlockedNumbers` & `SuratTugasFormFactory`), import Excel (`ListSuratTugas`), serta filter tabel dengan label prefix `[Pelatihan]` / `[Kegiatan]` (`Survey::$selector_label`).
  - Menambahkan auto-fill `tempat_tugas` dari lokasi pelatihan, tampilan informasi peran & kelas pelatihan pada dropdown peserta, pesan bentrok tanggal yang kontekstual (`pelatihan` vs `survei`), serta tombol pintasan **"Buat Surat Tugas"** di tabel dan halaman edit `PelatihanResource` dengan pre-fill parameter `?survey_id=`.
- **Modul Manajemen Pelatihan & Paket Dokumen SPJ:**
  - **Menu Terpisah `Kegiatan` & `Pelatihan` (`PelatihanResource.php`, `SurveyResource.php`):** Menambahkan resource **Pelatihan** di bawah grup *Manajemen Kegiatan* yang berbagi tabel `surveys` via flag `is_pelatihan`, lengkap dengan manajemen kelas dinamis (`pelatihan_classes`), opsi ATK (`pelatihan_has_atk`), serta metadata surat & waktu pelaksanaan.
  - **Peserta, Role & Kelas (`ParticipantsRelationManager.php`):** Menambahkan kolom `role` (*Peserta*, *Panitia*, *Pengajar*, *Narasumber*) dan `class` di `survey_users` dengan smart default saat mass-assign peserta, bulk action ubah kelas & ubah role, serta fitur **Download Template Excel (`PelatihanKelasTemplateExport`) & Import Kelas/Role (`PelatihanKelasImport`)**.
  - **Integrasi Data Bank & NIK SIPETRA (`SipetraUserDataService.php`):** Menarik batch data rekening (`nama_bank`, `nomor_rekening`, `nama_pemilik_rekening`), `nik`, dan `alamat` dari koneksi `sipetra` secara aman tanpa query *N+1*.
  - **Generator Undangan Word, Daftar Hadir PDF & Paket SPJ Excel (`PelatihanSpjDataBuilder`, `PelatihanUndanganService`, `PelatihanSpjExport`):** Menghasilkan file `.docx` Undangan + Daftar Kelas (`template_undangan_pelatihan.docx`), Quick-Print Daftar Hadir PDF (`daftar_hadir_pelatihan.blade.php`), dan workbook `.xlsx` Paket SPJ multi-sheet (8 sheet standar atau 9 sheet dengan Pengadaan ATK) beserta test `SipetraUserDataServiceTest`, `PelatihanDocumentsTest`, dan `PelatihanUiTest`.
  - **Proteksi Database Pengujian (`phpunit.xml`, `tests/TestCase.php`):** Menambahkan `force="true"` pada konfigurasi environment PHPUnit dan guard di `TestCase::createApplication()` agar suite pengujian selalu berjalan pada `sqlite :memory:` dan menolak berjalan jika koneksi mengarah ke database produksi.
- **Modernisasi Pengaturan Pejabat, Kompatibilitas Shield v4 & Perbaikan UX:**
  - **Pengaturan Sistem 4 Tab (`SystemSettingsPage.php`):** Merombak layout pengaturan menjadi 4 tab penuh (`Pejabat & Persuratan`, `Template Dokumen`, `Kantor & Presensi`, `Keamanan & AI`), mengganti input manual Kepala BPS dan PPK menjadi dropdown pegawai internal non-Mitra (`OfficialSettingsSyncService`) serta menambahkan konfigurasi **Bendahara Pengeluaran** dengan sinkronisasi otomatis ke properti lama.
  - **Perapian Menu & Upload File:** Mengubah label grup dan menu `Survei` → **Kegiatan** (`Manajemen Kegiatan`), menyembunyikan 3 field template/TTD lama yang tidak dipakai dari UI, menambahkan `->disk('public')` + status hint pada upload template, serta mengganti `MapPicker` dengan `MapWithSearch` agar peta Leaflet tampil mulus di dalam tab.
  - **Sinkronisasi Filament Shield v4:** Mengaktifkan `define_via_gate` untuk `super_admin`, mengecualikan `DailyActivityResource` & `SharedWorkReportResource`, meregenerasi 15 policy ke format PascalCase v4 (`shield:generate`), serta menambahkan migrasi non-destructive translasi permission v3 → v4 untuk seluruh role (`FilamentShieldV4CompatibilityTest`).
  - **UX Modal Wadah KIPAPP (`DailyActivityResource.php`):** Mengganti multi-select dropdown pada modal *Atur Wadah KIPAPP* menjadi `CheckboxList` dengan pencarian & scroll internal agar tidak menutupi tombol simpan.
- **Upgrade Stack ke Laravel 13, Filament v5 & Livewire v4 (`PHP 8.4`):**
  - **Framework & Runtime:** Upgrade bertahap `laravel/framework` (`v11` → `v12` → `v13.44.1`), `livewire/livewire` (`v4.4.10`), `pestphp/pest` (`v4.7.8`), `spatie/laravel-backup` (`v10.5.0`), `barryvdh/laravel-dompdf` (`v3.1.2`), `flowframe/laravel-trend` (`v0.5.0`), serta update `Dockerfile` ke `dunglas/frankenphp:php8.4`.
  - **Filament v5 & Plugin:** Upgrade `filament/filament` (`v3` → `v4` → `v5.12.0`), `bezhansalleh/filament-shield` (`v4.3.1`), `saade/filament-fullcalendar` (`v4.0.1`), `pxlrbt/filament-excel` (`v3.6.1`), `pxlrbt/filament-activity-log` (`v2.2.0`), dan `dotswan/filament-map-picker` (`v2.3.3`). Menghapus paket tidak terpakai (`humaidem/filament-map-picker`, `joshembling/image-optimizer`) serta menjaga migrasi Pulse lama tetap no-op.
  - **Custom Theme Tailwind v4 & Perbaikan Kompatibilitas:** Menambahkan `resources/css/filament/admin/theme.css` (`->viteTheme(...)`) agar seluruh halaman custom (`/admin/login`, `Survey Saya`, widget `Monitor Nomor Surat`, komponen Livewire) ter-styling penuh termasuk hasil build `public/build/` untuk deploy tanpa Node di container. Memperbaiki kalkulasi tanggal Carbon 3 (`diffIn*`), middleware `PreventRequestForgery`, normalisasi host `APP_URL` di `SsoController::redirect()` untuk SSO SIPETRA lokal, serta menyembunyikan menu `Manajemen Kantor Cabang` (`OfficeResource`, `ScheduleResource`, `ShiftResource`) dari sidebar tanpa menghapus model/fitur presensi & dokumen.
  - **Automated Smoke Tests:** Menambahkan `tests/Feature/FilamentUpgradeSmokeTest.php` untuk memverifikasi route panel, halaman, resource, dan widget Livewire/Filament.

### 2026-11-24
- **Redesain Landing Page Publik DINAMIT (`welcome.blade.php`)**:
  - **Struktur Baru Berbasis Token CSS:** Mengganti layout lama (hero terpusat + kartu generik + strip statistik gelap) dengan hero split yang menampilkan cuplikan produk nyata, bagian layanan, alur penggunaan, akses, dan bantuan. Seluruh warna, tipografi, radius, dan bayangan memakai CSS variable semantik dengan identitas BPS (biru `#005596`, oranye sebagai aksen).
  - **Cuplikan Produk Interaktif:** Menambahkan tab **Surat Tugas / Bukti Dukung / Sertifikat** pada mockup hero dengan dukungan keyboard (ARIA tab pattern), serta menu seluler yang dapat dibuka tanpa JS framework.
  - **Data Statistik Langsung dari Database:** Mengganti angka statis dengan `User::count()`, `SuratTugas::count()`, `LaporanPerjalananDinas::count()`, dan `Survey::count()` (total survei/kegiatan, bukan hanya yang aktif) dengan format ribuan Indonesia.
  - **Akses & Aksesibilitas:** Tombol menyesuaikan status login (`@auth`/`@else`) menuju dashboard atau halaman login Filament, logo memakai `asset()`, tahun footer dinamis, skip link, fokus keyboard terlihat, kontras teks minimum 4.5:1, dan `prefers-reduced-motion`.

### 2026-11-23
- **Konsolidasi SSOT Profil & Password Terpusat ke SIPETRA**:
  - **Peniadaan Halaman Profil Lokal DINAMIT (`ProfileMe`):** Menghapus halaman dan view profil lokal (`ProfileMe.php` & `profile-me.blade.php`) serta pendaftarannya di sidebar navigasi panel untuk mencegah duplikasi antarmuka profil dan inkonsistensi data.
  - **Satu Pintu Profil pada Menu Pengguna:** Memperbarui menu profil di dropdown avatar (`userMenuItems`) agar langsung mengarah ke halaman akun SIPETRA (`https://bpsdemak.com/account`) sebagai Single Source of Truth (SSOT), didampingi tombol sinkronisasi profil 1-klik.
  - **Redirect Otomatis Rute Legacy:** Menambahkan redirect otomatis dari `/admin/profile-me` langsung menuju akun SIPETRA bagi pengguna yang mengakses tautan atau bookmark lama.
  - **Integrasi Pintasan SIPETRA di CRUD Profil Pengguna:** Menambahkan tombol pintasan *"SIPETRA"* pada tabel dan form edit `UserProfileResource` agar admin dapat langsung beralih ke pengelolaan terpusat SIPETRA.

### 2026-11-21
- **UI/UX Polish Tombol Login SIPETRA SSO**:
  - **Penyempurnaan Padding & Kontainer Badge Logo BPS (`login.blade.php`):** Membungkus logo BPS ke dalam container badge putih ber-radius (`rounded-lg bg-white p-1.5 shadow-sm`) agar logo tidak mepet/terpotong di latar tombol biru BPS (`#005596`), memberikan tampilan yang lebih rapi, proporsional, dan estetik.
- **Transisi Login Tunggal SIPETRA SSO (Single Sign-On)**:
  - **Halaman Login Satu Pintu SIPETRA (`App\Filament\Pages\Auth\Login` & `login.blade.php`):** Menyederhanakan proses autentikasi menjadi metode tunggal berbasis SIPETRA SSO dengan antarmuka bersih dan tombol heroik ber-branding BPS Demak, menggantikan tampilan form ganda (email/password dan SSO).
  - **Opsi Darurat / Pengembang (Emergency Fallback):** Menyediakan collapsible toggle halus untuk form login email & password standar yang tersembunyi secara default (dapat diakses via toggle atau parameter `?fallback=1`) saat server SIPETRA offline atau untuk keperluan pengujian lokal.
  - **Penonaktifan Registrasi Publik & Pembersihan Route Auth Legacy:** Menghapus `->registration()` pada `AdminPanelProvider` dan membersihkan rute legacy Google Socialite di `routes/web.php` guna mencegah pembuatan akun lokal tanpa relasi SSO.
  - **Penyempurnaan Penanganan Error SSO (`SsoController.php`):** Memperbaiki penanganan callback saat terjadi error atau pembatalan otorisasi dengan redirect langsung ke login panel beserta notifikasi flash error yang informatif.
  - **Harmonisasi Halaman Profil Pengguna (`ProfileMe.php`):** Menambahkan penjelasan pada form ganti kata sandi bahwa akun dikelola terpusat via SIPETRA SSO dan pergantian sandi lokal hanya ditujukan untuk akses darurat.

### 2026-11-19
- **Perbaikan Urutan Default Tabel Bukti Dukung Harian (Terbaru di Paling Atas)**:
  - **Default Grouping Direction Descending (`ListDailyActivities.php` & `DailyActivityResource.php`):** Memperbaiki perilaku grouping tabel Filament yang sebelumnya secara default mengurutkan tanggal secara *ascending* (tanggal paling lawas di atas). Menambahkan properti Livewire `public ?string $tableGroupingDirection = 'desc'` dengan atribut `#[Url]` pada `ListDailyActivities` serta menyempurnakan `orderQueryUsing` agar memastikan arah pengurutan tanggal selalu *descending* (tanggal terbaru/hari ini di posisi paling atas) dan tetap menjaga kronologis internal per hari dari pagi ke sore (`created_at ASC`).
  - **Automated Regression Test:** Menambahkan test `test_activities_across_different_dates_are_ordered_with_newest_date_first` pada `DailyActivityDateRangeTest.php` untuk memastikan tanggal terbaru selalu tampil di atas secara konsisten.

### 2026-11-17
- **Hierarchical Sorting & Kolom Waktu Input Bukti Dukung Harian (`DailyActivityResource.php`)**:
  - **Sorting Bertingkat (Hierarchical Sorting):** Mengonfigurasi `orderQueryUsing` pada `Group` agar urutan data bertingkat: tingkat 1 berdasarkan tanggal kegiatan menurun (`activity_date DESC`) sehingga hari terbaru selalu di atas, dan tingkat 2 di dalam satu hari yang sama diurutkan kronologis naik (`created_at ASC`) sehingga beberapa kegiatan harian tersusun rapi dari pagi ke sore sesuai alur kerja.
  - **Kolom Waktu Input Fleksibel (`created_at`):** Menambahkan kolom `created_at` (*"Waktu Input"*) berformat `d M Y, H:i` yang `sortable()` dan `toggleable(isToggledHiddenByDefault: true)`. Pengguna yang baru saja menginput kegiatan backdate dapat sewaktu-waktu menyortir tabel berdasarkan waktu input terakhir tanpa merusak tampilan ringkas default tabel.
- **Table Grouping per Tanggal & Pengisian Rentang Tanggal Multi-Hari (Web & Telegram)**:
  - **Pengelompokan Tabel Harian Otomatis (`DailyActivityResource.php`):** Mengimplementasikan native Filament v3 `defaultGroup('activity_date')` yang mengelompokkan baris kegiatan secara rapi per tanggal dengan header collapsible berformat bahasa Indonesia (*"Senin, 12 Oktober 2026"*). Menghapus method `->date()` pada konfigurasi Group untuk mencegah Filament mem-parse ulang string bahasa Indonesia dengan Carbon (mengatasi error `Failed to parse time string (Selasa, 13 Oktober 2026): The timezone could not be found in the database`), serta menambahkan `getKeyFromRecordUsing()` berformat date string murni (`YYYY-MM-DD`). Kolom tanggal dijadikan `toggleable(isToggledHiddenByDefault: true)` sehingga tidak redundan berulang di setiap baris, sementara multi-kegiatan dalam 1 hari tampil kompak di bawah satu tanggal dengan tetap mempertahankan isolasi Wadah KIPAPP, Surat Tugas, dan foto bukti per kegiatan.
  - **Batch Generator Rentang Tanggal Web (`DailyActivityResource.php`, `CreateDailyActivity.php`):** Menyediakan toggle `is_range` (*Isi Rentang Tanggal (Multi-Hari)*) dengan input `range_start`, `range_end`, dan opsi `skip_weekends` (*Lewati Sabtu & Minggu*). Di halaman create, sistem secara otomatis men-generate entri harian per hari kerja aktif, menyinkronkan wadah KIPAPP, mengkloning lampiran foto, serta menampilkan notifikasi jumlah rekap kegiatan yang berhasil dibuat. Menambahkan `defaultItems(0)` pada repeater foto agar form dapat disimpan tanpa mewajibkan berkas lampiran seketika.
  - **Deteksi Rentang Multi-Hari Bot Telegram (`DailyActivityTelegramHandler.php`):** Menambahkan method `resolveActivityDateRange()` yang mampu mendeteksi pola rentang tanggal (misal: *"tgl 13 s.d. 16 oktober"*, *"13-16 okt"*, *"13 sampai 16 okt"*, *"13 dan 14 okt"*, hingga rentang beda bulan *"28 okt s.d. 2 nov"*). Bot secara otomatis membuat entri terpisah per hari kerja aktif dan mengirimkan balasan ringkasan daftar tanggal kegiatan yang berhasil dicatat ke Puslah.
- **Perbaikan Glitch Peta Leaflet, Livewire Re-render, & Console SyntaxError**:
  - **Pencegahan DOM Wipe Livewire (`map-with-search.blade.php`, `fallback-scripts.blade.php`):** Menambahkan `wire:ignore` pada kontainer peta Leaflet dan mengubah sinkronisasi koordinat `$wire.set` menjadi mode `deferred` (tanpa memicu request HTTP `POST /livewire/update` berulang kali saat inisialisasi maupun geser marker/klik GPS). Menghapus `container._leaflet_id` sebelum inisialisasi ulang untuk mencegah error `Map container is already initialized`. Peta kini stabil tanpa glitch atau blank.
  - **Pembersihan Console SyntaxError (`fallback-scripts.blade.php`):** Menambahkan atribut `type="module"` pada script komponen Filament (`file-upload.js`, `date-time-picker.js`, `textarea.js`, `chart.js`) yang menggunakan format ES module (`export default`), menuntaskan error `Uncaught SyntaxError: Unexpected token 'export'`.
- **Peningkatan Akurasi Deteksi Tanggal Kegiatan Telegram (Natural Date & AI Fallback)**:
  - **Pola Rentang & Format Fleksibel (`DailyActivityTelegramHandler.php`):** Mendukung parsing rentang tanggal (misal: `"13 dan 14 oktober"`, `"13-14 okt"`), variasi pemisah tanda hubung/titik (`13-okt`, `tgl. 13 oktober`), nama bulan bahasa Indonesia dan Inggris, format terbalik (`oktober 13`), serta penulisan tanggal tunggal (`"tgl 13"`).
  - **Fallback Cerdas Ekstraksi Tanggal Gemini AI (`DailyActivityAiService.php`):** Menambahkan method `extractDateFromText()` menggunakan Gemini AI dengan temperature 0.0 sebagai lapis deteksi cerdas apabila format bahasa alami pegawai tidak tercakup oleh regex standar, sehingga laporan backdate tanggal lampau selalu tercatat tepat pada tanggal kegiatannya.
  - **Notifikasi Tanggal pada Pesan Telegram:** Menampilkan badge tanggal kegiatan (`📅 Tanggal Kegiatan: ... (Backdate)`) secara transparan pada balasan bot Telegram ketika kegiatan diperbarui.
- **Perbaikan Pemilih Titik di Peta (Map Picker) Bukti Dukung Harian**:
  - **Inisialisasi Peta Leaflet & ResizeObserver (`map-with-search.blade.php`, `fallback-scripts.blade.php`, `AdminPanelProvider.php`):** Mendaftarkan library Leaflet CSS dan JS secara resmi di panel Filament serta menyediakan fallback dynamic loader. Mengatasi kegagalan eksekusi script external di dalam modal Livewire sehingga peta Leaflet kini langsung terbuka secara mulus. Menambahkan `ResizeObserver` untuk memastikan `map.invalidateSize()` otomatis menyesuaikan ukuran kontainer saat modal selesai dibuka/animasi.
  - **Pencarian Wilayah Instan (Nominatim OpenStreetMap):** Mengintegrasikan `<x-filament::input.wrapper>` dan `<x-filament::button>` native Filament v3 pada kolom pencarian lokasi beserta dropdown hasil yang mengambang rapi di atas peta (`z-index: 1050`). Memperbaiki error handling pencarian dan navigasi otomatis ke koordinat lokasi yang dipilih.
  - **Deteksi GPS Saya Responsif:** Menambahkan status loading interaktif (*"Mencari GPS..."*) pada tombol **GPS Saya**, dukungan fallback penanganan izin/error geolocation yang ramah pengguna, dan penguncian posisi peta secara otomatis ke titik akurat perangkat pengguna.
  - **Perbaikan Visual Tombol & Pre-fill Form Koordinat (`DailyActivityResource.php`):** Menambahkan `->button()` eksplisit pada aksi modal `pick_coordinate_map` di form repeater foto, mengganti styling tombol mentah dengan native Filament component sehingga teks tombol tidak lagi hilang/transparan, serta menambahkan `fillForm()` agar koordinat latitude/longitude foto yang sudah tersimpan otomatis terisi dan menjadi titik awal peta saat modal dibuka.

### 2026-11-12
- **Monitor Nomor SPPD, Perbaikan Edit Nomor SPPD, & Pembaruan Desain Card Monitor Nomor**:
  - **Monitor Nomor Terlewat SPPD (`Sppd.php`, `SkippedNumbersInfoWidget.php`):** Menambahkan deteksi nomor urut SPPD yang terlewat/belum terpakai per bulan (`Sppd::getSkippedNumbers()` & `Sppd::getSkippedNumbersByMonth()`) serta tab switcher **Surat Tugas | SPPD** dengan badge jumlah nomor terlewat di widget `Monitor Nomor Surat`. Sekaligus memperbaiki pengurutan bulan agar selalu kronologis (`Januari` s/d `Desember`) pada Surat Tugas dan SPPD.
  - **Perbaikan Bug Edit Nomor SPPD (`SuratTugasResource.php`, `EditSuratTugas.php`):** Menghapus `dehydrated(false)` pada toggle `is_sppd`, menjaga agar perubahan tanggal saat edit tidak menimpa `nomor_urut_sppd` / `nomor_sppd` yang sudah ada dengan nomor urut terakhir, mengganti `nomor_urut_sppd` ke `live(onBlur: true)`, serta menyinkronkan `nomor_sppd` dan `nomor_urut_sppd` saat menyimpan di `EditSuratTugas::mutateFormDataBeforeSave()`.
  - **Redesain Card Monitor Nomor (`skipped-numbers-info.blade.php`):** Mempercantik tampilan card *Belum Terpakai / Terlewat* dengan chip rentang nomor berformat monospace yang rapi serta card *Nomor Di-block (Khusus / Reserved)* dengan badge `whitespace-nowrap` (mencegah teks wrapping), kotak rentang nomor yang jelas, dan header aksi `Kelola Semua` full-width.
- **Sinkronisasi Foto Profil / Avatar dari SIPETRA SSO**:
  - **Auto-Download & Cache Avatar (`SsoController.php`):** Menambahkan mapping foto profil/avatar dari response OAuth2 SIPETRA (`$ssoUser->getAvatar()`, `$rawData['avatar']`, dll) pada proses callback SSO. Sistem secara otomatis mengunduh file gambar ke storage disk `public` Puslah (`avatars/sipetra_{user_id}_{timestamp}.{ext}`) dengan fallback URL yang aman, serta membersihkan file avatar lama saat sinkronisasi ulang.
  - **Dukungan Native Avatar Panel Filament (`User.php`):** Mengimplementasikan kontrak `Filament\Models\Contracts\HasAvatar` dan method `getFilamentAvatarUrl()` pada model `User`, sehingga foto profil yang tersinkron langsung tampil resmi di pojok kanan atas panel Filament serta form Profil Saya (`ProfileMe`).

### 2026-11-11
- **Penyelarasan Presisi Garis Underline & Layout Sertifikat**:
  - **Penyelarasan Garis Blanko Template (`resources/views/certificates/pdf.blade.php`):** Menyesuaikan posisi vertikal Nama Penerima (`top: 350px`) agar bertengger pas dan presisi tepat di atas garis underline bawaan blanko sertifikat (`y ≈ 404px`).
  - **Pemisahan Blok Peran & Survei di Bawah Garis:** Menempatkan blok Peran Petugas, Nama Survei, dan Tanggal Pelaksanaan di `top: 420px` (di bawah garis underline) dengan alur dinamis, sehingga teks peran survei tidak lagi terpotong/melintang di atas garis underline maupun bertabrakan dengan nama penerima.
  - **Skala Tipografi Proporsional:** Menggunakan font-size `30px` untuk nama penerima agar nama dengan gelar panjang tetap rapi dan seimbang di antara teks *"Diberikan Kepada :"* dan garis underline.

### 2026-11-10
- **Penyederhanaan Tampilan QR Code Tanda Tangan pada PDF Surat Tugas**:
  - Memperbarui bagian tanda tangan pada template PDF Surat Tugas (`resources/views/surat-tugas/pdf_table_layout.blade.php`) ketika status dokumen `approved` agar hanya menampilkan QR Code verifikasi (`60pt x 60pt`) tanpa kotak teks *"Ditandatangani secara elektronik oleh ..."*, karena jabatan dan nama penandatangan sudah tercantum langsung di atas dan di bawah QR Code. Placeholder `[ DRAFT - MENUNGGU PERSETUJUAN ]` tetap dipertahankan untuk surat yang belum disetujui.
- **Pembaruan Model Gemini AI (`gemini-3.5-flash` & Model Fallback Terbaru)**:
  - Memperbarui daftar model dan fallback Google Gemini AI pada `DailyActivityAiService` dan `LpdAiService`. Model generasi lama (`gemini-2.0-flash`, `gemini-1.5-flash`, `gemini-2.5-flash`) yang telah dipensiunkan oleh Google dengan status 404 diganti dengan model aktif resmi (`gemini-3.5-flash`, `gemini-3.6-flash`, `gemini-flash-lite-latest`, dan `gemini-3.8-flash`).
  - Pemolesan narasi otomatis via bot Telegram dan web kembali berjalan mulus dan instan tanpa kendala HTTP 404.
- **Dukungan Dokumen (PDF/Doc) & Auto-Merge Lampiran pada Bot Telegram**:
  - **Handler Dokumen (`MessageType::DOCUMENT`):** Menambahkan route dan handler `handleDocumentMessage` pada bot Telegram untuk menerima berkas dokumen (PDF, Word, Excel, dll). Dokumen otomatis diunduh dan disimpan ke `DailyActivityAttachment` dengan status siap lampir (`is_stamped = true`).
  - **Smart Media Merging (< 90 Detik):** Mengintegrasikan mekanisme pelacakan kegiatan terkini (`tg_recent_activity_{user_id}`) menggunakan Redis/Cache. Apabila pegawai mengirim foto dan dokumen secara bersamaan (atau teks susulan tanpa caption dalam rentang 90 detik), bot otomatis menggabungkannya ke dalam satu baris bukti dukung yang sama, mengadopsi caption dokumen untuk narasi AI formal, dan menautkan seluruh berkas foto maupun dokumen secara utuh.
- **Perbaikan Visual Badge Wadah KIPAPP & Interaktivitas Kolom Surat Tugas**:
  - **Pencegahan Row Click Hijack (`recordUrl(null) & recordAction(null)`):** Menghapus tautan klik otomatis seluruh baris ke halaman edit di tabel Bukti Dukung Harian. Klik pada badge Wadah KIPAPP maupun tombol Salin Link kini terisolasi secara sempurna dan tidak lagi membuka halaman edit baris tanpa disengaja.
  - **Styling Badge Native Filament v3:** Mengganti styling custom Tailwind arbitrary pada badge Wadah KIPAPP dan komponen modal dengan `<x-filament::badge>` dan `<x-filament::button>` native Filament v3. Tampilan badge kini rapi, bergradasi warna halus, konsisten dengan tema Filament, dan mendukung mode gelap (dark mode).
  - **Perbaikan State Kolom Surat Tugas (Pill Badge Interaktif):** Memperbaiki kolom Surat Tugas yang sebelumnya blank/kosong jika tidak memiliki ST. Kolom kini selalu menampilkan pill badge berikon kalender (`Kegiatan Rutin` berwarna abu-abu) atau dokumen (`No. ...` berwarna primer) yang dapat diklik langsung untuk memunculkan modal pemilihan atau pelepasan Surat Tugas.
  - **Fix ViewField Form Injection (`Undefined variable $get`):** Mengganti `ViewField` modal wadah dengan `Forms\Components\Placeholder` reaktif yang mem-passing data koleksi `$reports` langsung ke blade view, menyelesaikan crash error `Undefined variable $get` saat modal dibuka.
  - **Smart Split-Chip Wadah KIPAPP & Modal Multi-Select:** Klik judul wadah atau badge `+ Masuk Wadah` membuka modal pengelolaan multi-select wadah, sementara tombol salin (`📋`) melakukan *instant 1-click copy* tautan publik berkas KIPAPP untuk keperluan E-Kinerja.

### 2026-11-09
- **Default Kosong Surat Tugas pada Laporan Bukti Dukung Telegram**:
  - Mengubah perilaku resolusi Surat Tugas di bot Telegram (`DailyActivityTelegramHandler`). Sebelumnya sistem mencoba mencocokkan substring `"st"`, `"penugasan"`, `"dinas"` secara otomatis ke Surat Tugas aktif, yang menyebabkan kata umum seperti `"wilkerstat"` atau `"penugasan"` tidak sengaja mengaitkan kegiatan harian ke Surat Tugas aktif hari itu.
  - Sesuai alur operasional BPS, seluruh laporan kegiatan harian yang dikirim melalui Telegram (teks, foto album, maupun pesan suara) kini **secara default selalu kosong (`surat_tugas_id = null`)**.
  - Surat Tugas hanya akan dikaitkan jika pegawai secara sengaja dan eksplisit menuliskan hashtag nomor ST (misal `#st4467` atau `#st:4467`), atau dipilih secara terarah saat menyusun Laporan Perjalanan Dinas (LPD) via menu Tindakan masal di web.

### 2026-11-04
- **Resilient SafePolling Engine untuk Bot Telegram & Solusi Anti Dobel Watermark**:
  - **Arsitektur SafePolling (`App\Telegram\SafePolling`):** Mengatasi crash loop worker Telegram akibat timeout Guzzle cURL error 28 (16002ms) dan Telegram 502 Bad Gateway. SafePolling membungkus `getUpdates` dalam exception handler mandiri dan menyimpan progress offset secara persisten di Redis (`nutgram_safe_polling_offset`), sehingga antrean foto album multi-berkas tidak lagi terbuang atau hilang saat bot terhubung kembali.
  - **Custom Console Command (`App\Console\Commands\RunTelegramSafePollingCommand`):** Meng-override `nutgram:run` agar container `puslah-telegram-bot` otomatis menjalankan SafePolling mode dengan konfigurasi client timeout 45s dan polling 10s yang aman dari jitter jaringan.
  - **Command Telegram `/stempel` & Kontrol Anti-Dobel Watermark:** Menambahkan fitur pengelolaan stempel foto bagi pegawai. Pegawai yang kameranya sudah memiliki watermark hardware bawaan (seperti iQOO, Xiaomi, Samsung, Open Camera) dapat mengetik `/stempel off` agar bot tidak menimpa foto dengan watermark stempel tambahan. Dilengkapi perintah `/stempel on`, `/stempel posisi [kanan-bawah|kiri-bawah|kiri-atas|kanan-atas]`, dan `/stempel` untuk melihat status preferensi.
  - **Koreksi Timezone Jam Stempel (Asia/Jakarta):** Memperbaiki pencetakan waktu stempel foto agar selalu menggunakan zona waktu Indonesia Barat (`Asia/Jakarta`) sehingga tidak lagi menampilkan jam UTC sebagai WIB (misal jam 08:03 tercetak benar 08:03 WIB, bukan 01:03 WIB).
- **Alur Pembuatan LPD Terpadu via Menu Tindakan (Bulk Action Multi-Baris Kegiatan)**:
  - **Pemilihan Multi-Baris Kegiatan & Aksi Tindakan Masal:** Pegawai kini dapat mencentang beberapa baris kegiatan bukti dukung sekaligus di tabel dan mengklik tombol *"📝 Buat Laporan Perjalanan Dinas (LPD)"* pada menu dropdown *Tindakan*.
  - **Modal Interaktif Pemilihan Survey & Surat Tugas:** Menampilkan modal terpadu yang memungkinkan pemilihan Survei dan Surat Tugas terkait (otomatis pre-filled jika kegiatan sudah ber-ST), penentuan tanggal tugas, tujuan, instansi/desa, serta pejabat yang ditemui.
  - **Sintesis Narasi Kronologis Otomatis:** RichEditor narasi terisi otomatis oleh narasi kronologis 4 segmen per jam AI dari seluruh baris terpilih, dengan tombol *✨ Susun Ulang Kronologis via AI*.
  - **Lampiran Foto Otomatis & Pembaruan Relasi:** Seluruh foto dokumentasi dari semua kegiatan yang dicentang otomatis disalin dan diurutkan kronologis ke berkas LPD, seluruh kegiatan terkait otomatis terhubung ke LPD (`laporan_perjalanan_dinas_id`), dan notifikasi sukses menyediakan tombol langsung *"Buka & Edit LPD 🚀"* untuk memeriksa/mengedit hasil di menu LPD.
- **Agregator Cerdas Bukti Dukung Harian ke LPD & Generator Narasi Kronologis (AI Timeline)**:
  - **Generator Narasi Kronologis 4 Segmen Waktu BPS (`LpdAiService`):**
    - Mengintegrasikan fungsi sintesis multi-kegiatan satu hari (`generateChronologicalFromActivities`) untuk merangkai seluruh catatan lapangan dan waktu foto menjadi 4 segmen baku perjalanan dinas BPS berjam tebal (`Pukul HH.MM–HH.MM WIB`): Keberangkatan pagi dari Demak, Pelaksanaan Koordinasi & Substansi Teknis bersama Pejabat/Narasumber terkait, ISHOMA siang, serta Kepulangan sore dan penyelesaian SPPD.
    - Dilengkapi fallback algoritma kronologis lokal jika API key AI tidak tersedia atau jaringan offline.
  - **Transformasi Aksi "Salin ke LPD" Menjadi Modal Agregator Cerdas (`DailyActivityResource`):**
    - Aksi *Salin ke LPD* kini membuka modal interaktif yang otomatis mengumpulkan seluruh bukti dukung dan dokumentasi foto pegawai pada tanggal yang sama dengan Surat Tugas yang sama.
    - Menyediakan tombol *✨ Susun Ulang Kronologis via AI* dan editor interaktif agar pegawai dapat menyempurnakan narasi sebelum LPD resmi diterbitkan.
    - Sekali klik, seluruh foto dari semua kegiatan hari itu otomatis disalin dan diurutkan kronologis ke `laporan_foto`, serta seluruh kegiatan harian terkait otomatis ditandai statusnya (`laporan_perjalanan_dinas_id`).
  - **Sinkronisasi Dua Arah di Form Input LPD (`LaporanPerjalananDinasResource`):**
    - Menambahkan tombol aksi *📥 Tarik Bukti Dukung Hari Ini* pada form input LPD manual untuk menarik dan menyintesis data kegiatan harian langsung dari form LPD.
- **Fix Modal Action Hubungkan Telegram & Penyederhanaan Form Bukti Dukung**:
  - **Fix Error Modal Tombol Telegram (`BadMethodCallException: StaticAction::requiresConfirmation`):** Memindahkan tombol konfirmasi putus akun ke `extraModalFooterActions` sebagai `Actions\Action` resmi Filament yang mendukung `requiresConfirmation()`, dan mengembalikan `false` pada `modalSubmitAction` saat akun sudah terhubung.
  - **Penyederhanaan Form (Hapus Tombol Template BPS):** Menghilangkan tombol *Template BPS* dari hint action draft kegiatan sesuai arahan agar input tetap fleksibel dan terwadahi rapi melalui fitur Wadah KIPAPP.
- **Perbaikan Album Foto Telegram, Pemisahan Stempel Watermark & Stop Propagation Badge Tabel**:
  - **Dukungan Album Multi-Foto Telegram (`media_group_id`) & Ekstraksi Caption Dinamis:**
    - Bot Telegram kini secara cerdas mendeteksi pengiriman album 2 foto atau lebih sekaligus. Jika caption berada di foto ke-2 atau seterusnya, sistem otomatis memperbarui rekaman kegiatan dengan narasi asli yang dipoles AI, memperbarui deteksi tanggal (termasuk backdate), dan menghubungkan Surat Tugas serta wadah KIPAPP.
    - Mengintegrasikan atomic cache lock (`Cache::lock`) untuk mencegah race condition antar foto dalam satu album yang sama.
    - Bot secara real-time memperbarui pesan konfirmasinya (`editMessageText`) sehingga menampilkan jumlah total lampiran berkas yang sebenarnya (misal "2 berkas") dan narasi kegiatan AI yang akurat.
  - **Pencegahan Double Watermark & Smart Watermark Positioning:**
    - Mengubah posisi default stempel fisik watermark menjadi `bottom-right` (kanan bawah) agar tidak bertabrakan dengan watermark bawaan kamera ponsel cerdas (seperti iQOO, Xiaomi, Vivo, Samsung yang selalu terletak di pojok kiri bawah).
    - Menghilangkan duplikasi overlay HTML stempel di galeri publik web berkas KIPAPP (`shared-work-report`) untuk foto yang sudah memiliki stempel fisik permanen (`is_stamped = true`), digantikan oleh badge verifikasi GPS asli di sudut atas.
    - Menambahkan dukungan hashtag perintah stempel pada pesan Telegram: `#nostamp` / `#tanpastempel` (tanpa stempel jika kamera HP sudah berstempel), `#kiribawah` / `#bl`, `#kananbawah` / `#br`, `#kiriatas` / `#tl`, `#kananatas` / `#tr`.
  - **Stop Event Propagation Badge Wadah KIPAPP di Tabel:**
    - Memperbaiki komponen badge tautan KIPAPP pada tabel kegiatan: menambahkan pemutus event propagasi penuh (`@click.stop.prevent`, `@mousedown.stop`, `@mouseup.stop`) sehingga saat badge diklik untuk menyalin tautan, browser hanya menyalin tautan ke clipboard tanpa memicu pembukaan halaman edit baris kegiatan.
- **Fitur Lanjutan Bukti Dukung: Telegram Backdate, Smart Watermark, QR-Code PDF, Template BPS & Rekapan Akhir Bulan**:
  - **Deteksi Tanggal Alami & Backdate di Telegram Bot (Natural Date Parsing):**
    - Bot Telegram kini cerdas mengenali tanggal dari teks/caption santai baik kata relatif (`kemarin`, `kemarin lusa`, `X hari lalu`), nama bulan Indonesia (`tanggal 28 Oktober`, `tgl 15 nov 2026`), maupun numerik (`tgl 28/10`, `28-10-2026`).
    - *Auto-detect dari EXIF:* Foto lampau yang dikirim tanpa tanggal di teks otomatis dicatat berdasarkan tanggal asli pengambilan foto di kamera HP.
  - **Smart Position Watermark Foto (Kiri Bawah, Kanan Bawah, Kiri Atas):**
    - Menambahkan opsi pilihan penempatan stempel watermark pada repeater foto form bukti dukung (`stamp_position`). Pegawai dapat memilih pojok kanan bawah atau pojok kiri atas agar stempel tidak menutupi wajah atau objek penting foto.
  - **QR-Code Verifikasi Digital Resmi pada Berkas PDF:**
    - Lembar pengesahan buku bukti dukung PDF (*Merged Evidence Book*) kini dilengkapi cetakan stempel QR-Code digital resmi. Pindai QR-Code langsung membuka halaman verifikasi berkas publik online untuk membuktikan keaslian dokumen tanpa perlu login.
  - **Katalog Template Kegiatan BPS (Rutin Tahunan vs Berkala/Sensus):**
    - Menghadirkan tombol aksi *"📋 Template BPS"* pada form input kegiatan untuk memilih preset narasi standar BPS:
      - *Rutin Tahunan:* Sakernas, Susenas, Survei Harga (SHPB/HKD), KSA Padi & Jagung, Kompilasi PDRB, Pelayanan Umum TU.
      - *Berkala / Sensus:* Sensus Ekonomi, Updating SBR, Peta Wilkerstat, SKLNP, dan Pengembangan Sistem IT Puslah.
  - **Rekapan Hari Kosong Akhir Bulan (Telegram Command `/rekap` & Visual Kalender):**
    - Command `/rekap` di bot Telegram untuk mengecek persentase capaian hari kerja sebulan berjalan dan merinci tanggal-tanggal kerja (Senin–Jumat) yang belum ada laporannya.
    - Console artisan command `daily-activity:send-monthly-recap` untuk pengingat otomatis akhir bulan via Telegram.
    - Penanda visual otomatis pada FullCalendar web: hari kerja lampau yang belum ada laporannya diberi badge peringatan kuning (`⚠️ Kosong: Belum Ada Bukti`) yang dapat diklik langsung untuk input backdate instan.
- **Perbaikan Bug & Optimalisasi UI/UX Modul Bukti Dukung Harian & Wadah KIPAPP**:
  - **Fix Sinkronisasi Relasi Pivot Wadah (Bulk Action):** Aksi masal *"🔗 Buat Berkas Publik Multi-Hari"* kini otomatis menyinkronkan tabel pivot many-to-many `daily_activity_shared_work_report` dan field `shared_work_report_id`, sehingga kegiatan yang dibundel langsung terdeteksi oleh filter `wadah_kipapp` di tabel web dan badge wadah terbarui seketika.
  - **Eliminasi N+1 Query & Beban Memori (`SharedWorkReportResource`):** Menghapus eager-loading berat `getActivities()->count()` pada kolom jumlah kegiatan di tabel wadah dan menggantikannya dengan accessor SQL `activities_count` instan, mencegah pemborosan RAM server.
  - **Pencegahan Over-Watermarking Foto:** Menambahkan proteksi pencegahan stempel ganda pada tombol *"Cap Stempel Permanen"* di form input. Jika foto sudah memiliki stempel resmi BPS, tombol otomatis berstatus dinonaktifkan (`disabled`) dengan badge hijau ramah agar ketajaman gambar fisik tidak rusak akibat teks stempel bertumpuk.
  - **Keamanan Disconnect Akun Telegram:** Tombol *"Putus Hubungan Akun"* pada modal Telegram header kini dilengkapi konfirmasi ganda (`requiresConfirmation`) dan warna peringatan tegas (`danger`) agar pengguna tidak sengaja memutuskan integrasi bot.
  - **Penataan Margin & Spacing Tombol Form (Anti-Nempel):** Memberikan margin vertikal yang proporsional pada tombol *"Pilih Titik di Peta 📍"* (`my-3`) dan tombol *"Cap Stempel"* (`mt-3 mb-1`) sehingga tidak lagi menempel rapat pada input koordinat dan toggle stempel bawaan.
  - **Penyederhanaan Aksi Baris Tabel (*ActionGroup*):** Mengelompokkan aksi sekunder (*Unduh Dokumen Word*, *Ubah*, *Hapus*) ke dalam dropdown `ActionGroup` (`⋮`) yang rapi, memangkas lebar kolom aksi dari 360px+ menjadi kompak, serta mempertahankan tombol cepat *"Salin ke LPD"* tetap menonjol.
  - **Harmonisasi Warna Semantik Antarmuka:**
    - Mengganti warna badge *"Belum Masuk Wadah"* dari merah menyala (`danger`) menjadi abu-abu netral (`gray`) dengan ikon folder terbuka yang tenang.
    - Menyesuaikan tombol *"✨ Poles dengan Gemini AI"* menjadi warna `primary` dan *"Pilih Titik di Peta 📍"* menjadi `info` (biru lokasi).
  - **Responsivitas Header Berkas Publik Mobile:** Menambahkan pembungkusan `flex-wrap` dan teks tombol ringkas pada header halaman publik `/bukti-dukung/share/{uuid}` agar rapi dan tidak meluap (*overflow*) di layar smartphone.


### 2026-11-03
- **Fitur Ekosistem KIPAPP Lengkap: Voice Note Telegram, Filter Wadah, Salin Tautan Cepat, AI Ringkasan SKP & Ekspor PDF**:
  - **Pelaporan Pesan Suara Telegram (Gemini Multimodal Audio):** Pegawai kini dapat mengirimkan Voice Note / pesan audio langsung via Telegram bot; sistem mentranskripsikan suara secara presisi dan memolesnya langsung menjadi narasi laporan kedinasan formal aktif menggunakan Google Gemini Audio API.
  - **Filter Wadah KIPAPP pada Tabel Web:** Menambahkan `SelectFilter` pada tabel *Bukti Dukung Harian* untuk menyaring kegiatan berdasarkan wadah butir tertentu atau melihat kegiatan yang `Belum Masuk Wadah`.
  - **Satu-Klik Salin Tautan dari Badge Tabel:** Mengeklik badge wadah hijau pada kolom narasi kegiatan langsung menyalin link publik resmi bukti dukung ke clipboard secara instan (`Tautan Disalin!`).
  - **Generator Ringkasan Realisasi SKP (Gemini AI):** Tombol baru *"✨ Ringkasan SKP (AI)"* pada menu wadah KIPAPP yang membaca seluruh log kegiatan harian dan merangkumnya menjadi 1-2 paragraf narasi capaian kinerja padat untuk kotak Realisasi E-Kinerja BPS.
  - **Ekspor Buku Bukti Dukung PDF Resmi (*Merged Evidence Book*):** Opsi unduh dokumen PDF gabungan yang memuat kop instansi BPS Demak, matriks tabel kegiatan kronologis, lampiran galeri foto berstempel watermark fisik, dan lembar pengesahan pegawai.
  - **Pembaruan Halaman Publik:** Menambahkan tombol unduh PDF resmi pada halaman publik `/bukti-dukung/share/{uuid}` yang terintegrasi dengan lightbox foto mobile.
- **Penghapusan Halaman Heatmap Beban Petugas**:
  - Menghapus halaman `WorkloadHeatmap` (`app/Filament/Pages/WorkloadHeatmap.php`) dan view terkait (`resources/views/filament/pages/workload-heatmap.blade.php`) dari navigasi Filament karena fitur tidak dibutuhkan.
- **Fix SQL 1364 Default Value Kolom `activity_ids` Wadah KIPAPP**:
  - **Nilai Default Otomatis:** Menambahkan default array kosong `[]` pada event `booted()` model `SharedWorkReport` dan controller saat pembuatan wadah baru.
  - **Kolom Nullable:** Migrasi skema database untuk menetapkan kolom `activity_ids` menjadi nullable agar pembuatan wadah baru tidak mengalami kegagalan pada mode SQL strict MySQL.
- **Fix Penyimpanan Wadah KIPAPP pada Modal (AJAX Fetch & Resolusi Nested Form)**:
  - **Penyelesaian Bentrok Form Livewire:** Menghapus tag `<form>` bersarang di dalam modal Filament yang sebelumnya memicu submit form luar Livewire dan menutup modal tanpa menyimpan.
  - **Submit Asynchronous via Fetch API:** Menggunakan Alpine.js AJAX fetch untuk aksi simpan, ubah, dan hapus wadah dengan indikator loading (`Menyimpan...`) dan error handling yang jelas.
  - **Dukungan Respon JSON:** Memperbarui `SharedWorkReportController` agar mengembalikan respon JSON valid saat request dikirim dari modal.
- **Perbaikan Badge Status Wadah Menggunakan Komponen Native `<x-filament::badge>`**:
  - **Native Filament Badges:** Menggantikan SVG custom mentah dengan komponen resmi `<x-filament::badge>` (`color="success"` hijau untuk wadah terhubung, `color="danger"` merah untuk belum ada wadah). Menghindari distorsi SVG tanpa style di panel Filament.
  - **Uraian Narasi Ringkas (Maksimal 2 Baris):** Mengembalikan limitasi panjang teks narasi pada tabel (`limit(70)`) sehingga tinggi baris tabel tetap proporsional dan tidak memanjang ke bawah.
- **Multi-Wadah KIPAPP (Many-to-Many), Optimasi Kecepatan Modal & Tombol Native Tailwind**:
  - **Relasi Multi-Wadah (1 Kegiatan Bisa Masuk > 1 Wadah):** Menghadirkan tabel pivot `daily_activity_shared_work_report` sehingga satu kegiatan harian dapat dikaitkan ke beberapa wadah KIPAPP sekaligus. Form kegiatan mendukung multi-select dengan tag pencarian, dan bot Telegram dapat memproses multi-hashtag sekaligus (contoh: `#wilkerstat #inovasi`).
  - **Label Wadah pada Kolom Uraian Narasi Kegiatan:** Menampilkan badge/pill judul wadah (`📁 #wilkerstat • Judul Wadah`) langsung di bawah uraian kegiatan, atau indikator peringatan (`⚪ Belum Ada Wadah KIPAPP`) jika belum dimasukkan ke wadah manapun, memudahkan identifikasi status kegiatan.
  - **Optimasi Kecepatan Modal Wadah KIPAPP (Instant Load):** Mengganti kalkulasi hitung kegiatan yang sebelumnya memuat relasi attachment berat menjadi query SQL ringan `activities_count`, memangkas waktu buka modal dari beberapa detik menjadi instan (milidetik).
  - **Desain Tombol Proporsional & Native Tailwind:** Menghapus styling CSS manual yang kaku dan menggantinya dengan komponen native `<x-filament::button>` berbasis Tailwind standar panel Filament, menghasilkan proporsi tombol yang rapi, simetris, dan konsisten di seluruh tema.
- **Penyempurnaan Tombol Modal Wadah, TrueType Watermark & Pembersihan Auto-ST**:
  - **Tombol Tambah & Simpan Kontras Tinggi:** Memperbaiki styling tombol `+ Buat Wadah Baru` dan `Simpan Perubahan` pada modal berkas publik agar selalu tampil solid (#0284c7) dan teks putih tegas tanpa terpengaruh override tema.
  - **Hashtag sebagai Subteks Judul:** Menampilkan hashtag `#tag` sebagai deskripsi langsung di bawah judul butir kegiatan pada tabel wadah KIPAPP.
  - **Cegah Random Surat Tugas:** Membatasi deteksi surat tugas di bot Telegram agar hanya mengaitkan jika pesan secara spesifik menyebutkan indikasi 'ST' atau 'surat tugas', sehingga kegiatan harian rutin tetap berstatus kegiatan rutin tanpa surat tugas liar.
  - **Watermark TrueType Anti-Aliasing (Open Camera Style):** Memperbarui `PhotoWatermarkService` menggunakan font TrueType (Montserrat/DejaVu) dengan kalkulasi bounding box presisi di pojok kiri bawah, serta menghapus duplikasi preview gambar ganda di form Filament.
- **Perbaikan Kolom Surat Tugas, Redesain Modal Wadah KIPAPP & Penyederhanaan Header**:
  - **Fix SQL Unknown Column:** Memperbaiki relasi `suratTugas.nomor_surat` (menggantikan `nomor_surat_tugas`) di form dan tabel, serta menambahkan accessor `nomor_surat_tugas` pada model `SuratTugas` agar selalu kompatibel.
  - **Penyederhanaan Header:** Menghapus tombol *Unduh Rekap Word* dan menyatukan tombol tes Telegram ke dalam modal status, sehingga header kini tampil bersih dan proporsional dengan 3 tombol utama (`Telegram`, `Wadah KIPAPP`, `+ Tambah Kegiatan`).
  - **Modal Wadah KIPAPP Interaktif (Menu Titik Tiga `⋮`):**
    - Menyembunyikan menu resource `Wadah Berkas KIPAPP` dari sidebar agar menu aplikasi lebih ramping.
    - Pengelolaan penuh (Tambah Wadah Baru, Ubah/Edit, Hapus, Salin Link KIPAPP, Buka Publik, Unduh Word) kini dilakukan **langsung dari dalam modal pop-up** menggunakan menu dropdown titik tiga (`⋮`) yang bersih.
    - Memperbaiki kontras warna teks dan tombol pada modal agar terbaca jelas di mode terang maupun gelap.
- **Personalisasi Tampilan Kegiatan Mandiri & Modal SlideOver Wadah KIPAPP**:
  - **Fokus Kegiatan Pribadi:** Menyesuaikan query Bukti Dukung Harian dan Wadah KIPAPP agar hanya menampilkan data milik pengguna yang sedang login (Abdul Muhshi), menyembunyikan kolom pegawai, serta mengotomatiskan `user_id` tanpa perlu memilih nama lagi.
  - **Manajemen Wadah Cepat (SlideOver Modal):** Aksi Tambah dan Ubah (Edit) pada menu *Wadah Berkas KIPAPP* kini menggunakan panel SlideOver di samping kanan layar, sehingga pengguna dapat menambah atau mengedit butir kegiatan secara instan tanpa perlu berpindah-pindah halaman.
  - **Akses Cepat Pengelolaan Wadah:** Menambahkan tautan langsung ke menu Wadah KIPAPP dari modal Bukti Dukung Harian.
- **Wadah Berkas KIPAPP / E-Kinerja & Dukungan Lampiran PDF**:
  - **Sistem Wadah Berkas Butir KIPAPP (`SharedWorkReportResource`):** Menghadirkan menu baru `Manajemen Dokumen > Wadah Berkas KIPAPP` untuk mengelompokkan bukti dukung berdasarkan butir kegiatan SKP (contoh: *Pengolahan Peta Wilkerstat*, *Pengembangan Inovasi Sistem Puslah*). Setiap wadah memiliki **1 Tautan Publik Permanen** yang tidak perlu diganti setiap ada laporan baru.
  - **Auto-Hashtag Telegram (#wilkerstat, #inovasi):** Bot Telegram secara cerdas mendeteksi hashtag pada pesan atau caption foto (misal: `#wilkerstat`) dan otomatis memasukkan kegiatan ke dalam wadah KIPAPP terkait.
  - **Dukungan Dokumen PDF:** Repeater berkas bukti dukung kini menerima format gambar (`JPG, PNG, WebP`) **sekaligus dokumen PDF** (`application/pdf`) hingga 10MB. Dilengkapi pratinjau kartu dokumen PDF resmi di form dan tampilan terpisah yang rapi pada halaman publik `/bukti-dukung/share/{uuid}`.
  - **Tautan Langsung & Bulk Action di Web:** Menambahkan dropdown pemilihan wadah KIPAPP pada form input kegiatan harian serta aksi massal *"📁 Tautkan ke Wadah KIPAPP"* pada tabel.
  - **Pembersihan Form:** Menghilangkan kolom input status yang tidak terpakai dari form Tambah & Edit kegiatan.
- **Stempel Watermark Visual Langsung di Atas Foto & Pembakaran Fisik PHP GD**:
  - **Live Preview Watermark Overlay:** Menghapus tombol dan placeholder stempel foto lama yang terpisah. Kini preview stempel watermark tampil melayang (*live overlay*) tepat di pojok kiri bawah preview gambar foto (menampilkan Lat/Long, Waktu WIB, Keterangan Kegiatan, dan Satuan Kerja BPS Kabupaten Demak) layaknya hasil foto OpenCamera.
  - **Service Pembakar Stempel Permanen (`PhotoWatermarkService`):** Menggunakan ekstensi native PHP GD untuk menggambar kotak stempel semi-transparan dan teks stempel koordinat/waktu secara permanen (*burn-in*) langsung ke dalam file fisik gambar. Dilengkapi koreksi orientasi EXIF (`imagerotate`) agar foto jepretan kamera HP portrait tidak miring.
  - **Auto-Burn Watermark Telegram:** Foto yang dikirimkan petugas via bot Telegram kini otomatis dibakar stempel fisik permanennya saat disimpan ke server.
  - **Aksi Satu-Klik Stempel di Web:** Menyediakan tombol aksi *"⚡ Cap Stempel Permanen ke File Gambar"* pada form upload Filament jika petugas ingin membakar stempel ke file secara manual.
- **Modul Berkas Publik Multi-Hari untuk Bukti Dukung Aplikasi Pusat (E-Kinerja)**:
  - **Solusi Pekerjaan Berhari-hari:** Memfasilitasi pekerjaan sejenis yang dikerjakan selama beberapa hari (baik rentang tanggal berturut-turut maupun melompat-lompat) agar dapat dikumpulkan menjadi satu berkas terpadu dengan satu tautan publik resmi yang siap dilampirkan ke aplikasi E-Kinerja BPS.
  - **Bulk Action "🔗 Buat Berkas Publik Multi-Hari":** Pengguna cukup mencentang beberapa kegiatan di tabel Bukti Dukung, mengisi judul berkas, lalu sistem otomatis menerbitkan berkas resmi dengan UUID v4 unik.
  - **Halaman Berkas Publik Bebas Login (`/bukti-dukung/share/{uuid}`):** Halaman verifikasi publik ber-Kop BPS Kabupaten Demak, profil pegawai, timeline kronologis kegiatan harian, galeri foto dokumentasi berstempel dengan fitur modal lightbox zoom, tombol salin tautan satu-klik ke clipboard, serta tombol unduh berkas Word (.docx).
  - **Modal "Berkas Publik Saya 🔗":** Akses cepat di header halaman bukti dukung untuk melihat seluruh tautan berkas publik yang pernah diterbitkan, memantau jumlah penayangan (*view count*), dan menyalin kembali link E-Kinerja kapan saja.
- **Auto-Default Koordinat Kantor BPS Demak untuk Foto Telegram**:
  - Foto yang dikirim melalui kamera Telegram dan tidak memiliki metadata GPS secara otomatis diset ke koordinat kantor BPS Kabupaten Demak (`SystemSettings` / fallback `-6.894561, 110.637492`), sehingga lampiran bukti dukung selalu memiliki data koordinat yang valid.
- **Auto-Polish AI Instan, Visual Stempel Watermark, & Penyederhanaan Tampilan**:
  - **Poles AI Otomatis (Zero-Click):** Catatan teks dan caption foto yang dikirim lewat Telegram kini langsung otomatis dipoles oleh Gemini AI menjadi narasi laporan resmi tanpa perlu klik tombol lagi. Pembuatan kegiatan via web juga otomatis memoles narasi jika belum dipoles manual.
  - **Visual Stempel Watermark pada Form Foto:** Menambahkan preview visual stempel (watermark box) pada repeater lampiran foto di form Bukti Dukung. Menampilkan simulasi stempel siap cetak (Judul kegiatan, Koordinat, Jam/Tanggal, Satuan Kerja BPS Demak) serta indikator apakah foto sudah memiliki stempel bawaan.
  - **Ekstraksi EXIF Fleksibel & Fallback Jam:** Memperbaiki handler `FileUpload` di web agar mengekstrak EXIF dari `TemporaryUploadedFile` secara langsung saat dipilih. Fallback otomatis jam pesan Telegram untuk foto tanpa metadata EXIF.
  - **Penyederhanaan Tabel Bukti Dukung:** Menghilangkan kolom status yang belum digunakan dari tabel agar tampilan lebih bersih, ringkas, dan fokus pada uraian kegiatan, surat tugas, dan foto.
- **Stabilisasi Handler Foto Telegram, Penanganan Polling Timeout & Fitur Tes Koneksi**:
  - **Fix Download Foto Telegram:** Memperbaiki fatal error `BadMethodCallException: getToken()` pada `DailyActivityTelegramHandler` saat mendownload foto dari Telegram. Menggunakan method native Nutgram `$bot->downloadFile()` dengan fallback otomatis ke token environment dan pembuatan direktori penyimpanan otomatis.
  - **Stabilisasi Polling Jaringan (cURL Error 28):** Mengoptimalkan konfigurasi Guzzle dan long polling pada `config/nutgram.php` (client timeout 30 detik, polling timeout 15 detik) untuk mencegah timeout socket cURL 28 pada jaringan server.
  - **Tombol Uji Coba Koneksi (Ping Bot):** Menambahkan aksi **"Tes Koneksi Bot 🔔"** pada header menu Bukti Dukung Harian. Pengguna dapat mengirimkan pesan ping langsung dari web ke Telegram untuk memverifikasi secara instan bahwa bot aktif dan terhubung.
  - **Proteksi Status Pairing:** Menyempurnakan antarmuka modal status Telegram agar pemutusan akun tidak terjadi secara tidak sengaja dan status keterhubungan ditampilkan secara visual (Chat ID terverifikasi).

### 2026-11-02
- **Penyempurnaan Map Picker dengan Pencarian Wilayah & Perbaikan Respons Bot Telegram**:
  - **Pencarian Wilayah di Map Picker (Mirip Stempel Foto):** Menghadirkan komponen form peta interaktif `App\Filament\Forms\Components\MapWithSearch` (`map-with-search.blade.php`) di form bukti dukung. Pengguna kini dapat mencari nama wilayah, desa, atau kecamatan secara instan melalui OpenStreetMap Nominatim, menggunakan tombol cepat **GPS Saya**, beralih antara citra Satelit Google dan peta jalan OSM, serta menggeser marker koordinat secara mulus.
  - **Perbaikan Respons Telegram Bot (Fix Nutgram Type Error):** Memperbaiki tanda tangan pemanggilan `$bot->sendMessage()` di `DailyActivityTelegramHandler` agar menggunakan named arguments PHP 8 (`chat_id: $bot->chatId(), parse_mode: 'Markdown', reply_markup: ...`). Mengeliminasi TypeError sehingga bot Telegram kini membalas chat dan kiriman foto pengguna secara instan dan interaktif.
- **Modul Laporan Bukti Dukung Harian & Integrasi Telegram Bot**:
  - Menambahkan sistem pencatatan laporan kinerja harian / bukti dukung (`DailyActivityResource`) di menu `Manajemen Dokumen > Bukti Dukung Harian`.
  - Integrasi Bot Telegram via Nutgram: mendukung penerimaan teks santai, foto tunggal, dan album foto (`media_group_id`) dengan tombol inline polesan narasi AI.
  - Penambahan fitur Pairing Akun Telegram langsung dari dashboard Filament dengan tautan token unik (`/start <token>`).
  - Integrasi Gemini AI (`DailyActivityAiService`) untuk memoles catatan kasar kegiatan menjadi narasi laporan kinerja kedinasan formal secara otomatis.
  - Penambahan aksi satu-klik **"Salin ke LPD"**: otomatis membuat draf Laporan Perjalanan Dinas beserta foto lampirannya untuk kegiatan yang memiliki tautan Surat Tugas (lengkap dengan validasi kuota durasi & anti-bentrok tanggal).
  - Penambahan aksi shortcut **"Stempel Foto"** yang terhubung ke modul Stempel Foto Puslah untuk foto yang belum berstempel.
  - Implementasi Document Compiler (`WorkReportGeneratorService`) berbasis PHPWord: menyusun berkas Word (`.docx`) bukti dukung dalam layout landscape rapi dengan foto thumbnail dan galeri lampiran.
- **Penyempurnaan Auto-Detect ST, Ekstraksi EXIF, Multi-Tier Reminder & Kalender Interaktif**:
  - **Auto-Detect Surat Tugas:** Bot Telegram otomatis mendeteksi dan menautkan Surat Tugas aktif pegawai pada tanggal hari ini.
  - **Ekstraksi EXIF GPS & Timestamp:** Service `ImageExifExtractorService` otomatis mengekstrak koordinat latitude, longitude, dan jam asli jepretan kamera ke form upload (tetap 100% fleksibel diedit manual).
  - **Pilih Titik di Peta (Map Picker):** Menambahkan aksi modal Leaflet Map Picker (`Dotswan\MapPicker\Fields\Map`) pada kolom latitude/longitude bukti dukung untuk memilih koordinat langsung dengan klik/drag marker di peta.
  - **Fix Pairing Telegram:** Memperbaiki fallback username bot (`dinamit3321_bot`) pada tautan token pairing agar tidak memicu error "username not found" saat config di-cache.
  - **Pembersihan Widget Kalender:** Menghapus tombol kosong bawaan header FullCalendar ("Buat Daily Activity") agar antarmuka kalender bersih.
  - **Multi-Tier Reminder:** Command `daily-activity:send-reminders` terjadwal setiap hari kerja pada jam 15:00, 16:00, dan 18:30 WIB dengan proteksi hari libur akhir pekan dan pegawai yang sedang cuti approved.
  - **Kalender Interaktif Bukti Dukung:** Widget `DailyActivityCalendarWidget` (FullCalendar) di menu Bukti Dukung Harian dengan pemetaan visual (Hijau: Rutin, Biru: ST, Ungu: LPD) dan fitur klik tanggal kosong untuk input backdate instan.


### 2026-10-31
- **Heatmap Distribusi Beban Petugas (Workload Heatmap)**:
  - Menambahkan halaman interaktif `WorkloadHeatmap` di Filament (`Manajemen Dokumen > Heatmap Beban Petugas`) untuk memantau kepadatan penugasan harian seluruh pegawai BPS dan mitra dalam satu bulan.
  - Dilengkapi filter dinamis (Bulan, Tahun, Peran/Role, pencarian Nama/NIP), legend indikator warna (hijau: 1 tugas optimal, oranye: 2 tugas padat, merah: 3+ tugas overload/potensi bentrok jadwal), dan tooltip informasi rincian kegiatan saat cell di-hover.
- **Tanda Tangan Elektronik (TTE) & Segel Verifikasi Surat Tugas PDF**:
  - Memperbarui layout PDF Surat Tugas (`pdf_table_layout.blade.php`) dengan segel tanda tangan elektronik resmi Badan Pusat Statistik Demak dan QR Code verifikasi dokumen ketika status surat `approved`.
  - Memberikan penanda visual watermark/border draft `[ DRAFT - MENUNGGU PERSETUJUAN ]` yang rapi jika surat tugas belum disetujui.
  - Memperbarui aksi `approve` dan `approveBulk` pada `SuratTugasResource` dengan konfirmasi pengesahan modal dialog dan pembuatan hash verifikasi instan bila belum tersedia.
- **Integrasi Redis Cache & Session (Docker Stack)**:
  - Menambahkan container `puslah-redis` (`redis:7-alpine`) dengan kebijakan eviksi memori `allkeys-lru` dan batas memori 128MB pada `docker-compose.yml`.
  - Mengompilasi dan mengaktifkan ekstensi native `phpredis` di `Dockerfile` FrankenPHP.
  - Menghubungkan container aplikasi, worker, dan scheduler ke Redis untuk mempercepat performa sesi pengguna dan caching query Filament.
- **Kompresi & Auto-Resize Media Foto Dokumentasi (LPD & Lembur)**:
  - Mengaktifkan fitur auto-resizing client/server Filament pada upload foto di `LaporanPerjalananDinasResource` dan `LaporanLemburResource` (`imageResizeTargetWidth/Height = 1280px`, `imageResizeMode = cover`).
  - Mengurangi ukuran file foto mentah dari kamera HP (~5–8 MB menjadi ~200–300 KB), menghemat lebih dari 90% penyimpanan disk serta mempercepat ekspor Word dan ZIP tanpa lonjakan RAM.
- **Tuning Performa OPcache Docker FrankenPHP**:
  - Mengonfigurasi `docker/php.ini` dengan memori OPcache 256MB, 20.000 accelerated files, dan `validate_timestamps = 0` untuk eksekusi bytecode PHP langsung dari memori tanpa pembacaan disk di setiap HTTP request.
- **Pembuatan Surat Tugas Kolektif Cepat & Bebas N+1 Query**:
  - Mengoptimalkan `CreateBulkSuratTugas` dengan pre-loading data seluruh user dan `UserProfile` sebelum loop pembuatan surat, memangkas ratusan query SQL menjadi 1 query tunggal.
- **Pembersihan Log Otomatis & Refaktor Kode PDF**:
  - Menjadwalkan `activitylog:clean` harian di `routes/console.php` untuk mencegah pembengkakan tabel `activity_log`.
  - Merefaktor endpoint verifikasi PDF di `routes/web.php` untuk memanggil `SuratTugasPdfService::renderPdf()`, mengeliminasi duplikasi kode dan menjaga keseragaman layout.
- **Optimasi Performa Query N+1 & Skalabilitas Database**:
  - Mengeliminasi N+1 query dengan eager loading relasi `user.profile`, `survey`, `sppd`, dan `laporanPerjalananDinas` pada resource utama (`SuratTugasResource`, `LaporanPerjalananDinasResource`, `UserResource`, `AttendanceResource`, dan `LatestSuratTugasWidget`).
  - Pengecekan visibilitas action SPPD dan kuota LPD pada tabel Surat Tugas dialihkan ke in-memory loaded relation tanpa query SQL berulang per baris.
  - Penambahan composite database indexes pada tabel `surat_tugas` (`nomor_urut`, `status`, `tanggal`, `[tanggal, nomor_urut]`, `[user_id, status]`, `created_by`, `[waktu_mulai, waktu_selesai]`) dan `laporan_perjalanan_dinas` (`tanggal_kunjungan`, `[surat_tugas_id, tanggal_kunjungan]`, `nomor_surat_tugas`).
- **Pembersihan Modul Pulse & Optimasi Dashboard**:
  - Menghapus modul `laravel/pulse`, halaman `PulseAnalytics`, dan widget `DailyVisits` untuk mencegah pembengkakan ukuran database dan memangkas overhead query saat render dashboard.
  - Mengaktifkan asynchronous lazy loading (`$isLazy = true`) pada chart widget Filament (`SuratTugasChartWidget`, `SurveyChartWidget`) agar dashboard langsung terbuka seketika.
  - Standardisasi pengecekan role Spatie yang aman pada Dashboard dan Attendance.
- **Optimasi Build, FrankenPHP Caddyfile & Deployment**:
  - Penambahan caching header browser untuk static assets (`/build/*`, images, fonts) di `Caddyfile`.
  - Penambahan `php artisan icons:cache` dan `php artisan filament:optimize` pada `deploy.sh`.
- **Profil & Password Terpusat SIPETRA & Sinkronisasi 1-Klik**:
  - Menambahkan menu "Profil & Password (SIPETRA)" pada dropdown user Filament yang membuka modal pengaturan akun terpusat di `https://bpsdemak.com/account`.
  - Menambahkan opsi "Sinkronkan Profil dari SIPETRA" untuk menyegarkan data nama, NIP, email, dan jabatan secara instan dari SIPETRA SSO.
- **Federated Single Logout (SLO) & Anti Double-Click SSO Button**:
  - Implementasi `SsoLogoutResponse` pada Filament agar logout pengguna otomatis memutus sesi terpusat di SIPETRA (`/oauth/logout`) dan mencegah login otomatis tanpa kredensial.
  - Menambahkan animasi loading spinner dan disable state pada tombol "Masuk dengan SIPETRA SSO" untuk mencegah submit ganda.

### 2026-10-26
- **Format Narasi LPD Rapi Per Jam Tanpa Bullet & Numbering (`LpdAiService`)**:
  - Menyajikan narasi terstruktur per tahapan jam tanpa penomoran (angka 1, 2, 3) dan tanpa simbol bullet (`•`, `-`, atau `<ul><li>`).
  - Setiap tahapan waktu ditampilkan dalam baris/paragraf tersendiri dengan jam ditebalkan (`<p><strong>Pukul HH.MM–HH.MM WIB:</strong> Deskripsi kegiatan...</p>`).
  - Menghasilkan alur kegiatan logis yang runtut dari keberangkatan dari kantor, koordinasi aparat desa, pelaksanaan tugas lapangan, istirahat ISHOMA, kelanjutan tugas, perjalanan pulang, hingga tiba kembali di Kantor BPS Kabupaten Demak.
- **Penyempurnaan AI Auto-Generate Jam Kronologis & Jam Pulang LPD**:
  - Mewajibkan AI meng-generate estimasi jam logis pada setiap tahapan kegiatan lapangan (keberangkatan, koordinasi, briefing, wawancara pagi, jam istirahat/ISHOMA 12.00–13.00 WIB, kegiatan siang, selesai & perjalanan pulang 15.30 WIB, hingga tiba kembali di kantor BPS 16.30 WIB).
  - Melarang butir kegiatan tanpa awalan jam pada format kronologis.
  - Memperluas fallback model Gemini ke `gemini-3.1-flash-lite`, `gemini-3.5-flash`, dan `gemini-3.8-flash`.
- **Perbaikan Model Default Gemini & Pencegahan Kehilangan Teks Input AI**:
  - **Pembaruan Model Gemini Aktif**: Mengganti model default ke `gemini-3.5-flash` dan menambahkan opsi `gemini-3.1-flash-lite` serta `gemini-3.8-flash` (model lama `gemini-1.5-flash` sudah tidak didukung Google API).
  - **Mekanisme Auto-Fallback Cerdas**: Jika model yang dipilih mengalami error 404 (not found) atau 503 (high demand spike), backend otomatis mencoba model alternatif (`gemini-3.5-flash` / `gemini-3.1-flash-lite`) tanpa gagal.
  - **Perlindungan Input Pengguna**: Menambahkan `$action->halt()` pada penanganan exception modal sehingga jika terjadi kendala jaringan/API, modal tidak akan tertutup dan catatan yang telah diketik tidak hilang.
  - **Metode Pengisian Fleksibel**: Menambahkan opsi apakah ingin mengganti (*replace*) atau menambahkan (*append*) narasi AI ke teks yang sudah ada pada Uraian Kegiatan.
- **Asisten AI Penulisan Narasi Laporan Perjalanan Dinas (LPD) & Integrasi Gemini**:
  - **Asisten Penulisan Narasi Otomatis (`LpdAiService`)**: Menyediakan fitur penyusunan narasi kegiatan LPD formal dari catatan singkat/draft kasar pegawai lapangan menggunakan Google Gemini AI.
  - **Few-Shot In-Context Learning**: Sistem secara otomatis membaca 3 contoh LPD nyata dari database (diprioritaskan yang sejenis dengan survei yang sedang dikerjakan) sebagai acuan gaya bahasa resmi dan istilah statistik BPS (PPL, PML, Koseka, INNAS, responden, sampel, dsb.).
  - **Interaksi Form Cepat & Fleksibel**:
    - Tombol action *"✨ Bantu Tulis AI"* di samping label Uraian Kegiatan pada `LaporanPerjalananDinasResource`.
    - Modal input untuk catatan singkat lapangan dengan pilihan gaya narasi (*Paragraf Naratif Mengalir* atau *Kronologis Poin per Jam*).
    - Auto-detection pejabat & desa: AI otomatis mengekstrak nama pejabat dan desa/lokasi yang dikunjungi dari catatan jika kolom tersebut belum diisi pada form.
  - **Manajemen Konfigurasi API Key**:
    - Pengaturan terintegrasi pada halaman *Pengaturan Sistem* (`SystemSettingsPage`) untuk memasukkan Gemini API Key dan memilih model AI (`gemini-1.5-flash`, `gemini-2.0-flash`, `gemini-1.5-pro`).
    - Fallback otomatis ke konfigurasi `.env` (`GEMINI_API_KEY` dan `GEMINI_MODEL`) jika belum diisi di Pengaturan Sistem.
  - **Automated Tests**: Menambahkan test suite `LpdAiServiceTest` untuk validasi penanganan error tanpa API key, respons parsing narasi, dan pengambilan contoh LPD dari database.

### 2026-10-12
- **Pembatasan dan Validasi Kuota Laporan Perjalanan Dinas (LPD) Berdasarkan Rentang Surat Tugas**:
  - **Penentuan Rentang Mandiri Surat Tugas**: Menghapus ekspansi rentang tanggal LPD ke rentang survei bulanan. Rentang tanggal LPD kini presisi mengikuti rentang tanggal penugasan pada Surat Tugas (`waktu_mulai` & `waktu_selesai` / `tanggal`).
  - **Aturan Kuota Laporan (1 Hari vs Rentang Panjang)**:
    - Surat Tugas 1 hari hanya diperbolehkan membuat maksimal 1 laporan LPD.
    - Surat Tugas multi-hari (rentang panjang) diperbolehkan membuat beberapa laporan hingga maksimal sebanyak jumlah hari pada rentang surat tugas (1 laporan per tanggal kunjungan).
  - **Validasi & Proteksi Form LPD**:
    - Menambahkan validasi ketat pada pilihan `surat_tugas_id`: mencegah pembuatan LPD baru jika Surat Tugas sudah memenuhi kuota atau semua tanggal pada rentangnya sudah terisi.
    - Menampilkan indikator kuota dan status pada dropdown Surat Tugas (misal `[1/1 LPD] ⚠️ (Sudah Selesai/Penuh)`).
    - Memunculkan notifikasi peringatan saat form create dibuka dengan Surat Tugas yang kuotanya sudah habis.
  - **Tampilan Tabel Surat Tugas**:
    - Tombol action "Buat LPD" otomatis disembunyikan jika kuota LPD untuk Surat Tugas tersebut sudah terpenuhi.
    - Tombol "Lihat LPD" menampilkan progres kuota LPD untuk tugas multi-hari (contoh: `Lihat LPD (2/3)`).

### 2026-10-06
- **Pembaruan Modul Cuti Menjadi IZIN & Redesain Form Premium (`LeaveResource`)**:
  - Mengubah penamaan menu dan modul dari "Cuti" menjadi "IZIN" secara menyeluruh (label navigasi, model label, breadcrumbs, tombol cepat Dashboard "Persetujuan Izin", widget status presensi, chart pie presensi, dan notifikasi).
  - Menyesuaikan bahasa dan istilah perizinan menjadi Bahasa Indonesia baku dan informatif (Status "Menunggu Verifikasi", "Disetujui", "Ditolak").
  - Merancang ulang formulir permohonan izin sesuai panduan `filament-premium-forms`: container section full-width berikon, nested fieldset terstruktur ("Informasi Pegawai & Waktu Izin", "Status Verifikasi & Catatan"), pemilih tanggal `DatePicker` dengan prefix icon, textarea keperluan izin, serta segmented `ToggleButtons` status verifikasi interaktif.
  - Menyesuaikan pesan alert pada antarmuka presensi saat pegawai sedang berstatus izin.
- **Perbaikan Angka Rekap Presensi & Filter Survei Berbasis Aktivitas Presensi (`AttendanceRecap` & `Survey`)**:
  - Memperbaiki kalkulasi angka rekap presensi pada halaman `AttendanceRecap` yang sebelumnya bernilai 0 akibat keterikatan closure survey statis dan pemilihan default survei rapat yang tidak memiliki catatan presensi.
  - Memperbarui form filter `AttendanceRecap` menggunakan arsitektur reaktif Filament v3 (`->live()` dan `afterStateUpdated`) dengan state binding `data.surveyId`, sehingga tabel dan agregat rekap otomatis diperbarui secara realtime saat survei dipilih.
  - Menambahkan scope `withAttendanceActivity()` pada model `Survey` untuk memfilter survei agar hanya menampilkan survei yang anggotanya benar-benar melakukan aktivitas presensi pada rentang pelaksanaan survei, sehingga pengguna tidak perlu menggulir ratusan kegiatan administrasi lainnya.
  - Menerapkan filter survei dengan aktivitas presensi secara konsisten pada form Aturan Presensi (`AttendanceRuleResource`), halaman Rekap Presensi (`AttendanceRecap`), dan modal pemantauan presensi kegiatan (`AttendanceUnattendedRecap`).
- **Bulk Aturan Presensi (WFA/BANNED) Berbasis Survei Aktif (`AttendanceRuleResource`)**:
  - Menambahkan pemilihan survei terlebih dahulu pada form pembuatan Aturan Presensi untuk memfilter ribuan pegawai menjadi peserta survei terkait secara otomatis.
  - Membatasi daftar survei yang dapat dipilih hanya survei yang berstatus **aktif** (`is_active = true`) dan anggotanya memiliki aktivitas presensi untuk menjaga performa dan relevansi kegiatan.
  - Auto-fill otomatis tanggal mulai, tanggal selesai, dan alasan penugasan berdasarkan rentang waktu survei terpilih.
  - Menambahkan aksi bulk selection cepat: "Pilih Semua Peserta", "Hanya Mitra", "Hanya Organik (BPS)", dan "Kosongkan Pilihan".
  - Memungkinkan admin memilih pegawai satu per satu secara multiple dari daftar peserta survei terpilih.
  - Menerapkan layout form premium Filament (`filament-premium-forms`): single full-span container section, nested fieldsets, column grouping, rich iconography (prefix icons), dan segmented `ToggleButtons` untuk tipe aturan WFA / BANNED.
  - Menyimpan aturan presensi secara massal (bulk create) dalam transaksi database dengan notifikasi informatif jumlah aturan yang dibuat.
  - Menambahkan kolom radius override dan alasan pada tabel aturan presensi serta penyempurnaan query policy.

### 2026-10-02
- **Filter Kegiatan Aktif & Rekap Presensi Kegiatan Datang & Pulang (Manajemen Presensi)**:
  - Menyederhanakan pemantauan presensi agar terfokus pada kegiatan/survei yang sedang berjalan dan membutuhkan presensi petugas (misal: "Pengolahan Pemutakhiran Kerangka Geospasial dan Muatan Wilkerstat Hasil Pendataan SE2026").
  - Menambahkan filter dropdown "Kegiatan Aktif" pada tabel `AttendanceResource` yang memuat kegiatan aktif yang memiliki peserta.
  - Menambahkan Action Header "Rekap Presensi Kegiatan" di `ListAttendances` dengan badge status kehadiran dinamis: menampilkan "X Belum Datang" (pagi), "Y Belum Pulang" (sore), atau "Lengkap (17)" jika seluruhnya sudah selesai presensi datang dan pulang.
  - Modal pemantauan kini melacak **Presensi Datang** dan **Presensi Pulang**:
    - 4 Tab status: "Semua", "Belum Datang", "Belum Pulang", dan "Lengkap".
    - Kolom Jam Datang dan Jam Pulang pada tabel petugas.
    - Tombol "Ingatkan Datang" dan "Ingatkan Pulang" via WhatsApp dengan pesan otomatis yang sesuai waktu/kebutuhan.
    - Tombol "Salin Format WA Group" yang otomatis menyusun daftar pengingat datang (pagi) atau pengingat pulang (sore) untuk di-broadcast ke grup WhatsApp.
  - Menghapus widget umum dashboard yang tidak relevan agar tampilan halaman presensi tetap bersih dan langsung pada sasaran.
- **Filter Status & Informasi Tanggal Pelaksanaan Surat Tugas**:
  - Menambahkan filter `SelectFilter` status (`pending`, `approved`, `rejected`) pada tabel `SuratTugasResource`.
  - Menambahkan navigasi Tab cepat ("Semua", "Pending", "Approved") dengan badge counter jumlah surat tugas pending dan approved di `ListSuratTugas`.
  - Menambahkan deskripsi periode tanggal pelaksanaan tugas (berangkat s/d kembali/pulang) pada kolom `tanggal` di tabel `SuratTugasResource` (contoh: "Tugas: 01 - 10 Oktober 2026"), sehingga pengguna dapat langsung melihat tanggal tugas tanpa harus membuka detail surat.
- **Optimasi Alokasi Resource Docker & Web Server (FrankenPHP & Caddy)**:
  - Meningkatkan `mem_limit` pada service `puslah-franken` dari 512MB menjadi 1024MB (1GB) dengan `mem_reservation: 384m` untuk mencegah OOM-Killed mendadak dari Linux Kernel saat traffic/render Filament tinggi.
  - Menambahkan environment `MAX_REQUESTS=500` pada FrankenPHP agar worker thread PHP di-recycle secara berkala untuk mencegah akumulasi memory leak.
  - Menyesuaikan `Caddyfile` menjadi `:80` agar fleksibel melayani reverse proxy/Cloudflare tanpa kendala mismatch host atau automated HTTPS loop.
  - Menambahkan `healthcheck: disable: true` pada service `puslah-worker` dan `puslah-scheduler` untuk mengeliminasi false positive status 'Unhealthy' di Portainer/Beszel.
  - Menaikkan alokasi memori worker ke 512MB dan scheduler ke 256MB untuk keleluasaan eksekusi antrean background.

### 2026-10-01
- **Fitur Download dan Buka Foto / Dokumen Terunggah**:
  - Menambahkan kapabilitas download (`->downloadable()`) dan buka di tab baru (`->openable()`) pada seluruh komponen upload file, gambar, dan dokumen:
    - **Laporan Dinas (LPD)**: Foto dokumentasi perjalanan dinas pada repeater form (dilengkapi tombol hijau 'Download Foto Ini' langsung di bawah preview gambar, tombol unduh di header kartu repeater, dan hint action di label Foto).
    - **Laporan Lembur**: Seluruh field foto dokumentasi (`foto_1` s/d `foto_4`) pada form lembur (dilengkapi tombol 'Download Foto' di label foto).
    - **Pengaturan Sistem**: File template SPPD, Surat Tugas, Laporan Dinas, Laporan Lembur, Logo BPS, dan Scan Tanda Tangan.
    - **Template Sertifikat**: File Background dan Scan Gambar TTD/Cap pejabat.
    - **Profil Pengguna**: Foto avatar profil di formulir admin maupun halaman Profil Saya (`ProfileMe`).
  - Menambahkan aksi interaktif modal galeri foto pada tabel Laporan Dinas (`LaporanPerjalananDinasResource`) dan Laporan Lembur (`LaporanLemburResource`):
    - Pengguna dapat melihat preview foto terlampir langsung dari tabel tanpa harus membuka halaman edit.
    - Dilengkapi tombol unduh per foto ("Download") dan opsi "Download Semua Foto (ZIP)" untuk mengunduh seluruh dokumentasi foto sekaligus dalam satu arsip ZIP.
    - Kolom badge jumlah foto di tabel kini dapat diklik langsung untuk membuka modal galeri foto tersebut.
  - Menambahkan `FileDownloadController` dan rute unduh aman berbasis storage (`/storage/download-file`, `/laporan-perjalanan-dinas/{record}/download-photos`, `/laporan-lembur/{record}/download-photos`) dengan proteksi autentikasi dan pencegahan directory traversal.

### 2026-09-30
- **Optimasi Script Deployment (`deploy.sh`) Hanya Build Saat Diperlukan**:
  - Memperbaiki logika deteksi build di `deploy.sh` yang sebelumnya memicu `NEED_BUILD=true` pada setiap deploy akibat pengecekan container yang keliru.
  - Memastikan proses `docker compose build` hanya berjalan jika terdapat perubahan file konfigurasi Docker (`Dockerfile`, `docker-compose.yml`, `Caddyfile`, direktori `docker/`), dipicu secara eksplisit (`--build`), atau image Docker belum pernah dibuild sebelumnya.
  - Jika hanya kode aplikasi (PHP, Blade, config) yang berubah, deploy berjalan secara instan (menggunakan image & container aktif dengan volume mount tanpa rebuild).
- **Pembaruan Halaman Presensi Online & Navigasi Dashboard**:
  - Redesain antarmuka presensi online (`/presensi`) dengan tampilan modern, responsif, dan rapi sesuai identitas visual DINAMIT BPS Demak (Inter font, glassmorphism navbar, live clock, kartu status kehadiran, dan peta interaktif Leaflet dengan indikator radius).
  - Mengubah alur redirect setelah presensi berhasil: pengguna tetap berada di halaman presensi (`/presensi`) dengan notifikasi sukses, menghindari error 403 bagi akun mitra yang sebelumnya dialihkan ke `/admin/attendances`.
  - Menambahkan tombol akses cepat ke Halaman Dashboard (`/admin`) di navbar atas, notifikasi sukses, dan bagian kontrol presensi.
  - Memperbaiki error Livewire `MultipleRootElementsDetectedException` dengan menghapus tag HTML di dalam blok `<script>` Leaflet popup yang memicu parser `DOMDocument` Livewire mendeteksi multi-root element.

### 2026-09-28
- **Pembersihan File Temporary & Optimasi Resource Konfigurasi**:
  - Membersihkan file-file temporer ekstraksi DOCX/ZIP (`temp.zip`, `temp_docx/`, `temp_out.zip`, `temp_out_docx/`, `test_out.docx`) serta menambahkan pola pengecualian ke `.gitignore` agar tidak mengotori repositori git.
  - Memperbarui deskripsi variabel template laporan lembur pada `SystemSettingsPage` untuk menyertakan `${jabatan_kepala}`, `${nama_kepala}`, dan `${nip_kepala}`.
  - Mengoptimasi limitasi resource memori di `docker-compose.yml` (`mem_limit`, PHP memory limit) dan worker max-jobs (`--max-jobs=500`).
  - Menyesuaikan konfigurasi FrankenPHP pada `Caddyfile` (`num_threads 2`).

### 2026-09-18
- **Dukungan Multi-LPD per Surat Tugas & Validasi Rentang Tanggal**:
  - Mengubah relasi `SuratTugas` ke `LaporanPerjalananDinas` menjadi `HasMany` sehingga 1 Surat Tugas dapat memiliki lebih dari 1 LPD pada tanggal penugasan yang berbeda.
  - Membatasi input tanggal kunjungan (`tanggal_kunjungan`) dengan `minDate`, `maxDate`, dan validasi backend agar wajib berada dalam rentang tanggal surat tugas atau survei yang bersangkutan.
  - Menghapus pembatasan `whereDoesntHave('laporanPerjalananDinas')` pada dropdown pilihan Surat Tugas dan Survei, serta menyematkan indikator jumlah LPD yang sudah dibuat (`[N LPD]`) dan status `⚠️ (Semua tgl terisi LPD)`.
  - Menyesuaikan tombol aksi pada tabel Surat Tugas: tombol **Buat LPD** tetap muncul selama masih ada tanggal lowong dalam rentang tugas, serta tombol **Lihat LPD (N)** yang langsung mengarahkan ke dokumen atau daftar LPD terkait.
  - Menambahkan metode penentuan tanggal lowong pertama secara pintar (`determineAvailableDate` dan `getDateRangeForSuratTugas`) serta validasi duplikasi tanggal antar-LPD untuk pegawai yang sama.
- **Refactoring Arsitektur Resource & Controller ke Dedicated Service Layer**:
  - Mengekstrak logika bisnis, pemrosesan dokumen Word/PDF, dan penomoran dari Filament Resources ke kelas layanan mandiri (`app/Services/`):
    - `SppdService`: Menangani pembuatan SPPD (single & bulk), formatting nomor SPPD, nominal terbilang bahasa Indonesia, dan pembuatan file Word SPPD dari template.
    - `SuratTugasPdfService`: Menangani kompilasi dokumen PDF Surat Tugas via DomPDF, asset logo base64 ter-cache, SVG QR code, formatting rentang tanggal tugas bahasa Indonesia, serta proteksi enkripsi PDF.
    - `LpdExportService`: Menangani export Word Laporan Perjalanan Dinas (LPD), konversi HTML RichEditor ke OpenXML, kalkulasi dimensi gambar/foto dokumentasi proporsional, dan unduh massal (bulk ZIP).
    - `LemburExportService`: Menangani export Word Laporan Lembur, deteksi fallback template, formatting penandatangan, dan unduh massal (bulk ZIP).
    - `SuratTugasNumberingService`: Sentralisasi penomoran surat tugas, format nomor surat, serta utilitas rentang tanggal.
    - `CertificateIssuanceService`: Sentralisasi pembuatan sertifikat survei, penomoran urut tahunan, rendering PDF, dan hash verifikasi QR.
  - Mengekstrak duplikasi form modal Surat Tugas dari nomor terblokir ke reusable factory class `SuratTugasFormFactory` yang dipakai bersama oleh `ManageBlockedNumbers` dan `SkippedNumbersInfoWidget`.
  - Mengurangi ratusan baris kode pada Resource dan Page Filament tanpa merubah UI/UX maupun perilaku fungsional aplikasi.
  - Menambahkan unit test komprehensif `Tests\Unit\ServiceLayerRefactoringTest` untuk memastikan seluruh service layer terverifikasi 100%.
  - Menambahkan dokumentasi instalasi `php artisan passport:keys` untuk inisialisasi kunci enkripsi OAuth / Laravel Passport.
  - Menyediakan template otorisasi OAuth (`resources/views/auth/oauth/authorize.blade.php`) serta konfigurasi `Passport::viewPrefix('auth.oauth')` pada `AppServiceProvider` untuk kompatibilitas Laravel Passport 13+ (headless) guna mencegah `BindingResolutionException: Target [AuthorizationViewResponse] is not instantiable`.

### 2026-09-09
- **Penyempurnaan Fitur Laporan Lembur (Parity dengan Laporan Perjalanan Dinas)**:
  - Mengubah input uraian pekerjaan/output lembur dari Textarea biasa menjadi **RichEditor** dengan dukungan formatting teks (**bold**, *italic*, underline, strike) serta daftar berpoin/bernomor (bullet list & ordered list).
  - Mengintegrasikan service `HtmlToWordXmlConverter` pada generator dokumen Word (.docx) Laporan Lembur agar hasil unduhan rapi, font seragam (Aptos Display), list terindentasi bertingkat secara presisi, dan bebas dari distorsi spasi justify (*justification stretching*).
  - Merapikan penulisan nama pegawai pada cetakan dokumen lembur dengan standar Title Case nama depan tanpa merusak penulisan gelar akademik di belakang tanda koma.
  - Menambahkan dukungan variabel profil tambahan pada template Word lembur: `${nip_pegawai}`, `${jabatan}`, `${pangkat_golongan}`, dan `${unit_kerja}`.
  - Menambahkan proteksi *try-catch* dan pengecekan file foto dokumentasi untuk mencegah error saat proses unduh dokumen jika terjadi kendala pada file foto.
  - Menambahkan filter tabel daftar laporan lembur berdasarkan **Nama Pegawai** (khusus Super Admin / Atasan) dan **Status** (Pending, Approved, Rejected), serta mengurutkan data terbaru di posisi teratas (`defaultSort`).
  - Menghadirkan template bawaan resmi **Daftar Hadir Lembur** (`resources/templates/template_daftar_hadir_lembur.docx`) yang otomatis digunakan sistem sebagai fallback cerdas: memuat header Unit & Hari/Tanggal, tabel terstruktur (No, Nama Pegawai, Jam Mulai & Selesai berformat WIB, Uraian Pekerjaan/Output, baris tanda tangan kehadiran), blok tanda tangan Kepala BPS Kab. Demak, serta penempatan foto dokumentasi lembur sehingga pengguna tidak perlu repot membuat dan mengunggah template manual lagi.
  - Memperbaiki penamaan file saat proses unduh agar langsung menyajikan nama file dokumen resmi yang bersih tanpa awalan temporary `temp_lembur_`.
  - Memastikan keandalan input `user_id` pada formulir pembuatan lembur agar selalu terisi secara benar saat disubmit oleh pegawai non-admin.

### 2026-09-07
- **Sinkronisasi Akun Mitra Survei (Sensus Ekonomi & Survei Lainnya) ke Database SIPETRA SSO**:
  - Menambahkan artisan command `php artisan sipetra:sync-mitra` untuk mendeteksi dan menyinkronkan seluruh mitra survei yang terdaftar di Puslah ke dalam database SIPETRA (`db_sipetra`).
  - Berhasil menyinkronkan 864 mitra (termasuk seluruh petugas lapangan Sensus Ekonomi 2026) dengan role `mitra`, satker `3321`, status aktif, dan password default `3321`.
  - Menambahkan konfigurasi koneksi database `sipetra` pada `config/database.php`.
  - Mitra kini dapat langsung masuk (login) ke SIPETRA SSO melalui email masing-masing dan password default (`3321`) untuk mengakses Puslah.

### 2026-09-04
- **Perbaikan Error Unduh Sertifikat & Dukungan Format Gambar Template (WebP to JPEG/PNG)**:
  - Mengatasi `ErrorException: imagecreatefromstring(): No WEBP support in this PHP build` saat mengunduh sertifikat di server yang PHP GD-nya tidak memiliki modul WebP.
  - Menghadirkan `CertificateImageService` untuk memproses aset sertifikat dengan aman (mencakup konversi via Imagick, pemeriksaan dukungan GD WebP, fallback CLI, dan pencegahan error fatal).
  - Mengubah format QR code di `CertificateController` menggunakan SVG agar tidak memerlukan ekstensi PHP-Imagick.
  - Menghapus `->optimize('webp')` pada `CertificateTemplateResource` dan mengunci upload background/signer ke format JPEG/PNG yang kompatibel langsung dengan DomPDF.
  - Menambahkan dukungan `libwebp-dev`, `webp` (CLI), dan `--with-webp` pada `Dockerfile` container FrankenPHP agar GD di container memiliki kapabilitas WebP asli.
  - Memperbaiki CSS penempatan gambar latar (`top: 0; left: 0; right: 0; bottom: 0; z-index: -1`) pada `pdf.blade.php` agar kompatibel penuh dengan mesin rendering DomPDF (CSS 2.1).
  - Mengembalikan posisi asli tanggal dan blok tanda tangan agar pas di atas garis tanda tangan template, memecah teks jabatan (`Kepala Badan Pusat Statistik` / `Kabupaten Demak`) menjadi 2 baris rapi terpusat, dan menghapus catatan kaki elektronik di bawah jabatan.
  - Mendesain ulang seluruh halaman verifikasi dokumen publik (`/verify` untuk Sertifikat dan `/surat-tugas/verify/{hash}` untuk Surat Tugas) menjadi portal verifikasi digital modern BPS yang mobile-responsive, elegan, dan profesional lengkap dengan branding resmi BPS Demak, kartu profil pegawai, rincian penugasan, tombol salin nomor dokumen, serta tautan dokumen PDF resmi.
  - Menambahkan command `php artisan certificates:fix-webp` untuk memeriksa dan memperbarui file template lama.

### 2026-09-18
- **Validasi Duplikasi Tanggal & Disable Kalender Laporan Perjalanan Dinas (LPD)** —
  - Menambahkan fitur disabled dates pada date picker (`tanggal_kunjungan`) menggunakan kalender interaktif (`native(false)`): tanggal-tanggal yang sudah dibuatkan LPD untuk pegawai yang bersangkutan otomatis dinonaktifkan (abu-abu dan tidak dapat diklik).
  - Menambahkan validasi form backend untuk mencegah pembuatan atau pengeditan LPD dengan tanggal duplikat untuk pegawai yang sama (1 pegawai hanya diperbolehkan 1 kegiatan LPD per tanggal), lengkap dengan pesan error yang informatif mencantumkan nomor Surat Tugas yang bentrok.
  - Menambahkan metode penentuan tanggal awal otomatis (`determineAvailableDate`): jika tanggal mulai tugas sudah terisi LPD, sistem otomatis mencari tanggal berikutnya yang masih lowong dalam rentang surat tugas. Jika seluruh tanggal penugasan sudah memiliki LPD, dropdown surat tugas menampilkan indikator `[⚠️ Semua tgl terisi LPD]` dan memunculkan notifikasi peringatan.
  - Memperbaiki pengecekan role super admin agar aman dari null error menggunakan `hasRole('super_admin')`.

### 2026-08-20
- **Penyempurnaan Pesan Validasi Overlap Surat Tugas & Perbaikan Toggle Abaikan Validasi** — 
  - Memperjelas pesan error ketika terjadi bentrok (overlap) penugasan pegawai: kini pesan notifikasi secara detail mencantumkan nomor surat tugas, nama survei yang bertabrakan, serta rentang tanggal pelaksanaan tugas yang bentrok.
  - Memperbaiki toggle **Abaikan Validasi Bentrok Tanggal** pada form pembuatan Surat Tugas (Single, Kolektif/Bulk, dan Kelola Nomor Terblokir/Terlewat) dengan menghapus `->dehydrated(false)` agar nilai toggle benar-benar terbaca oleh backend untuk mengizinkan pembuatan surat tugas saat toggle diaktifkan.

### 2026-08-18
- **Optimasi Script Deployment (`deploy.sh`)** — Memperbarui alur deploy agar tidak selalu melakukan `docker compose build` setiap kali deploy. Script sekarang secara cerdas mendeteksi perubahan: jika hanya kode PHP/Blade/Asset yang berubah, deploy berjalan secara instan (pull git, migrasi database jika ada, clear/generate cache, dan restart worker/server). Rebuild image Docker hanya akan berjalan otomatis jika terdapat perubahan pada `Dockerfile`, `docker-compose.yml`, `Caddyfile`, direktori `docker/`, atau jika dipicu manual dengan flag `bash deploy.sh --build`.
- **Perbaikan Format Export Word Laporan Perjalanan Dinas (LPD)** — Memperbaiki hasil generate Word (.docx) pada bagian Uraian Kegiatan yang sebelumnya kehilangan format (teks tebal/miring terhapus, sub-bullet/daftar bertingkat menjadi rata kiri semua, dan muncul spasi kosong berlebih). Ditambahkan service `HtmlToWordXmlConverter` untuk mengonversi HTML RichEditor secara utuh menjadi OpenXML Word dengan mempertahankan formatting teks (**bold**, *italic*, underline), nested bullet/numbering list beserta indentasi berjenjang yang presisi, serta jarak antar paragraf yang rapi.

### 2026-08-12
- **Pembaruan Fitur Pembuatan Laporan Dinas (LPD)** — Menambahkan field filter **Pegawai / Petugas** pada form LPD khusus Super Admin yang secara **default otomatis terisi akun pengguna yang sedang login** (sehingga Surat Tugas milik pengguna sendiri langsung muncul tanpa tergeser/terpotong oleh data ribuan ST pegawai lain). Layout form disesuaikan secara dinamis: **3 kolom** (Pegawai, Survey, Surat Tugas) untuk Super Admin dan **2 kolom** (Survey, Surat Tugas) untuk pegawai non-super admin agar tampilan antarmuka tetap rapi dan seimbang. Menyesuaikan filter pilihan Surat Tugas sehingga hanya menampilkan Surat Tugas yang **belum dibuatkan LPD** serta mengecualikan petugas kolektif/mitra ("Terlampir"). Menambahkan tampilan tanggal/periode tugas (contoh: `(12 - 14 Agu 2026)`) pada label pilihan Surat Tugas di dropdown, serta dukungan auto-fill dan tombol aksi **Buat LPD** / **Lihat LPD** langsung di tabel Surat Tugas.

### 2026-07-28
- **Penggabungan Akun Duplikat & Relink SSO Sipetra** — Menggabungkan akun duplikat atas nama Saiful Mujab S.Pd dengan mengalihkan data login SSO Sipetra dari akun duplikat (`340065595@bps.go.id`) ke akun utama (`saifulmujab-pppk@bps.go.id`) yang memiliki 9 Surat Tugas, 3 Sertifikat, dan 6 Survey User, lalu menghapus akun duplikat secara aman dari database.

### 2026-07-24
- **Perbaikan Fitur Nomor Di-block (Khusus / Reserved)** — Menambahkan tombol aksi **Buat ST** dan **Release** secara langsung di setiap kartu (card) hasil block nomor pada widget `SkippedNumbersInfoWidget`. Pengguna kini bisa langsung membuat Surat Tugas menggunakan nomor terblokir pilihan dari card tersebut (otomatis di-release setelah Surat Tugas dibuat) atau merelease nomor yang di-block tanpa perlu bingung cara menggunakannya. Menambahkan pula widget monitor nomor ini pada halaman Kelola Nomor Terblokir (`ManageBlockedNumbers`).

### 2026-07-22
- **Dashboard Kunjungan Harian** — Menambahkan widget `DailyVisitsWidget` di Dashboard utama Filament untuk menampilkan jumlah kunjungan user unik hari ini, total interaksi/request, dan log aktivitas sistem menggunakan data dari Laravel Pulse. Dilengkapi dengan grafik trend 7 hari terakhir.

### 2026-07-20
- **Fitur Analytics & Log** — Menambahkan widget kunjungan (DashboardStatsWidget) di Dashboard utama, serta mengintegrasikan Laravel Pulse (khusus Super Admin/Kepala) di endpoint `/pulse` untuk pemantauan traffic & performa. Menambahkan fitur Activity Log menggunakan `spatie/laravel-activitylog` pada resource utama (Surat Tugas, Survey, User, Laporan Perjalanan Dinas) lengkap dengan tombol "History" untuk melacak riwayat perubahan.
- **Fix Error SSO Login** — Mengatasi bug `password cannot be null` saat login SSO pertama kali dengan men-generate random string password untuk user baru.
- **Perbaikan Tabel Laporan Dinas** — Menambahkan filter laporan dinas berdasarkan kegiatan (untuk semua pengguna) dan nama petugas (khusus super admin). Mengganti kolom 'Tujuan' menjadi 'Nama Petugas', menyesuaikan kolom tanggal agar menampilkan rentang tanggal berangkat dan kembali dari surat tugas (jika berbeda), membatasi lebar teks kolom survei, serta mengurutkan daftar tabel dari laporan terbaru.

### 2026-07-08
- **Perbaikan Validasi SPPD** — Memperbaiki bug validasi unique (error kolom tidak ditemukan) pada field `nomor_sppd` saat mengedit form Surat Tugas, dengan menyesuaikan pengecekan unik ke tabel `sppds` secara benar.

### 2026-07-01
- **Bypass Validasi Bentrok Surat Tugas** — Menambahkan opsi *toggle* "Abaikan Validasi Bentrok Tanggal" khusus untuk admin (`super_admin`, `Kepala`, `Kasubag`) pada pembuatan surat tugas single, bulk, dan release nomor. Fitur ini berguna untuk memberikan pengecualian ketika pegawai benar-benar ditugaskan pada 2 kegiatan berbeda (misal MOOC/pelatihan non-lapangan) di hari yang sama tanpa diblokir oleh sistem.


### 2026-06-29
- **Tab Role di Profil Pengguna** — Menambahkan tab filter secara dinamis pada halaman daftar Profil Pengguna (Filament) berdasarkan *role* (contoh: Pegawai, Mitra, Ketua Tim, dll) untuk mempermudah pencarian.
- **Update NIP Pegawai** — Melakukan sinkronisasi dan *update* data NIP Baru di profil pegawai berdasarkan `pegawai.json`.

### 2026-06-26
- **Multiple Surat Tugas Khusus Terlampir** — Petugas dengan nama "Terlampir" sekarang dapat dibuatkan Surat Tugas (serta di-import via Excel) berulang kali pada *survey* dan tanggal yang sama, mengabaikan batasan validasi *overlap* dan duplikasi.

### 2026-06-23
- **Fitur Daftar Pengeluaran Riil (DPR) SPPD** — Menambahkan field `biaya_transport` pada database dan form pengisian SPPD (single & bulk). Nilai ini otomatis di-generate ke dalam template Word SPPD dengan variabel `${biaya_transport}` (contoh: Rp 170.000,-) dan `${terbilang_biaya}` (contoh: Seratus tujuh puluh ribu rupiah) untuk mendukung format baru Daftar Pengeluaran Riil lampiran SPPD.
- **Update Variabel Surat Pernyataan** — Menambahkan variabel `${keperluan}` pada data yang di-generate untuk template SPPD (Surat Perjalanan Dinas) agar sinkron dengan template surat pernyataan yang baru.

### 2026-06-22
- **Penyesuaian Form Surat Tugas** — Menghapus isian manual format nomor surat tugas karena format pernomoran sudah sepenuhnya diotomatisasi oleh sistem. Pengguna tidak perlu lagi mengetik atau mengatur placeholder `{urut}` dan `{klasifikasi}` secara manual.
- **Penyederhanaan Form Bulk Create Surat Tugas** — Menghapus toggle dan form isian untuk pembuatan SPPD di halaman Bulk Create (Surat Tugas Kolektif) agar lebih ringkas, karena pembuatan SPPD secara massal bisa dilakukan via aksi Bulk Action `Buat SPPD` di tabel list Surat Tugas.
- **Update Format Penomoran** — Menyesuaikan format generasi otomatis penomoran dengan menghapus prefix `/SE2026/` pada Surat Tugas agar sesuai standar (contoh: `B-2843/33210/KP.650/2026`), sedangkan untuk SPPD tetap menggunakan prefix `/SE2026/` (contoh: `B-2843/33210/SE2026/KP.650/2026`).
- **Sinkronisasi Otomatis Form SPPD** — Nomor SPPD dan Nomor Urut SPPD kini tersinkronisasi 2 arah secara *real-time* di dalam form UI. Jika Anda mengubah format `B-20/...`, maka *field* Nomor Urut akan otomatis menjadi `20`, dan sebaliknya. Penomoran SPPD kembali menggunakan urutan mandirinya sendiri, tidak meminjam nomor urut dari Surat Tugas.
- **Pembaruan Profil Pegawai** — Menambahkan form input untuk melengkapi data informasi kepegawaian (NIP Baru, NIP Lama, Jabatan, Pangkat/Golongan) di halaman Pengaturan Profil Saya, serta melakukan sinkronisasi data pegawai dari sistem lama.
- **Default Maksud Perjalanan Dinas** — Menambahkan kalimat default menjadi *"Transport lokal dalam rangka [keperluan Surat Tugas]"* pada saat membuat SPPD.

### 2026-06-18
- **Perbaikan Pembuatan & Cetak SPPD** — Menambahkan form popup (modal) saat generate SPPD untuk mengisi Tingkat Perjalanan Dinas, Alat Angkutan, MAK, Maksud Perjalanan, Tempat Berangkat, dan Tempat Tujuan. Maksud Perjalanan dan Tempat Tujuan sekarang dapat diedit dan di-override khusus untuk SPPD tanpa harus merubah data utama di Surat Tugas. Memperbaiki bug placeholder pada template SPPD dimana variabel nama kepala, nip kepala, dan nomor surat tidak ter-replace dengan benar.
- **Pembaruan Layout Pengaturan Sistem** — Memindahkan letak form pengaturan Pejabat Pembuat Komitmen (SPPD) menjadi di bawah bagian Proteksi Dokumen PDF pada halaman Pengaturan Sistem untuk memperbaiki alur antarmuka pengguna.

### 2026-06-17
- **Modul SPPD Terintegrasi Surat Tugas** — Menambahkan kapabilitas pembuatan dokumen Surat Perjalanan Dinas (SPPD) yang menyatu langsung dengan pembuatan Surat Tugas.
  - Penomoran SPPD berjalan secara terpisah dari nomor urut Surat Tugas (menghindari lompatan/kerusakan penomoran Surat Tugas utama).
  - Data SPPD sekarang disimpan pada tabel terpisah (`sppds`) untuk manajemen data yang lebih rapi (terelasi 1-to-1 dengan Surat Tugas).
  - Terdapat toggle "Memerlukan SPPD" di single dan bulk create, field pendukung seperti MAK, Tingkat Perjalanan, dan Alat Angkutan.
  - Template dan konfigurasi Pejabat Pembuat Komitmen (PPK) dapat diubah melalui menu Pengaturan Sistem secara dinamis.
  - Mendukung penentuan SPPD yang spesifik via file Excel pada fitur import (berbasis kolom `perlu_sppd`).
  
### 2026-06-15
- **Multiple Surat Tugas per Survey & Validasi Tanggal Overlap** — Menambahkan opsi "Multiple Surat Tugas" (default: false) pada form Survey. Jika diaktifkan, batasan unik (satu pegawai hanya boleh memiliki satu Surat Tugas untuk survey yang sama) akan dilepas, sehingga satu pegawai dapat dibuatkan beberapa Surat Tugas untuk survey tersebut, misalnya untuk kegiatan Sensus dengan tanggal yang berbeda-beda. Namun demikian, sistem tetap menerapkan **proteksi overlap**: satu pegawai tidak bisa ditugaskan di survey yang sama dengan rentang tanggal yang saling tumpang tindih.

### 2026-06-12
- **Custom Nomor Urut Mulai di Import Excel** — Menambahkan opsi "Nomor Urut Mulai" pada fitur Import Excel Surat Tugas. Admin sekarang dapat menentukan secara manual dari nomor berapa surat tugas akan di-generate saat melakukan import dari Excel, mirip dengan fitur di Bulk Create. Hal ini sangat berguna untuk mengisi gap nomor yang kosong.

### 2026-06-11
- **Bulk Import Surat Tugas via Excel** — Menambahkan fitur baru untuk melakukan pembuatan Surat Tugas secara massal menggunakan file Excel (.xlsx). Fitur ini memadukan form UI (untuk memilih Survey, Tanggal, dan Keperluan) dengan template Excel (berisi Email, Jabatan, dan Tempat Tugas) agar pembuatan Surat Tugas untuk ratusan pegawai bisa dilakukan dengan sangat cepat dan akurat. Tanggal mulai dan selesai tugas akan ditarik secara otomatis dari data Survey yang dipilih. Jika email belum terdaftar, sistem juga akan otomatis membuatkan user tersebut.

### 2026-04-29
- **Leaderboard Performa Bulanan** — Menambahkan halaman Leaderboard premium untuk menampilkan peringkat performa Pegawai (Organik) dan Mitra berdasarkan jumlah Surat Tugas. Kini dilengkapi dengan **filter bulan dan tahun**, serta desain kartu yang telah diperbaiki agar lebih bersih dan profesional.
- **Implementasi SIPETRA SSO (OAuth2)** — Menambahkan integrasi Single Sign-On menggunakan SIPETRA BPS Demak. Fitur ini mencakup Custom Socialite Provider, sinkronisasi profil otomatis (NIP & Jabatan), dan penambahan kolom SSO pada tabel user.
- **Pembaruan UI Login** — Mengganti tombol login Google dengan tombol login SIPETRA SSO yang lebih premium di halaman login Filament. SSO Google sekarang disembunyikan dari antarmuka pengguna sesuai permintaan.

### 2026-04-08
- **Peningkatan Stempel Foto** — Mengubah format input tanggal & waktu pada fitur Stempel Foto menjadi date-time picker kalender bawaan browser (`datetime-local`) agar lebih mudah dipilih dan waktunya bisa diedit dengan lebih leluasa. Namun format cetakan huruf pada stempel gambar tetap dipertahankan seperti semula.
- **Fitur Download Bulk (ZIP)** — Menambahkan fitur "Download Semua" pada menu Laporan Perjalanan Dinas dan Laporan Lembur. Kini Laporan yang dipilih dapat di-download serentak menjadi satu file `.zip`.
- **Penggabungan Template Laporan Murni & Pernyataan** — Sesuai kebutuhan, form Sistem Pengaturan kini memadukan upload Template Laporan Perjalanan Dinas dan Surat Pernyataan menjadi satu file tunggal. Tombol download kedua laporan tersebut juga sudah disatukan otomatis.
- **Perbaikan Form Users** — Memperbaiki bug pada menu *Manajemen Pengguna > User* di mana field NIP, Jabatan, dan Pangkat/Golongan yang diubah tidak tersimpan ke dalam tabel profil. Formulir sekarang sudah terhubung dengan relasi yang tepat sehingga profil pengguna akan otomatis terupdate.
- **Perbaikan Laporan Perjalanan Dinas** — Memperbaiki format case gelar pada nama pegawai agar tetap sesuai aslinya (tidak terpotong oleh format proper case). Memperbaiki state field survey yang kosong saat melakukan edit laporan. Serta mengubah format nama file word hasil download menjadi lebih rapi dan informatif (`NamaPegawai_NamaSurvey_Tanggal.docx`). Perbaikan spasi justifikasi yang melar pada teks uraian kegiatan dengan menerapkan *hard return* paragraf secara sistem.

### 2026-04-09
- **Penyempurnaan Form dan View Survey** — Form pembuatan Survey sekarang secara *default* langsung memiliki status Aktif / *is_active* bernilai true. Selain itu, *Tab Filter* berbasis peran (Role) petugas kini ditambahkan pada bagian Peserta/Petugas Survey maupun di menu utama *Manajemen Pengguna*. Tersedia tab untuk "Semua", "Mitra", "Pegawai", dan "Ketua Tim" agar proses pencarian lebih mudah.
- **Bugfix Scheduler / Cronjob** — Memperbaiki *fatal syntax error* pada class `LaporanPerjalananDinasResource` yang secara diam-diam menyebabkan perintah `php artisan schedule:run` di cronjob server selalu gagal dan *crash*. Hal ini sempat mengakibatkan tugas penjadwalan otomatis seperti non-aktif survey dan generate sertifikat terhenti.

### 2026-04-02
- **Fitur Baru: Laporan Lembur** — Penambahan modul baru untuk mengelola Laporan Lembur pegawai. Admin dapat mengunggah template Word (.docx) di Pengaturan Sistem. Pegawai dapat membuat laporan lembur dengan menginput mulai/selesai, uraian pekerjaan, dan mengunggah minimal 2 foto dokumentasi. Laporan kemudian dapat diunduh (ter-generate otomatis) beserta foto-fotonya ke dalam format Word/PDF sesuai template.
- **Fix Case Nama Pegawai di Cetakan Surat Tugas** — Menyelaraskan format penulisan gelar pada nama pegawai di cetakan PDF/Word. Sebelumnya sistem kadang memaksakan *Title Case* (misal "SST" menjadi "Sst"). Sekarang nama yang tercetak di PDF dan Word dipastikan 100% sama dengan format database pengguna. Profil pegawai juga disinkronisasikan ulang agar gelar dapat muncul sesuai yang diset di database terbaru.

### 2026-03-11
- **Auto-Approve Sertifikat saat Survey Berakhir** — Command otomatisasi sertifikat (`app:generate-certificates`) sekarang tidak lagi mengecek "waktu selesai" di masing-masing Surat Tugas, melainkan mengecek status survey-nya. Ketika masa survey berakhir (survey otomatis menjadi `inactive`), sistem akan secara massal dan otomatis melakukan *Approve* & menerbitkan sertifikat untuk seluruh petugas yang terdaftar di survey tersebut.
- **Sort & Filter Survey di Surat Tugas Kolektif** — Dropdown pilihan survey pada form Kolektif (Bulk) sekarang diurutkan berdasarkan yang terbaru (tanggal dibuat), dan otomatis menyembunyikan survey yang seluruh petugasnya sudah dibuatkan Surat Tugas.
- **Pilih Sumber Jabatan di Surat Tugas Kolektif** — Form bulk surat tugas sekarang punya opsi untuk menggunakan data Jabatan dari profil database masing-masing pegawai, atau diketik seragam secara manual. Tampilannya juga sudah dioptimalkan menggunakan *Toggle Buttons* agar lebih rapi.
- **Hide Field Klasifikasi** — Field Kode Klasifikasi (KP.650) pada form pembuatan Surat Tugas (baik single maupun bulk) disembunyikan agar form terlihat lebih ringkas dan bersih.
- **Hapus Pilihan Jam pada Surat Tugas** — Input "Mulai" dan "Selesai" di form Surat Tugas (single maupun kolektif) sekarang difokuskan pada Tanggal/Bulan/Tahun saja (tanpa jam). Cetakan PDF dari template sistem juga disesuaikan untuk tidak menampilkan tabel jam.
- **Format Jabatan Multiline di PDF** — Field Jabatan Penandatangan di Pengaturan Sistem sekarang menggunakan Textarea sehingga admin bisa menggunakan enter/baris baru. Baris baru ini akan dirender secara dinamis di cetakan PDF Surat Tugas.

### 2026-03-10
- **Fix Template PDF Surat Tugas** — Menyesuaikan template PDF Surat Tugas agar nama dan jabatan penandatangan (Kepala/Pejabat Lainnya) ditarik secara dinamis dari pengaturan sistem, tidak lagi hardcoded "Kepala BPS".

### 2026-03-09
- **Fix Akses Approve Surat Tugas** — Perbaikan case-sensitivity role pada bulk approve (`'kepala'` → `'Kepala'`, `'kasubag'` → `'Kasubag'`). Tambah akses approve single untuk Kasubag.
- **Fitur Block/Reserve Nomor Surat Tugas** — Fitur baru untuk memblokir/memesan nomor urut surat tugas agar tidak dipakai orang lain. Nomor yang di-block otomatis dilewati saat pembuatan surat tugas (single & bulk). Bisa di-release kapanpun dari halaman "Kelola Nomor Terblokir".
- **Buat ST dari Nomor Terblokir** — Bisa langsung membuat surat tugas (single maupun kolektif) dari nomor-nomor yang sudah di-block melalui halaman Kelola Nomor Terblokir. Nomor akan otomatis di-release setelah ST terbentuk.
- **Monitor Nomor Surat Detail** — Widget Monitor Nomor Surat di dashboard/list sekarang memisahkan antara "Nomor Belum Terpakai / Terlewat" dan "Nomor Di-block (Khusus / Reserved)". Nomor yang di-block juga dikelompokkan berdasarkan nama kegiatannya (keterangan) agar lebih mudah dibaca. Tersedia juga tombol "Kelola & Buat ST" langsung pada widget.

### 2026-03-02
- **Auto-fill Tanggal Surat Tugas Kolektif** — Field "Mulai" dan "Selesai" di form pembuatan surat tugas kolektif sekarang otomatis terisi sesuai tanggal mulai dan selesai dari survey yang dipilih.
- **Smart Penomoran Surat Tugas Kolektif** — Penomoran otomatis melewati nomor yang sudah terpakai. Preview nomor aktual yang akan digunakan ditampilkan di helper text.
- **Warning Nomor Duplikat** — Jika user memasukkan nomor urut mulai yang sudah ada, muncul warning kuning. Error SQL mentah diganti dengan notifikasi user-friendly.

### 2026-02-19
- **Proteksi PDF Surat Tugas** — Fitur password master untuk membuat PDF read-only (anti-edit). Konfigurasi di Pengaturan Sistem.
- **Footer PDF Surat Tugas** — Footer berisi QR code dan disclaimer "*Dokumen ini telah ditandatangani secara elektronik...*"
- **Verifikasi PDF** — Halaman verifikasi QR sekarang bisa menampilkan PDF langsung di browser.
- **Optimasi Pengaturan Sistem** — Hanya menyimpan field yang diubah; file path tidak tertimpa null dari environment lokal.
- **Tabel Surat Tugas** — Lebar kolom Nama Survei dan Pegawai dibatasi agar tabel lebih proporsional.
- **Favicon Sistem** — Menggunakan logo BPS pada tab browser.
- **Refinement Footer** — Update teks pada footer PDF Surat Tugas.
- **Clickable Dashboard Stats** — Widget statistik di dashboard sekarang bisa diklik untuk menuju halaman terkait.
- **Auto-Generate Sertifikat** — Command terjadwal (`app:generate-certificates`) untuk otomatis menerbitkan sertifikat bagi petugas yang surat tugasnya selesai (status approved).

### 2026-02-10
- Auto-deactivate survei yang sudah expired.
- Sorting survei: aktif di atas, kemudian berdasarkan tanggal dibuat.
- Surat tugas diurutkan berdasarkan nomor urut.

### 2026-02-09
- Perbaikan teks keperluan di surat tugas (hapus kata "pendataan").

### 2026-01-30
- Ketua Tim dapat melihat semua surat tugas.
- Nomor surat yang dilewatkan (skip) dikategorikan per bulan dan ditampilkan merah.

### 2026-01-29
- Perbaikan template PDF: tambah kata "Melaksanakan" di keperluan.

### 2026-01-23 — 2026-01-24
- **Dashboard Calendar** — Kalender interaktif (FullCalendar) dengan toggle ST/LPD, detail modal, dan scoping per user/role.
- **Chart Survei Bulanan** — Grafik jumlah survei per bulan di dashboard.
- **Bulk PDF Download** — Download banyak surat tugas dalam satu file ZIP.
- **Bulk Approve** — Approve banyak surat tugas sekaligus.
- **Akses Ketua Tim** — Ketua Tim bisa melihat surat tugas + fitur Copy Survey.

### 2026-01-19
- Pembuatan bulk surat tugas bisa custom mulai dari nomor berapa.
- Notifikasi ketika semua petugas sudah dibuatkan surat tugas.

### 2026-01-13
- Fitur import user pegawai via Excel.
- Rebranding: ubah nama aplikasi dan landing page.

### 2026-07-21
- **Solusi Final Error 401 Pulse Analytics di Server Production** — Mengatasi masalah gate authorization bawaan Pulse yang menimpa gate kustom dengan memindahkan deklarasi Gate `viewPulse` ke dalam fungsi `app()->booted()` di `AppServiceProvider`. Menggunakan top-level HTTP redirect (`navigate: false`) pada halaman `PulseAnalytics` agar cookie sesi aman terkirim, serta menggunakan middleware `auth:web` pada konfigurasi `pulse.php`.
- Integrasi Pulse Analytics dengan Filament Shield (`HasPageShield`) — akses bisa diatur per-role dari pengaturan Shield.
- Integrasi `spatie/laravel-activitylog` pada model User, SuratTugas, Survey, LaporanPerjalananDinas.
- Halaman History (Activity Log) pada resource User, SuratTugas, Survey, LaporanPerjalananDinas.
- Widget DashboardStatsWidget untuk statistik sederhana.
- Fix SSO: password cannot be null saat user baru login via SSO.

### 2026-01-12
- Import user (Mitra) dengan Excel + validasi.
- Fix bug approve/unapprove sertifikat dan download.
- Perbaikan akses role Admin Pegawai di survey user.

### 2026-01-08 — 2026-01-09
- PDF Surat Tugas: layout table-based, setting tampilan, download.
- Approval workflow surat tugas.
- Dashboard widget baru (Stats Overview).
- Verifikasi sertifikat dipercantik.

## License

Proprietary — BPS Kabupaten Demak. All rights reserved.
