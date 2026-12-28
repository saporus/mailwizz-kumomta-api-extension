<?php declare(strict_types=1);

// Shared by workers using the same endpoint and tenant key. Stores no credential,
// recipient, or message content. Never sleeps while holding the cooldown lock.
final class MagicSmtpCooldown
{
    private $path;
    private $clock;
    private $jitter;

    // Store only fixed codes and timestamps. Response text can contain private data.
    private const CAUSES = [
        'sender_budget_exhausted' => 'Sender budget exhausted',
        'fresh_bounce_reporting_unavailable' => 'Bounce reporting is unavailable',
        'memory_admission_limited' => 'Kumo is limiting new submissions',
        'recovery_inflight' => 'Kumo recovery slots are busy',
        'recovery_rate_limited' => 'Kumo recovery rate limit reached',
        'memory_cutoff' => 'Kumo memory limit reached',
        'sender_rotation_unavailable' => 'Sender rotation is unavailable',
        'rate_limited' => 'Submission rate limit reached',
        'unavailable' => 'Kumo is temporarily unavailable',
        'unknown' => 'The earlier reason is unavailable',
    ];

    private $notice = [];
    private $localUntil = 0;

    private static function noticeFor(?array $response, int $status, int $now, int $delay, string $date): array
    {
        $error = $response['error'] ?? null;
        $cause = 'unavailable';
        if ($error === 'memory_admission_limited') {
            $reason = $response['reason'] ?? null;
            $cause = in_array($reason, ['fresh_bounce_reporting_unavailable', 'recovery_inflight',
                'recovery_rate_limited', 'memory_cutoff'], true) ? $reason : $error;
        } elseif ($error === 'sender_rotation_unavailable' || $error === 'rate_limited') {
            $cause = $error;
        } elseif ($error === 'sender_budget_exhausted' && $status === 429
            && ($response['retryable'] ?? null) === true
            && in_array($response['accepted'] ?? null, [false, 0], true)
            && ($response['DispatchAttempted'] ?? null) === false) {
            $cause = $error;
            foreach (['Admitted'=>false, 'ok'=>false, 'success'=>false, 'successCount'=>0, 'success_count'=>0] as $key=>$expected) {
                if (array_key_exists($key, $response) && $response[$key] !== $expected) $cause = 'unavailable';
            }
        }
        $stamp = $now;
        if ($date !== '' && strlen($date) === 29 && strpos($date, chr(0)) === false) {
            $parsed = DateTimeImmutable::createFromFormat(DATE_RFC7231, $date, new DateTimeZone('UTC'));
            if ($parsed && abs($parsed->getTimestamp() - $now) <= 300) $stamp = $parsed->getTimestamp();
        }
        // Report Kumo's full interval separately from the worker's capped wait and jitter.
        $retryAt = $delay > 0 && $delay <= 604800 ? $stamp + $delay : 0;
        $reset = 0;
        if ($cause === 'sender_budget_exhausted' && $retryAt && $delay <= 86400) {
            // Hourly and daily budgets roll over on UTC boundaries. The server
            // rounds up fractional seconds and the HTTP date has second precision.
            $boundary = (int)round($retryAt / 3600) * 3600;
            if (abs($retryAt - $boundary) <= 2 && $boundary > $stamp) $reset = $boundary;
        }
        $notice = ['cause'=>$cause, 'status'=>$status, 'retry_at'=>$retryAt, 'reset_at'=>$reset];
        $checked = $response['senderBudgetCheckedAt'] ?? null;
        if ($cause === 'sender_budget_exhausted' && ($response['accepted'] ?? null) === false
            && is_int($checked) && $checked > 0 && $checked >= ($now - 300) * 1000
            && $checked <= $now * 1000 + 999) {
            $notice['sender_budget_checked_at'] = $checked;
        }
        return $notice;
    }

    public function delayMessage(int $wait, bool $worker, bool $local): string
    {
        $now = ($this->clock)();
        $data = $this->notice;
        $cause = $data['cause'] ?? null;
        if (!is_string($cause) || !isset(self::CAUSES[$cause])) $cause = 'unknown';
        $status = $data['status'] ?? null;
        $label = self::CAUSES[$cause];
        if (is_int($status) && $status >= 400 && $status <= 599) $label .= " (HTTP $status)";
        $reset = $data['reset_at'] ?? null;
        $retry = $data['retry_at'] ?? null;
        $budget = $cause === 'sender_budget_exhausted';
        if ($budget && is_int($reset) && $reset > $now && $reset <= $now + 86700 && $reset % 3600 === 0) {
            $label .= '. Expected reset at ' . gmdate('d M Y H:i', $reset) . ' UTC' . ($local ? ' (from the earlier refusal)' : '');
        } elseif (is_int($retry) && $retry > $now && $retry <= $now + 605100) {
            $label .= '. Kumo retry time ' . gmdate('d M Y H:i:s', $retry) . ' UTC';
        } elseif ($budget) {
            $label .= '. No confirmed future reset time';
        }
        if ($wait > 0) {
            $label .= '. Local cooldown ends at ' . gmdate('d M Y H:i:s', $this->localUntil ?: ($now + $wait)) . ' UTC';
        }
        $outcome = $worker ? 'Campaign recipients remain queued.'
            : ($local ? 'This attempt was stopped before submission.'
                : ($budget ? 'Kumo did not accept this message.' : 'Check submission status before retrying.'));
        return 'Sending is temporarily delayed. ' . $label . '. ' . $outcome;
    }

