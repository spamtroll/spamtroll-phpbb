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

namespace spamtroll\phpbb\tests\migrations;

use PHPUnit\Framework\TestCase;

if (!class_exists('phpbb\\db\\migration\\migration')) {
    eval('namespace phpbb\\db\\migration; class migration { public $config; public $db_tools; public $table_prefix = "phpbb_"; }');
}

require_once __DIR__ . '/../../migrations/v10x/m1_initial_schema.php';
require_once __DIR__ . '/../../migrations/v10x/m2_default_config.php';
require_once __DIR__ . '/../../migrations/v10x/m4_add_threshold_override.php';

use spamtroll\phpbb\migrations\v10x\m1_initial_schema;
use spamtroll\phpbb\migrations\v10x\m2_default_config;
use spamtroll\phpbb\migrations\v10x\m4_add_threshold_override;

/**
 * Migration purge symmetry: purging the extension must remove the ACP
 * modules and every managed config key, leaving no orphans behind.
 */
final class migration_revert_test extends TestCase
{
    public function test_m1_removes_the_acp_modules_it_adds_in_reverse_order(): void
    {
        $migration = (new \ReflectionClass(m1_initial_schema::class))->newInstanceWithoutConstructor();

        $added = $migration->update_data();
        $removed = $migration->revert_data();

        self::assertCount(2, $added);
        self::assertCount(2, $removed);

        // update_data() adds the parent category first, then the child
        // module; revert_data() must take the child out first.
        self::assertSame('module.add', $added[0][0]);
        self::assertSame('module.add', $added[1][0]);
        self::assertSame('module.remove', $removed[0][0]);
        self::assertSame('module.remove', $removed[1][0]);

        self::assertSame($added[1][1], $removed[0][1], 'child module spec must match exactly');
        self::assertSame($added[0][1], $removed[1][1], 'parent category spec must match exactly');
        self::assertSame('\\spamtroll\\phpbb\\acp\\main_module', $removed[0][1][2]['module_basename']);
    }

    public function test_m4_adds_threshold_override_off_by_default_and_removes_it_on_revert(): void
    {
        $migration = (new \ReflectionClass(m4_add_threshold_override::class))->newInstanceWithoutConstructor();

        self::assertSame(
            ['\\spamtroll\\phpbb\\migrations\\v10x\\m3_remove_unused_settings'],
            $migration::depends_on()
        );
        self::assertSame([
            ['config.add', ['spamtroll_override_thresholds', '0']],
        ], $migration->update_data());
        self::assertSame([
            ['config.remove', ['spamtroll_override_thresholds']],
        ], $migration->revert_data());
    }

    public function test_m2_manages_the_quota_and_cleanup_keys_set_on_the_fly(): void
    {
        $migration = (new \ReflectionClass(m2_default_config::class))->newInstanceWithoutConstructor();

        $added = $migration->update_data();
        $removed = $migration->revert_data();

        $added_keys = [];
        foreach ($added as $step) {
            self::assertSame('config.add', $step[0]);
            $added_keys[] = $step[1][0];
        }
        $removed_keys = [];
        foreach ($removed as $step) {
            self::assertSame('config.remove', $step[0]);
            $removed_keys[] = $step[1][0];
        }

        // Written outside any migration until now: the cron task stamps
        // spamtroll_last_log_cleanup on every run, and older releases kept
        // quota skips in spamtroll_quota_skipped_log.
        self::assertContains('spamtroll_last_log_cleanup', $added_keys);
        self::assertContains('spamtroll_quota_skipped_log', $added_keys);

        // Every managed key must be removed again on purge — no orphans.
        foreach ($added_keys as $key) {
            self::assertContains($key, $removed_keys, "managed key {$key} is never removed");
        }
        self::assertSameSize($added_keys, $removed_keys);
    }
}
