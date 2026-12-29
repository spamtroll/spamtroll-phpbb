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

use Spamtroll\Sdk\Exception\SpamtrollException;
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Response\CheckSpamResponse;

/**
 * Wraps the Spamtroll SDK with phpBB-specific glue: thresholding,
 * fail-open behaviour, and persistence of the verdict to our local log
 * table.
 */
class scanner
{
    protected client_factory $factory;

    /** @var \phpbb\config\config */
    protected $config;

    protected logger $logger;

    /** @var \phpbb\user */
    protected $user;

    /**
     * Explicit quota-state file for tests and multi-board hosts. When
     * null, {@see self::quota_state_path()} falls back to the
     * `spamtroll_quota_state_path` config value and then the system
     * temp directory.
     */
    protected ?string $quota_state_path;

    /**
     * @param \phpbb\config\config $config
     * @param \phpbb\user $user
     */
    public function __construct(client_factory $factory, $config, logger $logger, $user, ?string $quota_state_path = null)
    {
        $this->factory = $factory;
        $this->config = $config;
        $this->logger = $logger;
        $this->user = $user;
        $this->quota_state_path = $quota_state_path;
    }

    public function check_post(string $content, ?string $username, ?string $ip): scan_result
    {
        return $this->scan($content, CheckSpamRequest::SOURCE_FORUM, $ip, $username, null, 'post');
    }

    public function check_registration(
        string $username,
        string $email,
        ?string $ip
    ): scan_result {
        $content = trim($username . ' ' . $email);
        return $this->scan($content, CheckSpamRequest::SOURCE_REGISTRATION, $ip, $username, $email, 'registration');
    }

    private function scan(
        string $content,
        string $source,
        ?string $ip,
        ?string $username,
        ?string $email,
        string $log_type
    ): scan_result {
        if (trim($content) === '') {
            return scan_result::allow_default();
        }

        try {
            $client = $this->factory->build();
            if (!$client->isConfigured()) {
                return scan_result::allow_default();
            }

            $response = $client->checkSpam(new CheckSpamRequest(
                $content,
                $source,
                $ip !== null && $ip !== '' ? $ip : null,
                $username !== null && $username !== '' ? $username : null,
                $email !== null && $email !== '' ? $email : null,
            ));

            // Quota exhausted — record locally for the ACP panel and
            // fail open (let the post / registration through).
            if ($response->httpCode === 402) {
                $this->record_quota_skipped($response);
                return scan_result::allow_default();
            }

            if (!$response->success) {
                error_log('Spamtroll: API returned error for ' . $log_type . ' scan: ' . ($response->error ?? '?'));
                return scan_result::allow_default();
            }

            // A 2xx is not a verdict by itself: an empty body, HTML from a
            // proxy or a WAF, or a JSON envelope without `status` all decode
            // to a response with no classification. Treat it as unscanned —
            // never log it as a clean ("safe") scan.
            if (!$this->response_has_verdict($response)) {
                error_log('Spamtroll: API returned HTTP ' . $response->httpCode . ' with no verdict for ' . $log_type . ' scan');
                return scan_result::allow_default();
            }

            $result = $this->build_result($response);
            $this->safe_log($log_type, $ip, $username, $result, $content);

            return $result;
        } catch (SpamtrollException $e) {
            // Fail-open: never block legitimate traffic on an outage.
            error_log('Spamtroll: API exception during ' . $log_type . ' scan: ' . $e->getMessage());
            return scan_result::allow_default();
        } catch (\Throwable $e) {
            error_log('Spamtroll: Unexpected error during ' . $log_type . ' scan: ' . $e->getMessage());
            return scan_result::allow_default();
        }
    }

    private function build_result(CheckSpamResponse $response): scan_result
    {
        $score = $response->getSpamScore();

        if ($this->uses_override_thresholds()) {
            // Legacy path: classify by the locally configured normalised
            // score thresholds instead of the API verdict. Kept behind the
            // opt-in setting for boards that tuned those numbers.
            $spam_threshold = $this->float_config('spamtroll_spam_threshold', 0.70);
            $suspicious_threshold = $this->float_config('spamtroll_suspicious_threshold', 0.40);

            if ($response->isSpam() || $score >= $spam_threshold) {
                $action = scan_result::ACTION_BLOCK;
                $status = 'blocked';
            } elseif ($score >= $suspicious_threshold) {
                $action = scan_result::ACTION_MODERATE;
                $status = 'suspicious';
            } else {
                $action = scan_result::ACTION_ALLOW;
                $status = 'safe';
            }
        } else {
            // Default: the backend's `status` decides; the score is for
            // display only. An unknown status falls through to allow so a
            // future verdict name cannot make an old board start blocking.
            $status = $response->getStatus();
            if ($status === CheckSpamResponse::STATUS_BLOCKED) {
                $action = scan_result::ACTION_BLOCK;
            } elseif ($status === CheckSpamResponse::STATUS_SUSPICIOUS) {
                $action = scan_result::ACTION_MODERATE;
            } else {
                $action = scan_result::ACTION_ALLOW;
            }
        }

        return new scan_result(
            $status,
            $action,
            $score,
            $response->getRawSpamScore(),
            $response->getSymbols(),
            true
        );
    }

