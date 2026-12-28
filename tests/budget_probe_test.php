<?php declare(strict_types=1);
// Offline fixtures only. The synthetic transport never opens a connection.
if (PHP_SAPI !== 'cli') exit(2);
if (!extension_loaded('curl')) {
    // Standalone CLI installations can exercise all decision paths without
    // curl. The public production entry point still requires the extension.
    $names = 'CURLOPT_HTTPHEADER CURLOPT_HEADERFUNCTION CURLOPT_WRITEFUNCTION CURLOPT_POST CURLOPT_POSTFIELDS CURLOPT_COOKIE CURLOPT_HTTPGET CURLOPT_PROTOCOLS CURLPROTO_HTTPS CURLOPT_REDIR_PROTOCOLS CURLOPT_FOLLOWLOCATION CURLOPT_MAXREDIRS CURLOPT_MAXFILESIZE CURLOPT_SSL_VERIFYPEER CURLOPT_SSL_VERIFYHOST CURLOPT_SSLVERSION CURL_SSLVERSION_TLSv1_2 CURLOPT_PROXY CURLOPT_NOPROXY CURLOPT_NETRC CURL_NETRC_IGNORED CURLOPT_RESOLVE CURLOPT_IPRESOLVE CURL_IPRESOLVE_V4 CURLOPT_CONNECTTIMEOUT_MS CURLOPT_TIMEOUT_MS CURLOPT_FRESH_CONNECT CURLOPT_FORBID_REUSE CURLINFO_EFFECTIVE_URL CURLINFO_REDIRECT_COUNT CURLINFO_SSL_VERIFYRESULT CURLINFO_HTTP_CODE CURLINFO_PRIMARY_IP CURLOPT_HTTP_CONTENT_DECODING CURL_IPRESOLVE_V6 CURLOPT_NOSIGNAL';
    foreach (explode(' ', $names) as $i=>$name) if (!defined($name)) define($name, 100000 + $i);
}
define('MW_PATH', dirname(__DIR__));
require_once dirname(__DIR__) . '/magicsmtp/models/MagicSmtpConnectHttp.php';
require_once dirname(__DIR__) . '/tools/MagicSmtpBudgetProbe.php';

$checks = 0;
function expectProbe(bool $ok, string $label): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('Budget probe check failed: ' . $label);
}

