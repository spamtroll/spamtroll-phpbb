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

namespace spamtroll\phpbb\tests\logger;

use PHPUnit\Framework\TestCase;
use spamtroll\phpbb\service\logger;
use spamtroll\phpbb\tests\support\fake_db;

if (!class_exists('phpbb\\cron\\task\\base')) {
    eval('namespace phpbb\\cron\\task; class base { }');
}

require_once __DIR__ . '/../../cron/task/cleanup_logs.php';

use spamtroll\phpbb\cron\task\cleanup_logs;

/**
 * The cron task and direct cleanup() callers agree on what a sub-one-day
 * retention means, because the decision lives in exactly one place:
 * logger::normalize_retention_days().
 */
final class cleanup_retention_agreement_test extends TestCase
{
    public function test_cron_passes_the_raw_value_through_without_its_own_substitution(): void
    {
        $spy = new spy_logger();

        $this->run_cron(['spamtroll_log_retention_days' => '0'], $spy);
        self::assertSame([0], $spy->seen, 'a zero retention must reach the logger untouched');

        $spy = new spy_logger();
        $this->run_cron(['spamtroll_log_retention_days' => '7'], $spy);
        self::assertSame([7], $spy->seen);
    }

    public function test_cron_falls_back_to_the_logger_default_when_unconfigured(): void
    {
        $spy = new spy_logger();

        $this->run_cron([], $spy);

        self::assertSame([logger::DEFAULT_RETENTION_DAYS], $spy->seen);
    }

    public function test_zero_and_default_agree_end_to_end(): void
    {
        // cleanup(0) must behave exactly like cleanup(DEFAULT): both prune
        // with the default window instead of one keeping everything.
        $first = new fake_db();
        $second = new fake_db();
        $log = new logger($first, 'phpbb_');

        self::assertSame($log->cleanup(logger::DEFAULT_RETENTION_DAYS), (new logger($second, 'phpbb_'))->cleanup(0));
        self::assertSame($first->queries, $second->queries);
    }

    public function test_cron_stamps_the_last_cleanup_time(): void
    {
        $config = new \phpbb\config\config(['spamtroll_log_retention_days' => 30]);

        (new cleanup_logs($config, new spy_logger()))->run();

        self::assertGreaterThan(0, (int) $config['spamtroll_last_log_cleanup']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function run_cron(array $values, spy_logger $logger): void
    {
        (new cleanup_logs(new \phpbb\config\config($values), $logger))->run();
    }
}

final class spy_logger extends logger
{
    /** @var array<int, int> */
    public array $seen = [];

    public function __construct()
    {
    }

    public function cleanup(int $retention_days, int $max_batches = 20): int
    {
        $this->seen[] = $retention_days;
        return 0;
    }
}
