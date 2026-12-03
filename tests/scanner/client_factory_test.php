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
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Pins the SDK User-Agent to the root composer.json "version" so a release
 * bump can never leave a hardcoded User-Agent behind.
 *
 * Lives in tests/scanner because the phpunit unit suite discovers
 * tests/scanner (a dedicated tests/service directory would need a
 * phpunit.xml.dist change, which is out of scope for this fix).
 *
 * @covers \spamtroll\phpbb\service\client_factory
 */
final class client_factory_test extends TestCase
{
    public function test_build_sets_user_agent_from_composer_json(): void
    {
        $factory = new client_factory($this->config(), $this->stub_http());
        $client = $factory->build();

        self::assertSame('spamtroll-phpbb/' . $this->composer_version(), $client->getConfig()->userAgent);
    }

    public function test_build_ignores_a_stored_api_url_and_only_attempts_once(): void
    {
        $factory = new client_factory($this->config(), $this->stub_http());
        $config = $factory->build()->getConfig();

        self::assertSame('https://api.spamtroll.io/api/v1', $config->baseUrl);
        self::assertSame(1, $config->maxRetries);
    }

    public function test_user_agent_helper_tracks_composer_json(): void
    {
        self::assertSame('spamtroll-phpbb/' . $this->composer_version(), client_factory::user_agent());
        self::assertSame('spamtroll-phpbb/' . $this->composer_version(), client_factory::PRODUCT . '/' . client_factory::extension_version());
    }

    private function composer_version(): string
    {
        $decoded = \json_decode((string) \file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true);
        if (!\is_array($decoded) || !isset($decoded['version']) || !\is_string($decoded['version']) || $decoded['version'] === '') {
            self::fail('composer.json must define a non-empty string "version"');
        }

        return $decoded['version'];
    }

    private function config()
    {
        return new \phpbb\config\config([
            'spamtroll_api_key' => 'test-key',
            'spamtroll_api_url' => 'https://legacy.invalid/api/v1',
            'spamtroll_timeout' => 5,
        ]);
    }

    private function stub_http(): HttpClientInterface
    {
        return new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                return new HttpResponse(200, '{}', []);
            }
        };
    }
}
