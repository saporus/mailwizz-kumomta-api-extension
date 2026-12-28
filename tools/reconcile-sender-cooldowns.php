<?php declare(strict_types=1);
// Separate operator job. No path from a send, controller or demo action to this runner.
// The normal send path remains responsible for admission, policy and idempotency.
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/MagicSmtpBudgetProbe.php';

final class MagicSmtpCooldownReconciler
{
    /** Fast path. Do not bootstrap the installation or resolve credentials for idle checks. */
    public static function pending(string $directory, int $now): bool
    {
        foreach (new DirectoryIterator($directory) as $entry) {
            if (!preg_match('/^magicsmtp-cooldown-[a-f0-9]{64}\.json$/D', $entry->getFilename())
                || $entry->isLink() || !$entry->isFile() || $entry->getSize()>8192) continue;
            $data=json_decode((string)@file_get_contents($entry->getPathname(),false,null,0,8193),true);
            if (is_int($data['until']??null) && $data['until']>$now &&
                ($data['notice']['cause']??null)==='sender_budget_exhausted' &&
                ($data['notice']['status']??null)===429 && is_int($data['notice']['sender_budget_checked_at']??null)) return true;
        }
        return false;
    }

    /** Only an enabled, explicitly paired server can be inspected. */
    public static function run(string $runtime, array $bindings, array $bases, callable $ownerAllowed,
        callable $resolve, callable $probe, ?int $check=null): array
    {
        $out=['checked'=>0,'released'=>0,'unavailable'=>0,'held'=>0,'changed'=>0,'inactive'=>0];
        $seen=[];$pairs=[];
        foreach ($bindings as $binding) {
            if (empty($binding['enabled'])) continue;
            $owner=(int)($binding['customer_id']??0);
            if ($owner<1 || !is_array($binding['server_ids']??null)) throw new RuntimeException('binding_required');
            foreach ($binding['server_ids'] as $value) {
                $id=(int)$value;
                if ($id<1 || (string)$id!==(string)$value || isset($seen[$id])) throw new RuntimeException('binding_invalid');
                $seen[$id]=true;
                if ($check===null || $id===$check) $pairs[]=[$id,$owner,$binding];
            }
        }
        foreach ($pairs as [$id,$owner,$binding]) {
            try {
                if ($ownerAllowed($owner,$binding)!==true) continue;
                $s=$resolve($id,$owner);
                if (!is_array($s)||($s['customerId']??0)!==$owner||($s['id']??0)!==$id||
                    ($s['type']??'')!=='magic-smtp-web-api'||($s['tlsVerified']??false)!==true||
                    !in_array($s['status']??'', ['active','in-use'],true)||
                    !in_array($s['apiBaseUrl']??'', $bases,true)||!is_string($s['key']??null)||!$s['key']) continue;
                $url=$s['apiBaseUrl'].'/ingest/email';
                if (($s['endpoint']??null)!==$url || MagicSmtpConnectHttp::apiBase($url)!==$s['apiBaseUrl']) continue;
                if ($check!==null) {
                    // Connectivity check with a recent timestamp. No marker read or write.
                    $result=$probe($s,$bases,(int)floor(microtime(true)*1000)-5000);
                    if (!is_bool($result)) throw new RuntimeException('status_unavailable');
                    ++$out['checked'];
                    continue;
                }
                $cooldown=new MagicSmtpCooldown($runtime,$url,$s['key']);
                $status=$cooldown->reconcileSenderReset(static function (int $since) use ($s,$bases,$probe,&$out) {
                    ++$out['checked'];
                    return $probe($s,$bases,$since);
                });
                if (!in_array($status,['released','unavailable','held','changed','inactive'],true)) throw new RuntimeException('bad_status');
                ++$out[$status];
            } catch (Throwable $e) { ++$out['unavailable']; }
        }
        return $out;
    }
}

if (defined('MAGIC_COOLDOWN_FIXTURE_ONLY')) return;
ini_set('display_errors','0');
ini_set('log_errors','0');
ini_set('zend.exception_ignore_args','1');
try {
    if (($argc!==2 && $argc!==3)||($argc===3&&!preg_match('/^--check=[1-9][0-9]{0,9}$/D',$argv[2]))) exit(2);
    $check=$argc===3?(int)substr($argv[2],8):null;
    $root=realpath($argv[1]);
    if (!$root || $root!==$argv[1] || !is_file($root.'/apps/init.php')) exit(2);
    $dir=$root.'/apps/common/runtime';
    if (!is_dir($dir)||realpath($dir)!==$dir) exit(2);
    if ($check===null && !MagicSmtpCooldownReconciler::pending($dir,time())) exit(0);

    define('MW_APP_NAME','console');
    define('MW_RETURN_APP_INSTANCE',true);
    require $root.'/apps/init.php';
    extensionsManager()->loadAllExtensions();
    $base=$root.'/apps/extensions/magicsmtp';
    require_once $base.'/MagicSmtpConnectRuntime.php';
    require_once $base.'/MagicSmtpPolicyRuntime.php';
    require_once $base.'/models/MagicSmtpCooldown.php';
    if (!method_exists('MagicSmtpCooldown','reconcileSenderReset') ||
        Yii::getPathOfAlias('common.runtime')!==$dir) throw new RuntimeException('unsupported_runtime');
    $settings=MagicSmtpConnectRuntime::settings();
    $bases=$settings['approvedApiBases']??[];
    if (!$bases) throw new RuntimeException('approval_missing');
    $allowed=static function(int $id,array $binding) use ($root):bool {
        MagicSmtpConnectRuntime::customerModel($id);
        if (MagicSmtpConnectRuntime::demo($id)!==null ||
            in_array($id,array_map('intval',(array)app_param('magicEngagement.demoCustomerIds',[])),true) ||
            !MagicSmtpPolicyRuntime::schedulerVerified($binding)) return false;
        if (is_dir($root.'/apps/extensions/magic-engagement-segmentation')) {
            if (!class_exists('MagicEngagement\Demo',false) || \MagicEngagement\Demo::registered($id)) return false;
            \MagicEngagement\Runtime::gateway()->authorize($id,$id,[]);
            \MagicEngagement\Runtime::gateway()->ready($id);
        }
        return true;
    };
    $resolve=static function(int $id,int $owner):?array {
        $server=DeliveryServerMagicSmtpWebApi::model()->findByPk($id);
        if (!$server || (int)$server->customer_id!==$owner || $server->type!=='magic-smtp-web-api' ||
            !in_array($server->status,['active','in-use'],true) || (int)$server->disable_ssl) return null;
        $url=(string)$server->hostname;
        $api=MagicSmtpConnectHttp::apiBase($url);
        if (!$api) return null;
        return ['id'=>(int)$server->server_id,'customerId'=>$owner,'apiBaseUrl'=>$api,'endpoint'=>$url,
            'tlsVerified'=>true,'type'=>$server->type,'key'=>(string)$server->password,'status'=>$server->status];
    };
    $counts=MagicSmtpCooldownReconciler::run($dir,MagicSmtpConnectRuntime::bindings(),$bases,$allowed,$resolve,
        [MagicSmtpBudgetProbe::class,'status'],$check);
    echo json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
    if (($check!==null&&$counts['checked']!==1)||$counts['unavailable'])exit(3);
} catch (Throwable $e) {
    fwrite(STDERR,"Sender cooldown verification unavailable. Existing waits remain protected.\n");exit(1);
}