$base = 'https://relay.example.org/ui/api';
$timestamp = 1798465000123;
$sample = [
    'id'=>7, 'customerId'=>11, 'status'=>'active', 'type'=>'magic-smtp-web-api',
    'tlsVerified'=>true, 'key'=>'magicsmtp_tp_' . str_repeat('x', 28), 'apiBaseUrl'=>$base,
];
// No DNS lookup, HTTP connection, stored credential or application bootstrap.
$count = 0;
$clock = 1000000000;
$dnsDelay = 0;
$httpDelay = 0;
$records = ['8.8.8.8'];
$mode = 'ok';
$seen = [];
$client = MagicSmtpBudgetProbe::createClient(
    static function (string $host) use (&$records, &$clock, &$dnsDelay, &$mode): array {
        if ($mode === 'dns-error') throw new RuntimeException('resolver unavailable');
        if ($host !== 'relay.example.org') throw new RuntimeException('test host mismatch');
        $clock += $dnsDelay;
        return $records;
    },
    static function (string $url, array $opts) use (&$count, &$clock, &$httpDelay, &$mode, &$seen, &$records, $base, $sample, $timestamp): array {
        ++$count;
        $clock += $httpDelay;
        if ($mode === 'transport-error') throw new RuntimeException('unavailable');
        if ($mode === 'options' && extension_loaded('curl')) {
            // Validate native option types without ever executing this handle.
            $handle = curl_init();
            if (!$handle || !curl_setopt_array($handle, $opts)) throw new RuntimeException('curl options');
        }
        $headers = $opts[CURLOPT_HTTPHEADER];
        $nonce = substr($headers[5], strlen('X-Magic-Budget-Nonce: '));
        $seen[] = [
            'nonce'=>$nonce, 'url'=>$url, 'options'=>$opts,
            'headers'=>$headers === ['Accept: application/json', 'Accept-Encoding: identity', 'Cache-Control: no-store',
                'X-Tenant-Api-Key: ' . $sample['key'], 'X-Magic-Budget-At: ' . $timestamp, 'X-Magic-Budget-Nonce: ' . $nonce],
        ];
        $header = $opts[CURLOPT_HEADERFUNCTION];
        $body = $opts[CURLOPT_WRITEFUNCTION];
        $header(null, "HTTP/1.1 200 OK\r\n");
        $header(null, 'Content-Type: ' . ($mode === 'mime' ? 'text/plain' : 'application/json; charset=utf-8') . "\r\n");
        if ($mode !== 'missing-cache') $header(null, 'Cache-Control: ' . ($mode === 'cached' ? 'max-age=60' : 'private, no-store') . "\r\n");
        if ($mode === 'location') $header(null, "Location: https://redirect.invalid/\r\n");
        if ($mode === 'age') $header(null, "Age: 1\r\n");
        if ($mode === 'duplicate-header') $header(null, "Content-Type: application/json\r\n");
        if ($mode === 'encoding') $header(null, "Content-Encoding: gzip\r\n");
        if ($mode === 'oversize-header') $header(null, 'X: ' . str_repeat('a', 8192) . "\r\n");
        $header(null, "\r\n");
        $data = ['ok'=>true, 'available'=>true, 'nonce'=>$nonce, 'senderBudgetCheckedAt'=>$timestamp];
        switch ($mode) {
            case 'false': $data['available'] = false; break;
            case 'not-true': $data['available'] = 1; break;
            case 'not-ok': $data['ok'] = 'true'; break;
            case 'missing': unset($data['nonce']); break;
            case 'extra': $data['other'] = true; break;
            case 'nonce': $data['nonce'] = str_repeat('0', 32); break;
            case 'stale': $data['senderBudgetCheckedAt']--; break;
            case 'string-time': $data['senderBudgetCheckedAt'] = (string)$timestamp; break;
        }
        $bytes = json_encode($data, JSON_THROW_ON_ERROR);
        if ($mode === 'duplicate') $bytes = '{"available":false,' . substr($bytes, 1);
        if ($mode === 'junk') $bytes = 'not json';
        if ($mode === 'max-size') $bytes = str_pad($bytes, 2048);
        $body(null, substr($bytes, 0, 10));
        $body(null, substr($bytes, 10));
        if ($mode === 'oversize') $body(null, str_repeat(' ', 2048));
        return [
            'status'=>match($mode){'redirect'=>302,'outage'=>503,default=>200},
            'peerIp'=>match($mode){'peer'=>'8.8.4.4','local'=>'127.0.0.1','ipv6'=>'2606:4700:4700:0:0:0:0:1111',default=>$records[0]},
        ];
    },
    static function () use (&$clock): int { return $clock; }
);

$call = static fn(array $changes = []) => $client(array_replace($sample, $changes), [$base], $timestamp);
expectProbe($call(), 'advisory success');
$first = $seen[0];
$opts = $first['options'];
expectProbe($first['headers'] && preg_match('/^[a-f0-9]{32}$/D', $first['nonce']) === 1, 'fixed headers');
expectProbe($first['url'] === $base . '/ingest/sender-reset-status', 'fixed destination');
expectProbe(!isset($opts[CURLOPT_POST]) && !isset($opts[CURLOPT_POSTFIELDS]) && !isset($opts[CURLOPT_COOKIE]), 'no body or cookies');
foreach ([
    CURLOPT_HTTPGET=>true, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
    CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXREDIRS=>0, CURLOPT_MAXFILESIZE=>2048,
    CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
    CURLOPT_PROXY=>'', CURLOPT_NOPROXY=>'*', CURLOPT_NETRC=>CURL_NETRC_IGNORED,
    CURLOPT_RESOLVE=>['relay.example.org:443:8.8.8.8'], CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
    CURLOPT_CONNECTTIMEOUT_MS=>2500, CURLOPT_TIMEOUT_MS=>2500,
    CURLOPT_FRESH_CONNECT=>true, CURLOPT_FORBID_REUSE=>true,
] as $option=>$expected) expectProbe(($opts[$option] ?? null) === $expected, 'transport option ' . $option);

