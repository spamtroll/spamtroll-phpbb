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

namespace spamtroll\phpbb\acp;

use spamtroll\phpbb\service\client_factory;
use spamtroll\phpbb\service\scanner;

/**
 * ACP "Settings" form for the Spamtroll extension.
 *
 * Mounted by phpBB through {@see main_info}. phpBB does **not** build ACP
 * modules through the DI container: includes/functions_module.php:598-600
 * does a bare `$class_name = $this->p_name; $this->module = new
 * $class_name($this);` and the file contains no reference to
 * $phpbb_container at all. A constructor with required arguments therefore
 * fataled with ArgumentCountError the moment an administrator opened the
 * module. Dependencies are resolved inside main() from globals and the
 * container instead — the same pattern phpBB's own bundled modules use
 * (see includes/acp/acp_extensions.php:41-55).
 *
 * The class is intentionally thin — it just maps form fields to config
 * rows and exposes a "Test connection" action that hits `GET /scan/status`
 * via the SDK.
 */
class main_module
{
    public string $u_action = '';
    public string $page_title = '';
    public string $tpl_name = '';

    // Assigned by phpBB at functions_module.php:677. Declared explicitly
    // because creating it dynamically is deprecated as of PHP 8.2.
    public string $module_path = '';

    /** @var \phpbb\config\config */
    protected $config;

    protected client_factory $factory;

    protected scanner $scanner;

    /** @var \phpbb\language\language */
    protected $language;

    /** @var \phpbb\request\request_interface */
    protected $request;

    /** @var \phpbb\template\template */
    protected $template;

    /** @var \phpbb\user */
    protected $user;

    /**
     * Field name => default value. Drives both rendering and persistence.
     *
     * @var array<string, string|int>
     */
    private const FIELDS = [
        'spamtroll_api_key' => '',
        'spamtroll_api_url' => 'https://api.spamtroll.io/api/v1',
        'spamtroll_timeout' => 5,
        'spamtroll_spam_threshold' => '0.7',
        'spamtroll_suspicious_threshold' => '0.4',
        'spamtroll_check_post' => 1,
        'spamtroll_check_pm' => 1,
        'spamtroll_check_registration' => 1,
        'spamtroll_log_retention_days' => 30,
    ];

    // No constructor on purpose. phpBB calls `new $class_name($this)`
    // (functions_module.php:600); PHP discards the argument when the class
    // declares no constructor, which is how every bundled ACP module works
    // (includes/acp/acp_extensions.php has none either).

    public function main(string $id, string $mode): void
    {
        // register_compatibility_globals() publishes these
        // (includes/compatibility_globals.php:40,60).
        global $config, $language, $phpbb_container, $request, $template, $user;

        $this->config = $config;
        $this->language = $language;
        $this->request = $request;
        $this->template = $template;
        $this->user = $user;
        $this->factory = $phpbb_container->get('spamtroll.phpbb.client_factory');
        $this->scanner = $phpbb_container->get('spamtroll.phpbb.scanner');

        $this->page_title = 'ACP_SPAMTROLL_SETTINGS';
        $this->tpl_name = 'acp_spamtroll_settings';

        if (is_object($this->language) && method_exists($this->language, 'add_lang')) {
            $this->language->add_lang('acp/spamtroll', 'spamtroll/phpbb');
        }

        $action = $this->request->variable('action', '');
        $form_key = 'acp_spamtroll_settings';
        if (function_exists('add_form_key')) {
            add_form_key($form_key);
        }

        if ($action === 'test') {
            // The test action performs a live outbound request, so it
            // requires the same form key as a settings save — a plain GET
            // link without a valid token must not be able to trigger it
            // (CSRF).
            if (function_exists('check_form_key') && !check_form_key($form_key)) {
                $this->template->assign_var('S_ERROR', $this->translate('FORM_INVALID'));
            } else {
                $this->handle_test_connection();
            }
        } elseif ($this->request->is_set_post('submit')) {
            if (function_exists('check_form_key') && !check_form_key($form_key)) {
                $this->template->assign_var('S_ERROR', $this->translate('FORM_INVALID'));
            } else {
                $invalid = $this->save_form();
                if ($invalid === []) {
                    $this->template->assign_var('S_SUCCESS', $this->translate('CONFIG_UPDATED'));
                } else {
                    $this->template->assign_var('S_ERROR', $this->invalid_message($invalid));
                }
            }
        }

        $this->render_form();
    }

