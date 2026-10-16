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

namespace spamtroll\phpbb\service;

use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
use Spamtroll\Sdk\Http\HttpClientInterface;

/**
 * Builds {@see \Spamtroll\Sdk\Client} instances from the live phpBB
 * configuration, so settings changes in the ACP take effect on the next
 * request without a service-container rebuild.
 */
class client_factory
{
    public const PRODUCT = 'spamtroll-phpbb';

    /**
     * Last-resort version when composer.json cannot be read. Deliberately
     * bogus so a fallback User-Agent can never be mistaken for a release;
     * the shipped package always includes composer.json (see
     * build/build-package.sh), so this path is never the release path.
     */
    public const FALLBACK_VERSION = '0.0.0';

    /** @var \phpbb\config\config */
    protected $config;

    protected HttpClientInterface $http;

    /**
     * @param \phpbb\config\config $config
     */
    public function __construct($config, HttpClientInterface $http)
    {
        $this->config = $config;
        $this->http = $http;
    }

    public function build(): Client
    {
        $base_url = (string) $this->config['spamtroll_api_url'];
        if ($base_url === '') {
            $base_url = ClientConfig::DEFAULT_BASE_URL;
        }

        $timeout = (int) $this->config['spamtroll_timeout'];
        if ($timeout < 1) {
            $timeout = ClientConfig::DEFAULT_TIMEOUT;
        }

        $sdk_config = new ClientConfig(
            $base_url,
            $timeout,
            ClientConfig::DEFAULT_MAX_RETRIES,
            ClientConfig::DEFAULT_RETRY_BASE_DELAY_MS,
            self::user_agent()
        );

        return new Client((string) $this->config['spamtroll_api_key'], $sdk_config, $this->http);
    }

    /**
     * Extension version with the root composer.json as the single source
     * of truth, so a release bump can never leave the User-Agent behind.
     */
    public static function extension_version(): string
    {
        $raw = @\file_get_contents(\dirname(__DIR__) . '/composer.json');
        if (!\is_string($raw)) {
            return self::FALLBACK_VERSION;
        }
        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded) || !isset($decoded['version']) || !\is_string($decoded['version']) || $decoded['version'] === '') {
            return self::FALLBACK_VERSION;
        }
        return $decoded['version'];
    }

    public static function user_agent(): string
    {
        return self::PRODUCT . '/' . self::extension_version();
    }
}