$mode = 'options';
expectProbe($call(['status'=>'in-use']), 'in-use native server');
expectProbe($first['nonce'] !== $seen[1]['nonce'], 'fresh nonce');
$before = $count;
foreach ([
    ['id'=>0], ['customerId'=>0], ['customerId'=>'2'], ['status'=>'inactive'], ['type'=>'smtp'],
    ['tlsVerified'=>false], ['tlsVerified'=>1], ['key'=>''], ['key'=>$sample['key'] . "\r\nOther: x"],
    ['apiBaseUrl'=>'https://other.example.org/ui/api'],
] as $row) expectProbe(!$call($row), 'ineligible record');
foreach (['', 'http://relay.example.org/ui/api', $base . '/', $base . '?x', $base . '#x',
    'https://127.0.0.1/ui/api', 'https://relay.example.org:444/ui/api', 'https://key@relay.example.org/ui/api'] as $bad) {
    expectProbe(!$client(array_replace($sample, ['apiBaseUrl'=>$bad]), [$bad], $timestamp), 'invalid base');
}
expectProbe(!$client($sample, [], $timestamp), 'absent allowlist');
expectProbe(!$client($sample, [$base], 0), 'absent timestamp');
$mode='dns-error';
expectProbe(!$call(), 'no DNS');
$mode='ok';
foreach ([[], ['127.0.0.1'], ['8.8.8.8','::1'], ['169.254.169.254'], [null], array_fill(0,65,'8.8.8.8')] as $bad) {
    $records=$bad;
    expectProbe(!$call(), 'invalid DNS set');
}
$records=['8.8.8.8'];
$dnsDelay=2500000000;
expectProbe(!$call() && $count === $before, 'no late or unauthorized transport');
$dnsDelay=400000000;
expectProbe($call() && end($seen)['options'][CURLOPT_TIMEOUT_MS] === 2100, 'remaining transport budget');
$httpDelay=2100000000;
expectProbe(!$call(), 'expired response');
$dnsDelay=$httpDelay=0;
$mode='ipv6';
$records=['2606:4700:4700::1111'];
expectProbe($call() && end($seen)['options'][CURLOPT_RESOLVE] === ['relay.example.org:443:[2606:4700:4700::1111]'], 'pinned IPv6');
$records=['8.8.8.8'];
$mode='max-size';
expectProbe($call(), 'exact body limit');
foreach (['transport-error','mime','cached','missing-cache','duplicate-header','oversize-header','location','age','encoding','oversize',
          'redirect','outage','peer','local','false','not-true','not-ok','missing','extra','nonce','stale','string-time','duplicate','junk'] as $mode) {
    $before=$count;
    expectProbe($call() === ($mode === 'false' ? false : null) && $count === $before+1, $mode . ' no retry');
}
expectProbe(MagicSmtpBudgetProbe::status($sample, [], $timestamp) === null, 'unapproved base has no verified result');
expectProbe(MagicSmtpBudgetProbe::available($sample, [], $timestamp) === false, 'unapproved base has no available result');
echo json_encode(['ok'=>true,'checks'=>$checks,'networkRequests'=>0,'curlOptionsValidated'=>extension_loaded('curl')], JSON_THROW_ON_ERROR) . PHP_EOL;
