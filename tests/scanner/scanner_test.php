<?php

declare(strict_types=1);

/**
 *
 * Spamtroll Anti-Spam extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 Spamtroll
 * @license   GPL-2.0-only
 *
 */

namespace spamtroll\phpbb\tests\scanner;

use PHPUnit\Framework\TestCase;
use spamtroll\phpbb\service\client_factory;
use spamtroll\phpbb\service\http_client;
use spamtroll\phpbb\service\logger;
use spamtroll\phpbb\service\scan_result;
use spamtroll\phpbb\service\scanner;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * @covers \spamtroll\phpbb\service\scanner
 */
final class scanner_test extends TestCase
{
    public function test_blocks_when_score_above_spam_threshold(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.95, 'blocked'));
        $result = $scanner->check_post('Buy cheap pills now!', 'spammer', '1.2.3.4');

        self::assertTrue($result->should_block());
        self::assertSame('blocked', $result->status);
        self::assertGreaterThanOrEqual(0.7, $result->score);
    }

    public function test_moderates_when_score_in_suspicious_band(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.5, 'suspicious'));
        $result = $scanner->check_post('Borderline content', 'user', '1.2.3.4');

        self::assertTrue($result->should_moderate());
        self::assertFalse($result->should_block());
        self::assertSame('suspicious', $result->status);
    }

    public function test_allows_clean_content(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.05, 'safe'));
        $result = $scanner->check_post('Regular friendly post', 'user', '1.2.3.4');

        self::assertFalse($result->should_block());
        self::assertFalse($result->should_moderate());
        self::assertSame('safe', $result->status);
    }

    public function test_fails_open_on_connection_error(): void
    {
        $http = new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                throw ConnectionException::fromMessage('boom');
            }
        };

        $scanner = $this->build_scanner($http);
        $result = $scanner->check_post('Hello world', 'user', '1.2.3.4');

        self::assertSame(scan_result::ACTION_ALLOW, $result->action);
        self::assertFalse($result->api_ok);
    }

    public function test_fails_open_when_api_key_missing(): void
    {
        $config = new \phpbb\config\config([
            'spamtroll_api_key' => '',
            'spamtroll_timeout' => 5,
            'spamtroll_spam_threshold' => '0.7',
            'spamtroll_suspicious_threshold' => '0.4',
        ]);
        $factory = new client_factory($config, new http_client());
        $scanner = new scanner($factory, $config, $this->null_logger(), null);
        $result = $scanner->check_post('Anything', 'user', null);

        self::assertSame(scan_result::ACTION_ALLOW, $result->action);
    }

    public function test_empty_content_short_circuits(): void
    {
        $scanner = $this->build_scanner($this->failing_http());
        $result = $scanner->check_post('   ', null, null);

        self::assertSame(scan_result::ACTION_ALLOW, $result->action);
    }

    public function test_registration_uses_username_and_email(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.95, 'blocked'));
        $result = $scanner->check_registration('spammer123', 'a@b.c', '1.2.3.4');

        self::assertTrue($result->should_block());
    }

    public function test_blocked_status_blocks_even_with_a_low_score(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.0, 'blocked'));
        $result = $scanner->check_post('Blocked by the API verdict', 'user', '1.2.3.4');

        self::assertTrue($result->should_block());
        self::assertSame('blocked', $result->status);
        self::assertTrue($result->api_ok);
    }

    public function test_suspicious_status_moderates_even_with_a_low_score(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.0, 'suspicious'));
        $result = $scanner->check_post('Suspicious by the API verdict', 'user', '1.2.3.4');

        self::assertTrue($result->should_moderate());
        self::assertFalse($result->should_block());
        self::assertSame('suspicious', $result->status);
    }

    public function test_safe_status_allows_even_with_a_high_score(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.99, 'safe'));
        $result = $scanner->check_post('Safe by the API verdict', 'user', '1.2.3.4');

        self::assertFalse($result->should_block());
        self::assertFalse($result->should_moderate());
        self::assertSame('safe', $result->status);
    }

    public function test_unknown_status_is_allowed_by_default(): void
    {
        $scanner = $this->build_scanner($this->fake_http(0.99, 'quarantined'));
        $result = $scanner->check_post('Future verdict name', 'user', '1.2.3.4');

        self::assertFalse($result->should_block());
        self::assertFalse($result->should_moderate());
        self::assertSame('quarantined', $result->status);
    }

    public function test_override_thresholds_restores_score_based_classification(): void
    {
        $blocked = $this->build_scanner_with(
            $this->fake_http(0.95, 'safe'),
            ['spamtroll_override_thresholds' => '1']
        )->check_post('High score overrides the safe verdict', 'user', '1.2.3.4');
        self::assertTrue($blocked->should_block());
        self::assertSame('blocked', $blocked->status);

        $moderated = $this->build_scanner_with(
            $this->fake_http(0.5, 'safe'),
            ['spamtroll_override_thresholds' => '1']
        )->check_post('Mid score overrides the safe verdict', 'user', '1.2.3.4');
        self::assertTrue($moderated->should_moderate());
        self::assertSame('suspicious', $moderated->status);

        $allowed = $this->build_scanner_with(
            $this->fake_http(0.05, 'suspicious'),
            ['spamtroll_override_thresholds' => '1']
        )->check_post('Low score overrides the suspicious verdict', 'user', '1.2.3.4');
        self::assertFalse($allowed->should_block());
        self::assertFalse($allowed->should_moderate());
        self::assertSame('safe', $allowed->status);
    }

    public function test_explicit_override_off_keeps_the_server_verdict(): void
    {
        $scanner = $this->build_scanner_with(
            $this->fake_http(0.99, 'safe'),
            ['spamtroll_override_thresholds' => '0']
        );
        $result = $scanner->check_post('Safe by the API verdict', 'user', '1.2.3.4');

        self::assertFalse($result->should_block());
        self::assertFalse($result->should_moderate());
        self::assertSame('safe', $result->status);
    }

    public function test_http_200_without_verdict_is_not_scanned_and_not_logged(): void
    {
        $bodies = [
            'missing status' => '{"success":true,"data":{"spam_score":30,"symbols":[]}}',
            'empty body' => '',
            'html from proxy' => '<html><body>captive portal</body></html>',
        ];

        foreach ($bodies as $label => $body) {
            $log = new capturing_logger();
            $result = $this->build_scanner_with($this->raw_http($body), [], $log)
                ->check_post('Something the API did not classify', 'user', '1.2.3.4');

            self::assertSame(scan_result::ACTION_ALLOW, $result->action, $label);
            self::assertFalse($result->api_ok, $label);
            self::assertSame([], $log->entries, $label . ' must not be recorded as a scanned verdict');
        }
    }

    public function test_http_200_without_verdict_stays_unscanned_with_override_enabled(): void
    {
        $log = new capturing_logger();
        $result = $this->build_scanner_with(
            $this->raw_http('{"success":true,"data":{"spam_score":30,"symbols":[]}}'),
            ['spamtroll_override_thresholds' => '1'],
            $log
        )->check_post('No verdict, high score', 'user', '1.2.3.4');

        self::assertSame(scan_result::ACTION_ALLOW, $result->action);
        self::assertFalse($result->api_ok);
        self::assertSame([], $log->entries);
    }

    public function test_a_real_verdict_is_written_to_the_log(): void
    {
        $log = new capturing_logger();
        $result = $this->build_scanner_with($this->fake_http(0.0, 'blocked'), [], $log)
            ->check_post('Blocked content', 'spammer', '1.2.3.4');

        self::assertTrue($result->should_block());
        self::assertCount(1, $log->entries);
        self::assertSame('blocked', $log->entries[0]['status']);
        self::assertSame(scan_result::ACTION_BLOCK, $log->entries[0]['action_taken']);
    }

    private function build_scanner(HttpClientInterface $http): scanner
    {
        return $this->build_scanner_with($http);
    }

    /**
     * @param array<string, mixed> $config_overrides
     */
    private function build_scanner_with(
        HttpClientInterface $http,
        array $config_overrides = [],
        ?logger $logger = null
    ): scanner {
        $config = new \phpbb\config\config(array_merge([
            'spamtroll_api_key' => 'test-key',
            'spamtroll_timeout' => 5,
            'spamtroll_spam_threshold' => '0.7',
            'spamtroll_suspicious_threshold' => '0.4',
        ], $config_overrides));
        $factory = new client_factory($config, $http);
        return new scanner($factory, $config, $logger ?? $this->null_logger(), null);
    }

    private function null_logger(): logger
    {
        return new class () extends logger {
            public function __construct()
            {
            }
            public function log(array $entry): void
            {
            }
            public function cleanup(int $retention_days, int $max_batches = 20): int
            {
                return 0;
            }
            public function table_name(): string
            {
                return 'noop';
            }
        };
    }

    private function fake_http(float $normalised_score, string $status): HttpClientInterface
    {
        // Score denominator default = 30 → multiply normalised score by 30
        // to get a raw value the SDK will renormalise the same way.
        $raw = $normalised_score * 30.0;
        $payload = json_encode([
            'success' => true,
            'data' => [
                'status' => $status,
                'spam_score' => $raw,
                'symbols' => [],
            ],
        ]);

        return new class ($payload) implements HttpClientInterface {
            public function __construct(private string $payload)
            {
            }
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                return new HttpResponse(200, $this->payload, []);
            }
        };
    }

    private function raw_http(string $body): HttpClientInterface
    {
        return new class ($body) implements HttpClientInterface {
            public function __construct(private string $body)
            {
            }
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                return new HttpResponse(200, $this->body, []);
            }
        };
    }

    private function failing_http(): HttpClientInterface
    {
        return new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                throw new \RuntimeException('HTTP must not be called');
            }
        };
    }
}

final class capturing_logger extends logger
{
    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public function __construct()
    {
    }

    public function log(array $entry): void
    {
        $this->entries[] = $entry;
    }

    public function cleanup(int $retention_days, int $max_batches = 20): int
    {
        return 0;
    }

    public function table_name(): string
    {
        return 'noop';
    }
}
