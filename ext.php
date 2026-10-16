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

namespace spamtroll\phpbb;

/**
 * Extension lifecycle hook.
 *
 * phpBB auto-discovers services.yml, runs migrations and registers
 * language files; this class additionally refuses to enable on boards
 * that cannot run the extension, so enabling degrades to a clean
 * "not enableable" notice instead of a fatal on the first API call.
 */
class ext extends \phpbb\extension\base
{
    /**
     * The SDK ships a cURL transport (used directly since the adapter
     * consolidation) and the extension targets PHP 8.2+ syntax, so both
     * are hard requirements for enabling.
     */
    public function is_enableable()
    {
        return parent::is_enableable()
            && version_compare(PHP_VERSION, '8.2.0', '>=')
            && extension_loaded('curl')
            && function_exists('curl_init');
    }
}
