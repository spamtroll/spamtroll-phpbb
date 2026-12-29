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

/**
 * Adds the opt-in switch for classifying with the local score thresholds.
 * Defaults to '0': the API's `status` verdict decides, including for boards
 * that upgrade from an earlier release. `config.add` fills in the key only
 * when it is missing, so an existing explicit value is never overwritten.
 */
class m4_add_threshold_override extends \phpbb\db\migration\migration
{
    public static function depends_on()
    {
        return ['\\spamtroll\\phpbb\\migrations\\v10x\\m3_remove_unused_settings'];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function update_data()
    {
        return [
            ['config.add', ['spamtroll_override_thresholds', '0']],
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function revert_data()
    {
        return [
            ['config.remove', ['spamtroll_override_thresholds']],
        ];
    }
}