    /**
     * Validate the submitted settings and persist the valid ones.
     *
     * Every numeric field is read as a raw string first and only stored
     * when it parses and sits inside its sane range. The previous code
     * cast blindly — a non-numeric spam threshold became (float) 0.0,
     * which blocks every submission — so invalid input now keeps the
     * stored value instead of silently storing a dangerous one.
     *
     * @return array<int, string> Names of the rejected fields.
     */
    private function save_form(): array
    {
        $invalid = [];

        $api_key = trim((string) $this->request->variable('spamtroll_api_key', '', true));
        $this->config->set('spamtroll_api_key', $api_key);

        $api_url = trim((string) $this->request->variable('spamtroll_api_url', (string) self::FIELDS['spamtroll_api_url'], true));
        if ($api_url === '' || self::is_valid_api_url($api_url)) {
            $this->config->set('spamtroll_api_url', $api_url);
        } else {
            $invalid[] = 'spamtroll_api_url';
        }

        $timeout = self::validate_int_in_range(
            (string) $this->request->variable('spamtroll_timeout', (string) self::FIELDS['spamtroll_timeout'], true),
            1,
            60
        );
        if ($timeout === null) {
            $invalid[] = 'spamtroll_timeout';
        } else {
            $this->config->set('spamtroll_timeout', (string) $timeout);
        }

        $spam = self::validate_threshold(
            (string) $this->request->variable('spamtroll_spam_threshold', (string) self::FIELDS['spamtroll_spam_threshold'], true)
        );
        $suspicious = self::validate_threshold(
            (string) $this->request->variable('spamtroll_suspicious_threshold', (string) self::FIELDS['spamtroll_suspicious_threshold'], true)
        );
        if ($spam === null) {
            $invalid[] = 'spamtroll_spam_threshold';
        }
        if ($suspicious === null) {
            $invalid[] = 'spamtroll_suspicious_threshold';
        }
        if ($spam !== null && $suspicious !== null && $suspicious >= $spam) {
            $invalid[] = 'spamtroll_suspicious_threshold';
        } else {
            if ($spam !== null) {
                $this->config->set('spamtroll_spam_threshold', (string) $spam);
            }
            if ($suspicious !== null) {
                $this->config->set('spamtroll_suspicious_threshold', (string) $suspicious);
            }
        }

        foreach (['spamtroll_check_post', 'spamtroll_check_pm', 'spamtroll_check_registration'] as $key) {
            $raw = $this->request->variable($key, 1);
            $this->config->set($key, in_array($raw, [1, '1', true], true) ? '1' : '0');
        }

        $retention = self::validate_int_in_range(
            (string) $this->request->variable('spamtroll_log_retention_days', (string) self::FIELDS['spamtroll_log_retention_days'], true),
            1,
            365
        );
        if ($retention === null) {
            $invalid[] = 'spamtroll_log_retention_days';
        } else {
            $this->config->set('spamtroll_log_retention_days', (string) $retention);
        }

        return $invalid;
    }

    /**
     * Whole-number input within [$min, $max]. Anything else — text,
     * decimals, out-of-range values — is rejected as null so the caller
     * keeps the stored value.
     */
    private static function validate_int_in_range(string $raw, int $min, int $max): ?int
    {
        $raw = trim($raw);
        if (!preg_match('/^\d+$/', $raw)) {
            return null;
        }
        $value = (int) $raw;
        if ($value < $min || $value > $max) {
            return null;
        }
        return $value;
    }

