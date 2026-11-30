<?php declare(strict_types=1);
// Use a disposable MySQL connection. All test tables have a fresh random prefix.
if (PHP_SAPI !== 'cli') exit(1);
if (!defined('MW_PATH')) define('MW_PATH', __DIR__);
if (!class_exists('MagicSmtpBounceReconciliation')) require dirname(__DIR__).'/magicsmtp/models/MagicSmtpBounceReconciliation.php';
if (!isset($pdo)) {
    $dsn = getenv('MAGICSMTP_QA_MYSQL_DSN');
    if (!$dsn || strpos($dsn,'mysql:') !== 0) throw new RuntimeException('Set an isolated MySQL DSN.');
    $pdo = new PDO($dsn, getenv('MAGICSMTP_QA_MYSQL_USER'), getenv('MAGICSMTP_QA_MYSQL_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}
function reconciliationCheck(bool $condition): void { if (!$condition) throw new RuntimeException('Reconciliation check failed.'); }
function reconciliationReject(callable $call): void { try { $call(); } catch (InvalidArgumentException | RuntimeException $e) { return; } throw new LogicException('Invalid input accepted.'); }
$prefix='brqa_'.bin2hex(random_bytes(6)).'_';
$table=$prefix.'magic_smtp_bounce_reconciliation';
$pdo->exec("CREATE TEMPORARY TABLE {$prefix}campaign (customer_id INT,campaign_id INT,campaign_uid CHAR(13),PRIMARY KEY(campaign_id)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO {$prefix}campaign VALUES (51,90,'aaaaaaaaaaaaa'),(52,91,'bbbbbbbbbbbbb')");
MagicSmtpBounceReconciliation::install($pdo,$prefix);
try {
    MagicSmtpBounceReconciliation::install($pdo,$prefix);
    $id='wh-history-'.str_repeat('A',32);
    $batch=['customer_id'=>51,'campaign_id'=>90,'campaign_uid'=>'aaaaaaaaaaaaa','started_at'=>'2026-01-01 01:00:00','through_at'=>'2026-01-01 02:00:00','verified_at'=>'2026-01-01 03:00:00','manifest_sha'=>str_repeat('a',64),'kumo_count'=>4,'native_count'=>3,'exceptions'=>[$id=>'unsubscribed']];
    MagicSmtpBounceReconciliation::record($pdo,$prefix,$batch);
    MagicSmtpBounceReconciliation::record($pdo,$prefix,$batch);
    reconciliationCheck((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn()===1);
    foreach ([['customer_id'=>52],['native_count'=>4],['campaign_uid'=>'bbbbbbbbbbbbb'],['started_at'=>'2026-02-30 01:00:00'],['exceptions'=>[$id=>'not_verified']],['exceptions'=>[$id=>'blacklisted']]] as $change) {
        reconciliationReject(static function()use($pdo,$prefix,$batch,$change){MagicSmtpBounceReconciliation::record($pdo,$prefix,array_replace($batch,$change));});
    }
    $saved=$pdo->query("SELECT reasons_json,exceptions_json FROM $table")->fetch(PDO::FETCH_ASSOC);
    reconciliationCheck(json_decode($saved['exceptions_json'],true)===[$id=>'unsubscribed']);
    reconciliationCheck(json_decode($saved['reasons_json'],true)===['unsubscribed'=>1]);
    echo json_encode(['mysql'=>true,'idempotent'=>true,'ownershipChecked'=>true,'countsAndDatesChecked'=>true,'conflictPreserved'=>true,'originalOutcomeUntouched'=>true],JSON_THROW_ON_ERROR)."\n";
} finally {
    $pdo->exec("DROP TABLE $table");
    $pdo->exec("DROP TEMPORARY TABLE {$prefix}campaign");
}
