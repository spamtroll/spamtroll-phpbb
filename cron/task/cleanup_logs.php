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

namespace spamtroll\phpbb\cron\task;

use spamtroll\phpbb\service\logger;

/**
 * Daily cron task that prunes the local Spamtroll scan log according to
 * the configured retention window. Without this, busy boards would grow
 * the table unbounded.
 */
class cleanup_logs extends \phpbb\cron\task\base
{
    /** @var \phpbb\config\config */
    protected $config;

    protected logger $logger;

    /**
     * @param \phpbb\config\config $config
     */
    public function __construct($config, logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    public function run()
    {
        // What "retention < 1" means is decided in exactly one place —
        // logger::normalize_retention_days() — so the cron task and every
        // direct cleanup() caller agree. A missing or garbled config value
        // casts to 0 and is normalised to the default window there.
        $retention = (int) ($this->config['spamtroll_log_retention_days'] ?? logger::DEFAULT_RETENTION_DAYS);
        $this->logger->cleanup($retention);

        $this->config->set('spamtroll_last_log_cleanup', (string) time());
    }

    public function should_run()
    {
        $last = (int) ($this->config['spamtroll_last_log_cleanup'] ?? 0);
        return ($last + 86400) < time();
    }
}