    /**
     * Whether the response actually carries a verdict.
     *
     * The SDK's getStatus() falls back to `safe` when the response has no
     * status field, so inspect the raw payload instead of trusting it.
     */
    private function response_has_verdict(CheckSpamResponse $response): bool
    {
        $payload = $response->data;
        if (isset($payload['success']) && $payload['success'] === true
            && isset($payload['data']) && is_array($payload['data'])) {
            $scan = $payload['data'];
        } elseif (isset($payload['data']) && is_array($payload['data'])) {
            $scan = $payload['data'];
        } else {
            $scan = $payload;
        }

        return $response->success
            && isset($scan['status'])
            && is_string($scan['status']);
    }

    private function uses_override_thresholds(): bool
    {
        $value = $this->config['spamtroll_override_thresholds'] ?? null;
        if ($value === null || $value === '') {
            return false;
        }
        return in_array($value, [1, '1', true], true);
    }

    private function safe_log(
        string $type,
        ?string $ip,
        ?string $username,
        scan_result $result,
        string $content
    ): void {
        try {
            $this->logger->log([
                'content_type' => $type,
                'ip_address' => $ip,
                'username' => $username,
                'status' => $result->status,
                'spam_score' => $result->score,
                'raw_score' => $result->raw_score,
                'symbols' => $result->symbols,
                'action_taken' => $result->action,
                'content_preview' => $content,
            ]);
        } catch (\Throwable $e) {
            // Logging failures must never block the main flow.
            error_log('Spamtroll: failed to write scan log: ' . $e->getMessage());
        }
    }

