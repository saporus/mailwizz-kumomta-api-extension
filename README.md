# MailWizz to KumoMTA API Extension

This MailWizz extension submits campaign messages directly to the Omni Knoweth Enterprise KumoMTA API. It removes the SMTP submission hop between MailWizz and KumoMTA while KumoMTA continues to perform final SMTP delivery to recipient mail servers.

The repository is public so MailWizz operators can inspect the extension before installing it.

## Version 1.3.5

See the [operator setup and verification guide](docs/sender-cooldown-reconciliation.md) for the optional reset checker and its systemd templates.

Delay messages show the local cooldown deadline separately from the original Kumo sender-budget reset estimate. A local refusal stops the attempt before submission. No test email is automatically resent.

A separate operator job can check an eligible pre-dispatch budget refusal every ten seconds while the marker remains active. Install `tools/MagicSmtpBudgetProbe.php` and `tools/reconcile-sender-cooldowns.php` together outside the document root. They are CLI-only files distributed separately from the extension ZIP. The helper makes no network request on its own. The job must use the matching authorized read-only Kumo endpoint. Without the job, existing cooldowns continue to expire normally.

Only a fresh positive check for a matching later administrative reset with available capacity can release a marked hold early. The helper holds no file lock during that check. A replaced or updated marker, a different active reason, an unconfirmed check or an older notice without the Kumo timestamp cannot authorize release. A later send still goes through all normal policy, quota, suppression and duplicate checks.

For rollback, stop the separate job first and restore the reviewed matching package or the backed-up helper for a helper-only installation. Keep the marker files, previous readiness receipts and usage records. The Web API delivery model is unchanged from 1.3.4.

## Enterprise platform requirement

This is **not** a standalone connector for a standard KumoMTA installation. It requires:

- access to the Omni Knoweth Enterprise SaaS platform for KumoMTA;
- an Enterprise API ingestion endpoint; and
- a tenant API key issued by the platform.

The Enterprise SaaS backend is not included in this repository.

## Benefits

- Direct MailWizz to KumoMTA API submission
- Duplicate-safe campaign/subscriber submission keys for ambiguous HTTP timeouts
- Faster handoff from the campaign application to the delivery engine
- Lower application-server SMTP connection and queue overhead
- Tenant-aware API authentication
- Optional egress-pool routing override
- KumoMTA bounce and complaint webhook processing

This extension does not guarantee inbox placement or eliminate SMTP from final delivery.

## Verified compatibility

- MailWizz 2.7.3
- PHP 8.1 for both PHP-FPM and CLI/cron processing
- Extension version 1.3.0 (MailWizz 2.7.3 / PHP 8.1, including self-service connection checks)
- Extension version 1.3.1 adds the separately qualified MailWizz 2.8.1 / PHP 8.3 pairing profile, requiring the exact native scheduler integration described below.

Other MailWizz or PHP combinations have not yet been included in the verified compatibility matrix.

Additional installation verification (2026-09-29): MailWizz 2.8.1 with PHP 8.3 passed all synthetic extension regression suites, real-application class/type registration, runtime permissions, enabled-extension UI, and API configuration-form checks. This is no-send compatibility verification, not end-to-end delivery validation. Use the matching 2.8.1 retry bridge below.

Additional 1.3.0 installation verification (2026-11-06): the complete content-guard release passed twenty-three synthetic suites on PHP 8.3.36, exact 2.8.1 native quota/interface checks, supported extension Update and enabled-version browser verification. Existing delivery configuration and limits were preserved. Optional policy scheduling and self-service pairing remain disabled/unqualified on 2.8.1; this transport update does not extend their compatibility. See the [parity rollout and acceptance limits](docs/2026-11-06-installation-parity.md).

The later 1.3.1 qualification supersedes that 1.3.0 pairing limitation only for the [exact inspected 2.8.1 scheduler profile](docs/policy-scheduler-281.md). Its [rollout record](docs/2026-11-06-pairing-281-rollout.md) distinguishes target-runtime tests, normal-login demo acceptance and the separate administrator enrollment action. Unknown scheduler sources remain blocked; installation alone does not enable or pair customers.

## Installation

### Source update 1.3.1: qualified MailWizz 2.8.1 pairing

The separate 2.8.1 profile retains native suppression and quota checks, with an additional policy recheck after rendering and before quota/send-group side effects. Temporary holds and failed required checks remain retryable. Follow the [preparation, qualification and rollback guide](docs/policy-scheduler-281.md), preserve a backup, install a new installation-specific private encryption key and accepted profile, and then enable connections from the normal backend page. Do not reuse another installation's secrets or scheduler receipts. Native 2.7.3 behavior remains unchanged.

