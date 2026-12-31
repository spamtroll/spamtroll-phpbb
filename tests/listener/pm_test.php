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

namespace spamtroll\phpbb\tests\listener;

use PHPUnit\Framework\TestCase;
use spamtroll\phpbb\event\main_listener;

/**
 * @covers \spamtroll\phpbb\event\main_listener
 */
final class pm_test extends TestCase
{
    public function test_private_message_events_are_not_subscribed(): void
    {
        self::assertSame([
            'core.user_setup' => 'load_language_on_setup',
            'core.ucp_register_data_after' => 'check_registration',
            'core.posting_modify_submission_errors' => 'check_post',
        ], main_listener::getSubscribedEvents());
    }
}