    private function float_config(string $key, float $default): float
    {
        $value = $this->config[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        return (float) $value;
    }

    /**
     * Records a quota-exhausted scan in a dedicated JSON state file
     * updated under an exclusive flock().
     *
     * The previous implementation kept the per-day counter in the
     * `spamtroll_quota_skipped_log` config key via read-modify-write.
     * \phpbb\config\config serves every request from a per-process
     * snapshot, so two concurrent 402s both read the same stale blob
     * and one increment is lost — serialising around the config object
     * cannot fix a read that never reaches the database. The state file
     * is read fresh inside the locked section, so increments serialize
     * exactly, and the hot path never calls `$this->config->set()`,
     * which keeps quota writes from touching the config table that
     * admin saves go through.
     *
     * The legacy config blob is still read by
     * {@see self::get_quota_skipped_stats()} as frozen pre-upgrade
     * history; it is never written here.
     */
    private function record_quota_skipped(CheckSpamResponse $response): void
    {
        $usage = method_exists($response, 'getQuotaUsage') ? $response->getQuotaUsage() : [];

        try {
            $this->increment_quota_state(is_array($usage) ? $usage : []);
        } catch (\Throwable $e) {
            // Quota accounting must never break the fail-open scan path.
            error_log('Spamtroll: failed to record quota skip: ' . $e->getMessage());
        }
    }

    /**
     * Read-modify-write of the quota state file. The caller-visible
     * guarantee: the whole body runs while an exclusive lock on the
     * file itself is held, so concurrent 402s serialize and no
     * increment is lost.
     *
     * @param array<string, mixed> $usage
     */
    private function increment_quota_state(array $usage): void
    {
        $handle = @fopen($this->quota_state_path(), 'c+');
        if (!is_resource($handle)) {
            throw new \RuntimeException('Cannot open quota state file.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock quota state file.');
            }

            try {
                $stored = $this->decode_quota_state((string) stream_get_contents($handle));
                $days = isset($stored['days']) && is_array($stored['days'])
                    ? $this->sanitize_day_counts($stored['days'])
                    : [];
                $today = gmdate('Y-m-d');
                $days[$today] = ($days[$today] ?? 0) + 1;

                $cutoff = gmdate('Y-m-d', strtotime('-30 days'));
                foreach (array_keys($days) as $day) {
                    if ($day < $cutoff) {
                        unset($days[$day]);
                    }
                }

                $payload = json_encode([
                    'days' => $days,
                    'last_at' => time(),
                    'last_usage' => $usage,
                ]);
                if (!is_string($payload)) {
                    throw new \RuntimeException('Cannot encode quota state.');
                }

                // In-place rewrite under the lock: every contender opens
                // the same inode, so unlike rename-based writes a late
                // locker can never resurrect a stale copy over a newer one.
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, $payload);
                fflush($handle);
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Where quota increments live. Hosts running several boards off one
     * temp directory can pin each board to its own file through the
     * (optional, read-only) `spamtroll_quota_state_path` config value;
     * no schema change is involved.
     */
    private function quota_state_path(): string
    {
        if (is_string($this->quota_state_path) && $this->quota_state_path !== '') {
            return $this->quota_state_path;
        }

        $configured = $this->config['spamtroll_quota_state_path'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return rtrim((string) sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR . 'spamtroll-phpbb-quota.json';
    }

    /**
     * Reads the quota state file under a shared lock. Missing,
     * unreadable, or corrupt state reads as empty — the ACP panel then
     * falls back to the legacy config blob.
     *
     * @return array<string, mixed>
     */
    private function read_quota_state_file(): array
    {
        $path = $this->quota_state_path();
        if (!is_file($path)) {
            return [];
        }

        $handle = @fopen($path, 'r');
        if (!is_resource($handle)) {
            return [];
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                return [];
            }

            try {
                return $this->decode_quota_state((string) stream_get_contents($handle));
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode_quota_state(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Keeps only well-formed day entries (`YYYY-MM-DD` → int count) so
     * a hand-edited state file or legacy blob cannot poison the stats.
     *
     * @param array<mixed, mixed> $days
     * @return array<string, int>
     */
    private function sanitize_day_counts(array $days): array
    {
        $clean = [];
        foreach ($days as $day => $count) {
            if (!is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
                continue;
            }
            if (!is_numeric($count)) {
                continue;
            }
            $clean[$day] = (int) $count;
        }
        return $clean;
    }

    /**
     * Sums the frozen legacy blob with the authoritative state file.
     * The two stores are disjoint by construction — every 402 writes
     * exactly one of them depending on the code version — so the sum
     * cannot double-count.
     *
     * @param array<mixed, mixed> $legacy
     * @param array<mixed, mixed> $current
     * @return array<string, int>
     */
    private function merge_day_counts(array $legacy, array $current): array
    {
        $merged = $this->sanitize_day_counts($legacy);
        foreach ($this->sanitize_day_counts($current) as $day => $count) {
            $merged[$day] = ($merged[$day] ?? 0) + $count;
        }
        return $merged;
    }

    /**
     * Public accessor for the ACP module that surfaces "X messages
     * were not scanned because scan quota was exhausted, upgrade
     * your plan". Always returns the canonical shape so the template
     * can render without null-checks.
     *
     * @return array{total: int, today: int, days: array<string,int>, last_usage: array<string,mixed>, last_at: int}
     */
    public function get_quota_skipped_stats(int $days = 7): array
    {
        $legacy = $this->load_quota_log();
        $state = $this->read_quota_state_file();
        $byDay = $this->merge_day_counts(
            isset($legacy['days']) && is_array($legacy['days']) ? $legacy['days'] : [],
            isset($state['days']) && is_array($state['days']) ? $state['days'] : []
        );
        $cutoff = gmdate('Y-m-d', strtotime('-' . max(1, $days) . ' days'));

        $window = [];
        $total = 0;
        foreach ($byDay as $day => $count) {
            if (!is_string($day) || !is_int($count) || $day < $cutoff) {
                continue;
            }
            $window[$day] = $count;
            $total += $count;
        }

        // Freshest usage block wins: the state file moves on every 402,
        // the legacy blob only when seeded externally.
        $state_at = isset($state['last_at']) && is_int($state['last_at']) ? $state['last_at'] : 0;
        $legacy_at = isset($legacy['last_at']) && is_int($legacy['last_at']) ? $legacy['last_at'] : 0;
        $fresh = $state_at >= $legacy_at ? $state : $legacy;

        $today = gmdate('Y-m-d');
        return [
            'total' => $total,
            'today' => $byDay[$today] ?? 0,
            'days' => $window,
            'last_usage' => isset($fresh['last_usage']) && is_array($fresh['last_usage']) ? $fresh['last_usage'] : [],
            'last_at' => isset($fresh['last_at']) && is_int($fresh['last_at']) ? $fresh['last_at'] : 0,
        ];
    }

    /**
     * Legacy quota blob in the `spamtroll_quota_skipped_log` config key.
     * Read-only since quota increments moved to the locked state file;
     * kept so pre-upgrade history (and externally seeded notices) stay
     * visible in the ACP panel.
     *
     * @return array<string, mixed>
     */
    private function load_quota_log(): array
    {
        $raw = (string) ($this->config['spamtroll_quota_skipped_log'] ?? '');
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
