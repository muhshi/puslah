<?php

use App\Telegram\Handlers\DailyActivityTelegramHandler;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\MessageType;

/** @var SergiX44\Nutgram\Nutgram $bot */

$handler = app(DailyActivityTelegramHandler::class);

// Command /start dan /start {token}
$bot->onCommand('start {token}', [$handler, 'handleStart'])
    ->description('Mulai bot atau hubungkan dengan akun DINAMIT');

$bot->onCommand('start', [$handler, 'handleStart'])
    ->description('Mulai bot Bukti Dukung DINAMIT');

// Command /today
$bot->onCommand('today', [$handler, 'handleToday'])
    ->description('Lihat daftar kegiatan dan bukti dukung hari ini');

// Command /rekap
$bot->onCommand('rekap', [$handler, 'handleRekap'])
    ->description('Lihat rekapan capaian hari kerja dan tanggal kosong bulan ini');

// Command /kipapp (laporan wadah KIPAPP bulanan beserta tanggal & link)
$bot->onCommand('kipapp {monthArg}', [$handler, 'handleKipapp'])
    ->where('monthArg', '.*')
    ->description('Laporan wadah KIPAPP per bulan (contoh: /kipapp 11-2026)');

$bot->onCommand('kipapp', [$handler, 'handleKipapp'])
    ->description('Tarik laporan wadah KIPAPP bulan ini (tanggal & link siap copas)');

// Command /wadah (lihat atau buat wadah KIPAPP langsung dari Telegram)
$bot->onCommand('wadah {args}', [$handler, 'handleWadah'])
    ->where('args', '.*')
    ->description('Buat wadah KIPAPP baru (/wadah baru Nama #hashtag)');

$bot->onCommand('wadah', [$handler, 'handleWadah'])
    ->description('Lihat daftar wadah KIPAPP dan tautan publik Anda');

// Command /belum (alokasi kegiatan yang belum masuk wadah)
$bot->onCommand('belum', [$handler, 'handleBelum'])
    ->description('Alokasikan kegiatan yang belum masuk wadah KIPAPP');

// Command /batal (batalkan mode input interaktif)
$bot->onCommand('batal', [$handler, 'handleBatal'])
    ->description('Batalkan input pembuatan wadah yang sedang berjalan');

// Command /stempel dan /stempel {mode}
$bot->onCommand('stempel {mode}', [$handler, 'handleStempel'])
    ->description('Atur preferensi stempel foto: on, off, atau posisi');

$bot->onCommand('stempel', [$handler, 'handleStempel'])
    ->description('Cek status preferensi stempel watermark foto');

// Command /help
$bot->onCommand('help', [$handler, 'handleHelp'])
    ->description('Panduan interaktif penggunaan bot');

// Handling pesan teks
$bot->onMessageType(MessageType::TEXT, [$handler, 'handleTextMessage']);

// Handling pesan foto
$bot->onMessageType(MessageType::PHOTO, [$handler, 'handlePhotoMessage']);

// Handling pesan dokumen (PDF, Word, Excel, dll)
$bot->onMessageType(MessageType::DOCUMENT, [$handler, 'handleDocumentMessage']);

// Handling pesan suara (Voice Note & Audio)
$bot->onMessageType(MessageType::VOICE, [$handler, 'handleVoiceMessage']);
$bot->onMessageType(MessageType::AUDIO, [$handler, 'handleVoiceMessage']);

// Handling callback query (AI Polish & Wadah KIPAPP)
$bot->onCallbackQueryData('ai_polish:{id}', [$handler, 'handleAiPolishCallback']);
$bot->onCallbackQueryData('wadah_assign:{activityId}:{reportId}', [$handler, 'handleWadahAssignCallback']);
$bot->onCallbackQueryData('wadah_more:{activityId}:{expand}', [$handler, 'handleWadahMoreCallback']);
$bot->onCallbackQueryData('wadah_new:{activityId}', [$handler, 'handleWadahNewCallback']);
$bot->onCallbackQueryData('wadah_pick_act:{activityId}', [$handler, 'handleWadahPickActivityCallback']);
$bot->onCallbackQueryData('wadah_kipapp_month:{ym}', [$handler, 'handleKipappMonthCallback']);
