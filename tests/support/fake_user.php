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

namespace spamtroll\phpbb\tests\support;

/**
 * Minimal stand-in for \phpbb\user with the lang() lookup used by the
 * listener and the data row read for the posting username.
 */
final class fake_user
{
    /** @var array<string, mixed> */
    public $data = [];

    /** @var array<string, string> */
    private array $lang = [];

    public function lang(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }

    public function load_language_file(string $path): void
    {
        if (!is_file($path)) {
            throw new \RuntimeException('Language file not found: ' . $path);
        }

        if (!defined('IN_PHPBB')) {
            define('IN_PHPBB', true);
        }

        $lang = [];
        include $path;
        /** @var array<string, mixed> $loaded */
        $loaded = $lang;

        foreach ($loaded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $this->lang[$key] = $value;
            }
        }
    }
}
