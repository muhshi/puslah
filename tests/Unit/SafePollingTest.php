<?php

namespace Tests\Unit;

use App\Telegram\SafePolling;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\TestCase;
use Throwable;

class SafePollingTest extends TestCase
{
    public function test_detects_curl_28_operation_timeout_as_normal_polling_timeout(): void
    {
        $polling = new class extends SafePolling {
            public function exposeIsPollingOperationTimeout(Throwable $e): bool
            {
                return $this->isPollingOperationTimeout($e);
            }
        };

        $timeoutEx = new TransferException(
            'cURL error 28: Operation timed out after 11001 milliseconds with 0 bytes received for https://api.telegram.org/bot123456:ABC-DEF_123/getUpdates',
            new Request('POST', 'https://api.telegram.org/bot123456:ABC-DEF_123/getUpdates')
        );
        $otherEx = new RuntimeException('Too Many Requests: retry after 5');

        $this->assertTrue($polling->exposeIsPollingOperationTimeout($timeoutEx));
        $this->assertFalse($polling->exposeIsPollingOperationTimeout($otherEx));
    }

    public function test_sanitizes_telegram_bot_token_from_error_messages(): void
    {
        config()->set('nutgram.token', '999888777:SecretTokenXYZ');

        $polling = new class extends SafePolling {
            public function exposeSanitizeErrorMessage(string $message): string
            {
                return $this->sanitizeErrorMessage($message);
            }
        };

        $raw = 'cURL error 28 for https://api.telegram.org/bot999888777:SecretTokenXYZ/getUpdates';
        $sanitized = $polling->exposeSanitizeErrorMessage($raw);

        $this->assertStringNotContainsString('SecretTokenXYZ', $sanitized);
        $this->assertStringContainsString('https://api.telegram.org/bot***/getUpdates', $sanitized);
    }

    public function test_fire_reconnects_database_when_connection_ping_fails_before_processing_update(): void
    {
        DB::shouldReceive('connection->select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new RuntimeException('SQLSTATE[HY000] [2006] MySQL server has gone away'));
        DB::shouldReceive('reconnect')->once();

        $polling = new class extends SafePolling {
            public function exposeFire(Nutgram $bot, array $updates): void
            {
                $this->fire($bot, $updates);
            }
        };

        /** @var FakeNutgram $bot */
        $bot = FakeNutgram::instance();
        $processed = false;
        $bot->onMessage(function () use (&$processed): void {
            $processed = true;
        });

        $chat = new Chat();
        $chat->id = 123456;
        $chat->type = 'private';

        $message = new Message();
        $message->message_id = 10;
        $message->chat = $chat;
        $message->text = 'Halo';

        $update = new Update();
        $update->update_id = 9001;
        $update->message = $message;

        $polling->exposeFire($bot, [$update]);

        $this->assertTrue($processed);
    }

    public function test_fire_sends_fallback_feedback_to_chat_when_update_handler_throws(): void
    {
        DB::shouldReceive('connection->select')->once()->with('SELECT 1')->andReturn([]);

        $polling = new class extends SafePolling {
            public function __construct()
            {
                parent::__construct();
                self::$STDERR = fopen('php://memory', 'w+');
            }

            public function exposeFire(Nutgram $bot, array $updates): void
            {
                $this->fire($bot, $updates);
            }
        };

        /** @var FakeNutgram $bot */
        $bot = FakeNutgram::instance();
        $bot->onMessage(function (): void {
            throw new RuntimeException('Simulated handler crash');
        });

        $chat = new Chat();
        $chat->id = 123456;
        $chat->type = 'private';

        $message = new Message();
        $message->message_id = 11;
        $message->chat = $chat;
        $message->text = 'Tes error';

        $update = new Update();
        $update->update_id = 9002;
        $update->message = $message;

        $polling->exposeFire($bot, [$update]);

        $history = $bot->getRequestHistory();
        $this->assertNotEmpty($history);
        $lastBody = (string) end($history)['request']->getBody();
        $this->assertStringContainsString('123456', $lastBody);
        $this->assertStringContainsString('kendala sementara', $lastBody);
    }
}
