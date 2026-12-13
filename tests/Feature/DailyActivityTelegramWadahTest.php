<?php

namespace Tests\Feature;

use App\Models\DailyActivity;
use App\Models\SharedWorkReport;
use App\Models\User;
use App\Services\DailyActivityAiService;
use App\Services\TelegramWadahService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DailyActivityTelegramWadahTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);

        $this->user = User::factory()->create([
            'name' => 'Budi Pegawai',
            'email' => 'budi@bpsdemak.com',
            'telegram_chat_id' => '111222333',
        ]);

        $this->otherUser = User::factory()->create([
            'name' => 'Pak Zaen',
            'email' => 'zaen@bpsdemak.com',
            'telegram_chat_id' => '999888777',
        ]);
    }

    public function test_create_wadah_generates_unique_tag_slug_and_parses_command_args(): void
    {
        $service = app(TelegramWadahService::class);

        $parsedWithTag = $service->parseCreateCommandArgs('baru Pengolahan Peta Wilkerstat #WilkerStat');
        $this->assertSame('Pengolahan Peta Wilkerstat', $parsedWithTag['title']);
        $this->assertSame('wilkerstat', $parsedWithTag['tag']);

        $parsedWithoutTag = $service->parseCreateCommandArgs('Rapat Koordinasi Susenas');
        $this->assertSame('Rapat Koordinasi Susenas', $parsedWithoutTag['title']);
        $this->assertNull($parsedWithoutTag['tag']);

        $wadah1 = $service->createWadah($this->user, 'Pengolahan Peta Wilkerstat');
        $this->assertSame('pengolahan-peta-wilkerstat', $wadah1->tag_slug);
        $this->assertTrue($wadah1->is_active);
        $this->assertSame($this->user->id, $wadah1->user_id);

        // Creating another wadah with same derived slug generates unique suffix for same user
        $wadah2 = $service->createWadah($this->user, 'Pengolahan Peta Wilkerstat');
        $this->assertSame('pengolahan-peta-wilkerstat-2', $wadah2->tag_slug);

        // Another user can reuse the same tag_slug independently
        $otherWadah = $service->createWadah($this->otherUser, 'Pengolahan Peta Wilkerstat', '#wilkerstat');
        $this->assertSame('wilkerstat', $otherWadah->tag_slug);
    }

    public function test_assign_wadah_to_activity_links_safely_and_blocks_cross_user_access(): void
    {
        $service = app(TelegramWadahService::class);

        $myWadah = $service->createWadah($this->user, 'Wilkerstat 2026', 'wilkerstat');
        $otherWadah = $service->createWadah($this->otherUser, 'Wadah Pak Zaen', 'wilkerstat');

        $myActivity = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-03',
            'raw_content' => 'Validasi peta',
            'final_content' => 'Melakukan validasi peta wilkerstat',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        // Cross-user assignment must be rejected
        $this->assertNull($service->assignWadahToActivity($this->user, $myActivity->id, $otherWadah->id));
        $this->assertNull($service->assignWadahToActivity($this->otherUser, $myActivity->id, $otherWadah->id));

        // Same-user assignment succeeds
        $result = $service->assignWadahToActivity($this->user, $myActivity->id, $myWadah->id);
        $this->assertNotNull($result);
        $myActivity->refresh();
        $this->assertSame($myWadah->id, $myActivity->shared_work_report_id);
        $this->assertTrue($myActivity->sharedWorkReports->contains($myWadah->id));
    }

    public function test_build_monthly_wadah_summary_filters_strictly_by_month_and_counts_unassigned(): void
    {
        $service = app(TelegramWadahService::class);

        $wadahA = $service->createWadah($this->user, 'Pengolahan Wilkerstat', 'wilkerstat');
        $wadahB = $service->createWadah($this->user, 'Pengembangan Inovasi', 'inovasi');

        // November activity inside wadahA (must NOT appear in December summary)
        $novAct = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-11-28',
            'raw_content' => 'Kegiatan November',
            'final_content' => 'Kegiatan November',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);
        $novAct->sharedWorkReports()->attach($wadahA->id);

        // December activities inside wadahA
        foreach (['2026-12-01', '2026-12-03'] as $date) {
            $act = DailyActivity::create([
                'user_id' => $this->user->id,
                'activity_date' => $date,
                'raw_content' => 'Kegiatan Desember',
                'final_content' => 'Kegiatan Desember',
                'status' => 'submitted',
                'source' => 'telegram',
            ]);
            $act->sharedWorkReports()->attach($wadahA->id);
        }

        // December unassigned activity
        DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-02',
            'raw_content' => 'Rapat internal lupa hashtag',
            'final_content' => 'Mengikuti rapat internal',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        // Other user's December activity in same-named wadah (must NOT leak)
        $otherAct = DailyActivity::create([
            'user_id' => $this->otherUser->id,
            'activity_date' => '2026-12-03',
            'raw_content' => 'Punya Pak Zaen',
            'final_content' => 'Punya Pak Zaen',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);
        $otherWadah = $service->createWadah($this->otherUser, 'Wadah Pak Zaen', 'wilkerstat');
        $otherAct->sharedWorkReports()->attach($otherWadah->id);

        $decSummary = $service->buildMonthlyWadahSummary($this->user, Carbon::parse('2026-12-03'));

        $this->assertCount(1, $decSummary['wadahs']); // Only wadahA has Dec activities; wadahB has 0 in Dec
        $this->assertSame('Pengolahan Wilkerstat', $decSummary['wadahs'][0]['title']);
        $this->assertSame(['01 Des', '03 Des'], $decSummary['wadahs'][0]['date_labels']);
        $this->assertSame(2, $decSummary['wadahs'][0]['date_count']);
        $this->assertStringContainsString($wadahA->uuid, $decSummary['wadahs'][0]['url']);
        $this->assertSame(1, $decSummary['unassigned_count']);
        $this->assertSame(['02 Des'], $decSummary['unassigned_dates']);

        $formatted = $service->formatMonthlyWadahMessage($this->user, Carbon::parse('2026-12-03'));
        $this->assertStringContainsString('Pengolahan Wilkerstat', $formatted);
        $this->assertStringContainsString('01 Des, 03 Des', $formatted);
        $this->assertStringContainsString($wadahA->uuid, $formatted);
        $this->assertStringNotContainsString('28 Nov', $formatted);
        $this->assertStringNotContainsString('Wadah Pak Zaen', $formatted);
    }

    public function test_build_wadah_quick_keyboard_respects_64_byte_callback_limit(): void
    {
        $service = app(TelegramWadahService::class);
        $wadah = $service->createWadah($this->user, 'Nama Wadah Panjang Sekali Untuk Uji Batas', 'panjang');

        $activity = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-03',
            'raw_content' => 'Uji tombol',
            'final_content' => 'Uji tombol',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        $keyboard = $service->buildWadahQuickKeyboard($this->user, $activity->id);
        $serialized = json_encode($keyboard->toArray());

        $this->assertStringContainsString("wadah_assign:{$activity->id}:{$wadah->id}", $serialized);
        $this->assertStringContainsString("wadah_new:{$activity->id}", $serialized);

        foreach ($keyboard->inline_keyboard as $row) {
            foreach ($row as $button) {
                $this->assertLessThanOrEqual(64, strlen((string) $button->callback_data));
            }
        }
    }

    public function test_text_without_hashtag_shows_quick_wadah_buttons_and_reply_hashtag_attaches_existing_activity(): void
    {
        $service = app(TelegramWadahService::class);
        $wadah = $service->createWadah($this->user, 'Pengolahan Peta Wilkerstat', 'wilkerstat');

        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Melaksanakan pengolahan peta wilkerstat.');
        });

        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);
        $bot->willReceivePartial(['message_id' => 5001]);

        $bot->hearMessage([
            'message_id' => 1001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => 'Olah peta wilkerstat hari ini',
        ])->reply();

        $activity = DailyActivity::where('user_id', $this->user->id)->first();
        $this->assertNotNull($activity);
        $this->assertCount(0, $activity->sharedWorkReports);
        $this->assertSame($activity->id, Cache::get('tg_msg_act_111222333_5001'));

        $bot->assertReply('sendMessage', [
            'chat_id' => 111222333,
        ]);

        $history = $bot->getRequestHistory();
        $lastRequest = end($history)['request'];
        $body = (string) $lastRequest->getBody();
        $this->assertStringContainsString("wadah_assign:{$activity->id}:{$wadah->id}", $body);

        // Now user replies to bot message 5001 with "#wilkerstat" -> must attach without creating new DailyActivity
        $bot->hearMessage([
            'message_id' => 1002,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'reply_to_message' => [
                'message_id' => 5001,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'date' => time(),
            ],
            'text' => '#wilkerstat',
        ])->reply();

        $this->assertSame(1, DailyActivity::where('user_id', $this->user->id)->count());
        $activity->refresh();
        $this->assertTrue($activity->sharedWorkReports->contains($wadah->id));
    }

    public function test_wadah_command_creates_wadah_directly_and_via_interactive_state(): void
    {
        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);

        // 1. One-line command /wadah baru ... #...
        $bot->hearMessage([
            'message_id' => 2001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => '/wadah baru Survei Ubinan Padi #ubinan',
        ])->reply();

        $created = SharedWorkReport::where('user_id', $this->user->id)->where('tag_slug', 'ubinan')->first();
        $this->assertNotNull($created);
        $this->assertSame('Survei Ubinan Padi', $created->title);

        $bot->assertReplyText(
            "✅ *Wadah KIPAPP Baru Berhasil Dibuat!*\n\n"
            . "📁 *Nama Wadah:* Survei Ubinan Padi\n"
            . "🏷️ *Hashtag Bot:* `#ubinan`\n"
            . "🔗 *Tautan Publik (Tap untuk Salin):*\n`" . route('shared-work-report.show', ['uuid' => $created->uuid]) . "`\n\n"
            . "💡 _Kirim kegiatan dengan `#ubinan` atau gunakan tombol cepat untuk memasukkannya ke wadah ini._"
        );

        // 2. Interactive create triggered by callback wadah_new:{activityId}
        $activity = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-03',
            'raw_content' => 'Monitoring sakernas',
            'final_content' => 'Monitoring sakernas',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 5002,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_new:{$activity->id}",
        ])->reply();

        $this->assertSame($activity->id, Cache::get("tg_wadah_create_state_{$this->user->id}")['activity_id'] ?? null);

        $bot->hearMessage([
            'message_id' => 2002,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => 'Pelaksanaan Sakernas 2026 #sakernas',
        ])->reply();

        $interactiveWadah = SharedWorkReport::where('user_id', $this->user->id)->where('tag_slug', 'sakernas')->first();
        $this->assertNotNull($interactiveWadah);
        $this->assertTrue($activity->fresh()->sharedWorkReports->contains($interactiveWadah->id));
        $this->assertNull(Cache::get("tg_wadah_create_state_{$this->user->id}"));
    }

    public function test_callback_assign_and_kipapp_and_belum_commands_work_end_to_end(): void
    {
        $service = app(TelegramWadahService::class);
        $wadah = $service->createWadah($this->user, 'Pengolahan Susenas', 'susenas');
        $otherWadah = $service->createWadah($this->otherUser, 'Wadah Pak Zaen', 'susenas');

        $act = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-03',
            'raw_content' => 'Entri data susenas',
            'final_content' => 'Melakukan entri data Susenas',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);

        // /belum lists unassigned activity
        $bot->hearMessage([
            'message_id' => 3001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => '/belum',
        ])->reply();

        $history = $bot->getRequestHistory();
        $belumBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString('Melakukan entri data Susenas', $belumBody);
        $this->assertStringContainsString("wadah_pick_act:{$act->id}", $belumBody);

        // Cross-user callback assign must NOT attach otherUser's wadah
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 5003,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_assign:{$act->id}:{$otherWadah->id}",
        ])->reply();

        $this->assertCount(0, $act->fresh()->sharedWorkReports);

        // Valid callback assign links wadah
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 5003,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_assign:{$act->id}:{$wadah->id}",
        ])->reply();

        $this->assertTrue($act->fresh()->sharedWorkReports->contains($wadah->id));

        // /kipapp 12-2026 shows December wadah dates + link
        $bot->hearMessage([
            'message_id' => 3002,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => '/kipapp 12-2026',
        ])->reply();

        $history = $bot->getRequestHistory();
        $kipappBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString('Pengolahan Susenas', $kipappBody);
        $this->assertStringContainsString('03 Des', $kipappBody);
        $this->assertStringContainsString($wadah->uuid, $kipappBody);
    }

    public function test_monthly_recap_command_dry_run_includes_wadah_kipapp_summary(): void
    {
        $service = app(TelegramWadahService::class);
        $wadah = $service->createWadah($this->user, 'Validasi Peta Wilkerstat', 'wilkerstat');

        $today = Carbon::today();
        $act = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => $today->toDateString(),
            'raw_content' => 'Validasi peta',
            'final_content' => 'Validasi peta',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);
        $act->sharedWorkReports()->attach($wadah->id);

        // Also add an unassigned activity so recap is triggered even if today is the only workday
        DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => $today->toDateString(),
            'raw_content' => 'Kegiatan belum masuk wadah',
            'final_content' => 'Kegiatan belum masuk wadah',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        $exitCode = Artisan::call('daily-activity:send-monthly-recap', ['--dry-run' => true]);
        $this->assertSame(0, $exitCode);

        $normalizedOutput = preg_replace('/\s+/', ' ', Artisan::output());
        $this->assertStringContainsString('Validasi Peta Wilkerstat', $normalizedOutput);
        $this->assertStringContainsString($wadah->uuid, str_replace(' ', '', $normalizedOutput));
        $this->assertStringContainsString('/belum', $normalizedOutput);
    }

    public function test_unlinked_telegram_messages_use_dinamit_branding_and_direct_daily_activities_link(): void
    {
        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);

        $expectedUrl = route('filament.admin.resources.daily-activities.index');

        // Unlinked /start
        $bot->hearMessage([
            'message_id' => 4001,
            'chat' => ['id' => 777888999, 'type' => 'private'],
            'from' => ['id' => 777888999, 'first_name' => 'Tamu'],
            'text' => '/start',
        ])->reply();

        $history = $bot->getRequestHistory();
        $startBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString('DINAMIT', $startBody);
        $this->assertStringContainsString('Bukti Dukung Harian', $startBody);
        $this->assertStringContainsString($expectedUrl, $startBody);
        $this->assertStringNotContainsString('Puslah', $startBody);
        $this->assertStringNotContainsString('Profil', $startBody);

        // Unlinked regular text
        $bot->hearMessage([
            'message_id' => 4002,
            'chat' => ['id' => 777888999, 'type' => 'private'],
            'from' => ['id' => 777888999, 'first_name' => 'Tamu'],
            'text' => 'Laporan kerja hari ini',
        ])->reply();

        $history = $bot->getRequestHistory();
        $unauthBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString('DINAMIT', $unauthBody);
        $this->assertStringContainsString('Bukti Dukung Harian', $unauthBody);
        $this->assertStringContainsString($expectedUrl, $unauthBody);
        $this->assertStringNotContainsString('Puslah', $unauthBody);
        $this->assertStringNotContainsString('Profil', $unauthBody);
    }

    public function test_build_wadah_quick_keyboard_shows_initial_six_with_more_button_and_expands_all(): void
    {
        $service = app(TelegramWadahService::class);
        $wadahs = [];
        for ($i = 1; $i <= 9; $i++) {
            $wadahs[] = $service->createWadah($this->user, "Wadah Kegiatan {$i}", "tag{$i}");
        }

        $activity = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-13',
            'raw_content' => 'Uji tombol more wadah',
            'final_content' => 'Uji tombol more wadah',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        // Default: shows 6 wadah + More (+3) + Buat Wadah Baru
        $compactKeyboard = $service->buildWadahQuickKeyboard($this->user, $activity->id);
        $compactCallbacks = [];
        foreach ($compactKeyboard->inline_keyboard as $row) {
            foreach ($row as $button) {
                $cb = (string) $button->callback_data;
                $this->assertLessThanOrEqual(64, strlen($cb));
                $compactCallbacks[] = $cb;
            }
        }

        $assignCompact = array_values(array_filter($compactCallbacks, fn ($c) => str_starts_with($c, 'wadah_assign:')));
        $this->assertCount(6, $assignCompact);
        $this->assertContains("wadah_more:{$activity->id}:1", $compactCallbacks);
        $this->assertContains("wadah_new:{$activity->id}", $compactCallbacks);

        $compactJson = json_encode($compactKeyboard->toArray());
        $this->assertStringContainsString('+3', (string) $compactJson);

        // Expanded: shows all 9 wadah + Ringkas + Buat Wadah Baru
        $expandedKeyboard = $service->buildWadahQuickKeyboard($this->user, $activity->id, [$wadahs[0]->id], true);
        $expandedCallbacks = [];
        foreach ($expandedKeyboard->inline_keyboard as $row) {
            foreach ($row as $button) {
                $cb = (string) $button->callback_data;
                $this->assertLessThanOrEqual(64, strlen($cb));
                $expandedCallbacks[] = $cb;
            }
        }

        $assignExpanded = array_values(array_filter($expandedCallbacks, fn ($c) => str_starts_with($c, 'wadah_assign:')));
        $this->assertCount(9, $assignExpanded);
        $this->assertContains("wadah_more:{$activity->id}:0", $expandedCallbacks);
        $this->assertContains("wadah_new:{$activity->id}", $expandedCallbacks);
    }

    public function test_wadah_more_callback_expands_and_collapses_and_assign_preserves_expanded_state(): void
    {
        $service = app(TelegramWadahService::class);
        $wadahs = [];
        for ($i = 1; $i <= 8; $i++) {
            $wadahs[] = $service->createWadah($this->user, "Wadah Ke-{$i}", "wadah{$i}");
        }

        $activity = DailyActivity::create([
            'user_id' => $this->user->id,
            'activity_date' => '2026-12-13',
            'raw_content' => 'Kegiatan test expand',
            'final_content' => 'Kegiatan test expand',
            'status' => 'submitted',
            'source' => 'telegram',
        ]);

        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);

        // 1. Expand via wadah_more:{id}:1
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 6001,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_more:{$activity->id}:1",
        ])->reply();

        $history = $bot->getRequestHistory();
        $expandBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString("wadah_assign:{$activity->id}:{$wadahs[0]->id}", $expandBody);
        $this->assertStringContainsString("wadah_assign:{$activity->id}:{$wadahs[7]->id}", $expandBody);
        $this->assertStringContainsString("wadah_more:{$activity->id}:0", $expandBody);

        // 2. Assign oldest wadah while expanded -> keyboard stays expanded
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 6001,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_assign:{$activity->id}:{$wadahs[0]->id}",
        ])->reply();

        $history = $bot->getRequestHistory();
        $assignBody = (string) end($history)['request']->getBody();
        $this->assertTrue($activity->fresh()->sharedWorkReports->contains($wadahs[0]->id));
        $this->assertStringContainsString("wadah_assign:{$activity->id}:{$wadahs[0]->id}", $assignBody);
        $this->assertStringContainsString("wadah_more:{$activity->id}:0", $assignBody);

        // 3. Collapse via wadah_more:{id}:0
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'message' => [
                'message_id' => 6001,
                'chat' => ['id' => 111222333, 'type' => 'private'],
                'from' => ['id' => 111222333, 'first_name' => 'Budi'],
                'date' => time(),
            ],
            'data' => "wadah_more:{$activity->id}:0",
        ])->reply();

        $history = $bot->getRequestHistory();
        $collapseBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString("wadah_more:{$activity->id}:1", $collapseBody);
        $this->assertStringNotContainsString("wadah_more:{$activity->id}:0", $collapseBody);
    }
}
