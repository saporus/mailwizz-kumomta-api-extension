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
    // A manual reset may have occurred since the refusal. Distinguish that
    // historical estimate from the file's independently expiring deadline.
    $now = strtotime('2027-02-09 15:02:04 UTC');
    $wait = $jittered->defer('32276',32276,$daily,429);
    check($wait===910);
    check(strpos($jittered->delayMessage($wait,false,false),'earlier refusal')===false);
    $now += 30;
    $wait = $b->remaining();
    $now += 2;
    $message = $b->delayMessage($wait,false,true);
    check(strpos($message,'10 Feb 2027 00:00 UTC (from the earlier refusal)')!==false);
    check(strpos($message,'Local cooldown ends at 09 Feb 2027 15:17:14 UTC')!==false);
    $now += 920;
    // Private CLI reconciliation. No HTTP client or delivery method is involved.
    $eligible = static function () use (&$now, $daily): array {
        return ['senderBudgetCheckedAt'=>$now * 1000 + 321] + $daily;
    };
    $called = 0;
    $yes = static function ($ms) use (&$called) { $called++; return true; };
    $virgin = new MagicSmtpCooldown($dir, 'https://fixture.invalid', 'unused-fixture', $clock, $zero);
    $fileCount = count(glob($dir . '/*'));
    check($virgin->reconcileSenderReset($yes) === 'inactive' && count(glob($dir . '/*')) === $fileCount);
    check($a->reconcileSenderReset($yes) === 'inactive' && !$called);
    file_put_contents($legacyFile, json_encode(['until'=>$now+15,'notice'=>['cause'=>'sender_budget_exhausted','status'=>429]]));
    check($a->reconcileSenderReset($yes) === 'held' && !$called);
    $now += 16;
    foreach ([null,0,-1,12345,'12345',false,1.0,[],($now - 301)*1000,($now + 99999)*1000] as $bad) {
        $a->defer('', 120, ['senderBudgetCheckedAt'=>$bad]+$daily, 429);
        check($a->reconcileSenderReset($yes) === 'held' && !$called);
        $now += 125;
    }
    foreach (['accepted'=>0,'DispatchAttempted'=>true,'retryable'=>false,'Admitted'=>true,
        'success'=>true,'ok'=>true,'successCount'=>1,'success_count'=>1] as $field=>$value) {
        $a->defer('', 120, [$field=>$value] + $eligible(), 429);
        check($a->reconcileSenderReset($yes) === 'held' && !$called);
        $now += 125;
    }
    $a->defer('', 120, $eligible(), 503);
    check($a->reconcileSenderReset($yes) === 'held' && !$called);
    $now += 125;
    $checked = $eligible()['senderBudgetCheckedAt'];
    $a->defer('900',900,$eligible(),429);
    $saved = file_get_contents($legacyFile);
    check(json_decode($saved,true)['notice']['sender_budget_checked_at'] === $checked);
    check(strpos($saved,'secret-response-body') === false && strpos($saved,'synthetic-key') === false);
    check($b->reconcileSenderReset(static function () { return false; }) === 'held');
    check($b->reconcileSenderReset(static function () { return 1; }) === 'unavailable');
    check($b->reconcileSenderReset(static function () { throw new RuntimeException('fixture'); }) === 'unavailable');
    check($saved === file_get_contents($legacyFile) && $b->remaining() === 900);
    $c = fopen($legacyFile,'r+');
    check(flock($c,LOCK_EX|LOCK_NB));
    check($a->reconcileSenderReset($yes) === 'unavailable' && !$called);
    flock($c,LOCK_UN); fclose($c);
    // A new write in the same millisecond must defeat a previously approved proof.
    $ok = $a->reconcileSenderReset(static function ($stamp) use ($checked,$legacyFile,$eligible,$b) {
        if ($stamp !== $checked) return false;
        $otherHandle = fopen($legacyFile,'r+');
        if (!flock($otherHandle,LOCK_EX|LOCK_NB)) { fclose($otherHandle); return false; }
        flock($otherHandle,LOCK_UN); fclose($otherHandle);
        $b->defer('900',900,$eligible(),429);
        return true;
    });
    check($ok === 'changed' && $a->remaining() === 900 && file_get_contents($legacyFile)!==$saved);
    $now += 1;
    check($a->reconcileSenderReset(static function () use ($b,$eligible) {
        $b->defer('60',60,$eligible(),429); return true;
    }) === 'changed');
    check($a->reconcileSenderReset(static function ($stamp) use ($checked) { return $stamp === $checked; }) === 'held');
    check($other->defer('300',300,$eligible(),429) === 300);
    check($b->reconcileSenderReset(static function ($stamp) use ($checked) { return $stamp === $checked+1000; }) === 'released');
    check($a->remaining()===0 && $b->remaining()===0 && $other->remaining()===300);
    check($a->reconcileSenderReset($yes)==='inactive' && !$called);
    // Non-budget overlaps are retained, in either arrival order.
    foreach ([false,true] as $pressureFirst) {
        if ($pressureFirst) $a->defer('120',120,$busy,503);
        $a->defer('900',900,$eligible(),429);
        if (!$pressureFirst) $a->defer('120',120,$busy,503);
        $previous = $called;
        check($a->reconcileSenderReset($yes)==='held' && $called===$previous && $b->remaining()===900);
        $now += 121;
        check($a->reconcileSenderReset($yes)==='released' && $called===$previous+1 && $b->remaining()===0);
    }
    $a->defer('900',900,$eligible(),429);
    check($a->reconcileSenderReset(static function () use ($b,$busy) {
        $b->defer('120',120,$busy,503); return true;
    })==='changed');
    check($a->reconcileSenderReset($yes)==='held' && $b->remaining()===900);
    $now += 901;
    $a->defer('900',900,$daily,429);
    $a->defer('60',60,$eligible(),429);
    check($a->reconcileSenderReset($yes)==='held' && $b->remaining()===900);
    $now += 901;
    $a->defer('2',2,$busy,429);
    check($b->reconcileSenderReset($yes)==='held' && $b->remaining()===2);
    $now += 3;
    $a->defer('60',60,$eligible(),429);
    $now += 58;
    check($b->reconcileSenderReset(static function () use (&$now) { $now+=3; return true; })==='inactive');
    $a->defer('120',120,$eligible(),429);
    check($b->reconcileSenderReset(static function () use (&$now) { $now+=11; return true; })==='unavailable');
    check($a->remaining()===109);
    $bad = '{invalid'; file_put_contents($legacyFile,$bad);
    check($b->reconcileSenderReset($yes)==='unavailable' && file_get_contents($legacyFile)===$bad);
    echo "PASS sender reset reconciliation, positive proof, busy lock, preserved overlaps, stale/new generations and legacy holds\n";
    echo "PASS shared cooldown, tenant isolation, retry header/date/body, floor/cap, expiry and secret-free storage\n";
} finally { foreach (glob($dir . '/*') as $p) unlink($p); rmdir($dir); }
