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

namespace spamtroll\phpbb\tests\ext;

use PHPUnit\Framework\TestCase;

if (!class_exists('phpbb\\extension\\base')) {
    eval('namespace phpbb\\extension; class base { public function is_enableable() { return true; } }');
}

require_once __DIR__ . '/../../ext.php';

/**
 * The extension must refuse to enable on boards that cannot run it
 * (missing ext-curl or an old PHP) instead of fataling on first use.
 */
final class ext_enableable_test extends TestCase
{
    public function test_enableable_when_requirements_are_met(): void
    {
        self::assertTrue(extension_loaded('curl'), 'test precondition: ext-curl (composer requires it)');
        self::assertTrue(version_compare(PHP_VERSION, '8.2.0', '>='));

        $ext = new \spamtroll\phpbb\ext();

        self::assertTrue($ext->is_enableable());
    }
}
