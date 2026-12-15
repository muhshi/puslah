<?php

namespace App\Telegram\Handlers;

use Throwable;
use App\Services\PhotoWatermarkService;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use App\Settings\SystemSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use App\Models\SharedWorkReport;
use App\Models\DailyActivity;
use App\Models\DailyActivityAttachment;
use App\Models\SuratTugas;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\DailyActivityAiService;
use App\Services\ImageExifExtractorService;
use App\Services\TelegramWadahService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class DailyActivityTelegramHandler
{
    /**
     * Handle command /start atau /start {token}
     */
    public function handleStart(Nutgram $bot, ?string $token = null): void
    {
        $chatId = $bot->chatId();

        // 1. Jika ada token, coba hubungkan akun
        if (!empty($token)) {
            $user = User::where('telegram_auth_token', trim($token))->first();
            if ($user) {
                $user->telegram_chat_id = (string) $chatId;
                $user->telegram_auth_token = null;
                $user->save();

                $this->sendSafeMessage(
                    bot: $bot,
                    text: "🎉 *Akun Berhasil Terhubung!*\n\n" .
                    "Halo *" . $this->escapeMd($user->name) . "*, akun DINAMIT Anda telah berhasil dihubungkan dengan bot ini.\n\n" .
                    "Mulai sekarang, Anda bisa langsung mengirimkan:\n" .
                    "📸 *Foto dokumentasi kegiatan* (bisa satu atau banyak sekaligus/album).\n" .
                    "📝 *Catatan teks kegiatan* dengan gaya bahasa santai.\n\n" .
                    "Sistem akan otomatis mendeteksi Surat Tugas aktif hari ini dan mengekstrak koordinat GPS foto Anda.",
                    chatId: $chatId
                );
                return;
            }

            $dailyActivitiesUrl = $this->getDailyActivitiesUrl();
            $bot->sendMessage(
                text: "⚠️ *Tautan Tidak Valid*\nKode penghubung salah atau sudah digunakan. Silakan buka menu *Bukti Dukung Harian* di DINAMIT lalu klik tombol *Hubungkan Telegram* untuk mendapatkan tautan baru:\n{$dailyActivitiesUrl}",
                chat_id: $chatId,
                parse_mode: 'Markdown',
                reply_markup: $this->buildDinamitLinkKeyboard()
            );
            return;
        }

        // 2. Jika tanpa token, cek apakah chat_id sudah terdaftar
        $user = User::where('telegram_chat_id', (string) $chatId)->first();
        if ($user) {
            $this->sendSafeMessage(
                bot: $bot,
                text: "Halo *" . $this->escapeMd($user->name) . "*! 👋\n" .
                "Bot siap menerima bukti dukung dan laporan pekerjaan Anda hari ini.\n\n" .
                "📌 *Perintah Cepat:*\n" .
                "/today - Lihat daftar kegiatan Anda hari ini\n" .
                "/wadah - Kelola wadah KIPAPP & copas link\n" .
                "/kipapp - Tarik laporan wadah bulanan\n" .
                "/belum - Alokasikan kegiatan yang belum masuk wadah\n" .
                "/help - Bantuan format pelaporan\n\n" .
                "Silakan kirimkan foto kegiatan atau ketik apa yang sedang Anda kerjakan!",
                chatId: $chatId
            );
            return;
        }

        $dailyActivitiesUrl = $this->getDailyActivitiesUrl();
        $bot->sendMessage(
            text: "Selamat datang di *Bot Bukti Dukung DINAMIT*! 🏛️\n\n" .
            "Akun Telegram Anda belum terhubung dengan akun DINAMIT.\n" .
            "Silakan login ke DINAMIT, buka menu *Bukti Dukung Harian*, lalu klik tombol *Hubungkan Telegram 📱*.\n\n" .
            "🔗 *Buka langsung:* {$dailyActivitiesUrl}",
            chat_id: $chatId,
            parse_mode: 'Markdown',
            reply_markup: $this->buildDinamitLinkKeyboard()
        );
    }

    /**
     * Handle command /today
     */
    public function handleToday(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::TYPING);

        $activities = DailyActivity::query()
            ->where('user_id', $user->id)
            ->whereDate('activity_date', Carbon::today())
            ->with(['attachments', 'suratTugas'])
            ->orderBy('id', 'asc')
            ->get();

        if ($activities->isEmpty()) {
            $bot->sendMessage(
                text: "📅 *Laporan Hari Ini (" . Carbon::today()->translatedFormat('d F Y') . ")*\n\nBelum ada kegiatan yang tercatat hari ini. Kirim foto atau ketik pekerjaan Anda sekarang untuk mulai mencatat!",
                chat_id: $bot->chatId(),
                parse_mode: 'Markdown'
            );
            return;
        }

        $text = "📅 *Laporan Kegiatan Hari Ini (" . Carbon::today()->translatedFormat('d F Y') . ")*\n";
        $text .= "Total: *{$activities->count()} kegiatan*\n\n";

        foreach ($activities as $idx => $act) {
            $no = $idx + 1;
            $fotoCount = $act->attachments->count();
            $fotoBadge = $fotoCount > 0 ? " [📷 {$fotoCount} foto]" : "";
            $stBadge = $act->suratTugas ? " (🔖 No. " . $this->escapeMd($act->suratTugas->nomor_surat_tugas ?: 'Draft') . ")" : "";
            $text .= "{$no}. *" . $this->escapeMd($act->final_content) . "*{$fotoBadge}{$stBadge}\n\n";
        }

        $text .= "_Buka menu Bukti Dukung Harian DINAMIT ({$this->getDailyActivitiesUrl()}) untuk mengedit, menambah surat tugas, atau mengunduh laporan Word/PDF._";

        $this->sendSafeMessage(
            bot: $bot,
            text: $text,
            chatId: $bot->chatId()
        );
    }

    /**
     * Handle command /rekap: Rekap capaian hari kerja dan daftar hari kosong bulan berjalan
     */
    public function handleRekap(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::TYPING);

        $startOfMonth = Carbon::today()->startOfMonth();
        $today = Carbon::today();

        // Kumpulkan hari kerja (Senin - Jumat) dari awal bulan sampai hari ini
        $workdays = [];
        $cur = $startOfMonth->copy();
        while ($cur->lte($today)) {
            if (!$cur->isWeekend()) {
                $workdays[] = $cur->copy();
            }
            $cur->addDay();
        }

        $totalWorkdays = count($workdays);
        if ($totalWorkdays === 0) {
            $bot->sendMessage(
                text: "Belum ada hari kerja pada bulan ini.",
                chat_id: $bot->chatId()
            );
            return;
        }

        // Ambil semua tanggal yang memiliki kegiatan
        $filledDates = DailyActivity::query()
            ->where('user_id', $user->id)
            ->whereBetween('activity_date', [$startOfMonth->toDateString(), $today->toDateString()])
            ->pluck('activity_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()
            ->toArray();

        $filledCount = 0;
        $missingDays = [];

        foreach ($workdays as $wd) {
            $dateStr = $wd->toDateString();
            if (in_array($dateStr, $filledDates)) {
                $filledCount++;
            } else {
                $missingDays[] = $wd;
            }
        }

        $percent = round(($filledCount / $totalWorkdays) * 100);
        $monthName = $today->translatedFormat('F Y');

        $message = "📊 *Rekap Bukti Dukung Bulan {$monthName}*\n";
        $message .= "Pegawai: *" . $this->escapeMd($user->name) . "*\n\n";
        $message .= "📈 *Capaian:* {$filledCount} dari {$totalWorkdays} hari kerja terisi (*{$percent}%*)\n";

        if (empty($missingDays)) {
            $message .= "\n🎉 *Luar Biasa!* Seluruh hari kerja bulan ini sudah terisi lengkap dengan laporan bukti dukung. Kinerja Anda siap dievaluasi!";
        } else {
            $missingCount = count($missingDays);
            $message .= "\n⚠️ *{$missingCount} Hari Kerja Belum Ada Laporan:*\n";
            foreach ($missingDays as $md) {
                $message .= "• " . $md->translatedFormat('l, d F Y') . "\n";
            }
            $message .= "\n💡 _Kirim foto dokumentasi atau ketik laporan dengan menyebut tanggalnya (misal: \"tgl " . $missingDays[0]->format('d/m') . ": kegiatan...\") untuk melengkapi backdate!_";
        }

        $monthlySummary = $this->wadahService()->buildMonthlyWadahSummary($user, $today);
        $wadahCount = count($monthlySummary['wadahs']);
        $message .= "\n\n📁 *Wadah KIPAPP Bulan Ini:* {$wadahCount} wadah aktif";
        if ($monthlySummary['unassigned_count'] > 0) {
            $message .= " (⚠️ {$monthlySummary['unassigned_count']} kegiatan belum masuk wadah — ketik /belum)";
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    text: '🗂️ Rincian Wadah & Link Bulan Ini',
                    callback_data: 'wadah_kipapp_month:' . $today->format('Y-m')
                )
            );

        $this->sendSafeMessage(
            bot: $bot,
            text: $message,
            chatId: $bot->chatId(),
            replyMarkup: $keyboard
        );
    }

    /**
     * Handle command /wadah dan /wadah {args}
     */
    public function handleWadah(Nutgram $bot, ?string $args = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $trimmed = trim((string) $args);
        if ($trimmed !== '') {
            $parsed = $this->wadahService()->parseCreateCommandArgs($trimmed);
            if ($parsed['title'] === '') {
                Cache::put("tg_wadah_create_state_{$user->id}", ['activity_id' => 0], now()->addMinutes(10));
                $bot->sendMessage(
                    text: "📝 *Buat Wadah KIPAPP Baru*\n\nKetik *Nama Butir Kegiatan KIPAPP* yang ingin dibuat (boleh tambahkan `#hashtag`, contoh: `Survei Ubinan #ubinan`).\n\nKetik `/batal` untuk membatalkan.",
                    chat_id: $bot->chatId(),
                    parse_mode: 'Markdown'
                );
                return;
            }

            $report = $this->wadahService()->createWadah($user, $parsed['title'], $parsed['tag']);
            $this->sendWadahCreatedReply($bot, $report);
            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    text: '➕ Buat Wadah Baru',
                    callback_data: 'wadah_new:0'
                ),
                InlineKeyboardButton::make(
                    text: '🗂️ Rekap Bulan Ini',
                    callback_data: 'wadah_kipapp_month:' . Carbon::today()->format('Y-m')
                )
            );

        $bot->sendMessage(
            text: $this->wadahService()->formatWadahListMessage($user),
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown',
            reply_markup: $keyboard
        );
    }

    /**
     * Handle command /kipapp dan /kipapp {monthArg}
     */
    public function handleKipapp(Nutgram $bot, ?string $monthArg = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::TYPING);

        $month = $this->parseMonthArgument($monthArg);
        $payload = $this->buildKipappMonthPayload($user, $month);

        $bot->sendMessage(
            text: $payload['text'],
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown',
            reply_markup: $payload['keyboard']
        );
    }

    /**
     * Handle command /belum: Daftar kegiatan belum masuk wadah
     */
    public function handleBelum(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::TYPING);

        $payload = $this->wadahService()->formatUnassignedMessage($user);

        $bot->sendMessage(
            text: $payload['text'],
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown',
            reply_markup: $payload['keyboard']
        );
    }

    /**
     * Handle command /batal: Batalkan state input interaktif
     */
    public function handleBatal(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if (Cache::has("tg_wadah_create_state_{$user->id}")) {
            Cache::forget("tg_wadah_create_state_{$user->id}");
            $bot->sendMessage(
                text: "❌ Pembuatan wadah KIPAPP baru dibatalkan.",
                chat_id: $bot->chatId()
            );
            return;
        }

        $bot->sendMessage(
            text: "ℹ️ Tidak ada proses input yang sedang berjalan.",
            chat_id: $bot->chatId()
        );
    }

    /**
     * Handle command /help
     */
    public function handleHelp(Nutgram $bot): void
    {
        $text = "📖 *Panduan Penggunaan Bot Bukti Dukung DINAMIT*\n\n" .
            "Bot ini bersifat *dua arah & interaktif* untuk membantu pencatatan kinerja harian & pengelolaan Wadah KIPAPP langsung dari Telegram.\n\n" .
            "📌 *Cara Kerja Interaktif:*\n" .
            "1️⃣ *Kirim Catatan / Foto / Dokumen / Voice Note:*\n" .
            "Sertakan `#hashtag` wadah (misal: `#wilkerstat`) agar otomatis masuk ke wadah.\n" .
            "Jika lupa `#hashtag`, cukup *tap tombol wadah* di bawah balasan bot atau *Reply* pesan bot dengan `#hashtag`!\n\n" .
            "📌 *Perintah Cepat:*\n" .
            "• `/today` - Lihat rekap seluruh kegiatan Anda hari ini\n" .
            "• `/rekap` - Lihat capaian hari kerja dan tanggal kosong bulan ini\n" .
            "• `/wadah` - Lihat daftar wadah + link siap copas, atau `/wadah baru Nama #tag`\n" .
            "• `/kipapp` - Tarik laporan wadah bulanan (tanggal & link siap copas)\n" .
            "• `/belum` - Alokasikan kegiatan yang belum masuk wadah\n" .
            "• `/stempel` - Atur stempel foto (matikan jika kamera HP sudah ber-watermark)\n" .
            "• `/batal` - Batalkan mode input interaktif\n" .
            "• `/help` - Buka panduan ini\n\n" .
            "🏛️ _Akses Bukti Dukung Harian DINAMIT ({$this->getDailyActivitiesUrl()}) untuk mengunduh rekap Word/PDF atau menyalin ke Laporan Perjalanan Dinas (LPD)._";

        $bot->sendMessage(
            text: $text,
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown'
        );
    }

    /**
     * Handle command /stempel: Mengatur preferensi auto-stempel foto (on/off/posisi)
     */
    public function handleStempel(Nutgram $bot, ?string $mode = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $chatId = $bot->chatId();
        $arg = strtolower(trim($mode ?? ''));

        if (in_array($arg, ['off', 'mati', 'disable', 'nonaktif'])) {
            Cache::forever("tg_user_stamp_pref_{$user->id}", false);

            $bot->sendMessage(
                text: "🔕 *Auto-Stempel Foto Dinonaktifkan!*\n\n" .
                "Mulai sekarang, foto kegiatan yang Anda kirim ke bot *tidak akan dibakar stempel lagi* oleh sistem DINAMIT.\n\n" .
                "✅ *Anti Dobel Watermark:* Sangat cocok untuk Anda yang kameranya sudah memiliki watermark bawaan ponsel (seperti iQOO, Xiaomi, Samsung, Vivo) atau aplikasi Open Camera agar *foto tetap bersih dan tidak timbul watermark bertumpuk*.\n\n" .
                "💡 Ketik `/stempel on` kapan pun Anda ingin mengaktifkan stempel kembali.",
                chat_id: $chatId,
                parse_mode: 'Markdown'
            );
            return;
        }

        if (in_array($arg, ['on', 'aktif', 'enable', 'hidup'])) {
            Cache::forever("tg_user_stamp_pref_{$user->id}", true);

            $bot->sendMessage(
                text: "🔔 *Auto-Stempel Foto Diaktifkan!*\n\n" .
                "Setiap foto kegiatan yang Anda kirim ke bot akan otomatis dibubuhi stempel resmi BPS (koordinat GPS dan waktu WIB).\n\n" .
                "💡 Ketik `/stempel off` jika ingin mematikannya kembali.",
                chat_id: $chatId,
                parse_mode: 'Markdown'
            );
            return;
        }

        if (str_starts_with($arg, 'posisi') || in_array($arg, ['kanan-bawah', 'kiri-bawah', 'kiri-atas', 'kanan-atas', 'br', 'bl', 'tl', 'tr'])) {
            $pos = str_replace('posisi', '', $arg);
            $pos = trim($pos);

            $mappedPos = match ($pos) {
                'kiri-bawah', 'bl' => 'bottom-left',
                'kiri-atas', 'tl' => 'top-left',
                'kanan-atas', 'tr' => 'top-right',
                default => 'bottom-right',
            };

            $label = match ($mappedPos) {
                'bottom-left' => 'Pojok Kiri Bawah',
                'top-left' => 'Pojok Kiri Atas',
                'top-right' => 'Pojok Kanan Atas',
                default => 'Pojok Kanan Bawah (Standar Aman)',
            };

            Cache::forever("tg_user_stamp_pos_{$user->id}", $mappedPos);

            $bot->sendMessage(
                text: "📍 *Posisi Stempel Diperbarui!*\n\nPosisi stempel foto Anda sekarang: *{$label}*.\nStempel akan ditempatkan pada posisi ini sehingga tidak menimpa objek penting atau watermark ponsel Anda.",
                chat_id: $chatId,
                parse_mode: 'Markdown'
            );
            return;
        }

        // Tampilkan status & menu bantuan
        $isStamped = Cache::get("tg_user_stamp_pref_{$user->id}", true);
        $currentPos = Cache::get("tg_user_stamp_pos_{$user->id}", 'bottom-right');
        $posLabel = match ($currentPos) {
            'bottom-left' => 'Pojok Kiri Bawah',
            'top-left' => 'Pojok Kiri Atas',
            'top-right' => 'Pojok Kanan Atas',
            default => 'Pojok Kanan Bawah (Standar Aman)',
        };

        $statusBadge = $isStamped ? "🟢 *AKTIF* (Foto otomatis distempel)" : "🔴 *NONAKTIF* (Foto asli tanpa stempel)";

        $text = "⚙️ *Pengaturan Stempel Foto Bukti Dukung*\n\n" .
            "Pegawai: *" . $this->escapeMd($user->name) . "*\n" .
            "Status Stempel: {$statusBadge}\n" .
            "Posisi Stempel: *{$posLabel}*\n\n" .
            "📌 *Perintah Cepat:*\n" .
            "• `/stempel off` - Matikan stempel (cegah dobel watermark jika kamera HP sudah ber-watermark)\n" .
            "• `/stempel on` - Nyalakan stempel otomatis\n" .
            "• `/stempel posisi kanan-bawah` - Ubah posisi ke kanan bawah\n" .
            "• `/stempel posisi kiri-atas` - Ubah posisi ke kiri atas\n" .
            "• `/stempel posisi kanan-atas` - Ubah posisi ke kanan atas\n\n" .
            "💡 _Anda juga bisa menggunakan hashtag langsung pada caption foto: `#nostamp` untuk tanpa stempel, `#kiriatas`, `#kananatas`, atau `#kananbawah`._";

        $bot->sendMessage(
            text: $text,
            chat_id: $chatId,
            parse_mode: 'Markdown'
        );
    }

    /**
     * Handle pesan teks (catatan harian santai)
     */
    public function handleTextMessage(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $rawText = trim($bot->message()->text ?? '');
        if (empty($rawText) || str_starts_with($rawText, '/')) {
            return;
        }

        // 1. Cek jika user sedang dalam mode interaktif buat wadah baru
        if ($this->handlePendingWadahCreateInput($bot, $user, $rawText)) {
            return;
        }

        // 2. Cek jika user me-reply pesan bot hanya dengan #hashtag untuk menautkan wadah ke kegiatan asal
        $replyToMsgId = $bot->message()->reply_to_message?->message_id ?? null;
        if ($replyToMsgId && $this->isHashtagOnlyReply($rawText)) {
            $this->handleReplyHashtagAssignment($bot, $user, (int) $replyToMsgId, $rawText);
            return;
        }

        $loadingMsgId = $this->startLoadingState(
            bot: $bot,
            chatId: $bot->chatId(),
            action: ChatAction::TYPING,
            loadingText: "⏳ _Memproses catatan & memoles laporan..._"
        );

        // Parse tanggal kegiatan cerdas (hari ini atau backdate lampau)
        $activityDate = $this->resolveActivityDate($rawText);

        // Deteksi Surat Tugas HANYA jika pesan menyebutkan indikasi ST/surat tugas atau penugasan spesifik
        $activeSt = $this->resolveActiveSuratTugas($user, $activityDate, $rawText);

        // Auto-detect wadah KIPAPP jika ada hashtag (misal: #wilkerstat, #inovasi)
        $sharedReports = $this->resolveSharedWorkReports($user, $rawText);

        // Otomatis poles narasi dengan Gemini AI langsung saat diterima
        $formalContent = $rawText;
        try {
            $aiService = app(DailyActivityAiService::class);
            $formalContent = $aiService->formalize($rawText, [
                'user_name' => $user->name,
                'tanggal' => $activityDate->translatedFormat('d F Y'),
            ]);
        } catch (Throwable $e) {
            Log::warning('AI Polish direct error: ' . $e->getMessage());
        }

        // Cek apakah pesan menyebutkan rentang tanggal multi-hari (misal: "13 s.d. 16 oktober", "13-16 okt")
        $dateRange = $this->resolveActivityDateRange($rawText);
        if ($dateRange) {
            $period = CarbonPeriod::create($dateRange['start'], $dateRange['end']);
            $createdDates = [];

            DB::transaction(function () use ($period, $user, $rawText, $formalContent, $activeSt, $sharedReports, &$createdDates) {
                foreach ($period as $dt) {
                    if ($dt->isSaturday() || $dt->isSunday()) {
                        continue;
                    }

                    $act = DailyActivity::create([
                        'user_id' => $user->id,
                        'surat_tugas_id' => $activeSt?->id,
                        'shared_work_report_id' => $sharedReports->first()?->id,
                        'activity_date' => $dt->toDateString(),
                        'raw_content' => $rawText,
                        'ai_formal_content' => $formalContent,
                        'final_content' => $formalContent,
                        'status' => 'submitted',
                        'source' => 'telegram',
                    ]);

                    if ($sharedReports->isNotEmpty()) {
                        $act->sharedWorkReports()->sync($sharedReports->pluck('id'));
                    }

                    $createdDates[] = $dt->translatedFormat('l, d M Y');
                }
            });

            if (empty($createdDates)) {
                $this->editOrSendSafeMessage(
                    bot: $bot,
                    chatId: $bot->chatId(),
                    messageId: $loadingMsgId,
                    text: "⚠️ *Rentang tanggal yang dimasukkan hanya mencakup hari libur (Sabtu/Minggu).*\nTidak ada kegiatan yang dicatat."
                );
                return;
            }

            $listStr = implode("\n• ", $createdDates);
            $stBadge = $activeSt ? "\n🔖 *Terkait ST:* No. " . $this->escapeMd($activeSt->nomor_surat_tugas ?: 'DRAFT') : "";
            $wadahBadge = $sharedReports->isNotEmpty() ? "\n📁 *Wadah KIPAPP:* " . $this->escapeMd($sharedReports->pluck('title')->implode(', ')) : "";
            $safeRawText = $this->escapeMd($rawText);
            $safeFormalContent = $this->escapeMd($formalContent);

            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "🗓️ *Laporan Rentang Multi-Hari Berhasil Dibuat!* 🚀\n\n" .
                "📝 *Catatan:* \"{$safeRawText}\"\n" .
                "✨ *Narasi AI:* \"{$safeFormalContent}\"" .
                $stBadge . $wadahBadge . "\n\n" .
                "📅 *Tercatat untuk " . count($createdDates) . " hari kerja:*\n• {$listStr}\n\n" .
                "✅ _Semua kegiatan berhasil dicatat di DINAMIT._"
            );
            return;
        }

        // Cek jika ada foto/dokumen yang baru dikirim tanpa caption dalam 90 detik terakhir
        $recentActId = Cache::get("tg_recent_activity_{$user->id}");
        if ($recentActId) {
            $candidate = DailyActivity::find($recentActId);
            if ($candidate && $candidate->created_at->diffInSeconds(now(), true) <= 90 && ($candidate->raw_content === 'Dokumentasi kegiatan' || str_starts_with($candidate->raw_content, 'Dokumen kegiatan:'))) {
                $candidate->raw_content = $rawText;
                $candidate->ai_formal_content = $formalContent;
                $candidate->final_content = $formalContent;
                $candidate->activity_date = $activityDate;
                if ($activeSt) $candidate->surat_tugas_id = $activeSt->id;
                if ($sharedReports->isNotEmpty()) {
                    $candidate->shared_work_report_id = $sharedReports->first()->id;
                    $candidate->sharedWorkReports()->sync($sharedReports->pluck('id'));
                }
                $candidate->save();

                Cache::put("tg_recent_activity_{$user->id}", $candidate->id, 90);

                $totalAtt = $candidate->attachments()->count();
                $dateBadge = "\n📅 *Tanggal Kegiatan:* " . $candidate->activity_date->translatedFormat('l, d F Y') . (!$candidate->activity_date->isToday() ? " _(Backdate)_" : "");
                $safeRawText = $this->escapeMd($rawText);
                $safeFormalContent = $this->escapeMd($formalContent);

                $sent = $this->editOrSendSafeMessage(
                    bot: $bot,
                    chatId: $bot->chatId(),
                    messageId: $loadingMsgId,
                    text: "📝 *Catatan Berhasil Ditambahkan ke Bukti Dukung!* 🚀\n\n" .
                    "📝 *Catatan:* \"{$safeRawText}\"\n" .
                    "✨ *Narasi AI:* \"{$safeFormalContent}\"\n" .
                    "🖼️ *Lampiran Terkait:* {$totalAtt} berkas" .
                    $dateBadge . "\n\n" .
                    "✅ _Kegiatan diperbarui otomatis di DINAMIT._",
                    replyMarkup: $this->buildActivityReplyMarkup($user, $candidate)
                );
                $this->rememberBotActivityMessage($bot->chatId(), $sent, $candidate->id, $loadingMsgId);
                return;
            }
        }

        // Simpan kegiatan baru
        $activity = DailyActivity::create([
            'user_id' => $user->id,
            'surat_tugas_id' => $activeSt?->id,
            'shared_work_report_id' => $sharedReports->first()?->id,
            'activity_date' => $activityDate,
            'raw_content' => $rawText,
            'ai_formal_content' => $formalContent,
            'final_content' => $formalContent,
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        if ($sharedReports->isNotEmpty()) {
            $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
        }

        Cache::put("tg_recent_activity_{$user->id}", $activity->id, 90);

        $dateNotice = "📅 *Tanggal Kegiatan:* " . $activityDate->translatedFormat('l, d F Y');
        if (!$activityDate->isToday()) {
            $dateNotice .= " _(Backdate)_";
        }

        $stInfo = "";
        if ($activeSt) {
            $stNo = $this->escapeMd($activeSt->nomor_surat_tugas ?: 'DRAFT');
            $stTujuan = $this->escapeMd($activeSt->keperluan ?: $activeSt->tempat_tugas ?: 'Penugasan Lapangan');
            $stInfo = "\n🔖 *Terkait ST:* No. {$stNo} ({$stTujuan})";
        }

        $kipappInfo = "";
        if ($sharedReports->isNotEmpty()) {
            $wadahNames = $this->escapeMd($sharedReports->pluck('title')->implode(', '));
            $kipappInfo = "\n📁 *Wadah KIPAPP:* {$wadahNames}";
        }

        $safeRawText = $this->escapeMd($rawText);
        $safeFormalContent = $this->escapeMd($formalContent);

        $sent = $this->editOrSendSafeMessage(
            bot: $bot,
            chatId: $bot->chatId(),
            messageId: $loadingMsgId,
            text: "✅ *Kegiatan Berhasil Dicatat & Dipoles AI!*\n\n" .
            $dateNotice . "\n\n" .
            "📝 *Catatan Kasar:*\n_{$safeRawText}_\n\n" .
            "✨ *Narasi Laporan Formal (AI):*\n*\"{$safeFormalContent}\"*" .
            $stInfo . $kipappInfo . "\n\n" .
            "💡 _Kirim foto/dokumen jika ada. Laporan Anda sudah tersimpan otomatis di DINAMIT!_",
            replyMarkup: $this->buildActivityReplyMarkup($user, $activity)
        );
        $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id, $loadingMsgId);
    }

    /**
     * Handle foto masuk (single foto maupun album media group)
     */
    public function handlePhotoMessage(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $msg = $bot->message();
        $photos = $msg->photo;
        if (empty($photos)) return;

        // Ambil foto ukuran tertinggi (item terakhir di array photo Telegram)
        $photo = end($photos);
        $caption = trim($msg->caption ?? '');
        $mediaGroupId = $msg->media_group_id ?? null;

        $loadingMsgId = empty($mediaGroupId)
            ? $this->startLoadingState(
                bot: $bot,
                chatId: $bot->chatId(),
                action: ChatAction::UPLOAD_PHOTO,
                loadingText: "⏳ _Mengunduh foto, membaca GPS & memoles laporan..._"
            )
            : null;

        if (!empty($mediaGroupId)) {
            $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::UPLOAD_PHOTO);
        }

        // Download foto dari Telegram
        $file = null;
        try {
            $file = $bot->getFile($photo->file_id);
        } catch (Throwable $e) {
            Log::warning("Nutgram getFile photo error: " . $e->getMessage());
        }

        if (!$file || empty($file->file_path)) {
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Gagal membaca data file foto dari Telegram.",
                parseMode: null
            );
            return;
        }

        $ext = pathinfo($file->file_path, PATHINFO_EXTENSION) ?: 'jpg';
        $todayStr = Carbon::today()->format('Y-m-d');
        $fileName = 'activity_' . time() . '_' . uniqid() . '.' . $ext;
        $relativePath = "daily-activities/{$user->id}/{$todayStr}/{$fileName}";
        $fullPath = storage_path('app/public/' . $relativePath);

        $this->downloadTelegramFile($bot, $file, $fullPath);

        if (!file_exists($fullPath) || filesize($fullPath) === 0) {
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Gagal mengunduh foto dari server Telegram. Silakan coba kirim ulang.",
                parseMode: null
            );
            return;
        }

        $fileSize = filesize($fullPath);

        // Ekstraksi EXIF GPS dan Waktu Pengambilan
        $exifService = app(ImageExifExtractorService::class);
        $exifData = $exifService->extract($fullPath);

        // Parse tanggal kegiatan cerdas (dari caption atau tanggal EXIF foto asli)
        $activityDate = $this->resolveActivityDate($caption ?: '', $exifData['captured_at'] ?? null);

        // Kunci atomic lock jika media_group (album) untuk mencegah race condition antar foto
        $albumLock = null;
        if (!empty($mediaGroupId)) {
            try {
                $albumLock = Cache::lock("tg_album_{$bot->chatId()}_{$mediaGroupId}", 30);
                $albumLock->block(15);
            } catch (Throwable $e) {
                Log::warning('Album lock warning: ' . $e->getMessage());
            }
        }

        try {
            // Tentukan waktu foto: gunakan EXIF jika ada, atau waktu pesan Telegram saat dikirim (konversi ke WIB)
            $capturedAt = $exifData['captured_at'] ?? Carbon::createFromTimestamp($msg->date ?? time(), 'Asia/Jakarta')->setTimezone('Asia/Jakarta');

            // Tentukan koordinat: gunakan EXIF jika ada; jika kosong (kamera in-app Telegram), gunakan default kantor
            $officeCoords = $this->getOfficeCoordinates();
            $isDefaultOffice = false;

            if (!empty($exifData['latitude']) && !empty($exifData['longitude'])) {
                $latitude = $exifData['latitude'];
                $longitude = $exifData['longitude'];
            } else {
                $latitude = $officeCoords['latitude'];
                $longitude = $officeCoords['longitude'];
                $isDefaultOffice = true;
            }

            // Cek preferensi auto-stempel pengguna dan instruksi hashtag caption
            $userAutoStamp = Cache::get("tg_user_stamp_pref_{$user->id}", true);
            $noStampRequested = str_contains(strtolower($caption), '#nostamp')
                || str_contains(strtolower($caption), '#nowatermark')
                || str_contains(strtolower($caption), '#tanpastempel');

            $shouldStamp = $userAutoStamp && !$noStampRequested;

            // Posisi stempel: prioritaskan hashtag di caption, lalu preferensi user, fallback bottom-right
            $userPrefPos = Cache::get("tg_user_stamp_pos_{$user->id}", 'bottom-right');
            $stampPosition = $userPrefPos;

            if (str_contains(strtolower($caption), '#kiribawah') || str_contains(strtolower($caption), '#bl')) {
                $stampPosition = 'bottom-left';
            } elseif (str_contains(strtolower($caption), '#kiriatas') || str_contains(strtolower($caption), '#tl')) {
                $stampPosition = 'top-left';
            } elseif (str_contains(strtolower($caption), '#kananatas') || str_contains(strtolower($caption), '#tr')) {
                $stampPosition = 'top-right';
            } elseif (str_contains(strtolower($caption), '#kananbawah') || str_contains(strtolower($caption), '#br')) {
                $stampPosition = 'bottom-right';
            }

            // Siapkan narasi AI di luar transaksi DB agar lock transaksi singkat
            $preparedFormal = null;
            if (!empty($caption)) {
                try {
                    $aiService = app(DailyActivityAiService::class);
                    $preparedFormal = $aiService->formalize($caption, [
                        'user_name' => $user->name,
                        'tanggal' => $activityDate->translatedFormat('d F Y'),
                    ]);
                } catch (Throwable $e) {
                    Log::warning('AI Polish photo caption error: ' . $e->getMessage());
                }
            }

            // Terapkan watermark stempel fisik permanen ke file foto (PHP GD) jika diizinkan
            $watermarkSuccess = false;
            if ($shouldStamp) {
                try {
                    $watermarkService = app(PhotoWatermarkService::class);
                    $watermarkSuccess = $watermarkService->applyWatermark($fullPath, [
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'captured_at' => $capturedAt,
                        'caption' => !empty($caption) ? $caption : 'Dokumentasi kegiatan',
                        'office_name' => $officeCoords['name'] ?? 'BPS KABUPATEN DEMAK',
                        'position' => $stampPosition,
                    ]);
                    if ($watermarkSuccess) {
                        clearstatcache(true, $fullPath);
                        $fileSize = filesize($fullPath);
                    }
                } catch (Throwable $e) {
                    Log::warning('Gagal membakar watermark foto telegram: ' . $e->getMessage());
                }
            }

            $activity = null;
            $existingUpdate = null;

            DB::transaction(function () use (
                $bot,
                $user,
                $msg,
                $caption,
                $mediaGroupId,
                $exifData,
                $activityDate,
                $preparedFormal,
                $relativePath,
                $fileName,
                $fileSize,
                $watermarkSuccess,
                $shouldStamp,
                $stampPosition,
                $latitude,
                $longitude,
                $capturedAt,
                &$activity,
                &$existingUpdate
            ) {
                // Jika bagian dari media_group (album), cari kegiatan yang baru dibuat dengan media_group_id yang sama
                if (!empty($mediaGroupId)) {
                    $existingUpdate = TelegramUpdate::where('chat_id', $bot->chatId())
                        ->where('media_group_id', $mediaGroupId)
                        ->where('created_at', '>=', Carbon::now()->subMinutes(10))
                        ->latest()
                        ->first();

                    if ($existingUpdate && !empty($existingUpdate->payload['activity_id'])) {
                        $activity = DailyActivity::find($existingUpdate->payload['activity_id']);
                    }
                }

                // Jika bukan album atau belum ada, cek recent activity user dalam 90 detik terakhir
                if (!$activity) {
                    $recentActId = Cache::get("tg_recent_activity_{$user->id}");
                    if ($recentActId) {
                        $candidate = DailyActivity::find($recentActId);
                        if ($candidate && $candidate->created_at->diffInSeconds(now(), true) <= 90) {
                            if (empty($caption) || $candidate->raw_content === 'Dokumentasi kegiatan' || str_starts_with($candidate->raw_content, 'Dokumen kegiatan:')) {
                                $activity = $candidate;
                            }
                        }
                    }
                }

                // Jika activity sudah ada (foto ke-2 dst di album) dan ada caption baru
                if ($activity && !empty($caption)) {
                    $isOldDefault = empty($activity->raw_content) || $activity->raw_content === 'Dokumentasi kegiatan';
                    if ($isOldDefault || strlen($caption) > strlen($activity->raw_content)) {
                        $activity->raw_content = $caption;
                        $activity->activity_date = $this->resolveActivityDate($caption, $exifData['captured_at'] ?? null);

                        $formalContent = $preparedFormal ?: $caption;
                        $activity->ai_formal_content = $formalContent;
                        $activity->final_content = $formalContent;

                        $activeSt = $this->resolveActiveSuratTugas($user, $activity->activity_date, $caption);
                        if ($activeSt) {
                            $activity->surat_tugas_id = $activeSt->id;
                        }
                        $sharedReports = $this->resolveSharedWorkReports($user, $caption);
                        if ($sharedReports->isNotEmpty()) {
                            $activity->shared_work_report_id = $sharedReports->first()->id;
                            $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
                        }

                        $activity->save();
                    }
                }

                // Jika belum ada activity dari album, atau single photo
                if (!$activity) {
                    $rawContent = !empty($caption) ? $caption : 'Dokumentasi kegiatan';
                    $formalContent = !empty($caption) ? ($preparedFormal ?: $caption) : $rawContent;

                    $activeSt = $this->resolveActiveSuratTugas($user, $activityDate, $caption ?: '');
                    $sharedReports = $this->resolveSharedWorkReports($user, $caption ?: '');

                    $activity = DailyActivity::create([
                        'user_id' => $user->id,
                        'surat_tugas_id' => $activeSt?->id,
                        'shared_work_report_id' => $sharedReports->first()?->id,
                        'activity_date' => $activityDate,
                        'raw_content' => $rawContent,
                        'ai_formal_content' => $formalContent,
                        'final_content' => $formalContent,
                        'status' => 'submitted',
                        'source' => 'telegram',
                    ]);

                    if ($sharedReports->isNotEmpty()) {
                        $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
                    }

                    if (!empty($mediaGroupId)) {
                        $existingUpdate = TelegramUpdate::create([
                            'update_id' => $bot->updateId() ?? time(),
                            'chat_id' => $bot->chatId(),
                            'message_id' => $msg->message_id,
                            'media_group_id' => $mediaGroupId,
                            'payload' => ['activity_id' => $activity->id],
                            'processed_at' => Carbon::now(),
                        ]);
                    }
                }

                // Buat attachment: jika sengaja tidak distempel (misal kamera sudah ada watermark bawaan),
                // set is_stamped = true agar event booted model tidak membakar stempel otomatis di database
                DailyActivityAttachment::create([
                    'daily_activity_id' => $activity->id,
                    'file_path' => Str::limit($relativePath, 250, ''),
                    'file_name' => Str::limit($fileName, 240, ''),
                    'file_size' => $fileSize,
                    'mime_type' => 'image/jpeg',
                    'is_stamped' => $watermarkSuccess || !$shouldStamp,
                    'stamp_position' => $stampPosition,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'captured_at' => $capturedAt,
                    'caption' => $caption ?: null,
                ]);
            });

            Cache::put("tg_recent_activity_{$user->id}", $activity->id, 90);

            // Format data badge untuk pesan konfirmasi
            $totalPhotos = $activity->attachments()->count();

            $stBadge = "";
            if ($activity->suratTugas) {
                $stNo = $this->escapeMd($activity->suratTugas->nomor_surat_tugas ?: 'DRAFT');
                $stBadge = "\n🔖 *Terkait ST:* No. {$stNo}";
            }

            $kipappBadge = "";
            $allReports = $activity->sharedWorkReports;
            if ($allReports->isEmpty() && $activity->sharedWorkReport) {
                $allReports = collect([$activity->sharedWorkReport]);
            }
            if ($allReports->isNotEmpty()) {
                $wadahList = $this->escapeMd($allReports->pluck('title')->implode(', '));
                $kipappBadge = "\n📁 *Wadah KIPAPP:* {$wadahList}";
            }

            $gpsBadge = "";
            if (!$isDefaultOffice) {
                $gpsBadge = "\n📍 *GPS Terdeteksi:* `{$latitude}, {$longitude}`";
            } else {
                $safeOfficeName = $this->escapeMd($officeCoords['name'] ?? 'BPS Kabupaten Demak');
                $gpsBadge = "\n📍 *GPS:* `{$latitude}, {$longitude}` _(Default Kantor: {$safeOfficeName})_";
            }

            $timeBadge = "\n🕒 *Waktu:* " . $capturedAt->translatedFormat('d M Y H:i') . " WIB";

            $captionInfo = "";
            if (!empty($activity->raw_content) && $activity->raw_content !== 'Dokumentasi kegiatan') {
                $safeRaw = $this->escapeMd($activity->raw_content);
                $safeFinal = $this->escapeMd($activity->final_content);
                $captionInfo = "\n📝 *Catatan:* \"{$safeRaw}\"\n✨ *Narasi AI:* \"{$safeFinal}\"\n";
            } else {
                $safeFinal = $this->escapeMd($activity->final_content);
                $captionInfo = "\n📝 *Kegiatan:* {$safeFinal}\n";
            }

            $dateBadge = "\n📅 *Tanggal Kegiatan:* " . $activity->activity_date->translatedFormat('l, d F Y') . (!$activity->activity_date->isToday() ? " _(Backdate)_" : "");

            $stampBadge = $shouldStamp ? "" : "\n🛡️ *Watermark:* _Asli Kamera Bawaan (Anti Dobel Stempel)_";

            $responseMsgText = "📸 *Foto Berhasil Disimpan!*\n" .
                $captionInfo .
                "🖼️ *Lampiran:* {$totalPhotos} berkas" .
                $dateBadge .
                $stBadge .
                $kipappBadge .
                $gpsBadge .
                $timeBadge .
                $stampBadge . "\n\n" .
                "✅ _Tersimpan otomatis di bukti dukung DINAMIT._";

            $replyMarkup = $this->buildActivityReplyMarkup($user, $activity);

            if (empty($mediaGroupId)) {
                // Single photo: edit pesan loading menjadi konfirmasi akhir
                $sent = $this->editOrSendSafeMessage(
                    bot: $bot,
                    chatId: $bot->chatId(),
                    messageId: $loadingMsgId,
                    text: $responseMsgText,
                    replyMarkup: $replyMarkup
                );
                $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id, $loadingMsgId);
            } else {
                // Album (Media Group): Coba edit pesan sebelumnya agar update real-time
                $botMsgId = $existingUpdate?->payload['response_message_id'] ?? null;
                $edited = false;

                if ($botMsgId) {
                    try {
                        $this->editMessageSafe(
                            bot: $bot,
                            chatId: $bot->chatId(),
                            messageId: (int) $botMsgId,
                            text: $responseMsgText,
                            replyMarkup: $replyMarkup
                        );
                        Cache::put("tg_msg_act_{$bot->chatId()}_{$botMsgId}", $activity->id, now()->addDays(7));
                        $edited = true;
                    } catch (Throwable $e) {
                        Log::info("Nutgram editMessageText album note: " . $e->getMessage());
                    }
                }

                // Jika belum diedit (misal foto pertama dari album, atau editMessageText gagal):
                if (!$edited && $totalPhotos === 1) {
                    $sent = $this->sendSafeMessage(
                        bot: $bot,
                        text: $responseMsgText,
                        chatId: $bot->chatId(),
                        replyMarkup: $replyMarkup
                    );
                    $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id);
                    if ($sent && $existingUpdate) {
                        $payload = $existingUpdate->payload ?? [];
                        $payload['response_message_id'] = $sent->message_id;
                        $existingUpdate->update(['payload' => $payload]);
                    }
                } elseif (!$edited && $totalPhotos > 1) {
                    // Jika edit gagal dan foto bertambah, kirim notifikasi pembaruan lampiran
                    $sent = $this->sendSafeMessage(
                        bot: $bot,
                        text: $responseMsgText,
                        chatId: $bot->chatId(),
                        replyMarkup: $replyMarkup
                    );
                    $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id);
                    if ($sent && $existingUpdate) {
                        $payload = $existingUpdate->payload ?? [];
                        $payload['response_message_id'] = $sent->message_id;
                        $existingUpdate->update(['payload' => $payload]);
                    }
                }
            }
        } catch (Throwable $e) {
            Log::error('Telegram photo processing error: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'trace' => $e->getTraceAsString(),
            ]);
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Maaf, terjadi kendala sementara saat memproses foto Anda. Silakan coba kirim ulang beberapa saat lagi.",
                parseMode: null
            );
        } finally {
            if ($albumLock) {
                try {
                    $albumLock->release();
                } catch (Throwable $e) {
                    // Abaikan release exception
                }
            }
        }
    }

    /**
     * Handle pesan dokumen masuk (PDF, Word, Excel, berkas lampiran lainnya)
     */
    public function handleDocumentMessage(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $msg = $bot->message();
        $doc = $msg->document;
        if (!$doc || empty($doc->file_id)) return;

        $caption = trim($msg->caption ?? '');
        $mediaGroupId = $msg->media_group_id ?? null;
        $originalFileName = $doc->file_name ?? ('dokumen_' . time() . '.pdf');
        $mimeType = $doc->mime_type ?? 'application/pdf';

        $loadingMsgId = empty($mediaGroupId)
            ? $this->startLoadingState(
                bot: $bot,
                chatId: $bot->chatId(),
                action: ChatAction::UPLOAD_DOCUMENT,
                loadingText: "⏳ _Mengunduh dokumen & mencatat bukti dukung..._"
            )
            : null;

        if (!empty($mediaGroupId)) {
            $this->sendChatActionSafe($bot, $bot->chatId(), ChatAction::UPLOAD_DOCUMENT);
        }

        // Unduh berkas dokumen dari Telegram
        $file = null;
        try {
            $file = $bot->getFile($doc->file_id);
        } catch (Throwable $e) {
            Log::warning("Nutgram getFile document error: " . $e->getMessage());
        }

        if (!$file || empty($file->file_path)) {
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Gagal membaca berkas dokumen dari Telegram. File mungkin terlalu besar (maks 20MB oleh batasan Telegram Bot API).",
                parseMode: null
            );
            return;
        }

        $ext = pathinfo($originalFileName, PATHINFO_EXTENSION) ?: (pathinfo($file->file_path, PATHINFO_EXTENSION) ?: 'pdf');
        $todayStr = Carbon::today()->format('Y-m-d');
        $sanitizedName = Str::limit((string) preg_replace('/[^a-zA-Z0-9_\.-]/', '_', pathinfo($originalFileName, PATHINFO_FILENAME)), 120, '');
        $fileName = 'doc_' . time() . '_' . uniqid() . '_' . $sanitizedName . '.' . $ext;
        $relativePath = "daily-activities/{$user->id}/{$todayStr}/{$fileName}";
        $fullPath = storage_path('app/public/' . $relativePath);

        $this->downloadTelegramFile($bot, $file, $fullPath);

        if (!file_exists($fullPath) || filesize($fullPath) === 0) {
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Gagal mengunduh dokumen dari server Telegram. Silakan coba kirim ulang.",
                parseMode: null
            );
            return;
        }

        $fileSize = filesize($fullPath);
        $activityDate = $this->resolveActivityDate($caption ?: '');

        // Kunci atomic lock jika media_group (album dokumen)
        $albumLock = null;
        if (!empty($mediaGroupId)) {
            try {
                $albumLock = Cache::lock("tg_album_{$bot->chatId()}_{$mediaGroupId}", 30);
                $albumLock->block(15);
            } catch (Throwable $e) {
                Log::warning('Album document lock warning: ' . $e->getMessage());
            }
        }

        try {
            $preparedFormal = null;
            if (!empty($caption)) {
                try {
                    $aiService = app(DailyActivityAiService::class);
                    $preparedFormal = $aiService->formalize($caption, [
                        'user_name' => $user->name,
                        'tanggal' => $activityDate->translatedFormat('d F Y'),
                    ]);
                } catch (Throwable $e) {
                    Log::warning('AI Polish doc error: ' . $e->getMessage());
                }
            }

            $officeCoords = $this->getOfficeCoordinates();
            $capturedAt = Carbon::createFromTimestamp($msg->date ?? time(), 'Asia/Jakarta')->setTimezone('Asia/Jakarta');

            $activity = null;
            $existingUpdate = null;
            $isMergedWithExisting = false;

            DB::transaction(function () use (
                $bot,
                $user,
                $msg,
                $caption,
                $mediaGroupId,
                $originalFileName,
                $mimeType,
                $relativePath,
                $fileSize,
                $activityDate,
                $preparedFormal,
                $officeCoords,
                $capturedAt,
                &$activity,
                &$existingUpdate,
                &$isMergedWithExisting
            ) {
                // Jika bagian dari media_group (album dokumen)
                if (!empty($mediaGroupId)) {
                    $existingUpdate = TelegramUpdate::where('chat_id', $bot->chatId())
                        ->where('media_group_id', $mediaGroupId)
                        ->where('created_at', '>=', Carbon::now()->subMinutes(10))
                        ->latest()
                        ->first();

                    if ($existingUpdate && !empty($existingUpdate->payload['activity_id'])) {
                        $activity = DailyActivity::find($existingUpdate->payload['activity_id']);
                        if ($activity) $isMergedWithExisting = true;
                    }
                }

                // Jika bukan media_group atau belum ada, cek recent activity user dalam 90 detik terakhir
                if (!$activity) {
                    $recentActId = Cache::get("tg_recent_activity_{$user->id}");
                    if ($recentActId) {
                        $candidate = DailyActivity::find($recentActId);
                        if ($candidate && $candidate->created_at->diffInSeconds(now(), true) <= 90) {
                            if (empty($caption) || $candidate->raw_content === 'Dokumentasi kegiatan' || str_starts_with($candidate->raw_content, 'Dokumen kegiatan:')) {
                                $activity = $candidate;
                                $isMergedWithExisting = true;
                            }
                        }
                    }
                }

                // Jika activity sudah ada dan dokumen membawa caption baru
                if ($activity && !empty($caption)) {
                    $isOldDefault = empty($activity->raw_content) || $activity->raw_content === 'Dokumentasi kegiatan' || str_starts_with($activity->raw_content, 'Dokumen kegiatan:');
                    if ($isOldDefault || strlen($caption) > strlen($activity->raw_content)) {
                        $activity->raw_content = $caption;
                        $activity->activity_date = $this->resolveActivityDate($caption);

                        $formalContent = $preparedFormal ?: $caption;
                        $activity->ai_formal_content = $formalContent;
                        $activity->final_content = $formalContent;

                        $activeSt = $this->resolveActiveSuratTugas($user, $activity->activity_date, $caption);
                        if ($activeSt) {
                            $activity->surat_tugas_id = $activeSt->id;
                        }
                        $sharedReports = $this->resolveSharedWorkReports($user, $caption);
                        if ($sharedReports->isNotEmpty()) {
                            $activity->shared_work_report_id = $sharedReports->first()->id;
                            $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
                        }

                        $activity->save();
                    }
                }

                // Jika belum ada activity, buat baru khusus dokumen ini
                if (!$activity) {
                    $rawContent = !empty($caption) ? $caption : ('Dokumen kegiatan: ' . pathinfo($originalFileName, PATHINFO_FILENAME));
                    $formalContent = !empty($caption) ? ($preparedFormal ?: $caption) : $rawContent;

                    $activeSt = $this->resolveActiveSuratTugas($user, $activityDate, $caption ?: '');
                    $sharedReports = $this->resolveSharedWorkReports($user, $caption ?: '');

                    $activity = DailyActivity::create([
                        'user_id' => $user->id,
                        'surat_tugas_id' => $activeSt?->id,
                        'shared_work_report_id' => $sharedReports->first()?->id,
                        'activity_date' => $activityDate,
                        'raw_content' => $rawContent,
                        'ai_formal_content' => $formalContent,
                        'final_content' => $formalContent,
                        'status' => 'submitted',
                        'source' => 'telegram',
                    ]);

                    if ($sharedReports->isNotEmpty()) {
                        $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
                    }

                    if (!empty($mediaGroupId)) {
                        TelegramUpdate::create([
                            'update_id' => $bot->updateId() ?? time(),
                            'chat_id' => $bot->chatId(),
                            'message_id' => $msg->message_id,
                            'media_group_id' => $mediaGroupId,
                            'payload' => ['activity_id' => $activity->id],
                            'processed_at' => Carbon::now(),
                        ]);
                    }
                }

                DailyActivityAttachment::create([
                    'daily_activity_id' => $activity->id,
                    'file_path' => Str::limit($relativePath, 250, ''),
                    'file_name' => Str::limit($originalFileName, 240, ''),
                    'file_size' => $fileSize,
                    'mime_type' => Str::limit($mimeType, 64, ''),
                    'is_stamped' => true, // Dokumen PDF/Word siap dilampirkan tanpa stempel kamera
                    'latitude' => $officeCoords['latitude'],
                    'longitude' => $officeCoords['longitude'],
                    'captured_at' => $capturedAt,
                    'caption' => $caption ?: $originalFileName,
                ]);
            });

            // Simpan ke cache agar media selanjutnya dalam 90 detik otomatis bergabung
            Cache::put("tg_recent_activity_{$user->id}", $activity->id, 90);

            // Hitung total lampiran
            $totalAttachments = $activity->attachments()->count();

            $stBadge = "";
            if ($activity->suratTugas) {
                $stNo = $this->escapeMd($activity->suratTugas->nomor_surat_tugas ?: 'DRAFT');
                $stBadge = "\n🔖 *Terkait ST:* No. {$stNo}";
            }

            $kipappBadge = "";
            $allReports = $activity->sharedWorkReports;
            if ($allReports->isEmpty() && $activity->sharedWorkReport) {
                $allReports = collect([$activity->sharedWorkReport]);
            }
            if ($allReports->isNotEmpty()) {
                $wadahList = $this->escapeMd($allReports->pluck('title')->implode(', '));
                $kipappBadge = "\n📁 *Wadah KIPAPP:* {$wadahList}";
            }

            $dateBadge = "\n📅 *Tanggal Kegiatan:* " . $activity->activity_date->translatedFormat('l, d F Y') . (!$activity->activity_date->isToday() ? " _(Backdate)_" : "");

            $captionInfo = "";
            if (!empty($activity->raw_content) && !str_starts_with($activity->raw_content, 'Dokumen kegiatan:')) {
                $safeRaw = $this->escapeMd($activity->raw_content);
                $safeFinal = $this->escapeMd($activity->final_content);
                $captionInfo = "\n📝 *Catatan:* \"{$safeRaw}\"\n✨ *Narasi AI:* \"{$safeFinal}\"\n";
            } else {
                $safeFinal = $this->escapeMd($activity->final_content);
                $captionInfo = "\n📝 *Kegiatan:* {$safeFinal}\n";
            }

            $headerTitle = $isMergedWithExisting
                ? "📎 *Dokumen Berhasil Ditambahkan ke Bukti Dukung!*"
                : "📄 *Dokumen Berhasil Disimpan!*";

            $safeFileName = $this->escapeInlineCode($originalFileName);
            $responseMsgText = "{$headerTitle}\n" .
                $captionInfo .
                "📎 *Nama Berkas:* `{$safeFileName}`\n" .
                "🖼️ *Total Lampiran:* {$totalAttachments} berkas" .
                $dateBadge .
                $stBadge .
                $kipappBadge . "\n\n" .
                "✅ _Tersimpan otomatis di bukti dukung DINAMIT._";

            $sent = $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: $responseMsgText,
                replyMarkup: $this->buildActivityReplyMarkup($user, $activity)
            );
            $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id, $loadingMsgId);

        } catch (Throwable $e) {
            Log::error('Telegram document processing error: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'trace' => $e->getTraceAsString(),
            ]);
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Maaf, terjadi kendala sementara saat memproses dokumen Anda. Silakan coba kirim ulang beberapa saat lagi.",
                parseMode: null
            );
        } finally {
            if ($albumLock) {
                try {
                    $albumLock->release();
                } catch (Throwable $e) {
                    // Abaikan release exception
                }
            }
        }
    }

    /**
     * Handle pesan suara / voice note dan audio langsung dari lapangan.
     */
    public function handleVoiceMessage(Nutgram $bot): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $msg = $bot->message();
        $voice = $msg->voice ?? $msg->audio;
        if (!$voice || empty($voice->file_id)) return;

        $bot->sendChatAction(ChatAction::RECORD_VOICE);

        // Download file suara dari Telegram
        $file = $bot->getFile($voice->file_id);
        if (!$file || empty($file->file_path)) {
            $bot->sendMessage(text: "⚠️ Gagal membaca berkas pesan suara dari Telegram.", chat_id: $bot->chatId());
            return;
        }

        $ext = pathinfo($file->file_path, PATHINFO_EXTENSION) ?: 'ogg';
        $tempPath = storage_path('app/temp_voice_' . time() . '_' . uniqid() . '.' . $ext);

        $downloaded = $this->downloadTelegramFile($bot, $file, $tempPath);

        if (!$downloaded || !file_exists($tempPath)) {
            $bot->sendMessage(text: "⚠️ Gagal mengunduh berkas audio dari Telegram.", chat_id: $bot->chatId());
            return;
        }

        $loadingMsgId = null;
        try {
            $loadingMsgId = $this->startLoadingState(
                bot: $bot,
                chatId: $bot->chatId(),
                action: ChatAction::TYPING,
                loadingText: "🎙️ _Mendengarkan rekaman suara & memoles laporan dengan Gemini AI..._"
            );

            $aiService = app(DailyActivityAiService::class);
            $mimeType = str_contains($ext, 'mp3') ? 'audio/mp3' : 'audio/ogg';
            $aiResult = $aiService->formalizeAudio($tempPath, $mimeType, [
                'user_name' => $user->name,
                'tanggal' => Carbon::today()->translatedFormat('d F Y'),
            ]);

            $rawTranscript = $aiResult['raw_transcript'];
            $formalContent = $aiResult['formal_content'];

            // Deteksi Tanggal, ST dan Wadah KIPAPP
            $combinedText = $rawTranscript . " " . ($msg->caption ?? '');
            $activityDate = $this->resolveActivityDate($combinedText);
            $activeSt = $this->resolveActiveSuratTugas($user, $activityDate, $combinedText);
            $sharedReports = $this->resolveSharedWorkReports($user, $combinedText);

            $activity = DailyActivity::create([
                'user_id' => $user->id,
                'surat_tugas_id' => $activeSt?->id,
                'shared_work_report_id' => $sharedReports->first()?->id,
                'activity_date' => $activityDate,
                'raw_content' => '[Pesan Suara] ' . $rawTranscript,
                'ai_formal_content' => $formalContent,
                'final_content' => $formalContent,
                'status' => 'submitted',
                'source' => 'telegram_voice',
            ]);

            if ($sharedReports->isNotEmpty()) {
                $activity->sharedWorkReports()->sync($sharedReports->pluck('id'));
            }

            $dateNotice = "📅 *Tanggal Kegiatan:* " . $activityDate->translatedFormat('l, d F Y') . (!$activityDate->isToday() ? " _(Backdate)_" : "");

            $stInfo = "";
            if ($activeSt) {
                $stNo = $this->escapeMd($activeSt->nomor_surat_tugas ?: 'DRAFT');
                $stInfo = "\n🔖 *Terkait ST:* No. {$stNo}";
            }

            $kipappInfo = "";
            if ($sharedReports->isNotEmpty()) {
                $wadahNames = $this->escapeMd($sharedReports->pluck('title')->implode(', '));
                $kipappInfo = "\n📁 *Wadah KIPAPP:* {$wadahNames}";
            }

            $safeTranscript = $this->escapeMd($rawTranscript);
            $safeFormalContent = $this->escapeMd($formalContent);

            $sent = $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "🎙️ *Laporan Suara Berhasil Dicatat!*\n\n" .
                $dateNotice . "\n\n" .
                "🗣️ *Transkrip Ucapan:*\n_{$safeTranscript}_\n\n" .
                "✨ *Narasi Laporan Formal (AI):*\n*\"{$safeFormalContent}\"*" .
                $stInfo . $kipappInfo . "\n\n" .
                "✅ _Laporan kinerja harian Anda sudah otomatis tersimpan di DINAMIT!_",
                replyMarkup: $this->buildActivityReplyMarkup($user, $activity)
            );
            $this->rememberBotActivityMessage($bot->chatId(), $sent, $activity->id, $loadingMsgId);
        } catch (Throwable $e) {
            Log::error("Voice processing error: " . $e->getMessage());
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Terjadi kendala saat memproses rekaman suara dengan AI: " . $e->getMessage() . "\n\nSilakan kirimkan laporan dalam bentuk teks atau coba lagi.",
                parseMode: null
            );
        } finally {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Handle callback query inline button (Poles dengan AI)
     */
    public function handleAiPolishCallback(Nutgram $bot): void
    {
        $callbackData = $bot->callbackQuery()->data ?? '';
        if (!str_starts_with($callbackData, 'ai_polish:')) {
            return;
        }

        $activityId = (int) substr($callbackData, 10);
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        $activity = DailyActivity::where('id', $activityId)->where('user_id', $user->id)->first();
        if (!$activity) {
            $bot->answerCallbackQuery(text: 'Kegiatan tidak ditemukan atau sudah dihapus.');
            return;
        }

        $bot->answerCallbackQuery(text: 'Sedang memoles narasi dengan Gemini AI...');

        $loadingMsgId = $this->startLoadingState(
            bot: $bot,
            chatId: $bot->chatId(),
            action: ChatAction::TYPING,
            loadingText: "⏳ _Memoles ulang narasi dengan Gemini AI..._"
        );

        try {
            $aiService = app(DailyActivityAiService::class);
            $formalized = $aiService->formalize($activity->raw_content, [
                'user_name' => $user->name,
                'tanggal' => $activity->activity_date->translatedFormat('d F Y'),
            ]);

            $activity->update([
                'ai_formal_content' => $formalized,
                'final_content' => $formalized,
            ]);

            $safeFormalized = $this->escapeMd($formalized);

            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "✨ *Narasi Berhasil Dipoles AI:*\n\n" .
                "\"{$safeFormalized}\"\n\n" .
                "✅ _Telah diperbarui pada laporan bukti dukung DINAMIT._"
            );
        } catch (Throwable $e) {
            Log::error('AI Polish Error via Telegram: ' . $e->getMessage());
            $this->editOrSendSafeMessage(
                bot: $bot,
                chatId: $bot->chatId(),
                messageId: $loadingMsgId,
                text: "⚠️ Gagal memoles narasi dengan AI: " . $e->getMessage(),
                parseMode: null
            );
        }
    }

    /**
     * Handle callback query tombol cepat pilih wadah untuk sebuah kegiatan (wadah_assign:{activityId}:{reportId})
     */
    public function handleWadahAssignCallback(Nutgram $bot, ?string $activityId = null, ?string $reportId = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if ($activityId === null || $reportId === null) {
            $data = $bot->callbackQuery()?->data ?? '';
            if (preg_match('/^wadah_assign:(\d+):(\d+)$/', $data, $m)) {
                $activityId = $m[1];
                $reportId = $m[2];
            }
        }

        $result = $this->wadahService()->assignWadahToActivity($user, (int) $activityId, (int) $reportId);
        if (!$result) {
            $bot->answerCallbackQuery(
                text: 'Kegiatan atau wadah tidak ditemukan / bukan milik akun Anda.',
                show_alert: true
            );
            return;
        }

        /** @var DailyActivity $activity */
        $activity = $result['activity'];
        /** @var SharedWorkReport $report */
        $report = $result['report'];
        $selectedIds = $activity->sharedWorkReports->pluck('id')->all();

        $bot->answerCallbackQuery(text: "✅ Masuk ke wadah {$report->title}");

        $cbMsg = $bot->callbackQuery()?->message;
        if ($cbMsg && !empty($cbMsg->message_id)) {
            $showAll = $this->isWadahKeyboardExpanded($user->id, $activity->id, $cbMsg);
            $updatedKeyboard = $this->wadahService()->buildWadahQuickKeyboard($user, $activity->id, $selectedIds, $showAll);
            try {
                $bot->editMessageReplyMarkup(
                    chat_id: $bot->chatId(),
                    message_id: (int) $cbMsg->message_id,
                    reply_markup: $updatedKeyboard
                );
            } catch (Throwable $e) {
                Log::info('Update keyboard wadah_assign skipped: ' . $e->getMessage());
            }
        }
    }

    /**
     * Handle callback query tombol "Tampilkan Semua" / "Ringkas" daftar wadah (wadah_more:{activityId}:{expand})
     */
    public function handleWadahMoreCallback(Nutgram $bot, ?string $activityId = null, ?string $expand = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if ($activityId === null || $expand === null) {
            $data = $bot->callbackQuery()?->data ?? '';
            if (preg_match('/^wadah_more:(\d+):([01])$/', $data, $m)) {
                $activityId = $m[1];
                $expand = $m[2];
            }
        }

        $activity = DailyActivity::query()
            ->where('id', (int) $activityId)
            ->where('user_id', $user->id)
            ->with('sharedWorkReports')
            ->first();

        if (!$activity) {
            $bot->answerCallbackQuery(
                text: 'Kegiatan tidak ditemukan atau bukan milik akun Anda.',
                show_alert: true
            );
            return;
        }

        $showAll = $expand === '1';
        $cacheKey = "tg_wadah_more_{$user->id}_{$activity->id}";
        if ($showAll) {
            Cache::put($cacheKey, true, now()->addHours(2));
        } else {
            Cache::forget($cacheKey);
        }

        $selectedIds = $activity->sharedWorkReports->pluck('id')->all();
        $updatedKeyboard = $this->wadahService()->buildWadahQuickKeyboard($user, $activity->id, $selectedIds, $showAll);

        $bot->answerCallbackQuery(
            text: $showAll ? 'Menampilkan semua wadah KIPAPP' : 'Menampilkan 6 wadah terbaru'
        );

        $cbMsg = $bot->callbackQuery()?->message;
        if ($cbMsg && !empty($cbMsg->message_id)) {
            try {
                $bot->editMessageReplyMarkup(
                    chat_id: $bot->chatId(),
                    message_id: (int) $cbMsg->message_id,
                    reply_markup: $updatedKeyboard
                );
            } catch (Throwable $e) {
                Log::info('Update keyboard wadah_more skipped: ' . $e->getMessage());
            }
        }
    }

    protected function isWadahKeyboardExpanded(int $userId, int $activityId, mixed $cbMsg): bool
    {
        if (Cache::get("tg_wadah_more_{$userId}_{$activityId}", false)) {
            return true;
        }

        $rows = $cbMsg?->reply_markup?->inline_keyboard ?? [];
        foreach ($rows as $row) {
            foreach ($row as $button) {
                if (($button->callback_data ?? null) === "wadah_more:{$activityId}:0") {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Handle callback query tombol "➕ Buat Wadah Baru" (wadah_new:{activityId})
     */
    public function handleWadahNewCallback(Nutgram $bot, ?string $activityId = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if ($activityId === null) {
            $data = $bot->callbackQuery()?->data ?? '';
            if (preg_match('/^wadah_new:(\d+)$/', $data, $m)) {
                $activityId = $m[1];
            }
        }

        $actId = (int) ($activityId ?? 0);
        Cache::put("tg_wadah_create_state_{$user->id}", ['activity_id' => $actId], now()->addMinutes(10));

        $bot->answerCallbackQuery(text: 'Ketik nama wadah baru Anda...');

        $extra = $actId > 0
            ? "\n\n_Setelah dibuat, kegiatan terkait akan otomatis dimasukkan ke wadah ini._"
            : '';

        $bot->sendMessage(
            text: "➕ *Buat Wadah KIPAPP Baru*\n\n"
                . "Silakan ketik *Nama Butir Kegiatan KIPAPP* yang ingin dibuat (boleh langsung sertakan `#hashtag`, contoh: `Pengolahan Data Sakernas #sakernas`)."
                . $extra
                . "\n\nKetik `/batal` untuk membatalkan.",
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown'
        );
    }

    /**
     * Handle callback query pilih kegiatan dari /belum (wadah_pick_act:{activityId})
     */
    public function handleWadahPickActivityCallback(Nutgram $bot, ?string $activityId = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if ($activityId === null) {
            $data = $bot->callbackQuery()?->data ?? '';
            if (preg_match('/^wadah_pick_act:(\d+)$/', $data, $m)) {
                $activityId = $m[1];
            }
        }

        $activity = DailyActivity::query()
            ->where('id', (int) $activityId)
            ->where('user_id', $user->id)
            ->with('sharedWorkReports')
            ->first();

        if (!$activity) {
            $bot->answerCallbackQuery(text: 'Kegiatan tidak ditemukan.', show_alert: true);
            return;
        }

        $bot->answerCallbackQuery(text: 'Pilih wadah KIPAPP untuk kegiatan ini');

        $tgl = $activity->activity_date ? Carbon::parse($activity->activity_date)->locale('id')->translatedFormat('l, d F Y') : '-';
        $narasi = $this->wadahService()->escapeMarkdown(Str::limit($activity->final_content ?: $activity->raw_content, 180));
        $selectedIds = $activity->sharedWorkReports->pluck('id')->all();

        $bot->sendMessage(
            text: "📁 *Pilih Wadah KIPAPP*\n\n"
                . "📅 *Tanggal:* {$tgl}\n"
                . "📝 *Kegiatan:* {$narasi}\n\n"
                . "_Tap tombol wadah di bawah untuk menautkannya:_",
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown',
            reply_markup: $this->wadahService()->buildWadahQuickKeyboard($user, $activity->id, $selectedIds)
        );
    }

    /**
     * Handle callback query navigasi bulan pada laporan /kipapp (wadah_kipapp_month:{ym})
     */
    public function handleKipappMonthCallback(Nutgram $bot, ?string $ym = null): void
    {
        $user = $this->getAuthenticatedUser($bot);
        if (!$user) return;

        if ($ym === null) {
            $data = $bot->callbackQuery()?->data ?? '';
            if (preg_match('/^wadah_kipapp_month:(.+)$/', $data, $m)) {
                $ym = $m[1];
            }
        }

        $month = $this->parseMonthArgument($ym);
        $payload = $this->buildKipappMonthPayload($user, $month);

        $bot->answerCallbackQuery(text: 'Menampilkan ' . $month->translatedFormat('F Y'));

        $cbMsg = $bot->callbackQuery()?->message;
        if ($cbMsg && !empty($cbMsg->message_id)) {
            try {
                $bot->editMessageText(
                    text: $payload['text'],
                    chat_id: $bot->chatId(),
                    message_id: (int) $cbMsg->message_id,
                    parse_mode: 'Markdown',
                    reply_markup: $payload['keyboard']
                );
                return;
            } catch (Throwable $e) {
                Log::info('Edit message kipapp month skipped: ' . $e->getMessage());
            }
        }

        $bot->sendMessage(
            text: $payload['text'],
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown',
            reply_markup: $payload['keyboard']
        );
    }

    protected function wadahService(): TelegramWadahService
    {
        return app(TelegramWadahService::class);
    }

    protected function escapeMd(?string $text): string
    {
        return $this->wadahService()->escapeMarkdown((string) $text);
    }

    protected function escapeInlineCode(?string $text): string
    {
        return str_replace('`', "'", (string) $text);
    }

    protected function isMarkdownParseException(Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'parse entities')
            || str_contains($msg, "can't find end of the entity");
    }

    protected function downloadTelegramFile(Nutgram $bot, mixed $file, string $fullPath): bool
    {
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $downloaded = false;
        try {
            $downloaded = (bool) $bot->downloadFile($file, $fullPath);
        } catch (Throwable $e) {
            Log::warning('Nutgram downloadFile error: ' . $e->getMessage());
        }

        if (!$downloaded || !file_exists($fullPath) || filesize($fullPath) === 0) {
            $token = config('nutgram.token');
            if (is_string($token) && $token !== '' && !empty($file->file_path)) {
                $fileUrl = "https://api.telegram.org/file/bot{$token}/" . $file->file_path;
                $fileContents = @file_get_contents($fileUrl);
                if ($fileContents) {
                    file_put_contents($fullPath, $fileContents);
                    $downloaded = true;
                }
            }
        }

        return $downloaded && file_exists($fullPath) && filesize($fullPath) > 0;
    }

    protected function stripMarkdownForPlainFallback(string $text): string
    {
        $unescaped = str_replace(['\\_', '\\*', '\\`', '\\['], ['_', '*', '`', '['], $text);

        return str_replace(['*', '_', '`'], '', $unescaped);
    }

    protected function sendSafeMessage(
        Nutgram $bot,
        string $text,
        int|string $chatId,
        ?string $parseMode = 'Markdown',
        mixed $replyMarkup = null,
    ): mixed {
        try {
            return $bot->sendMessage(
                text: $text,
                chat_id: $chatId,
                parse_mode: $parseMode,
                reply_markup: $replyMarkup
            );
        } catch (Throwable $e) {
            if ($parseMode !== null && $this->isMarkdownParseException($e)) {
                Log::warning('Telegram Markdown parse fallback triggered on sendMessage: ' . $e->getMessage());

                return $bot->sendMessage(
                    text: $this->stripMarkdownForPlainFallback($text),
                    chat_id: $chatId,
                    parse_mode: null,
                    reply_markup: $replyMarkup
                );
            }

            throw $e;
        }
    }

    protected function editMessageSafe(
        Nutgram $bot,
        int|string $chatId,
        int $messageId,
        string $text,
        ?string $parseMode = 'Markdown',
        mixed $replyMarkup = null,
    ): mixed {
        try {
            return $bot->editMessageText(
                text: $text,
                chat_id: $chatId,
                message_id: $messageId,
                parse_mode: $parseMode,
                reply_markup: $replyMarkup
            );
        } catch (Throwable $e) {
            if ($parseMode !== null && $this->isMarkdownParseException($e)) {
                Log::warning('Telegram Markdown parse fallback triggered on editMessageText: ' . $e->getMessage());

                return $bot->editMessageText(
                    text: $this->stripMarkdownForPlainFallback($text),
                    chat_id: $chatId,
                    message_id: $messageId,
                    parse_mode: null,
                    reply_markup: $replyMarkup
                );
            }

            throw $e;
        }
    }

    protected function editOrSendSafeMessage(
        Nutgram $bot,
        int|string $chatId,
        ?int $messageId,
        string $text,
        ?string $parseMode = 'Markdown',
        mixed $replyMarkup = null,
    ): mixed {
        if ($messageId) {
            try {
                $edited = $this->editMessageSafe(
                    bot: $bot,
                    chatId: $chatId,
                    messageId: $messageId,
                    text: $text,
                    parseMode: $parseMode,
                    replyMarkup: $replyMarkup
                );

                if (is_object($edited) && property_exists($edited, 'message_id')) {
                    $edited->message_id = $messageId;
                }

                return $edited;
            } catch (Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'message is not modified')) {
                    return null;
                }

                Log::info('Telegram editOrSend fallback to sendMessage: ' . $e->getMessage());
            }
        }

        return $this->sendSafeMessage(
            bot: $bot,
            text: $text,
            chatId: $chatId,
            parseMode: $parseMode,
            replyMarkup: $replyMarkup
        );
    }

    protected function sendChatActionSafe(Nutgram $bot, int|string $chatId, ChatAction $action): void
    {
        try {
            $bot->sendChatAction(action: $action, chat_id: $chatId);
        } catch (Throwable $e) {
            Log::info('Telegram sendChatAction skipped: ' . $e->getMessage());
        }
    }

    protected function startLoadingState(
        Nutgram $bot,
        int|string $chatId,
        ChatAction $action,
        string $loadingText,
    ): ?int {
        $loadingMsgId = null;

        try {
            $loadingMsg = $this->sendSafeMessage(
                bot: $bot,
                text: $loadingText,
                chatId: $chatId
            );
            $loadingMsgId = $this->resolveMessageId($loadingMsg);
        } catch (Throwable $e) {
            Log::info('Telegram loading placeholder skipped: ' . $e->getMessage());
        }

        $this->sendChatActionSafe($bot, $chatId, $action);

        return $loadingMsgId;
    }

    protected function resolveMessageId(mixed $messageOrResult, ?int $fallbackId = null): ?int
    {
        if (is_object($messageOrResult) && !empty($messageOrResult->message_id)) {
            return (int) $messageOrResult->message_id;
        }

        return $fallbackId;
    }

    protected function rememberBotActivityMessage(
        int|string $chatId,
        mixed $sentMessage,
        int $activityId,
        ?int $fallbackMessageId = null,
    ): void {
        $messageId = $this->resolveMessageId($sentMessage, $fallbackMessageId);
        if ($messageId) {
            Cache::put("tg_msg_act_{$chatId}_{$messageId}", $activityId, now()->addDays(7));
        }
    }

    protected function buildActivityReplyMarkup(User $user, DailyActivity $activity): ?InlineKeyboardMarkup
    {
        $hasWadah = $activity->sharedWorkReports()->exists() || !empty($activity->shared_work_report_id);
        if ($hasWadah) {
            return null;
        }

        return $this->wadahService()->buildWadahQuickKeyboard($user, $activity->id);
    }

    protected function isHashtagOnlyReply(string $text): bool
    {
        return (bool) preg_match('/^(#[a-zA-Z0-9_\-]+\s*)+$/', trim($text));
    }

    protected function handlePendingWadahCreateInput(Nutgram $bot, User $user, string $rawText): bool
    {
        $cacheKey = "tg_wadah_create_state_{$user->id}";
        $state = Cache::get($cacheKey);
        if (!is_array($state)) {
            return false;
        }

        if (strtolower(trim($rawText)) === 'batal') {
            Cache::forget($cacheKey);
            $bot->sendMessage(
                text: "❌ Pembuatan wadah KIPAPP baru dibatalkan.",
                chat_id: $bot->chatId()
            );
            return true;
        }

        $parsed = $this->wadahService()->parseCreateCommandArgs($rawText);
        if ($parsed['title'] === '') {
            $bot->sendMessage(
                text: "⚠️ Nama wadah tidak boleh kosong. Ketik nama wadah KIPAPP atau `/batal`.",
                chat_id: $bot->chatId(),
                parse_mode: 'Markdown'
            );
            return true;
        }

        $report = $this->wadahService()->createWadah($user, $parsed['title'], $parsed['tag']);
        Cache::forget($cacheKey);

        $linkedActivity = null;
        $actId = (int) ($state['activity_id'] ?? 0);
        if ($actId > 0) {
            $linked = $this->wadahService()->assignWadahToActivity($user, $actId, $report->id);
            $linkedActivity = $linked['activity'] ?? null;
        }

        $this->sendWadahCreatedReply($bot, $report, $linkedActivity);
        return true;
    }

    protected function handleReplyHashtagAssignment(Nutgram $bot, User $user, int $replyToMsgId, string $rawText): void
    {
        $targetActivityId = Cache::get("tg_msg_act_{$bot->chatId()}_{$replyToMsgId}");
        if (!$targetActivityId) {
            $bot->sendMessage(
                text: "⚠️ Pesan yang di-reply tidak tertaut ke catatan kegiatan.\n\nGunakan `/belum` untuk memilih kegiatan & wadahnya lewat tombol cepat.",
                chat_id: $bot->chatId(),
                parse_mode: 'Markdown'
            );
            return;
        }

        $reports = $this->resolveSharedWorkReports($user, $rawText);
        if ($reports->isEmpty()) {
            $bot->sendMessage(
                text: "⚠️ Wadah dengan hashtag tersebut tidak ditemukan di akun Anda.\n\nKetik `/wadah` untuk melihat daftar hashtag Anda, atau `/wadah baru Nama Wadah #hashtag` untuk membuatnya.",
                chat_id: $bot->chatId(),
                parse_mode: 'Markdown'
            );
            return;
        }

        $updated = $this->wadahService()->attachHashtagsToActivity($user, (int) $targetActivityId, $reports);
        if (!$updated) {
            $bot->sendMessage(
                text: "⚠️ Kegiatan tidak ditemukan atau bukan milik akun Anda.",
                chat_id: $bot->chatId()
            );
            return;
        }

        $wadahNames = $reports->pluck('title')->map(fn ($t) => $this->wadahService()->escapeMarkdown($t))->implode(', ');
        $tgl = $updated->activity_date ? $updated->activity_date->locale('id')->translatedFormat('l, d F Y') : '-';

        $bot->sendMessage(
            text: "✅ *Berhasil Ditambahkan ke Wadah KIPAPP!*\n\n"
                . "📅 *Tanggal:* {$tgl}\n"
                . "📁 *Wadah:* {$wadahNames}",
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown'
        );
    }

    protected function sendWadahCreatedReply(Nutgram $bot, SharedWorkReport $report, ?DailyActivity $linkedActivity = null): void
    {
        $url = route('shared-work-report.show', ['uuid' => $report->uuid]);
        $title = $this->wadahService()->escapeMarkdown($report->title);
        $tag = $this->wadahService()->escapeMarkdown($report->tag_slug ?: 'kegiatan');

        $linkedLine = '';
        if ($linkedActivity) {
            $tgl = $linkedActivity->activity_date ? $linkedActivity->activity_date->locale('id')->translatedFormat('d M Y') : '-';
            $linkedLine = "\n📎 *Kegiatan tertaut otomatis:* {$tgl}";
        }

        $bot->sendMessage(
            text: "✅ *Wadah KIPAPP Baru Berhasil Dibuat!*\n\n"
                . "📁 *Nama Wadah:* {$title}\n"
                . "🏷️ *Hashtag Bot:* `#{$tag}`\n"
                . "🔗 *Tautan Publik (Tap untuk Salin):*\n`{$url}`"
                . $linkedLine . "\n\n"
                . "💡 _Kirim kegiatan dengan `#{$tag}` atau gunakan tombol cepat untuk memasukkannya ke wadah ini._",
            chat_id: $bot->chatId(),
            parse_mode: 'Markdown'
        );
    }

    /**
     * @return array{text: string, keyboard: InlineKeyboardMarkup}
     */
    protected function buildKipappMonthPayload(User $user, Carbon $month): array
    {
        $text = $this->wadahService()->formatMonthlyWadahMessage($user, $month);
        $prev = $month->copy()->subMonthNoOverflow();
        $next = $month->copy()->addMonthNoOverflow();

        $markup = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    text: '◀️ ' . $prev->translatedFormat('M Y'),
                    callback_data: 'wadah_kipapp_month:' . $prev->format('Y-m')
                ),
                InlineKeyboardButton::make(
                    text: $next->translatedFormat('M Y') . ' ▶️',
                    callback_data: 'wadah_kipapp_month:' . $next->format('Y-m')
                )
            )
            ->addRow(
                InlineKeyboardButton::make(
                    text: '➕ Buat Wadah Baru',
                    callback_data: 'wadah_new:0'
                )
            );

        return [
            'text' => $text,
            'keyboard' => $markup,
        ];
    }

    public function parseMonthArgument(?string $arg): Carbon
    {
        $trimmed = trim((string) $arg);
        $today = Carbon::today()->locale('id')->startOfMonth();
        if ($trimmed === '') {
            return $today;
        }

        if (preg_match('/^(\d{4})[-\/\s](\d{1,2})$/', $trimmed, $m)) {
            $year = (int) $m[1];
            $month = max(1, min(12, (int) $m[2]));
            return Carbon::create($year, $month, 1)->locale('id')->startOfMonth();
        }

        if (preg_match('/^(\d{1,2})[-\/\s](\d{4})$/', $trimmed, $m)) {
            $month = max(1, min(12, (int) $m[1]));
            $year = (int) $m[2];
            return Carbon::create($year, $month, 1)->locale('id')->startOfMonth();
        }

        $indoMonths = [
            'jan' => 1, 'januari' => 1,
            'feb' => 2, 'februari' => 2,
            'mar' => 3, 'maret' => 3,
            'apr' => 4, 'april' => 4,
            'mei' => 5,
            'jun' => 6, 'juni' => 6,
            'jul' => 7, 'juli' => 7,
            'agu' => 8, 'ags' => 8, 'agustus' => 8,
            'sep' => 9, 'sept' => 9, 'september' => 9,
            'okt' => 10, 'oktober' => 10,
            'nov' => 11, 'november' => 11,
            'des' => 12, 'desember' => 12,
        ];

        $lower = strtolower($trimmed);
        foreach ($indoMonths as $name => $num) {
            if (str_contains($lower, $name)) {
                $year = preg_match('/\b(20\d{2})\b/', $lower, $ym) ? (int) $ym[1] : (int) $today->year;
                return Carbon::create($year, $num, 1)->locale('id')->startOfMonth();
            }
        }

        return $today;
    }

    /**
     * Deteksi Surat Tugas aktif pegawai.
     * Hanya mengaitkan jika pesan menyebutkan indikasi 'st' atau 'surat tugas', atau nomor spesifik,
     * untuk mencegah pekerjaan rutin tersambung ke random surat tugas.
     */
    /**
     * Resolusi Surat Tugas aktif:
     * Default SELALU KOSONG (null) sesuai alur kedinasan BPS.
     * Pekerjaan harian yang dikirim via Telegram default-nya adalah kegiatan rutin/internal kantor non-surat tugas.
     * Surat Tugas hanya akan dikaitkan jika user secara EKSPLISIT menyertakan tag nomor ST (misal: #st4467 atau #st:4467).
     */
    public function resolveActiveSuratTugas(User $user, Carbon $date, string $text = ''): ?SuratTugas
    {
        if (empty($text)) {
            return null;
        }

        // Hanya deteksi jika ada hashtag eksplisit dengan nomor ST, misal: #st4467, #st:4467, #st-4467
        if (preg_match('/#st[:\s_-]?(\d{3,})/i', $text, $matches)) {
            $stNumber = $matches[1];
            return SuratTugas::where('user_id', $user->id)
                ->where(function ($q) use ($stNumber) {
                    $q->where('id', $stNumber)
                      ->orWhere('nomor_surat', 'like', "%{$stNumber}%");
                })
                ->where('status', '!=', 'rejected')
                ->first();
        }

        return null;
    }

    /**
     * Verifikasi user terdaftar via Telegram chat_id
     */
    protected function getAuthenticatedUser(Nutgram $bot): ?User
    {
        $chatId = $bot->chatId();
        $user = User::where('telegram_chat_id', (string) $chatId)->first();

        if (!$user) {
            $dailyActivitiesUrl = $this->getDailyActivitiesUrl();
            $bot->sendMessage(
                text: "⚠️ *Akun Belum Terhubung*\n" .
                "Silakan login ke DINAMIT, buka menu *Bukti Dukung Harian*, lalu klik tombol *Hubungkan Telegram 📱* untuk mulai mencatat.\n\n" .
                "🔗 *Buka langsung:* {$dailyActivitiesUrl}",
                chat_id: $chatId,
                parse_mode: 'Markdown',
                reply_markup: $this->buildDinamitLinkKeyboard()
            );
            return null;
        }

        return $user;
    }

    protected function getDailyActivitiesUrl(): string
    {
        return route('filament.admin.resources.daily-activities.index');
    }

    protected function buildDinamitLinkKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    text: '🔗 Buka Bukti Dukung Harian DINAMIT',
                    url: $this->getDailyActivitiesUrl()
                )
            );
    }

    /**
     * Dapatkan koordinat kantor default BPS Demak dari SystemSettings atau fallback.
     */
    public function getOfficeCoordinates(): array
    {
        try {
            $settings = app(SystemSettings::class);
            if (!empty($settings->default_office_lat) && !empty($settings->default_office_lng) && $settings->default_office_lat != 0) {
                return [
                    'latitude' => round((float) $settings->default_office_lat, 8),
                    'longitude' => round((float) $settings->default_office_lng, 8),
                    'name' => $settings->default_office_name ?? 'BPS Kabupaten Demak',
                ];
            }
        } catch (Throwable $e) {
            // ignore
        }

        return [
            'latitude' => -6.894561,
            'longitude' => 110.637492,
            'name' => 'BPS Kabupaten Demak',
        ];
    }

    /**
     * Deteksi dan kaitkan satu atau beberapa wadah KIPAPP berdasarkan semua hashtag (#wilkerstat, #inovasi, dsb).
     */
    protected function resolveSharedWorkReports(User $user, string $text): Collection
    {
        if (empty($text)) {
            return collect();
        }

        $reports = collect();
        if (preg_match_all('/#([a-zA-Z0-9_\-]+)/', $text, $matches)) {
            foreach ($matches[1] as $tag) {
                $slug = Str::slug($tag);
                if (empty($slug)) continue;

                $found = SharedWorkReport::where('user_id', $user->id)
                    ->where('is_active', true)
                    ->where(function ($q) use ($slug) {
                        $q->where('tag_slug', $slug)
                          ->orWhere('title', 'like', "%{$slug}%");
                    })
                    ->latest()
                    ->first();

                if ($found && !$reports->contains('id', $found->id)) {
                    $reports->push($found);
                }
            }
        }

        return $reports;
    }

    /**
     * Backward-compatible helper untuk mengambil wadah pertama.
     */
    protected function resolveSharedWorkReport(User $user, string $text): ?SharedWorkReport
    {
        return $this->resolveSharedWorkReports($user, $text)->first();
    }

    /**
     * Deteksi apakah teks menyebutkan rentang tanggal (misal: "13 s.d. 16 oktober", "13-16 okt", "28 okt s.d. 2 nov")
     * @return array{start: Carbon, end: Carbon}|null
     */
    public function resolveActivityDateRange(string $text): ?array
    {
        $lower = strtolower(trim($text));

        $monthMap = [
            'januari' => 1, 'jan' => 1, 'january' => 1,
            'februari' => 2, 'feb' => 2, 'february' => 2,
            'maret' => 3, 'mar' => 3, 'march' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'jun' => 6, 'june' => 6,
            'juli' => 7, 'jul' => 7, 'july' => 7,
            'agustus' => 8, 'agu' => 8, 'ags' => 8, 'agust' => 8, 'august' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'sept' => 9,
            'oktober' => 10, 'okt' => 10, 'october' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11, 'nopember' => 11, 'nop' => 11,
            'desember' => 12, 'des' => 12, 'december' => 12, 'dec' => 12,
        ];
        $monthPattern = implode('|', array_keys($monthMap));

        // 1. Rentang beda bulan: "28 oktober s.d. 2 november 2026", "28 okt - 2 nov"
        if (preg_match('/(?:tgl\.?|tanggal)?\s*(\d{1,2})[\s\-\.\/]+(' . $monthPattern . ')(?:[\s\-\.\/]+(\d{4}))?\s*(?:-|s\/d|s\.d\.|sampai|sd|dan|&)\s*(?:tgl\.?|tanggal)?\s*(\d{1,2})[\s\-\.\/]+(' . $monthPattern . ')(?:[\s\-\.\/]+(\d{4}))?/i', $lower, $m)) {
            $startDay = (int) $m[1];
            $startMonth = $monthMap[strtolower($m[2])] ?? null;
            $startYear = !empty($m[3]) ? (int) $m[3] : (!empty($m[6]) ? (int) $m[6] : (int) date('Y'));

            $endDay = (int) $m[4];
            $endMonth = $monthMap[strtolower($m[5])] ?? null;
            $endYear = !empty($m[6]) ? (int) $m[6] : (int) date('Y');

            if ($startMonth && $endMonth && checkdate($startMonth, $startDay, $startYear) && checkdate($endMonth, $endDay, $endYear)) {
                $start = Carbon::createFromDate($startYear, $startMonth, $startDay)->startOfDay();
                $end = Carbon::createFromDate($endYear, $endMonth, $endDay)->startOfDay();

                if ($start->gt($end)) {
                    [$start, $end] = [$end, $start];
                }

                $diffDays = (int) round($start->diffInDays($end, true));
                if ($diffDays >= 1 && $diffDays <= 60) {
                    return ['start' => $start, 'end' => $end];
                }
            }
        }

        // 2. Rentang satu bulan: "13 s.d. 16 oktober 2026", "13 - 16 oktober", "13 dan 14 okt", "13 sd 16 okt"
        if (preg_match('/(?:tgl\.?|tanggal)?\s*(\d{1,2})\s*(?:-|s\/d|s\.d\.|sampai|sd|dan|&)\s*(?:tgl\.?|tanggal)?\s*(\d{1,2})[\s\-\.\/]+(' . $monthPattern . ')(?:[\s\-\.\/]+(\d{4}))?/i', $lower, $m)) {
            $startDay = (int) $m[1];
            $endDay = (int) $m[2];
            $month = $monthMap[strtolower($m[3])] ?? null;
            $year = !empty($m[4]) ? (int) $m[4] : (int) date('Y');

            if ($month && checkdate($month, $startDay, $year) && checkdate($month, $endDay, $year)) {
                $start = Carbon::createFromDate($year, $month, min($startDay, $endDay))->startOfDay();
                $end = Carbon::createFromDate($year, $month, max($startDay, $endDay))->startOfDay();

                $diffDays = (int) round($start->diffInDays($end, true));
                if ($diffDays >= 1 && $diffDays <= 31) {
                    return ['start' => $start, 'end' => $end];
                }
            }
        }

        return null;
    }

    /**
     * Parse tanggal kegiatan secara cerdas (Natural Date Parsing):
     * - Mendukung kata relatif: "kemarin", "kemarin lusa", "X hari yang lalu"
     * - Mendukung rentang tanggal: "13 dan 14 oktober", "13-14 okt"
     * - Mendukung pola nama bulan Indo/Inggris: "28 Oktober", "tgl 5 mei 2026", "28 okt", "13-okt"
     * - Mendukung pola numerik: "28/10", "28-10-2026", "28.10.2026"
     * - Mendukung pola hanya tanggal: "tgl 13", "tanggal 14"
     * - Deteksi AI pintar dengan Gemini jika format bahasa alami belum tercover regex
     * - Fallback ke metadata EXIF foto jika foto diambil di hari lampau
     * - Default ke Carbon::today()
     */
    public function resolveActivityDate(string $text, ?Carbon $exifCapturedAt = null): Carbon
    {
        $lower = strtolower(trim($text));

        // 1. Relatif: kemarin lusa
        if (preg_match('/\bkemarin\s+lusa\b/i', $lower)) {
            return Carbon::yesterday()->subDay()->startOfDay();
        }

        // 2. Relatif: kemarin
        if (preg_match('/\bkemarin\b/i', $lower)) {
            return Carbon::yesterday()->startOfDay();
        }

        // 3. Relatif: (\d+) hari (yang) lalu
        if (preg_match('/(\d+)\s*(?:hari|hr)\s*(?:yang\s*)?lalu/i', $lower, $m)) {
            $days = (int) $m[1];
            if ($days > 0 && $days <= 365) {
                return Carbon::today()->subDays($days)->startOfDay();
            }
        }

        // 4. Pola Nama Bulan Indonesia & Inggris (Lengkap dan Singkatan)
        $monthMap = [
            'januari' => 1, 'jan' => 1, 'january' => 1,
            'februari' => 2, 'feb' => 2, 'february' => 2,
            'maret' => 3, 'mar' => 3, 'march' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'jun' => 6, 'june' => 6,
            'juli' => 7, 'jul' => 7, 'july' => 7,
            'agustus' => 8, 'agu' => 8, 'ags' => 8, 'agust' => 8, 'august' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'sept' => 9,
            'oktober' => 10, 'okt' => 10, 'october' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11, 'nopember' => 11, 'nop' => 11,
            'desember' => 12, 'des' => 12, 'december' => 12, 'dec' => 12,
        ];
        $monthPattern = implode('|', array_keys($monthMap));

        // 4a. Pola Rentang Tanggal: "13 dan 14 oktober", "13 - 14 oktober", "13 s/d 14 okt"
        if (preg_match('/(?:tgl\.?|tanggal)?\s*(\d{1,2})\s*(?:-|s\/d|sampai|dan|&)\s*(\d{1,2})[\s\-\.\/]+(' . $monthPattern . ')(?:[\s\-\.\/]+(\d{4}))?/i', $lower, $m)) {
            $day = (int) $m[1];
            $month = $monthMap[strtolower($m[3])] ?? null;
            $year = !empty($m[4]) ? (int) $m[4] : (int) date('Y');

            if ($month && checkdate($month, $day, $year)) {
                return Carbon::createFromDate($year, $month, $day)->startOfDay();
            }
        }

        // 4b. Pola Tanggal + Bulan: "13 oktober", "tgl 13 okt", "13-okt", "13.oktober.2026", "tanggal: 14 oktober"
        if (preg_match('/(?:tgl\.?|tanggal)?\s*(\d{1,2})[\s\-\.\/]+(' . $monthPattern . ')(?:[\s\-\.\/]+(\d{4}))?/i', $lower, $m)) {
            $day = (int) $m[1];
            $month = $monthMap[strtolower($m[2])] ?? null;
            $year = !empty($m[3]) ? (int) $m[3] : (int) date('Y');

            if ($month && checkdate($month, $day, $year)) {
                return Carbon::createFromDate($year, $month, $day)->startOfDay();
            }
        }

        // 4c. Pola Terbalik: "oktober 13", "bulan oktober tgl 13"
        if (preg_match('/(' . $monthPattern . ')[\s\-\.\/]+(?:tgl\.?|tanggal)?\s*(\d{1,2})(?:[\s\-\.\/]+(\d{4}))?/i', $lower, $m)) {
            $day = (int) $m[2];
            $month = $monthMap[strtolower($m[1])] ?? null;
            $year = !empty($m[3]) ? (int) $m[3] : (int) date('Y');

            if ($month && checkdate($month, $day, $year)) {
                return Carbon::createFromDate($year, $month, $day)->startOfDay();
            }
        }

        // 5. Pola Numerik: "28/10", "28/10/2026", "28-10-2026", "28.10.2026"
        if (preg_match('/(?:tgl\.?|tanggal)?\s*(\d{1,2})[\/\-\.](\d{1,2})(?:[\/\-\.](\d{2,4}))?/i', $lower, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $rawYear = !empty($m[3]) ? (int) $m[3] : (int) date('Y');
            $year = ($rawYear < 100) ? (2000 + $rawYear) : $rawYear;

            if ($month >= 1 && $month <= 12 && $day >= 1 && $day <= 31 && checkdate($month, $day, $year)) {
                return Carbon::createFromDate($year, $month, $day)->startOfDay();
            }
        }

        // 5b. Pola Hanya Tanggal: "tgl 13", "tanggal 14"
        if (preg_match('/\b(?:tgl\.?|tanggal)\s*(\d{1,2})\b/i', $lower, $m)) {
            $day = (int) $m[1];
            if ($day >= 1 && $day <= 31) {
                $today = Carbon::today();
                $targetMonth = ($day <= $today->day) ? $today->month : $today->copy()->subMonth()->month;
                $targetYear = ($day <= $today->day) ? $today->year : $today->copy()->subMonth()->year;
                if (checkdate($targetMonth, $day, $targetYear)) {
                    return Carbon::createFromDate($targetYear, $targetMonth, $day)->startOfDay();
                }
            }
        }

        // 6. Coba deteksi cerdas dengan Gemini AI jika teks memiliki indikasi penyebutan waktu
        if (!empty($lower) && preg_match('/(?:tgl|tanggal|bulan|hari|kemarin|lalu|senin|selasa|rabu|kamis|jumat|sabtu|minggu|\d{1,2})/i', $lower)) {
            try {
                $aiDate = app(DailyActivityAiService::class)->extractDateFromText($text);
                if ($aiDate instanceof Carbon) {
                    return $aiDate;
                }
            } catch (Throwable $e) {}
        }

        // 7. Fallback EXIF metadata foto jika diambil sebelum hari ini (backdate foto asli)
        if ($exifCapturedAt instanceof Carbon && $exifCapturedAt->lt(Carbon::today())) {
            return $exifCapturedAt->copy()->startOfDay();
        }

        return Carbon::today();
    }
}
