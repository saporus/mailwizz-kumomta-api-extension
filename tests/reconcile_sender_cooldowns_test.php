<?php declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
define('MAGIC_COOLDOWN_FIXTURE_ONLY',true);
require __DIR__.'/../tools/reconcile-sender-cooldowns.php';
require __DIR__.'/../magicsmtp/models/MagicSmtpCooldown.php';
final class MagicSmtpConnectHttp {
    public static function apiBase(string $url):string {return $url==='https://approved.invalid/ui/api/ingest/email'?'https://approved.invalid/ui/api':'';}
}
$dir=sys_get_temp_dir().'/cooldown-review-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) exit(1);
$n=0;
function checked($ok):void {global $n;++$n;if(!$ok)throw new RuntimeException('fixture failed '.$n);}
try {
    $bases=['https://approved.invalid/ui/api'];
    $bindings=[['enabled'=>true,'customer_id'=>1,'server_ids'=>[4]],['enabled'=>false,'customer_id'=>1,'server_ids'=>[5]]];
    $url=$bases[0].'/ingest/email';
    $key='synthetic-only';
    $server=['id'=>4,'customerId'=>1,'type'=>'magic-smtp-web-api','apiBaseUrl'=>$bases[0],'endpoint'=>$url,'key'=>$key,'status'=>'active','tlsVerified'=>true];
    $status=['error'=>'sender_budget_exhausted','retryable'=>true,'accepted'=>false,'DispatchAttempted'=>false,'senderBudgetCheckedAt'=>time()*1000-5000];
    $hold=new MagicSmtpCooldown($dir,$url,$key);
    $calls=0;$loads=0;
    $run=static function($answer,$eligible=true,$patch=[],$health=null)use($dir,$bindings,$server,$bases,&$calls,&$loads){
        return MagicSmtpCooldownReconciler::run($dir,$bindings,$bases,static fn()=>$eligible,
          static function()use(&$loads,$patch,$server){++$loads;return $patch+$server;},
          static function()use($answer,&$calls){++$calls;return $answer;},$health);
    };
    checked(!MagicSmtpCooldownReconciler::pending($dir,time()));
    $hold->defer('700',700,$status,429);
    checked(MagicSmtpCooldownReconciler::pending($dir,time()));
    // New, edited, expired and administrator-configured demos are rejected
    // by the owner gate before any server or status access.
    foreach(['new','edited','expired','configured']as $kind)checked($run(true,false)['released']===0);
    checked(!$calls&&!$loads);
    foreach([['id'=>8],['customerId'=>2],['status'=>'inactive'],['tlsVerified'=>false],
        ['endpoint'=>'https://other.invalid/ui/api/ingest/email'],['type'=>'smtp-pmta']]as $patch)
        checked(!$run(true,true,$patch)['released']);
    checked(!$calls);
    checked($run(true,true,[],4)['checked']===1&&$hold->remaining()>0);
    checked($run(false)['held']===1&&$hold->remaining()>0);
    checked($run(null)['unavailable']===1&&$hold->remaining()>0);
    checked($run(true)['released']===1&&$hold->remaining()===0);
    checked(!$run(true)['released']&&$calls===4);
    checked(!MagicSmtpCooldownReconciler::pending($dir,time()));
    $hold->defer('700',700,['error'=>'memory_admission_limited'],503);
    checked($run(true)['held']===1&&$calls===4);
    foreach(glob($dir.'/*')as $f)checked(strpos(file_get_contents($f),$key)===false);
    echo json_encode(['checks'=>$n,'sent'=>0,'network'=>0,'syntheticReleases'=>1]).PHP_EOL;
}finally{
    foreach(glob($dir.'/magicsmtp-cooldown-*.json')as $p)unlink($p);
    rmdir($dir);
}
