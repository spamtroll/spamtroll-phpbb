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

namespace spamtroll\phpbb\tests\acp;

use PHPUnit\Framework\TestCase;
use spamtroll\phpbb\acp\main_module;
use spamtroll\phpbb\service\client_factory;
use spamtroll\phpbb\service\logger;
use spamtroll\phpbb\service\scanner;
use spamtroll\phpbb\tests\support\fake_db;
use spamtroll\phpbb\tests\support\fake_request;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

if (!function_exists('add_form_key')) {
    eval('function add_form_key($form_name) { $GLOBALS["spamtroll_test_form_keys"][$form_name] = true; }');
}

if (!function_exists('check_form_key')) {
    eval('function check_form_key($form_name) { return $GLOBALS["spamtroll_test_form_key_valid"] ?? true; }');
}

/**
 * ACP input validation, test-action CSRF gating and transport-error
 * handling (audit: unvalidated saves, GET test action, narrow catch).
 *
 * @covers \spamtroll\phpbb\acp\main_module
 */
final class main_module_validation_test extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved_globals = [];

    /** @var array<string> */
    private static array $global_names = ['config', 'language', 'phpbb_container', 'request', 'template', 'user'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::$global_names as $name) {
            $this->saved_globals[$name] = $GLOBALS[$name] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach (self::$global_names as $name) {
            $GLOBALS[$name] = $this->saved_globals[$name];
            if ($this->saved_globals[$name] === null) {
                unset($GLOBALS[$name]);
            }
        }
        $this->saved_globals = [];
        unset($GLOBALS['spamtroll_test_form_key_valid']);

        parent::tearDown();
    }

    public function test_non_numeric_threshold_is_rejected_and_keeps_the_stored_value(): void
    {
        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_spam_threshold' => 'banana',
        ]));

        self::assertSame('0.7', $config['spamtroll_spam_threshold']);
        self::assertArrayHasKey('S_ERROR', $template->vars);
        self::assertStringContainsString('spamtroll_spam_threshold', (string) $template->vars['S_ERROR']);
        self::assertArrayNotHasKey('S_SUCCESS', $template->vars);
    }

    public function test_zero_and_out_of_range_numbers_are_rejected_never_silently_stored(): void
    {
        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_timeout' => '0',
            'spamtroll_log_retention_days' => '99999',
            'spamtroll_suspicious_threshold' => '2.5',
        ]));

        self::assertSame(5, $config['spamtroll_timeout']);
        self::assertSame(30, $config['spamtroll_log_retention_days']);
        self::assertSame('0.4', $config['spamtroll_suspicious_threshold']);
        $error = (string) $template->vars['S_ERROR'];
        self::assertStringContainsString('spamtroll_timeout', $error);
        self::assertStringContainsString('spamtroll_log_retention_days', $error);
        self::assertStringContainsString('spamtroll_suspicious_threshold', $error);
    }

    public function test_suspicious_threshold_must_stay_below_the_spam_threshold(): void
    {
        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_spam_threshold' => '0.3',
            'spamtroll_suspicious_threshold' => '0.5',
        ]));

        // The pair is stored together or not at all, so the board can
        // never end up with an inverted band.
        self::assertSame('0.7', $config['spamtroll_spam_threshold']);
        self::assertSame('0.4', $config['spamtroll_suspicious_threshold']);
        self::assertStringContainsString('spamtroll_suspicious_threshold', (string) $template->vars['S_ERROR']);
    }

    public function test_invalid_api_url_is_rejected_but_empty_falls_back_to_the_default(): void
    {
        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_api_url' => 'not a url',
        ]));

        self::assertSame('https://api.spamtroll.io/api/v1', $config['spamtroll_api_url']);
        self::assertStringContainsString('spamtroll_api_url', (string) $template->vars['S_ERROR']);

        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_api_url' => 'https://example.com/api/v1',
        ]));

        self::assertSame('https://example.com/api/v1', $config['spamtroll_api_url']);
        self::assertArrayHasKey('S_SUCCESS', $template->vars);
    }

    public function test_valid_settings_are_saved(): void
    {
        $config = $this->default_config();
        $template = $this->run_main($config, array_merge($this->valid_vars(), [
            'spamtroll_timeout' => '10',
            'spamtroll_spam_threshold' => '0.8',
            'spamtroll_suspicious_threshold' => '0.2',
            'spamtroll_log_retention_days' => '90',
            'spamtroll_check_pm' => '0',
        ]));

        self::assertSame('10', $config['spamtroll_timeout']);
        self::assertSame('0.8', $config['spamtroll_spam_threshold']);
        self::assertSame('0.2', $config['spamtroll_suspicious_threshold']);
        self::assertSame('90', $config['spamtroll_log_retention_days']);
        self::assertSame('0', $config['spamtroll_check_pm']);
        self::assertArrayHasKey('S_SUCCESS', $template->vars);
    }

    public function test_test_action_without_a_valid_form_key_is_refused(): void
    {
        $GLOBALS['spamtroll_test_form_key_valid'] = false;
        $http = new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                throw new \Error('must not perform HTTP without a form key');
            }
        };

        $template = $this->run_main($this->default_config(), ['action' => 'test'], $http);

        self::assertSame('FORM_INVALID', $template->vars['S_ERROR'] ?? null);
        self::assertArrayNotHasKey('S_TEST_OK', $template->vars);
        self::assertArrayNotHasKey('S_TEST_ERROR', $template->vars);
    }

    public function test_test_action_survives_a_non_sdk_transport_error(): void
    {
        $http = new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                // cURL DNS/TLS failures surface as plain RuntimeExceptions,
                // not SpamtrollExceptions — the old narrow catch let this
                // bubble up and white-screen the ACP page.
                throw new \RuntimeException('Could not resolve host');
            }
        };

        $config = $this->default_config();
        $template = $this->run_main($config, ['action' => 'test'], $http);

        self::assertArrayHasKey('S_TEST_ERROR', $template->vars);
        self::assertStringContainsString('Could not resolve host', (string) $template->vars['S_TEST_ERROR']);
    }

    public function test_test_action_reports_a_working_connection(): void
    {
        $http = new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                return new HttpResponse(200, '{}', []);
            }
        };

        $template = $this->run_main($this->default_config(), ['action' => 'test'], $http);

        self::assertArrayHasKey('S_TEST_OK', $template->vars);
    }

    private function default_config()
    {
        return new \phpbb\config\config([
            'spamtroll_api_key' => 'test-key',
            'spamtroll_api_url' => 'https://api.spamtroll.io/api/v1',
            'spamtroll_timeout' => 5,
            'spamtroll_spam_threshold' => '0.7',
            'spamtroll_suspicious_threshold' => '0.4',
            'spamtroll_check_post' => 1,
            'spamtroll_check_pm' => 1,
            'spamtroll_check_registration' => 1,
            'spamtroll_log_retention_days' => 30,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function valid_vars(): array
    {
        return [
            'submit' => 'Save',
            'spamtroll_api_key' => 'test-key',
            'spamtroll_api_url' => 'https://api.spamtroll.io/api/v1',
            'spamtroll_timeout' => '5',
            'spamtroll_spam_threshold' => '0.7',
            'spamtroll_suspicious_threshold' => '0.4',
            'spamtroll_check_post' => '1',
            'spamtroll_check_pm' => '1',
            'spamtroll_check_registration' => '1',
            'spamtroll_log_retention_days' => '30',
        ];
    }

    /**
     * @param mixed $config
     * @param array<string, mixed> $vars
     */
    private function run_main($config, array $vars, ?HttpClientInterface $http = null): fake_acp_template
    {
        $http = $http ?? new class () implements HttpClientInterface {
            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                throw new \RuntimeException('must not perform HTTP during a save test');
            }
        };
        $factory = new client_factory($config, $http);
        $state = tempnam(sys_get_temp_dir(), 'spamtroll-acp-');
        self::assertIsString($state);
        $scanner = new scanner($factory, $config, new logger(new fake_db(), 'phpbb_'), null, (string) $state);
        $container = new fake_acp_container($factory, $scanner);

        $template = new fake_acp_template();
        $this->publish_globals($config, new fake_request($vars), $template, $container);

        $module = new main_module();
        $module->u_action = 'index.php';
        $module->main('id', 'settings');

        return $template;
    }

    /**
     * @param mixed $config
     */
    private function publish_globals($config, fake_request $request, fake_acp_template $template, fake_acp_container $container): void
    {
        $GLOBALS['config'] = $config;
        $GLOBALS['language'] = new fake_acp_language();
        $GLOBALS['phpbb_container'] = $container;
        $GLOBALS['request'] = $request;
        $GLOBALS['template'] = $template;
        $GLOBALS['user'] = new \stdClass();
    }
}

final class fake_acp_template
{
    /** @var array<string, mixed> */
    public array $vars = [];

    /**
     * @param mixed $value
     */
    public function assign_var(string $key, $value): void
    {
        $this->vars[$key] = $value;
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function assign_vars(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $this->vars[$key] = $value;
        }
    }
}

final class fake_acp_language
{
    public function add_lang(string $file, string $ext): void
    {
    }

    public function lang(string $key): string
    {
        return $key;
    }
}

final class fake_acp_container
{
    public bool $resolved = false;

    private ?client_factory $factory;

    private ?scanner $scanner;

    public function __construct(?client_factory $factory, ?scanner $scanner)
    {
        $this->factory = $factory;
        $this->scanner = $scanner;
    }

    /**
     * @return mixed
     */
    public function get(string $id)
    {
        $this->resolved = true;
        if ($id === 'spamtroll.phpbb.client_factory' && $this->factory !== null) {
            return $this->factory;
        }
        if ($id === 'spamtroll.phpbb.scanner' && $this->scanner !== null) {
            return $this->scanner;
        }
        throw new \RuntimeException('unexpected service ' . $id);
    }
}
