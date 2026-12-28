<?php declare(strict_types=1);
require dirname(__DIR__) . '/magicsmtp/models/MagicSmtpCooldown.php';
function check($condition): void { if (!$condition) throw new RuntimeException('assertion_failed'); }
$dir = sys_get_temp_dir() . '/magic-cooldown-' . bin2hex(random_bytes(8)); mkdir($dir, 0700);
$now = 1800000000;
$clock = static function () use (&$now): int { return $now; };
$zero = static function (): int { return 0; };
try {
    $a = new MagicSmtpCooldown($dir, 'https://fixture.invalid', 'synthetic-key', $clock, $zero);
    $b = new MagicSmtpCooldown($dir, 'https://fixture.invalid', 'synthetic-key', $clock, $zero);
    $other = new MagicSmtpCooldown($dir, 'https://fixture.invalid', 'other-synthetic-key', $clock, $zero);
    check($a->remaining() === 0); check($a->defer('120', 60) === 120); check($b->remaining() === 120); check($other->remaining() === 0);
    check($b->defer('60', null) === 120); $now += 121; check($a->remaining() === 0);
    check($a->defer(gmdate('D, d M Y H:i:s \G\M\T', $now + 180), 60) === 180);
    $now += 181; check($a->defer('invalid', -1) === 60); $now += 61;
    $busy = ['error'=>'memory_admission_limited', 'reason'=>'recovery_inflight', 'retryable'=>true, 'accepted'=>false, 'DispatchAttempted'=>false];
    check(MagicSmtpCooldown::isRecoveryRefusal($busy, 429));
    check(MagicSmtpCooldown::isRecoveryRefusal(['accepted'=>0] + $busy, 429));
    foreach (array_keys($busy) as $key) {
        $missing = $busy;
        unset($missing[$key]);
        check(!MagicSmtpCooldown::isRecoveryRefusal($missing, 429));
    }
    foreach (['accepted'=>[1,true,'0','false',null,[],0.0], 'DispatchAttempted'=>[true,0,null,'false'], 'Admitted'=>[true,null,'false',0]] as $field=>$values) {
        foreach ($values as $value) check(!MagicSmtpCooldown::isRecoveryRefusal([$field=>$value] + $busy, 429));
    }
    foreach (['success','ok','successCount','success_count'] as $field) {
        check(!MagicSmtpCooldown::isRecoveryRefusal([$field=>1] + $busy, 429));
    }
    check($a->defer('2', 2, $busy, 429) === 2); check($b->remaining() === 2);
    $now += 3; check($a->remaining() === 0);
    check($a->defer('120', 2, $busy, 429) === 120);
    check($b->defer('2', 2, $busy, 429) === 120); // Cannot shorten existing pressure pause.
    $now += 121;
    foreach (['memory_cutoff','recovery_rate_limited','storage_unavailable','unknown'] as $reason) {
        check($a->defer('2', 2, array_merge($busy, ['reason'=>$reason]), 429) === 60); $now += 61;
    }
    check($a->defer('2', 2, $busy, 503) === 60); $now += 61;
    check($a->defer('2', 2, array_merge($busy, ['retryable'=>false]), 429) === 60); $now += 61;
    check($a->defer('2', 2) === 60); $now += 61;
    $jittered = new MagicSmtpCooldown($dir, 'https://fixture.invalid', 'synthetic-key', $clock, static function (): int { return 10; });
    check($jittered->defer('2', 2, $busy, 429) === 4); $now += 5;
    check($a->defer('999999', 999999) === 900);
    foreach (glob($dir . '/*') as $p) check(strpos(file_get_contents($p), 'synthetic-key') === false);
    // A long budget refusal carries a separate upstream reset through the 900s local cap.
    $now = strtotime('2027-01-20 10:49:08 UTC');
    $daily = ['error'=>'sender_budget_exhausted', 'accepted'=>false, 'retryable'=>true,
        'DispatchAttempted'=>false, 'detail'=>'secret-response-body'];
    $wait = $a->defer('47452', 47452, $daily, 429, gmdate(DATE_RFC7231, $now));
    check($wait === 900);
    $first = $a->delayMessage($wait, false, false);
    check(strpos($first, 'Sender budget exhausted (HTTP 429)') !== false);
    check(strpos($first, '21 Jan 2027 00:00 UTC') !== false);
    check(strpos($first, 'Kumo did not accept') !== false);
    check(strpos($first, 'secret-response-body') === false);
    $now += 660;
    check($a->defer('2', 2, $busy, 429) === 240);
    check($b->remaining() === 240);
    $saved = $b->delayMessage(240, false, true);
    check(strpos($saved, '21 Jan 2027 00:00 UTC') !== false && strpos($saved, 'before submission') !== false);
    check(strpos($saved, '240') === false && strpos($saved, 'remain queued') === false);
    check(strpos($b->delayMessage(240, true, true), 'remain queued') !== false);
    check($other->remaining() === 0 && strpos($other->delayMessage(0, false, true), 'exhausted') === false);
    foreach (glob($dir . '/*') as $file) check(strpos(file_get_contents($file), 'secret-response-body') === false);
    $now += 241;
    check($b->remaining() === 0 && strpos($b->delayMessage(0,false,true), 'exhausted') === false);
    $now = strtotime('2027-01-20 11:58:00 UTC');
    $a->defer('', 121, $daily, 429);
    check(strpos($a->delayMessage(121, false, false), '20 Jan 2027 12:00 UTC') !== false);
    $now += 130;
    $a->defer('', 500, $daily, 429);
    check(strpos($a->delayMessage(500, false, false), 'Kumo retry time') !== false);
    check(strpos($a->delayMessage(500, false, false), 'Expected reset') === false);
    $now += 501;
    $a->defer('', null, $daily, 429);
    check(strpos($a->delayMessage(60, false, false), 'No confirmed future reset') !== false);
    $now += 61;
    $a->defer('', 180, ['DispatchAttempted'=>true]+$daily, 429);
    check(strpos($a->delayMessage(180, false, false), 'did not accept') === false);
    $now += 181;
    $a->defer('', 60, ['reason'=>'fresh_bounce_reporting_unavailable']+$busy, 503);
    check($b->remaining() === 60 && strpos($b->delayMessage(60, false, true), 'Bounce reporting is unavailable') !== false);
    $legacyFile = $dir . '/magicsmtp-cooldown-' . hash('sha256', "https://fixture.invalid\0synthetic-key") . '.json';
    file_put_contents($legacyFile, json_encode(['until'=>$now+15]));
    check($a->remaining() === 15 && strpos($a->delayMessage(15, false, true), 'earlier reason is unavailable') !== false);
    $now += 16;
    echo "PASS shared cooldown, tenant isolation, retry header/date/body, floor/cap, expiry and secret-free storage\n";
} finally { foreach (glob($dir . '/*') as $p) unlink($p); rmdir($dir); }
