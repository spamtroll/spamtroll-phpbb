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
use spamtroll\phpbb\tests\support\event_harness;
use spamtroll\phpbb\tests\support\fake_request;
use spamtroll\phpbb\tests\support\fake_user;
use spamtroll\phpbb\tests\support\listener_builder;
use spamtroll\phpbb\tests\support\recording_http;

/**
 * Frontend language loading regression.
 *
 * phpBB loads an extension's language files only when core.user_setup
 * adds them to lang_set_ext (phpBB/phpbb/user.php:205-247). Without that
 * registration language/en/common.php is never read and the listener
 * falls back to its hardcoded English strings.
 *
 * @covers \spamtroll\phpbb\event\main_listener
 */
final class language_test extends TestCase
{
    public function test_user_setup_announces_the_common_language_set(): void
    {
        $events = main_listener::getSubscribedEvents();

        self::assertArrayHasKey('core.user_setup', $events);
        self::assertSame('load_language_on_setup', $events['core.user_setup']);

        [, , $result] = $this->listener_with_phpbb_language_loading(
            listener_builder::verdict_http(0.0, 'safe')
        );

        self::assertContains(
            ['ext_name' => 'spamtroll/phpbb', 'lang_set' => 'common'],
            $result['lang_set_ext']
        );
    }

    public function test_blocked_registration_uses_the_language_file_message(): void
    {
        $expected = $this->common_strings()['SPAMTROLL_BLOCKED'];
        [$listener] = $this->listener_with_phpbb_language_loading(
            listener_builder::verdict_http(0.95, 'blocked')
        );

        $result = event_harness::trigger(
            event_harness::ucp_register_data_after(),
            static fn ($event) => $listener->check_registration($event)
        );

        self::assertSame([$expected], $result['error']);
    }

    public function test_blocked_post_uses_the_language_file_message(): void
    {
        $expected = $this->common_strings()['SPAMTROLL_BLOCKED'];
        [$listener] = $this->listener_with_phpbb_language_loading(
            listener_builder::verdict_http(0.95, 'blocked'),
            new fake_request(['message' => 'Buy cheap pills now!'])
        );

        $result = event_harness::trigger(
            event_harness::posting_modify_submission_errors(),
            static fn ($event) => $listener->check_post($event)
        );

        self::assertSame([$expected], $result['error']);
    }

    public function test_queued_post_uses_the_language_file_message(): void
    {
        $expected = $this->common_strings()['SPAMTROLL_QUEUED'];
        [$listener] = $this->listener_with_phpbb_language_loading(
            listener_builder::verdict_http(0.5, 'suspicious'),
            new fake_request(['message' => 'Borderline content'])
        );

        $result = event_harness::trigger(
            event_harness::posting_modify_submission_errors(),
            static fn ($event) => $listener->check_post($event)
        );

        self::assertSame([$expected], $result['error']);
    }

    /**
     * Builds a listener, runs core.user_setup through the same filtered
     * event return phpBB uses, and loads every language set the listener
     * registered for the current language into the fake user.
     *
     * @return array{0: main_listener, 1: fake_user, 2: array<string, mixed>}
     */
    private function listener_with_phpbb_language_loading(
        recording_http $http,
        ?fake_request $request = null
    ): array {
        $user = new fake_user();
        $listener = listener_builder::build($http, $request, [], $user);

        $events = main_listener::getSubscribedEvents();
        // Only run the handler when the listener is actually subscribed,
        // exactly as phpBB's dispatcher would.
        if (($events['core.user_setup'] ?? null) === 'load_language_on_setup') {
            $result = event_harness::trigger(
                event_harness::user_setup(),
                static fn ($event) => $listener->load_language_on_setup($event)
            );
        } else {
            $result = event_harness::trigger(
                event_harness::user_setup(),
                static function ($event): void {
                }
            );
        }

        foreach ($result['lang_set_ext'] as $entry) {
            self::assertIsArray($entry);
            self::assertSame('spamtroll/phpbb', $entry['ext_name'] ?? null);
            $lang_set = $entry['lang_set'] ?? null;
            self::assertIsString($lang_set);
            $user->load_language_file(
                __DIR__ . '/../../language/en/' . $lang_set . '.php'
            );
        }

        return [$listener, $user, $result];
    }

    /**
     * @return array<string, string>
     */
    private function common_strings(): array
    {
        $user = new fake_user();
        $user->load_language_file(__DIR__ . '/../../language/en/common.php');

        $blocked = $user->lang('SPAMTROLL_BLOCKED');
        $queued = $user->lang('SPAMTROLL_QUEUED');
        self::assertNotSame('SPAMTROLL_BLOCKED', $blocked);
        self::assertNotSame('SPAMTROLL_QUEUED', $queued);

        return [
            'SPAMTROLL_BLOCKED' => $blocked,
            'SPAMTROLL_QUEUED' => $queued,
        ];
    }
}
