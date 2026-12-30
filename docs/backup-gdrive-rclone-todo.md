# TODO: Sinkronisasi Off-Site Backup Database ke Google Drive (`rclone` + n8n Alert)

> **Status:** Pending — dikerjakan saat menggunakan PC Kantor (agar tidak perlu install `rclone` di Mac).  
> **Server Target:** `bpsdemak@10.133.21.24`  
> **Tanggal Catatan:** 2026-12-30

---

## Kondisi Backup Server Saat Ini
1. **Backup Harian (`02:00 WIB`, rotasi 7 hari):** `/home/bpsdemak/scripts/daily-backup.sh`
   - Menyimpan: `mysql_all`, `db_puslah` (khusus DINAMIT), `postgres_metabase` (termasuk `umami_db`), dan `mongodb` + verifikasi `gzip -t` + `SHA256SUMS.txt`.
   - Total ukuran harian: **±90 MB/hari** (±650 MB untuk 7 hari — sangat ringan untuk Google Drive).
   - Lokasi di server: `/home/bpsdemak/backups/daily/`
2. **Backup Bulanan DemakAI (`tgl 1 jam 03:30 WIB`, simpan 2 terbaru):** `/home/bpsdemak/scripts/monthly-demakai-backup.sh`
   - Lokasi di server: `/home/bpsdemak/backups/monthly-demakai/` (±2,8 GB × 2 = ±5,6 GB).

---

## Langkah Setup Saat di PC Kantor

### Langkah 1 — Install `rclone` & Ambil Token OAuth di PC Kantor
Pilih sesuai OS PC Kantor:

- **Windows (PowerShell):**
  ```powershell
  winget install Rclone.Rclone
  # Tutup lalu buka ulang PowerShell, kemudian jalankan:
  rclone authorize "drive"
  ```
  *(Alternatif tanpa install: unduh ZIP portable dari https://rclone.org/downloads/ → ekstrak → jalankan `.\rclone.exe authorize "drive"`)*

- **Linux:**
  ```bash
  curl https://rclone.org/install.sh | sudo bash
  rclone authorize "drive"
  ```

Browser akan terbuka → login dengan akun **Google Drive khusus backup kantor** → klik **Allow** → **salin blok JSON token** yang muncul di terminal.

### Langkah 2 — Install & Konfigurasi `rclone` di Server (`10.133.21.24`)
```bash
ssh bpsdemak@10.133.21.24
sudo apt update && sudo apt install -y rclone
rclone config
```
Isian `rclone config`:
- `n` (New remote) → nama: `gdrive_bps`
- Storage: `drive` (Google Drive)
- `client_id` & `client_secret`: tekan Enter (kosongkan)
- `scope`: pilih **`3` (`drive.file`)** — *paling aman, rclone hanya punya akses ke folder/file yang dibuatnya sendiri*
- `Use web browser to automatically authenticate?`: **`n`**
- Paste blok JSON token dari PC Kantor → konfirmasi `y` → keluar `q`.

### Langkah 3 — Tes Upload Manual di Server
```bash
rclone sync /home/bpsdemak/backups/daily gdrive_bps:Server-Backups/daily \
  --exclude "*.log" \
  --transfers 2 \
  --progress
```
*(Opsional: tambahkan folder `monthly-demakai` hanya jika kuota Google Drive >15 GB masih longgar).*

### Langkah 4 — Integrasi Otomatis ke `daily-backup.sh` + Notifikasi n8n (Hybrid)
Tambahkan blok berikut sebelum `exit 0` di `/home/bpsdemak/scripts/daily-backup.sh`:

```bash
# Sync ke Google Drive (hanya jika seluruh backup lokal sukses)
if [ "${FAILURES}" -eq 0 ] && command -v rclone >/dev/null 2>&1; then
    log "Syncing daily backups to Google Drive..."
    if rclone sync "${BACKUP_ROOT}" gdrive_bps:Server-Backups/daily --exclude "*.log" --transfers 2; then
        log "✓ Google Drive sync succeeded"
    else
        log "✗ Google Drive sync failed!"
        FAILURES=$((FAILURES + 1))
    fi
fi
```

**Opsional (Pola Hybrid dengan n8n yang sudah jalan di `https://n8n.bpsdemak.com`):**
- Buat 1 workflow di n8n dengan trigger **Webhook** (mis. `POST /webhook/backup-report`) yang meneruskan pesan ke Telegram/WhatsApp.
- Kirim ringkasan status ringan (<1 KB JSON) di akhir `daily-backup.sh` via `curl -sS -X POST ...` — jangan upload file dump via node Google Drive n8n agar container n8n tidak OOM.

---

## Catatan Keamanan
- **JANGAN** commit file `~/.config/rclone/rclone.conf` atau JSON token OAuth ke repository Git.
- Gunakan `chmod 600 ~/.config/rclone/rclone.conf` di server setelah konfigurasi selesai.
