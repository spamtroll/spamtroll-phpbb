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

namespace spamtroll\phpbb\migrations\v10x;

class m3_remove_unused_settings extends \phpbb\db\migration\migration
{
    public static function depends_on()
    {
        return ['\\spamtroll\\phpbb\\migrations\\v10x\\m2_default_config'];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function update_data()
    {
        return [
            ['config.remove', ['spamtroll_api_url']],
            ['config.remove', ['spamtroll_check_pm']],
        ];
    }
}