### Source update 1.3.0: Connect MailWizz

Customers with native delivery-server management access can pair their account from the normal customer page, then discover and add eligible servers in the normal MagicSMTP tenant panel. An installation administrator enables the feature once with protected encryption settings and a verified scheduler profile. One shared callback serves the explicitly authorized servers; no separate tenant webhook is required for each server. Existing bindings and secrets are preserved. See the [setup, permissions, demo acceptance and recovery guide](docs/self-service-connect-mailwizz.md).

Deploy the complete current source and run MailWizz's native extension **Update** action. Older 1.1.5 archives do not include this feature. Self-service policy pairing is verified on MailWizz 2.7.3 / PHP 8.1; 2.8.1 requires the separate 1.3.1 profile above.

### Source update 1.2.0: signed recipient policy synchronization

Customer delivery-error rules can now synchronize permanent suppression or temporary holds independently of MailWizz's bounce label. This requires an explicitly bound and signed policy webhook plus the verified MailWizz 2.7.3 scheduler bridge. A readiness probe blocks activation until compatibility is proven. Policy release preserves native blacklists and paused campaigns. See [installation, callback contract, acceptance and rollback](docs/recipient-policy-bridge-1.2.0.md) before enabling this feature. The earlier transport compatibility matrix does not extend this new scheduler feature to other MailWizz versions.

### Source update 1.1.6: customer form validation

Version 1.1.6 declares that the Web API connector receives bounce events through its DSWH webhook, so customer accounts requiring mailbox bounce servers can save it without an invisible `bounce_server_id` error. Both custom forms now render an error summary. SMTP transport requirements and customer group policies are unchanged. Deploy the complete `magicsmtp` folder from this source revision and update the extension through MailWizz; older 1.1.5 release archives do not contain this fix.

Customer create submission and subsequent saved update-form rendering were verified on MailWizz 2.8.1 / PHP 8.3, in addition to synthetic regression tests and real-model validation without sending email. Saving a delivery server is not a delivery or webhook test.

No SaaS demo resources, credentials, migration, or production-execution permissions are changed. Synthetic tests do not use real API keys or send email. Existing and new tenant demo workspace integration was not rerun for this standalone MailWizz-only correction; those platform boundaries remain unchanged.

1. Back up your MailWizz files and database.
2. Download the current [magicsmtp-1.3.5.zip](releases/magicsmtp-1.3.5.zip) and verify its [SHA-256 manifest](releases/magicsmtp-1.3.5.manifest.json).
3. In MailWizz, open **Backend > Extend > Extensions**.
4. Upload the release ZIP and enable **Magic SMTP Web API Delivery Server**.
5. Create a delivery server of type **Magic SMTP Web API**.

### Temporary API failure retry bridge

Version 1.1.4 introduced, and 1.1.5 retains, handling that propagates temporary transport failures and HTTP 408/425/429/5xx responses with MailWizz's existing safe-retry exception code. MailWizz 2.7.3 catches delivery-server exceptions inside `SendCampaignsCommand`, so the small reviewed bridge in [`patches/mailwizz-2.7.3-transient-retry.patch`](patches/mailwizz-2.7.3-transient-retry.patch) is also required for temporary API failures to stop the current batch instead of becoming terminal giveups.

Apply the patch only to a matching MailWizz 2.7.3 installation after taking a backup, run PHP lint on the result, and keep the backup for rollback. Recheck this integration after every MailWizz upgrade. Permanent non-retryable rejections continue through MailWizz's normal failure path.

MailWizz 2.8.1 retains the same inner exception catch and also requires this bridge. Use [`patches/mailwizz-2.8.1-transient-retry.patch`](patches/mailwizz-2.8.1-transient-retry.patch) only for the matching official 2.8.1 source. Verify with `patch --dry-run --fuzz=0 -p0`, apply it from the MailWizz root, and run PHP lint. Keep the unpatched file and full pre-upgrade file/database backups. The bridge does not change campaign states, quotas, tenant API credentials, or demo execution permissions. No proprietary MailWizz application files are included in this repository.

6. Enter the Enterprise API endpoint and tenant API key supplied by Omni Knoweth.
7. Keep SSL verification enabled in production.
8. Configure the displayed MailWizz webhook URL in the Enterprise KumoMTA UI.
9. Validate the delivery server with a controlled test before assigning it to campaigns.

### MailWizz webhook integration

