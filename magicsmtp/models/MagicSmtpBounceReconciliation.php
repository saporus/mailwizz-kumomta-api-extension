<?php declare(strict_types=1);
defined('MW_PATH') or exit('No direct script access allowed');

/** An immutable comparison of terminal Kumo events with MailWizz's native bounce records. */
final class MagicSmtpBounceReconciliation
{
    private const REASONS = [
        'unsubscribed' => 'Subscriber already unsubscribed',
        'blacklisted' => 'Subscriber already blacklisted',
        'message_id_mismatch' => 'Original Message-ID differs from the campaign delivery record',
        'delivery_missing' => 'Original campaign delivery record could not be matched',
    ];

    private static function table(string $prefix): string
    {
        if (!preg_match('/^[a-z0-9_]*$/iD', $prefix)) throw new InvalidArgumentException('Invalid table prefix.');
        return $prefix . 'magic_smtp_bounce_reconciliation';
    }

    public static function install(PDO $db, string $prefix): void
    {
        $table = self::table($prefix);
        $db->exec("CREATE TABLE IF NOT EXISTS `$table` (
            customer_id INT UNSIGNED NOT NULL, campaign_id INT UNSIGNED NOT NULL,
            campaign_uid CHAR(13) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            manifest_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            started_at DATETIME NOT NULL, through_at DATETIME NOT NULL, verified_at DATETIME NOT NULL,
            kumo_count INT UNSIGNED NOT NULL, native_count INT UNSIGNED NOT NULL,
            reasons_json TEXT NOT NULL, exceptions_json MEDIUMTEXT NOT NULL,
            PRIMARY KEY(customer_id,campaign_id,manifest_sha),
            KEY latest_campaign_audit(customer_id,campaign_id,through_at,verified_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Accept completed, operator-verified batches. Never called by an HTTP route. */
    public static function record(PDO $db, string $prefix, array $batch): void
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('Only the operator can import a reconciliation.');
        $table = self::table($prefix);
        foreach (['customer_id','campaign_id','kumo_count','native_count'] as $field) {
            if (!is_int($batch[$field] ?? null) || $batch[$field] < 0) throw new InvalidArgumentException('Invalid batch counts or scope.');
        }
        foreach (['started_at','through_at','verified_at'] as $field) {
            $value = $batch[$field] ?? '';
            $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC')) : false;
            if (!$date || $date->format('Y-m-d H:i:s') !== $value) throw new InvalidArgumentException('Invalid UTC date.');
        }
        if (!$batch['customer_id'] || !$batch['campaign_id'] || !$batch['kumo_count'] ||
            $batch['started_at'] >= $batch['through_at'] || $batch['verified_at'] < $batch['through_at'] ||
            !preg_match('/^[a-z0-9]{13}$/D', $batch['campaign_uid'] ?? '') ||
            !preg_match('/^[a-f0-9]{64}$/D', $batch['manifest_sha'] ?? '') || !is_array($batch['exceptions'] ?? null)) {
            throw new InvalidArgumentException('Invalid reconciliation identity or time window.');
        }
        $exceptions = $batch['exceptions'];
        ksort($exceptions, SORT_STRING);
        $reasons = [];
        foreach ($exceptions as $event => $why) {
            if (!preg_match('/^wh-history-[A-Za-z0-9_-]{32}$/D', (string)$event) || !is_string($why) || !isset(self::REASONS[$why])) {
                throw new InvalidArgumentException('Unverified exception identity or reason.');
            }
            $reasons[$why] = ($reasons[$why] ?? 0) + 1;
        }
        ksort($reasons);
        if ($batch['native_count'] + count($exceptions) !== $batch['kumo_count']) throw new InvalidArgumentException('Reconciliation is incomplete.');
        $scope = [$batch['customer_id'], $batch['campaign_id'], $batch['campaign_uid']];
        $values = array_merge($scope, [$batch['manifest_sha'],$batch['started_at'],$batch['through_at'],$batch['verified_at'],
            $batch['kumo_count'],$batch['native_count'],json_encode($reasons, JSON_THROW_ON_ERROR),json_encode($exceptions, JSON_THROW_ON_ERROR)]);
        $db->beginTransaction();
        try {
            $campaign = $db->prepare("SELECT campaign_id FROM `{$prefix}campaign` WHERE customer_id=? AND campaign_id=? AND campaign_uid=? LOCK IN SHARE MODE");
            $campaign->execute($scope);
            if (!$campaign->fetchColumn()) throw new RuntimeException('Campaign owner or identity changed.');
            $add = $db->prepare("INSERT INTO `$table` (customer_id,campaign_id,campaign_uid,manifest_sha,started_at,through_at,verified_at,kumo_count,native_count,reasons_json,exceptions_json) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE manifest_sha=manifest_sha");
            $add->execute($values);
            $check = $db->prepare("SELECT customer_id,campaign_id,campaign_uid,manifest_sha,started_at,through_at,verified_at,kumo_count,native_count,reasons_json,exceptions_json FROM `$table` WHERE customer_id=? AND campaign_id=? AND manifest_sha=? FOR UPDATE");
            $check->execute([$scope[0],$scope[1],$batch['manifest_sha']]);
            $actual = $check->fetch(PDO::FETCH_NUM);
            if (!$actual || array_map('strval',$actual) !== array_map('strval',$values)) throw new RuntimeException('A different reconciliation is already recorded for this batch.');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** The native controller has already checked access to the campaign and set the filter's campaign ID. */
    public static function grid(array $properties): array
    {
        $filter = $properties['filter'] ?? null;
        if (!$filter instanceof CampaignBounceLog || !apps()->isAppName('customer') || customer()->isGuest) return $properties;
        $owner = (int)customer()->getId();
        $campaign = (int)$filter->campaign_id;
        if (!$owner || !$campaign) return $properties;
        $conn = Yii::app()->getDb();
        $conn->setActive(true);
        $db = $conn->getPdoInstance();
        $prefix = (string)$conn->tablePrefix;
        $table = self::table($prefix);
        try {
            $q = $db->prepare("SELECT c.campaign_id,a.through_at,a.started_at,a.verified_at,a.kumo_count,a.native_count,a.reasons_json
            FROM `{$prefix}campaign` c LEFT JOIN `$table` a ON a.customer_id=c.customer_id AND a.campaign_id=c.campaign_id AND a.campaign_uid=c.campaign_uid
            WHERE c.customer_id=? AND c.campaign_id=? ORDER BY a.through_at DESC,a.verified_at DESC LIMIT 1");
            $q->execute([$owner,$campaign]);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return $properties;
            throw $e;
        }
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $properties;
        $sample = false;
        if ($row['kumo_count'] === null) {
            $registered = class_exists('MagicEngagement\\Demo') && \MagicEngagement\Demo::registered($owner);
            if ($registered) {
                \MagicEngagement\Demo::assertSafe($owner);
            } elseif (!class_exists('MagicSmtpConnectRuntime') || !MagicSmtpConnectRuntime::demo($owner)) {
                return $properties;
            }
            $count = $db->prepare("SELECT COUNT(*) FROM `{$prefix}campaign_bounce_log` WHERE campaign_id=?");
            $count->execute([$campaign]);
            $native = (int)$count->fetchColumn();
            $row = ['kumo_count'=>$native+3,'native_count'=>$native,'reasons_json'=>'{"blacklisted":2,"message_id_mismatch":1}'];
            $sample = true;
        }
        $info = self::render($row, $sample);
        $properties['template'] = $info . "\n" . ($properties['template'] ?? "{summary}\n{items}\n{pager}");
        return $properties;
    }

    private static function render(array $row, bool $sample): string
    {
        $reasons = json_decode($row['reasons_json'], true, 16, JSON_THROW_ON_ERROR);
        $listed = (int)$row['native_count'];
        $total = (int)$row['kumo_count'];
        if (!is_array($reasons) || array_diff_key($reasons,self::REASONS) || array_sum($reasons) !== $total-$listed) throw new UnexpectedValueException('Invalid reconciliation summary.');
        $heading = $sample ? 'Sample Kumo bounce reconciliation' : 'Kumo bounce reconciliation';
        $window = $sample ? '' : ' for ' . $row['started_at'] . ' to ' . $row['through_at'] . ' UTC';
        $summary = number_format($total).' terminal bounces'.$window.'. MailWizz recorded '.number_format($listed).'. ';
        $summary .= number_format($total-$listed).' appear only in this reconciliation.';
        $html = CHtml::tag('strong', [], html_encode($heading)) . CHtml::tag('p', [], html_encode($summary));
        foreach (self::REASONS as $code => $label) {
            if (!empty($reasons[$code])) $html .= CHtml::tag('div', [], html_encode($label.' ('.number_format((int)$reasons[$code]).')'));
        }
        return CHtml::tag('div', ['class'=>'well well-sm magic-smtp-bounce-reconciliation'], $html);
    }
}
