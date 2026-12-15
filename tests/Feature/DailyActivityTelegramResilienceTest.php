<?php

namespace Tests\Feature;

use App\Models\DailyActivity;
use App\Models\DailyActivityAttachment;
use App\Models\User;
use App\Services\DailyActivityAiService;
use App\Services\ImageExifExtractorService;
use App\Services\PhotoWatermarkService;
use App\Telegram\Handlers\DailyActivityTelegramHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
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

    public function test_photo_with_long_caption_over_255_chars_saves_attachment_and_edits_loading_message(): void
    {
        $longCaption = str_repeat('perbaikan syntax aplikasi siputri bagian generate jadwal dan pdf ', 7); // > 400 chars
        $this->assertGreaterThan(255, strlen($longCaption));

        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Melaksanakan perbaikan sintaks modul jadwal.');
        });
        $this->mock(ImageExifExtractorService::class, function ($mock) {
            $mock->shouldReceive('extract')->andReturn([]);
        });
        $this->mock(PhotoWatermarkService::class, function ($mock) {
            $mock->shouldReceive('applyWatermark')->andReturn(true);
        });

        $handler = new class extends DailyActivityTelegramHandler {
            protected function downloadTelegramFile(Nutgram $bot, mixed $file, string $fullPath): bool
            {
                @mkdir(dirname($fullPath), 0755, true);
                file_put_contents($fullPath, 'fake-jpeg-bytes');
                return true;
            }
        };
        $this->app->instance(DailyActivityTelegramHandler::class, $handler);

        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);
        $bot->willReceivePartial(['message_id' => 6201]);
        $bot->willReceivePartial(true);
        $bot->willReceivePartial(['file_id' => 'photo_1', 'file_unique_id' => 'u_p1', 'file_path' => 'photos/test.jpg']);

        $bot->hearMessage([
            'message_id' => 3001,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'photo' => [
                ['file_id' => 'photo_1', 'file_unique_id' => 'u_p1', 'width' => 800, 'height' => 600],
            ],
            'caption' => $longCaption,
        ])->reply();

        $activity = DailyActivity::where('user_id', $this->user->id)->first();
        $this->assertNotNull($activity);
        $attachment = DailyActivityAttachment::where('daily_activity_id', $activity->id)->first();
        $this->assertNotNull($attachment);
        $this->assertSame(trim($longCaption), $attachment->caption);

        if ($attachment && file_exists(storage_path('app/public/' . $attachment->file_path))) {
            @unlink(storage_path('app/public/' . $attachment->file_path));
        }

        $history = $bot->getRequestHistory();
        $uris = array_map(fn ($item) => (string) $item['request']->getUri(), $history);
        $this->assertContains('editMessageText', $uris);
    }

    public function test_document_with_long_caption_and_long_filename_truncates_filename_safely_and_saves(): void
    {
        $longCaption = str_repeat('Laporan dokumentasi kegiatan pengolahan data survei ', 7); // > 350 chars
        $longFileName = str_repeat('dokumen_panjang_', 20) . '.pdf'; // > 320 chars

        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Menyusun dokumen laporan survei.');
        });

        $handler = new class extends DailyActivityTelegramHandler {
            protected function downloadTelegramFile(Nutgram $bot, mixed $file, string $fullPath): bool
            {
                @mkdir(dirname($fullPath), 0755, true);
                file_put_contents($fullPath, '%PDF-1.4 fake');
                return true;
            }
        };
        $this->app->instance(DailyActivityTelegramHandler::class, $handler);

        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);
        $bot->willReceivePartial(['message_id' => 6202]);
        $bot->willReceivePartial(true);
        $bot->willReceivePartial(['file_id' => 'doc_1', 'file_unique_id' => 'u_d1', 'file_path' => 'documents/test.pdf']);

        $bot->hearMessage([
            'message_id' => 3002,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'document' => [
                'file_id' => 'doc_1',
                'file_unique_id' => 'u_d1',
                'file_name' => $longFileName,
                'mime_type' => 'application/pdf',
            ],
            'caption' => $longCaption,
        ])->reply();

        $attachment = DailyActivityAttachment::first();
        $this->assertNotNull($attachment);
        $this->assertSame(trim($longCaption), $attachment->caption);
        $this->assertLessThanOrEqual(240, strlen((string) $attachment->file_name));

        if ($attachment && file_exists(storage_path('app/public/' . $attachment->file_path))) {
            @unlink(storage_path('app/public/' . $attachment->file_path));
        }
    }

    public function test_failed_photo_attachment_rolls_back_daily_activity_and_edits_loading_message(): void
    {
        $this->mock(DailyActivityAiService::class, function ($mock) {
            $mock->shouldReceive('formalize')->andReturn('Melaksanakan kegiatan.');
        });
        $this->mock(ImageExifExtractorService::class, function ($mock) {
            $mock->shouldReceive('extract')->andReturn([]);
        });
        $this->mock(PhotoWatermarkService::class, function ($mock) {
            $mock->shouldReceive('applyWatermark')->andReturn(true);
        });

        DailyActivityAttachment::creating(function () {
            throw new \RuntimeException('Simulated DB insert failure');
        });

        $handler = new class extends DailyActivityTelegramHandler {
            protected function downloadTelegramFile(Nutgram $bot, mixed $file, string $fullPath): bool
            {
                @mkdir(dirname($fullPath), 0755, true);
                file_put_contents($fullPath, 'fake-jpeg-bytes');
                return true;
            }
        };
        $this->app->instance(DailyActivityTelegramHandler::class, $handler);

        /** @var FakeNutgram $bot */
        $bot = app(Nutgram::class);
        $bot->willReceivePartial(['message_id' => 6203]);
        $bot->willReceivePartial(true);
        $bot->willReceivePartial(['file_id' => 'photo_2', 'file_unique_id' => 'u_p2', 'file_path' => 'photos/test2.jpg']);

        $bot->hearMessage([
            'message_id' => 3003,
            'chat' => ['id' => 111222333, 'type' => 'private'],
            'from' => ['id' => 111222333, 'first_name' => 'Budi'],
            'photo' => [
                ['file_id' => 'photo_2', 'file_unique_id' => 'u_p2', 'width' => 800, 'height' => 600],
            ],
            'caption' => 'Uji rollback saat attachment gagal',
        ])->reply();

        // Must not leave an orphan DailyActivity row with 0 attachments
        $this->assertSame(0, DailyActivity::count());

        $history = $bot->getRequestHistory();
        $lastData = FakeNutgram::getActualData(end($history)['request']);
        $this->assertSame('editMessageText', (string) end($history)['request']->getUri());
        $this->assertSame(6203, (int) ($lastData['message_id'] ?? 0));
        $this->assertStringContainsString('kendala', strtolower((string) ($lastData['text'] ?? '')));
    }
}
