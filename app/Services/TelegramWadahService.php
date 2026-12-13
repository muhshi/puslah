<?php

namespace App\Services;

use App\Models\DailyActivity;
use App\Models\SharedWorkReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class TelegramWadahService
{
    /**
     * Ambil daftar seluruh wadah KIPAPP aktif milik user, urut terbaru.
     *
     * @return Collection<int, SharedWorkReport>
     */
    public function listUserWadah(User $user): Collection
    {
        return SharedWorkReport::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->latest()
            ->get();
    }

    /**
     * Parse argumen pembuatan wadah dari teks perintah, misal:
     * "baru Pengolahan Peta Wilkerstat #wilkerstat".
     *
     * @return array{title: string, tag: ?string}
     */
    public function parseCreateCommandArgs(string $input): array
    {
        $cleaned = trim($input);
        $cleaned = (string) preg_replace('/^(baru|buat|add)\s+/i', '', $cleaned);

        $tag = null;
        if (preg_match('/#([a-zA-Z0-9_\-]+)/', $cleaned, $matches)) {
            $slug = Str::slug($matches[1]);
            $tag = $slug !== '' ? $slug : null;
            $cleaned = (string) preg_replace('/#[a-zA-Z0-9_\-]+/', '', $cleaned, 1);
        }

        $title = trim((string) preg_replace('/\s+/', ' ', $cleaned));

        return [
            'title' => $title,
            'tag' => $tag,
        ];
    }

    /**
     * Buat wadah KIPAPP baru khusus milik user dengan tag_slug unik per user.
     */
    public function createWadah(User $user, string $title, ?string $rawTag = null): SharedWorkReport
    {
        $cleanTitle = trim($title);
        $baseSource = filled($rawTag) ? ltrim(trim((string) $rawTag), '#') : $cleanTitle;
        $baseSlug = Str::slug($baseSource);
        if ($baseSlug === '') {
            $baseSlug = 'wadah';
        }
        $baseSlug = Str::limit($baseSlug, 55, '');

        $slug = $baseSlug;
        $suffix = 2;
        while (
            SharedWorkReport::query()
                ->where('user_id', $user->id)
                ->where('tag_slug', $slug)
                ->exists()
        ) {
            $slug = Str::limit($baseSlug, 55, '') . '-' . $suffix;
            $suffix++;
        }

        return SharedWorkReport::create([
            'user_id' => $user->id,
            'title' => $cleanTitle,
            'tag_slug' => $slug,
            'is_active' => true,
            'activity_ids' => [],
        ]);
    }

    /**
     * Tautkan kegiatan milik user ke wadah milik user (verifikasi kepemilikan ketat).
     *
     * @return array{activity: DailyActivity, report: SharedWorkReport}|null
     */
    public function assignWadahToActivity(User $user, int $activityId, int $reportId): ?array
    {
        $activity = DailyActivity::query()
            ->where('id', $activityId)
            ->where('user_id', $user->id)
            ->first();

        $report = SharedWorkReport::query()
            ->where('id', $reportId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if (! $activity || ! $report) {
            return null;
        }

        $activity->sharedWorkReports()->syncWithoutDetaching([$report->id]);
        if (empty($activity->shared_work_report_id)) {
            $activity->shared_work_report_id = $report->id;
            $activity->save();
        }

        return [
            'activity' => $activity->fresh('sharedWorkReports'),
            'report' => $report,
        ];
    }

    /**
     * Tautkan koleksi wadah milik user ke kegiatan tertentu (tanpa menghapus wadah yang sudah ada).
     *
     * @param  Collection<int, SharedWorkReport>  $reports
     */
    public function attachHashtagsToActivity(User $user, int $activityId, Collection $reports): ?DailyActivity
    {
        $activity = DailyActivity::query()
            ->where('id', $activityId)
            ->where('user_id', $user->id)
            ->first();

        if (! $activity || $reports->isEmpty()) {
            return null;
        }

        $ownedIds = $reports
            ->filter(fn (SharedWorkReport $r) => (int) $r->user_id === (int) $user->id)
            ->pluck('id')
            ->all();

        if ($ownedIds === []) {
            return null;
        }

        $activity->sharedWorkReports()->syncWithoutDetaching($ownedIds);
        if (empty($activity->shared_work_report_id)) {
            $activity->shared_work_report_id = $ownedIds[0];
            $activity->save();
        }

        return $activity->fresh('sharedWorkReports');
    }

    /**
     * Ambil kegiatan terbaru milik user yang belum dimasukkan ke wadah KIPAPP mana pun.
     *
     * @return Collection<int, DailyActivity>
     */
    public function getUnassignedActivities(User $user, int $limit = 8): Collection
    {
        return DailyActivity::query()
            ->where('user_id', $user->id)
            ->whereDoesntHave('sharedWorkReports')
            ->whereNull('shared_work_report_id')
            ->orderByDesc('activity_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Susun ringkasan wadah KIPAPP aktif milik user beserta tanggal-tanggal kegiatan pada bulan tertentu.
     *
     * @return array{
     *     month_label: string,
     *     month_ym: string,
     *     wadahs: array<int, array{
     *         id: int,
     *         title: string,
     *         tag_slug: string,
     *         url: string,
     *         date_labels: array<int, string>,
     *         date_count: int,
     *         activity_count: int,
     *     }>,
     *     unassigned_count: int,
     *     unassigned_dates: array<int, string>,
     * }
     */
    public function buildMonthlyWadahSummary(User $user, Carbon $month): array
    {
        $monthId = $month->copy()->locale('id');
        $startOfMonth = $monthId->copy()->startOfMonth()->toDateString();
        $endOfMonth = $monthId->copy()->endOfMonth()->toDateString();

        $wadahItems = [];
        foreach ($this->listUserWadah($user) as $report) {
            $datesRaw = $report->activitiesQuery()
                ->whereBetween('activity_date', [$startOfMonth, $endOfMonth])
                ->whereNotNull('activity_date')
                ->orderBy('activity_date', 'asc')
                ->pluck('activity_date');

            $actCount = $datesRaw->count();
            if ($actCount === 0) {
                continue;
            }

            $uniqueLabels = $datesRaw
                ->map(fn ($d) => Carbon::parse($d)->locale('id')->startOfDay())
                ->unique(fn (Carbon $d) => $d->toDateString())
                ->map(fn (Carbon $d) => $d->translatedFormat('d M'))
                ->values()
                ->all();

            $wadahItems[] = [
                'id' => $report->id,
                'title' => $report->title,
                'tag_slug' => $report->tag_slug ?: 'kegiatan',
                'url' => route('shared-work-report.show', ['uuid' => $report->uuid]),
                'date_labels' => $uniqueLabels,
                'date_count' => count($uniqueLabels),
                'activity_count' => $actCount,
            ];
        }

        $unassignedRaw = DailyActivity::query()
            ->where('user_id', $user->id)
            ->whereBetween('activity_date', [$startOfMonth, $endOfMonth])
            ->whereDoesntHave('sharedWorkReports')
            ->whereNull('shared_work_report_id')
            ->orderBy('activity_date', 'asc')
            ->pluck('activity_date');

        $unassignedDates = $unassignedRaw
            ->filter()
            ->map(fn ($d) => Carbon::parse($d)->locale('id')->startOfDay())
            ->unique(fn (Carbon $d) => $d->toDateString())
            ->map(fn (Carbon $d) => $d->translatedFormat('d M'))
            ->values()
            ->all();

        return [
            'month_label' => $monthId->translatedFormat('F Y'),
            'month_ym' => $monthId->format('Y-m'),
            'wadahs' => $wadahItems,
            'unassigned_count' => $unassignedRaw->count(),
            'unassigned_dates' => $unassignedDates,
        ];
    }

    /**
     * Buat inline keyboard pilih wadah 1-klik untuk satu kegiatan (callback_data <= 64 byte).
     * Awalnya tampilkan maksimal 6 wadah terbaru, disertai tombol "Tampilkan Semua" bila wadah > 6.
     *
     * @param  array<int, int>  $selectedReportIds
     */
    public function buildWadahQuickKeyboard(
        User $user,
        int $activityId,
        array $selectedReportIds = [],
        bool $showAll = false,
    ): InlineKeyboardMarkup {
        $initialLimit = 6;
        $maxExpanded = 96; // Batas aman inline keyboard Telegram (maks 100 tombol)

        $allReports = $this->listUserWadah($user);
        $totalCount = $allReports->count();
        $reports = $showAll ? $allReports->take($maxExpanded) : $allReports->take($initialLimit);

        $markup = InlineKeyboardMarkup::make();

        $row = [];
        foreach ($reports as $rep) {
            $isSelected = in_array($rep->id, $selectedReportIds, true);
            $tagLabel = $rep->tag_slug ? '#' . $rep->tag_slug : Str::limit($rep->title, 18);
            $btnLabel = ($isSelected ? '✅ ' : '📁 ') . Str::limit($tagLabel, 22);

            $row[] = InlineKeyboardButton::make(
                text: $btnLabel,
                callback_data: "wadah_assign:{$activityId}:{$rep->id}"
            );

            if (count($row) === 2) {
                $markup->addRow(...$row);
                $row = [];
            }
        }

        if ($row !== []) {
            $markup->addRow(...$row);
        }

        if ($totalCount > $initialLimit) {
            if (!$showAll) {
                $remaining = $totalCount - $initialLimit;
                $markup->addRow(
                    InlineKeyboardButton::make(
                        text: "📋 Tampilkan Semua (+{$remaining})",
                        callback_data: "wadah_more:{$activityId}:1"
                    )
                );
            } else {
                $markup->addRow(
                    InlineKeyboardButton::make(
                        text: '🔼 Ringkas (6 Wadah)',
                        callback_data: "wadah_more:{$activityId}:0"
                    )
                );
            }
        }

        $markup->addRow(
            InlineKeyboardButton::make(
                text: '➕ Buat Wadah Baru',
                callback_data: "wadah_new:{$activityId}"
            )
        );

        return $markup;
    }

    /**
     * Format daftar seluruh wadah aktif milik user lengkap dengan link siap copas.
     */
    public function formatWadahListMessage(User $user): string
    {
        $reports = $this->listUserWadah($user);

        if ($reports->isEmpty()) {
            return "📁 *Daftar Wadah KIPAPP Anda*\n\n"
                . "Belum ada wadah yang dibuat.\n\n"
                . "💡 Ketik `/wadah baru Nama Kegiatan #hashtag` atau tekan tombol *Buat Wadah Baru* di bawah untuk membuat wadah langsung dari Telegram!";
        }

        $text = "📁 *Daftar Wadah KIPAPP Anda ({$reports->count()})*\n"
            . "_Tap link di bawah setiap wadah untuk langsung menyalin (copy) ke KIPAPP:_\n\n";

        foreach ($reports as $idx => $rep) {
            $no = $idx + 1;
            $dates = $rep->getActivityDates();
            $dateCount = $dates->count();
            $tag = $this->escapeMarkdown($rep->tag_slug ?: 'kegiatan');
            $title = $this->escapeMarkdown($rep->title);
            $url = route('shared-work-report.show', ['uuid' => $rep->uuid]);

            $text .= "{$no}. *{$title}* (`#{$tag}`)\n";
            $text .= "   📅 {$dateCount} hari | 🔗 `{$url}`\n\n";
        }

        $text .= "💡 _Buat cepat:_ `/wadah baru Nama Wadah #hashtag`";

        return $text;
    }

    /**
     * Format laporan wadah KIPAPP bulanan beserta tanggal kegiatan & tautan publik.
     */
    public function formatMonthlyWadahMessage(User $user, Carbon $month): string
    {
        $summary = $this->buildMonthlyWadahSummary($user, $month);
        $monthLabel = $summary['month_label'];
        $wadahs = $summary['wadahs'];

        $text = "🗂️ *Laporan Wadah KIPAPP — {$monthLabel}*\n"
            . "Pegawai: *{$this->escapeMarkdown($user->name)}*\n\n";

        if (empty($wadahs)) {
            $text .= "Belum ada kegiatan yang masuk ke wadah KIPAPP pada bulan {$monthLabel}.\n";
        } else {
            foreach ($wadahs as $idx => $w) {
                $no = $idx + 1;
                $title = $this->escapeMarkdown($w['title']);
                $tag = $this->escapeMarkdown($w['tag_slug']);
                $datesStr = implode(', ', $w['date_labels']);

                $text .= "{$no}. *{$title}* (`#{$tag}`)\n";
                $text .= "   📅 *Tanggal ({$w['date_count']} hari):* {$datesStr}\n";
                $text .= "   🔗 `{$w['url']}`\n\n";
            }
        }

        if ($summary['unassigned_count'] > 0) {
            $unassignedStr = implode(', ', $summary['unassigned_dates']);
            $text .= "⚠️ *Belum Masuk Wadah ({$summary['unassigned_count']} kegiatan):*\n"
                . "   Tanggal: {$unassignedStr}\n"
                . "   Ketik `/belum` untuk mengalokasikan lewat tombol cepat.\n";
        } else {
            $text .= "✅ _Semua kegiatan pada bulan ini sudah teralokasi ke wadah._";
        }

        return $text;
    }

    /**
     * Format daftar kegiatan terbaru yang belum masuk wadah + tombol pilih wadah per item.
     *
     * @return array{text: string, keyboard: ?InlineKeyboardMarkup}
     */
    public function formatUnassignedMessage(User $user): array
    {
        $activities = $this->getUnassignedActivities($user, 8);

        if ($activities->isEmpty()) {
            return [
                'text' => "🎉 *Mantap!* Semua kegiatan bukti dukung Anda sudah masuk ke Wadah KIPAPP.",
                'keyboard' => null,
            ];
        }

        $text = "📌 *Kegiatan Belum Masuk Wadah ({$activities->count()} terbaru)*\n"
            . "_Tap tombol di bawah untuk memilih wadah KIPAPP-nya:_\n\n";

        $markup = InlineKeyboardMarkup::make();
        $row = [];

        foreach ($activities as $idx => $act) {
            $no = $idx + 1;
            $tgl = $act->activity_date ? Carbon::parse($act->activity_date)->locale('id')->translatedFormat('d M Y') : '-';
            $snippet = $this->escapeMarkdown(Str::limit($act->final_content ?: $act->raw_content, 65));
            $text .= "{$no}. *[{$tgl}]* {$snippet}\n";

            $row[] = InlineKeyboardButton::make(
                text: "📁 #{$no} (" . ($act->activity_date ? Carbon::parse($act->activity_date)->format('d/m') : '-') . ")",
                callback_data: "wadah_pick_act:{$act->id}"
            );

            if (count($row) === 2) {
                $markup->addRow(...$row);
                $row = [];
            }
        }

        if ($row !== []) {
            $markup->addRow(...$row);
        }

        return [
            'text' => $text,
            'keyboard' => $markup,
        ];
    }

    /**
     * Escape karakter khusus Telegram Markdown v1 agar narasi/judul tidak memicu error parse.
     */
    public function escapeMarkdown(string $text): string
    {
        return str_replace(['\\', '_', '*', '`', '['], ['\\\\', '\\_', '\\*', '\\`', '\\['], $text);
    }
}
