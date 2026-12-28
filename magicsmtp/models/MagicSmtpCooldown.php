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
        return ['cause'=>$cause, 'status'=>$status, 'retry_at'=>$retryAt, 'reset_at'=>$reset];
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
            $label .= '. Expected reset at ' . gmdate('d M Y H:i', $reset) . ' UTC';
        } elseif (is_int($retry) && $retry > $now && $retry <= $now + 605100) {
            $label .= '. Kumo retry time ' . gmdate('d M Y H:i:s', $retry) . ' UTC';
        } elseif ($budget) {
            $label .= '. No confirmed future reset time';
        }
        if ($wait > 0 && (!$budget || !is_int($reset) || $reset < $now + $wait)) {
            $label .= '. Local cooldown ends at ' . gmdate('d M Y H:i:s', $now + $wait) . ' UTC';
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

    private function access(?int $until, bool $shortRetry = false): array
    {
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
                // Keep the explanation of the controlling hold when requests overlap.
                $prior = is_array($state['notice'] ?? null) ? $state['notice'] : [];
                if ($until > $state['until'] || ($until === $state['until']
                    && $this->notice['retry_at'] >= ($prior['retry_at'] ?? 0))) {
                    $state['notice'] = $this->notice;
                }
                // An overlapping long/unknown pause must never become a short retry,
                // even as it nears expiry or a sibling reports slot contention.
                $state['short_retry'] = $shortRetry && ($state['until'] <= ($this->clock)() || ($state['short_retry'] ?? false) === true);
                $state['until'] = max($state['until'], $until);
                $data = json_encode($state);
                rewind($file);
                if (!ftruncate($file, 0) || fwrite($file, $data) !== strlen($data) || !fflush($file)) throw new RuntimeException('cooldown_write_failed');
            }
            return ['remaining' => max(0, $state['until'] - ($this->clock)()), 'short_retry' => ($state['short_retry'] ?? false) === true];
        } finally { flock($file, LOCK_UN); fclose($file); }
    }
}
