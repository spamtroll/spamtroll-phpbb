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

use Spamtroll\Sdk\Http\CurlHttpClient;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * HTTP adapter for the Spamtroll PHP SDK.
 *
 * Thin alias over the SDK's own {@see CurlHttpClient}: the previous
 * ~86-line cURL implementation duplicated it line for line (handle setup,
 * timeout mapping, response shaping) and silently dropped response headers
 * while doing so. Delegation keeps the phpBB service id
 * (`spamtroll.phpbb.http_client`) stable while the wire behaviour lives in
 * exactly one place.
 */
class http_client implements HttpClientInterface
{
    private CurlHttpClient $inner;

    public function __construct(?CurlHttpClient $inner = null)
    {
        $this->inner = $inner ?? new CurlHttpClient();
    }

    /**
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout
    ): HttpResponse {
        return $this->inner->send($method, $url, $headers, $body, $timeout);
    }
}
