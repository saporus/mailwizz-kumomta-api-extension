<?php declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
$root = realpath($argv[1]);
if (!$root || !is_file($root.'/apps/init.php')) throw new InvalidArgumentException('Supply the MailWizz application root.');
$input = stream_get_contents(STDIN, 8*1024*1024+1);
if ($input === false || strlen($input) > 8*1024*1024) throw new InvalidArgumentException('Invalid reconciliation input size.');
$batch = json_decode($input, true, 32, JSON_THROW_ON_ERROR);
if (!is_array($batch)) throw new InvalidArgumentException('Expected one verified reconciliation batch.');

chdir($root);
define('MW_APP_NAME','console');
define('MW_RETURN_APP_INSTANCE',true);
$app = require $root.'/apps/init.php';
require_once $root.'/apps/extensions/magicsmtp/models/MagicSmtpBounceReconciliation.php';
$conn = $app->getDb();
$conn->setActive(true);
MagicSmtpBounceReconciliation::record($conn->getPdoInstance(), (string)$conn->tablePrefix, $batch);
echo json_encode(['campaign'=>$batch['campaign_uid'],'kumo'=>$batch['kumo_count'],'native'=>$batch['native_count'],
    'reportingOnly'=>count($batch['exceptions'])],JSON_THROW_ON_ERROR)."\n";