    /**
     * Normalised score threshold in [0.0, 1.0], or null when the input is
     * not a number in that band.
     */
    private static function validate_threshold(string $raw): ?float
    {
        $raw = trim($raw);
        if (!is_numeric($raw)) {
            return null;
        }
        $value = (float) $raw;
        if ($value < 0.0 || $value > 1.0) {
            return null;
        }
        return $value;
    }

    private static function is_valid_api_url(string $url): bool
    {
        if (strlen($url) > 255) {
            return false;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * @param array<int, string> $invalid
     */
    private function invalid_message(array $invalid): string
    {
        return 'Invalid value for ' . implode(', ', $invalid) . '. The previous value was kept.';
    }

    private function render_form(): void
    {
        foreach (self::FIELDS as $key => $default) {
            $current = $this->config[$key] ?? $default;
            $this->template->assign_var(strtoupper($key), $current);
        }
        $this->template->assign_var('U_ACTION', $this->u_action);
        $this->template->assign_var('U_TEST_ACTION', $this->u_action . '&amp;action=test');

        // Quota-skipped panel — only populated when at least one scan
        // was skipped because of HTTP 402 in the trailing 7 days.
        // Template gates the whole block on S_QUOTA_SKIPPED so an
        // empty log produces zero output.
        $stats = $this->scanner->get_quota_skipped_stats(7);
        if ($stats['total'] > 0) {
            $usage = $stats['last_usage'];
            $current = isset($usage['current']) && is_numeric($usage['current']) ? (int) $usage['current'] : 0;
            $limit = isset($usage['limit']) && is_numeric($usage['limit']) ? (int) $usage['limit'] : 0;
            $plan = isset($usage['plan']) && is_string($usage['plan']) ? $usage['plan'] : 'free';
            // Render the body string in PHP rather than the template
            // engine — phpBB's STX templates don't support sprintf
            // interpolation, and pulling Twig in just for one banner
            // isn't worth it. Heading + body land as opaque strings.
            $heading = sprintf($this->translate('SPAMTROLL_QUOTA_SKIPPED_HEADING'), (int) $stats['total']);
            if ($limit > 0) {
                $body = sprintf(
                    $this->translate('SPAMTROLL_QUOTA_SKIPPED_BODY'),
                    (int) $stats['total'],
                    $current,
                    $limit,
                    utf8_htmlspecialchars($plan),
                );
            } else {
                $body = sprintf(
                    $this->translate('SPAMTROLL_QUOTA_SKIPPED_BODY_NO_USAGE'),
                    (int) $stats['total'],
                );
            }
            $this->template->assign_vars([
                'S_QUOTA_SKIPPED' => true,
                'L_SPAMTROLL_QUOTA_SKIPPED_HEADING' => $heading,
                'S_QUOTA_SKIPPED_MESSAGE' => $body,
                'U_QUOTA_SKIPPED_UPGRADE' => 'https://spamtroll.io/faq#limits',
            ]);
        }
    }

    private function handle_test_connection(): void
    {
        try {
            $client = $this->factory->build();
            if (!$client->isConfigured()) {
                $this->template->assign_var('S_TEST_ERROR', $this->translate('TEST_NO_KEY'));
                return;
            }
            $response = $client->testConnection();
            if ($response->isConnectionValid()) {
                $this->template->assign_var('S_TEST_OK', $this->translate('TEST_OK'));
            } else {
                $msg = $response->error ?? ('HTTP ' . $response->httpCode);
                $this->template->assign_var('S_TEST_ERROR', $this->translate('TEST_FAIL') . ': ' . $msg);
            }
        } catch (\Throwable $e) {
            // Transport failures are plain \RuntimeExceptions, not
            // SpamtrollExceptions — catching only the SDK type let a DNS
            // or TLS error bubble up and white-screen the ACP page.
            $this->template->assign_var('S_TEST_ERROR', $this->translate('TEST_FAIL') . ': ' . $e->getMessage());
        }
    }

    private function translate(string $key): string
    {
        if (is_object($this->language) && method_exists($this->language, 'lang')) {
            $translated = $this->language->lang($key);
            if (is_string($translated) && $translated !== '' && $translated !== $key) {
                return $translated;
            }
        }
        return $key;
    }
}