    public function __construct(string $directory, string $endpoint, string $key, ?callable $clock = null, ?callable $jitter = null)
    {
        $this->path = $directory . '/magicsmtp-cooldown-' . hash('sha256', $endpoint . "\0" . $key) . '.json';
        $this->clock = $clock ?? static function (): int { return time(); };
        $this->jitter = $jitter ?? static function (): int { return random_int(0, 10); };
    }

    public function remaining(): int { return $this->snapshot()['remaining']; }

    public function snapshot(): array { return $this->access(null); }

    public static function isRecoveryRefusal(?array $response, int $status): bool
    {
        return $status === 429
            && ($response['error'] ?? null) === 'memory_admission_limited'
            && ($response['reason'] ?? null) === 'recovery_inflight'
            && ($response['retryable'] ?? null) === true
            // Kumo emits JSON false. A legacy zero is safe only with the
            // same explicit pre-dispatch proof. Never guess from a 429.
            && ($response['DispatchAttempted'] ?? null) === false
            && in_array($response['accepted'] ?? null, [false, 0], true)
            && (!array_key_exists('Admitted', $response) || $response['Admitted'] === false)
            && (!array_key_exists('success', $response) || $response['success'] === false)
            && (!array_key_exists('ok', $response) || $response['ok'] === false)
            && (!array_key_exists('successCount', $response) || $response['successCount'] === 0)
            && (!array_key_exists('success_count', $response) || $response['success_count'] === 0);
    }

    public function defer(string $header, $body, ?array $response = null, int $status = 0, string $responseDate = ''): int
    {
        $now = ($this->clock)();
        $headerDelay = ctype_digit(trim($header)) ? (int)$header : (($date = strtotime($header)) !== false ? $date - $now : 0);
        $bodyDelay = is_numeric($body) ? (int)ceil((float)$body) : 0;
        // Only an explicit concurrency refusal may use a short pause. Older APIs,
        // unknown failures, memory pressure and exhausted budgets retain the floor.
        $this->notice = self::noticeFor($response, $status, $now, max($headerDelay, $bodyDelay), $responseDate);
        $concurrency = self::isRecoveryRefusal($response, $status);
        $jitter = max(0, min($concurrency ? 2 : 10, ($this->jitter)()));
        $delay = min(900, max($concurrency ? 2 : 60, $headerDelay, $bodyDelay)) + $jitter;
        return $this->access($now + $delay, $concurrency && $delay <= 4)['remaining'];
    }

    // The same shared marker can contain a shorter overlapping local hold.
    // A notice without the new metadata has no proof of what else overlapped.
    private static function budgetCheck(array $state, int $now): ?int
    {
        $notice = $state['notice'] ?? null;
        $checked = $notice['sender_budget_checked_at'] ?? null;
        $generation = $state['generation'] ?? null;
        $protected = $state['protected_until'] ?? null;
        if (($notice['cause'] ?? null) !== 'sender_budget_exhausted' || ($notice['status'] ?? null) !== 429
            || !is_int($checked) || $checked <= 0 || $checked > $now * 1000 + 999
            || $checked < ($now - 1210) * 1000 || !is_string($generation)
            || !preg_match('/^[a-f0-9]{32}$/D', $generation)
            || !is_int($protected) || $protected < 0 || $protected > $state['until']
            || (array_key_exists('short_retry', $state) && $state['short_retry'] !== false)) return null;
        return $checked;
    }

    private static function overlaps(array &$state, array $incoming, int $until, int $now, string $generation): void
    {
        $old = $state['until'] > $now ? self::budgetCheck($state, $now) : null;
        $protect = $old === null ? max(0, $state['until']) : $state['protected_until'];
        if ($state['until'] <= $now) $protect = 0;
        $checked = $incoming['sender_budget_checked_at'] ?? null;
        if ($checked === null) $protect = max($protect, $until);
        $prior = is_array($state['notice'] ?? null) ? $state['notice'] : [];
        if ($until > $state['until'] || ($until === $state['until']
            && $incoming['retry_at'] >= ($prior['retry_at'] ?? 0))) {
            $state['notice'] = $incoming;
        }
        if ($checked !== null && $old !== null) {
            // Even a shorter, newer refusal invalidates the earlier reset proof.
            $state['notice']['sender_budget_checked_at'] = max($old, $checked);
        }
        $state['protected_until'] = $protect;
        // Every write gets a different identity, even within the same millisecond.
        $state['generation'] = $generation;
    }

