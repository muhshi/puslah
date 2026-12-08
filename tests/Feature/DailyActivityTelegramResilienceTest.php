<?php

namespace Tests\Feature;

use App\Models\DailyActivity;
use App\Models\User;
use App\Services\DailyActivityAiService;
use App\Telegram\Handlers\DailyActivityTelegramHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DailyActivityTelegramResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);

        $this->user = User::factory()->create([
            'name' => 'Budi_Pegawai *Test',
            'email' => 'budi@bpsdemak.com',
            'telegram_chat_id' => '111222333',
        ]);
    }

    public function test_text_message_with_unbalanced_markdown_characters_escapes_content_and_replies(): void
    {
        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Melakukan sinkronisasi data_sakernas [tahap_1] dan *rekap.');
        });

        /** @var \SergiX44\Nutgram\Testing\FakeNutgram $bot */
        $bot = app(Nutgram::class);

        $bot->hearMessage([
            'message_id' => 1001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => 'input data_sakernas_2026 [draft *1',
        ])->reply();

        $activity = DailyActivity::where('user_id', $this->user->id)->first();
        $this->assertNotNull($activity);

        $history = $bot->getRequestHistory();
        $this->assertNotEmpty($history);
        $lastData = FakeNutgram::getActualData(end($history)['request']);
        $lastText = (string) ($lastData['text'] ?? '');
        $this->assertStringContainsString('data\\_sakernas\\_2026', $lastText);
        $this->assertStringContainsString('\\[tahap\\_1]', $lastText);
    }

    public function test_send_safe_message_retries_without_parse_mode_when_telegram_rejects_entities(): void
    {
        $handler = new class extends DailyActivityTelegramHandler {
            public function exposeSendSafeMessage(Nutgram $bot, string $text, int|string $chatId): mixed
            {
                return $this->sendSafeMessage($bot, $text, $chatId, 'Markdown');
            }
        };

        $sentMsg = new Message();
        $sentMsg->message_id = 777;

        $bot = \Mockery::mock(Nutgram::class);
        $bot->shouldReceive('sendMessage')
            ->once()
            ->withArgs(function (...$args) {
                return ($args[3] ?? null) === 'Markdown';
            })
            ->andThrow(new TelegramException("Bad Request: can't parse entities: Can't find end of the entity", 400));

        $bot->shouldReceive('sendMessage')
            ->once()
            ->withArgs(function (...$args) {
                return ($args[3] ?? null) === null
                    && ($args[1] ?? null) === 111222333
                    && str_contains((string) ($args[0] ?? ''), 'Kegiatan Berhasil');
            })
            ->andReturn($sentMsg);

        $result = $handler->exposeSendSafeMessage($bot, '✅ *Kegiatan Berhasil* _test', 111222333);

        $this->assertInstanceOf(Message::class, $result);
        $this->assertSame(777, $result->message_id);
    }

    public function test_text_message_shows_loading_placeholder_and_typing_then_edits_into_final_reply(): void
    {
        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Melaksanakan koordinasi persiapan pendataan Susenas.');
        });

        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);
        $bot->willReceivePartial(['message_id' => 6101]);

        $bot->hearMessage([
            'message_id' => 2001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => 'Koordinasi persiapan pendataan susenas',
        ])->reply();

        $activity = DailyActivity::where('user_id', $this->user->id)->first();
        $this->assertNotNull($activity);
        $this->assertSame($activity->id, \Illuminate\Support\Facades\Cache::get('tg_msg_act_111222333_6101'));

        $history = $bot->getRequestHistory();
        $uris = array_map(fn ($item) => (string) $item['request']->getUri(), $history);

        $this->assertContains('sendMessage', $uris);
        $this->assertContains('sendChatAction', $uris);
        $this->assertContains('editMessageText', $uris);

        $firstSend = FakeNutgram::getActualData($history[0]['request']);
        $this->assertStringContainsString('Memproses', (string) ($firstSend['text'] ?? ''));

        $actionData = FakeNutgram::getActualData($history[1]['request']);
        $this->assertSame('typing', $actionData['action'] ?? null);

        $editData = FakeNutgram::getActualData($history[2]['request']);
        $this->assertSame(6101, (int) ($editData['message_id'] ?? 0));
        $this->assertStringContainsString('Kegiatan Berhasil Dicatat & Dipoles AI', (string) ($editData['text'] ?? ''));
    }

    public function test_commands_send_typing_chat_action(): void
    {
        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);

        $bot->hearMessage([
            'message_id' => 2002,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'text' => '/today',
        ])->reply();

        $history = $bot->getRequestHistory();
        $uris = array_map(fn ($item) => (string) $item['request']->getUri(), $history);

        $this->assertSame(['sendChatAction', 'sendMessage'], $uris);
        $actionData = FakeNutgram::getActualData($history[0]['request']);
        $this->assertSame('typing', $actionData['action'] ?? null);
    }
}
