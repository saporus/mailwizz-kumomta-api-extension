<?php declare(strict_types=1);

/**
 * One advisory, read-only sender-budget check. Callers authorize the customer
 * and server before resolving the private record. No redirects or retries.
 */
final class MagicSmtpBudgetProbe
{
    private const TIMEOUT_MS = 2500;
    private const MAX_BODY = 2048;

    public static function available(array $server, array $approvedBases, int $checkedAtMs): bool
    {
        return self::status($server, $approvedBases, $checkedAtMs) === true;
    }

    /** false is a verified negative. null means no trustworthy response. */
    public static function status(array $server, array $approvedBases, int $checkedAtMs): ?bool
    {
        if (!extension_loaded('curl') || !function_exists('curl_init') ||
            !function_exists('dns_get_record') || !class_exists('MagicSmtpConnectHttp', false)) {
            return null;
        }
        $client = self::createClient(
            static function (string $host): array {
                $records = @dns_get_record($host, DNS_A | DNS_AAAA);
                if (!is_array($records)) return [];
                $addresses = [];
                foreach ($records as $row) {
                    if (($row['type'] ?? '') === 'CNAME') continue;
                    $ip = $row['ip'] ?? $row['ipv6'] ?? null;
                    if (!is_string($ip)) return [];
                    $addresses[] = $ip;
                }
                return array_values(array_unique($addresses));
            },
            static function (string $url, array $options): array {
                $curl = curl_init($url);
                if (!$curl || !curl_setopt_array($curl, $options)) return [];
                if (curl_exec($curl) !== true || curl_errno($curl) !== 0 ||
                    curl_getinfo($curl, CURLINFO_EFFECTIVE_URL) !== $url ||
                    curl_getinfo($curl, CURLINFO_REDIRECT_COUNT) !== 0 ||
                    curl_getinfo($curl, CURLINFO_SSL_VERIFYRESULT) !== 0) return [];
                return [
                    'status' => curl_getinfo($curl, CURLINFO_HTTP_CODE),
                    'peerIp' => curl_getinfo($curl, CURLINFO_PRIMARY_IP),
                ];
            }
        );
        return $client($server, $approvedBases, $checkedAtMs);
    }

    /** Dependencies are fixed when constructing an isolated client, never taken from a server row. */
    public static function createClient(callable $resolve, callable $transport, ?callable $clock = null): callable
    {
        $clock ??= static fn(): int => hrtime(true);
        return static function (array $server, array $approvedBases, int $checkedAtMs) use ($resolve, $transport, $clock): ?bool {
            try {
                $start = $clock();
                $deadline = $start + self::TIMEOUT_MS * 1000000;
                $base = $server['apiBaseUrl'] ?? null;
                $key = $server['key'] ?? null;
                if (!is_int($start) || $checkedAtMs < 1000000000000 || $checkedAtMs > 9999999999999 ||
                    !is_int($server['id'] ?? null) || $server['id'] < 1 ||
                    !is_int($server['customerId'] ?? null) || $server['customerId'] < 1 ||
                    ($server['type'] ?? null) !== 'magic-smtp-web-api' ||
                    !in_array($server['status'] ?? null, ['active', 'in-use'], true) ||
                    ($server['tlsVerified'] ?? null) !== true ||
                    !is_string($base) || $base === '' || !in_array($base, $approvedBases, true) ||
                    MagicSmtpConnectHttp::apiBase($base . '/ingest/email') !== $base ||
                    !is_string($key) || !preg_match('/^(?:magicsmtp|kumo)_tp_[A-Za-z0-9_-]{16,400}$/D', $key)) return null;

                $host = parse_url($base, PHP_URL_HOST);
                $ips = $resolve($host);
                if (!is_array($ips) || !array_is_list($ips) || !$ips || count($ips) > 64) return null;
                foreach ($ips as $ip) {
                    if (!is_string($ip) || !MagicSmtpConnectHttp::publicAddress($ip)) return null;
                }
                $ip = $ips[0];
                $ipv6 = str_contains($ip, ':');
                $nonce = bin2hex(random_bytes(16));
                $body = '';
                $headers = [];
                $headerBytes = 0;
                $overflow = false;
                $onHeader = static function ($curl, string $line) use (&$headers, &$headerBytes, &$overflow): int {
                    $length = strlen($line);
                    $headerBytes += $length;
                    if ($headerBytes > 8192) { $overflow = true; return 0; }
                    if (str_starts_with($line, 'HTTP/')) {
                        $headers = [];
                    } elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $name = strtolower(trim($name));
                        if (in_array($name, ['content-type','cache-control','content-encoding','location','age'], true)) {
                            if (isset($headers[$name])) { $overflow = true; return 0; }
                            $headers[$name] = trim($value);
                        }
                    }
                    return $length;
                };
                $onBody = static function ($curl, string $chunk) use (&$body, &$overflow): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BODY) { $overflow = true; return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                };
                // Charge DNS to the same monotonic budget. If the OS resolver
                // blocks, never initiate an HTTP request after the deadline.
                $now = $clock();
                if ($now < $start || $now >= $deadline) return null;
                $remaining = intdiv($deadline - $now, 1000000);
                if ($remaining < 1) return null;
                $response = $transport($base . '/ingest/sender-reset-status', [
                    CURLOPT_HTTPGET => true,
                    CURLOPT_HTTPHEADER => [
                        'Accept: application/json', 'Accept-Encoding: identity', 'Cache-Control: no-store',
                        'X-Tenant-Api-Key: ' . $key,
                        'X-Magic-Budget-At: ' . $checkedAtMs,
                        'X-Magic-Budget-Nonce: ' . $nonce,
                    ],
                    CURLOPT_HEADERFUNCTION => $onHeader, CURLOPT_WRITEFUNCTION => $onBody,
                    CURLOPT_MAXFILESIZE => self::MAX_BODY, CURLOPT_HTTP_CONTENT_DECODING => false,
                    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
                    CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_NETRC => CURL_NETRC_IGNORED,
                    CURLOPT_RESOLVE => [$host . ':443:' . ($ipv6 ? '[' . $ip . ']' : $ip)],
                    CURLOPT_IPRESOLVE => $ipv6 ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4,
                    CURLOPT_NOSIGNAL => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
                    CURLOPT_CONNECTTIMEOUT_MS => $remaining, CURLOPT_TIMEOUT_MS => $remaining,
                ]);
                $finished = $clock();
                if ($finished < $now || $finished >= $deadline || $overflow ||
                    !is_array($response) || ($response['status'] ?? null) !== 200 ||
                    !is_string($response['peerIp'] ?? null) || @inet_pton($response['peerIp']) !== inet_pton($ip) ||
                    isset($headers['location']) || ($headers['age'] ?? '0') !== '0' ||
                    strtolower($headers['content-encoding'] ?? 'identity') !== 'identity' ||
                    !preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD', $headers['content-type'] ?? '') ||
                    !in_array('no-store', array_map('trim', explode(',', strtolower($headers['cache-control'] ?? ''))), true)) return null;

                // This exact schema contains no colon inside any value or key.
                // Count separators before decoding so duplicate keys cannot be hidden.
                if (substr_count($body, ':') !== 4) return null;
                $reply = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
                if (!is_array($reply) || count($reply) !== 4 || ($reply['ok'] ?? null) !== true ||
                    !is_bool($reply['available'] ?? null) || ($reply['nonce'] ?? null) !== $nonce ||
                    ($reply['senderBudgetCheckedAt'] ?? null) !== $checkedAtMs) return null;
                return $reply['available'];
            } catch (Throwable) {
                return null;
            }
        };
    }
}