    /**
     * Independent CLI only. The trusted probe verifies current authorization,
     * a matching later reset and headroom. No probe runs on the submission path.
     */
    public function reconcileSenderReset(callable $probe): string
    {
        if (PHP_SAPI !== 'cli') return 'unavailable';
        try {
            clearstatcache(true, $this->path);
            if (is_link($this->path)) return 'unavailable';
            if (!file_exists($this->path)) return 'inactive';
            if (!is_file($this->path)) return 'unavailable';
            $start = ($this->clock)();
            $candidate = $this->reconcileState($start, null);
            if (is_string($candidate)) return $candidate;
            // The file has been unlocked and closed before this read-only call.
            $proof = $probe($candidate['checked']);
            if ($proof !== true) return $proof === false ? 'held' : 'unavailable';
            $now = ($this->clock)();
            if ($now < $start || $now - $start > 10) return 'unavailable';
            return $this->reconcileState($now, $candidate);
        } catch (Throwable $e) {
            return 'unavailable';
        }
    }

    /** @return string|array Private snapshot on first pass or a terminal status. */
    private function reconcileState(int $now, ?array $expected)
    {
        $file = @fopen($this->path, 'r+');
        if (!$file) return 'unavailable';
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) return 'unavailable';
            clearstatcache(true, $this->path);
            $stat = fstat($file);
            $named = @lstat($this->path);
            if (!$stat || !$named || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
                || $stat['size'] > 8192 || $stat['dev'] !== $named['dev'] || $stat['ino'] !== $named['ino']) return 'unavailable';
            $raw = stream_get_contents($file);
            if ($raw === false || strlen($raw) !== $stat['size']) return 'unavailable';
            if ($expected !== null && ($expected['dev'] !== $stat['dev'] || $expected['ino'] !== $stat['ino']
                || $expected['raw'] !== $raw)) return 'changed';
            if ($raw === '') return 'inactive';
            $state = json_decode($raw, true);
            if (!is_array($state) || !is_int($state['until'] ?? null) || $state['until'] < 0) return 'unavailable';
            if ($state['until'] <= $now) return 'inactive';
            $checked = self::budgetCheck($state, $now);
            if ($checked === null || $state['protected_until'] > $now || $state['until'] > $now + 910) return 'held';
            if ($expected === null) return ['raw'=>$raw, 'checked'=>$checked, 'dev'=>$stat['dev'], 'ino'=>$stat['ino']];
            // Keep evidence and inode. Never unlink or truncate the shared lock file.
            $state['until'] = 0;
            $new = json_encode($state);
            if (!is_string($new) || strlen($new) > strlen($raw)) return 'unavailable';
            $new = str_pad($new, strlen($raw));
            if (!rewind($file) || fwrite($file, $new) !== strlen($new) || !fflush($file)) return 'unavailable';
            if (!rewind($file) || stream_get_contents($file) !== $new) return 'unavailable';
            $this->notice = [];
            $this->localUntil = 0;
            return 'released';
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    private function access(?int $until, bool $shortRetry = false): array
    {
        $generation = $until === null ? '' : bin2hex(random_bytes(16));
        $file = fopen($this->path, 'c+');
        if (!$file) throw new RuntimeException('cooldown_storage_unavailable');
        try {
            if (!flock($file, LOCK_EX)) throw new RuntimeException('cooldown_lock_unavailable');
            chmod($this->path, 0600);
            $raw = stream_get_contents($file);
            $state = $raw === '' ? ['until' => 0] : json_decode($raw, true);
            if (!is_array($state) || !isset($state['until']) || !is_int($state['until'])) throw new RuntimeException('cooldown_state_invalid');
            if ($until === null) {
                $this->notice = $state['until'] > ($this->clock)() && is_array($state['notice'] ?? null)
                    ? $state['notice'] : [];
            } else {
                self::overlaps($state, $this->notice, $until, ($this->clock)(), $generation);
                // An overlapping long/unknown pause must never become a short retry,
                // even as it nears expiry or a sibling reports slot contention.
                $state['short_retry'] = $shortRetry && ($state['until'] <= ($this->clock)() || ($state['short_retry'] ?? false) === true);
                $state['until'] = max($state['until'], $until);
                $data = json_encode($state);
                rewind($file);
                if (!ftruncate($file, 0) || fwrite($file, $data) !== strlen($data) || !fflush($file)) throw new RuntimeException('cooldown_write_failed');
            }
            $this->localUntil = $state['until'];
            return ['remaining' => max(0, $state['until'] - ($this->clock)()), 'short_retry' => ($state['short_retry'] ?? false) === true];
        } finally { flock($file, LOCK_UN); fclose($file); }
    }
}
