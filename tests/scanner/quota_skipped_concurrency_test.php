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
use spamtroll\phpbb\service\logger;
use spamtroll\phpbb\service\scan_result;
use spamtroll\phpbb\service\scanner;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Quota accounting moved off the shared config blob (read-modify-write
 * on a per-process snapshot loses concurrent increments) into a
 * dedicated file updated under an exclusive flock(). These tests pin
 * down the new contract: concurrent 402s serialize without loss, the
 * hot path never writes the config table, and pre-upgrade blob history
 * stays visible in the ACP stats.
 *
 * @covers \spamtroll\phpbb\service\scanner
 */
final class quota_skipped_concurrency_test extends TestCase
{
    public function test_concurrent_quota_skips_serialize_without_loss(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::markTestSkipped('pcntl is required for the fork-based concurrency test.');
        }

        $state = tempnam(sys_get_temp_dir(), 'spamtroll-quota-');
        self::assertIsString($state);

        $children = 8;
        $per_child = 5;
        $pids = [];

        try {
            for ($i = 0; $i < $children; $i++) {
                $pid = pcntl_fork();
                self::assertNotSame(-1, $pid, 'pcntl_fork failed');

                if ($pid === 0) {
                    // Fresh process with a fresh config snapshot — the
                    // exact layout that lost increments on the old
                    // config-blob implementation.
                    try {
                        $scanner = $this->build_scanner($this->build_config(), $state);
                        for ($n = 0; $n < $per_child; $n++) {
                            $result = $scanner->check_post('content ' . $n, 'user', '1.2.3.4');
                            if ($result->action !== scan_result::ACTION_ALLOW || $result->api_ok) {
                                exit(2);
                            }
                        }
                    } catch (\Throwable $e) {
                        exit(1);
                    }
                    exit(0);
                }

                $pids[] = $pid;
            }

            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                self::assertTrue(
                    pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0,
                    'quota child process failed'
                );
            }

            $stats = $this->build_scanner($this->build_config(), $state)->get_quota_skipped_stats(7);
            self::assertSame($children * $per_child, $stats['total']);
            self::assertSame($children * $per_child, $stats['today']);
            self::assertSame(200, (int) ($stats['last_usage']['current'] ?? 0));
        } finally {
            @unlink($state);
        }
    }

    public function test_quota_stats_sum_state_file_and_legacy_blob_without_config_writes(): void
    {
        $today = gmdate('Y-m-d');
        $seeded = (string) json_encode([
            'days' => [$today => 3],
            'last_at' => 1,
            'last_usage' => ['plan' => 'legacy'],
        ]);

        $state = tempnam(sys_get_temp_dir(), 'spamtroll-quota-');
        self::assertIsString($state);

        try {
            $config = $this->build_config(['spamtroll_quota_skipped_log' => $seeded]);
            $scanner = $this->build_scanner($config, $state);

            $scanner->check_post('one', 'user', '1.2.3.4');
            $scanner->check_post('two', 'user', '1.2.3.4');

            $stats = $scanner->get_quota_skipped_stats(7);
            self::assertSame(5, $stats['total']);
            self::assertSame(5, $stats['today']);
            // The state file (2 fresh 402s) beats the seeded blob.
            self::assertSame(200, (int) ($stats['last_usage']['current'] ?? 0));

            // The hot path must not touch the config table at all, so an
            // admin save racing a burst of 402s has nothing to collide with.
            self::assertSame($seeded, $config['spamtroll_quota_skipped_log']);
        } finally {
            @unlink($state);
        }
    }

    public function test_legacy_blob_stays_visible_without_state_file(): void
    {
        $today = gmdate('Y-m-d');
        $state = tempnam(sys_get_temp_dir(), 'spamtroll-quota-');
        self::assertIsString($state);
        @unlink($state);

        $config = $this->build_config([
            'spamtroll_quota_skipped_log' => (string) json_encode([
                'days' => [$today => 1],
                'last_at' => 1234567890,
                'last_usage' => ['current' => 200, 'limit' => 200, 'plan' => 'free'],
            ]),
        ]);
        $stats = $this->build_scanner($config, $state)->get_quota_skipped_stats(7);

        self::assertSame(1, $stats['total']);
        self::assertSame(1, $stats['today']);
        self::assertSame('free', $stats['last_usage']['plan'] ?? null);
        self::assertSame(1234567890, $stats['last_at']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function build_config(array $extra = [])
    {
        return new \phpbb\config\config(array_merge([
            'spamtroll_api_key' => 'test-key',
            'spamtroll_api_url' => 'https://api.spamtroll.io/api/v1',
            'spamtroll_timeout' => 5,
            'spamtroll_spam_threshold' => '0.7',
            'spamtroll_suspicious_threshold' => '0.4',
        ], $extra));
    }

    /**
     * @param \phpbb\config\config $config
     */
    private function build_scanner($config, string $state): scanner
    {
        $factory = new client_factory($config, $this->quota_http());
        return new scanner($factory, $config, $this->null_logger(), null, $state);
    }

    private function quota_http(): HttpClientInterface
    {
        return new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                return new HttpResponse(402, (string) json_encode([
                    'success' => false,
                    'error' => [
                        'code' => 'QUOTA_EXCEEDED',
                        'usage' => ['current' => 200, 'limit' => 200, 'plan' => 'free'],
                    ],
                ]), []);
            }
        };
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
}