The extension registers its processor through MailWizz's supported `dswh_process_map` filter. The generated callback uses MailWizz's standard `/dswh/{delivery-server-id}` endpoint. No MailWizz core file is read, patched, or replaced.

### Upgrading from 1.1.1

Version 1.1.2 does not modify or automatically clean an existing MailWizz core file. If version 1.1.1 previously inserted the legacy `actionMagicsmtp()` method, switch the Enterprise webhook to the new callback URL displayed by the delivery server first. Restore the MailWizz controller only from a trusted backup or matching official MailWizz package after confirming the standard DSWH callback works.

## Retry pacing and upgrade to 1.1.5

This release packages the later retry and delivery-report fixes together. Upgrade the entire `magicsmtp` directory from the release ZIP, including `models/MagicSmtpCooldown.php`; do not copy only the API model. Keep a complete backup of the current extension first, including any local customizations. The extension runtime directory must be writable by both MailWizz web and cron workers under the same application user. Cooldown files contain only an expiry time and are mode 0600.

Since 1.3.4, an explicit sender budget refusal shows its expected UTC reset when Kumo provides a delay consistent with a budget boundary. The same reason is available from a shared cooldown. A shorter local wait does not restore sender capacity. An interactive attempt stopped locally is never automatically sent by the cooldown. Existing state without a reason shows a local wait. Unknown or ambiguous responses cannot establish a successful send or a reset time.

`Retry-After` seconds or HTTP-date and the JSON retry delay are honored with a 900-second base cap and up to 10 seconds jitter. Memory pressure, minute-budget exhaustion and unknown errors keep a 60-second minimum. In 1.3.3 the two-second minimum with up to two seconds of jitter requires HTTP 429, `error=memory_admission_limited`, `reason=recovery_inflight`, boolean `retryable=true`, boolean `DispatchAttempted=false` and `accepted=false` or integer zero. Missing evidence or a contradictory success signal keeps the longer pause. The serverâ€™s admission and ISP limits still apply.

Campaign workers retain exception code 99 and the recipient stays retryable through the required MailWizz bridge. Interactive forms receive a temporary-delay log and an empty send result instead of the campaign exception; no successful send is fabricated. No worker sleeps during cooldown. Corrupt or unavailable cooldown storage prevents submission.

Rollback restores the complete previous extension, including its helper files. Existing cooldown files can remain in the MailWizz runtime directory. This release does not migrate a database, modify campaigns, change provider limits, or apply the MailWizz core retry bridge automatically.

### Demo compatibility

The Enterprise platform's normal tenant-login demo workspaces continue to use isolated synthetic data with production execution disabled server-side. There are no new tenant resources or demo migrations in this extension release. Existing and newly created isolated workspace tests cover save/reload persistence, nested routes, expiry, isolation, and production-route rejection. MailWizz retry tests use fake HTTP clients and synthetic credentials; no test emails are sent. Do not configure the standalone MailWizz extension with real credentials for a prospect demo or treat local retry fixtures as a separate demo UI.

## Configuration fields

- **API URL:** Enterprise email-ingestion endpoint
- **API Username:** unused for tenant-key authentication
- **Tenant API Key:** secret key issued by the Enterprise platform
- **Egress Pool Override:** optional static routing-pool name
- **Disable SSL Verification:** leave set to **No** in production

Never publish or commit a real tenant API key.

## Source verification

Run the source contract checks with:

```bash
php tests/source_contract_test.php
php tests/hook_runtime_test.php
php tests/idempotency_runtime_test.php
php tests/send_runtime_test.php
php tests/delivery_report_clarity_test.php
php tests/cooldown_runtime_test.php
php tests/transient_send_runtime_test.php
php tests/customer_form_test.php
```

The checks confirm that the supported DSWH hook and JSON renderer are used, that callback dispatch preserves the delivery-server ID, that campaign sends receive stable opaque idempotency keys, and that no MailWizz core controller is bundled or modified.

## Links

- [Video demonstration](https://youtu.be/-MAi0nyaYCU)
- [Enterprise KumoMTA UI](https://go.magicsmtp.com/ui/)
- [Omni Knoweth](https://www.omniknoweth.com/)

## Disclosure

This extension is developed and maintained by Omni Knoweth. The public repository contains the MailWizz extension only; access to the required Enterprise SaaS platform is provided separately.

## Source notice

Copyright 2026 Omni Knoweth. The source is published for transparency and use with the Omni Knoweth Enterprise SaaS platform. MailWizz and KumoMTA are trademarks of their respective owners. Omni Knoweth is not affiliated with MailWizz or KumoMTA.
