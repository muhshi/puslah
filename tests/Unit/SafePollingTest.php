<?php

namespace Tests\Unit;

use App\Telegram\SafePolling;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use RuntimeException;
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
}
