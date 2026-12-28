# Changelog

## 1.3.5 - 2026-12-28

- Display the actual local wait deadline separately from Kumo’s expected reset.
- Add optional CLI reconciliation for an explicit sender-budget refusal after a verified administrative reset. Preserve legacy waits, overlapping non-budget holds and newer observations. The delivery model, retry eligibility and idempotency contract are unchanged.
- Install the operator probe and reconciliation command separately from the extension ZIP. Neither form nor campaign submissions invoke the probe.

## 1.3.4 - 2026-12-28

- Show the sender budget refusal and its expected UTC reset on both the first failure and a later shared cooldown. Distinguish a local hold from a Kumo response.
- Preserve code 99, the retry schedule, worker eligibility checks and request identity. Keep credentials and raw response data out of the notice.

## 1.3.3 - 2026-12-16

- Recognize a retryable recovery slot refusal when Kumo returns JSON false for both acceptance and dispatch. Require explicit proof that dispatch never started, including with older integer zero acceptance responses.
- Preserve longer cooldowns on missing or contradictory evidence. Existing worker eligibility checks, message identity, retry budget and quota checks still apply.

## 1.3.2 - 2026-11-30

- Show verified Kumo reconciliation batches on the customer's existing campaign bounce report. The report lists native MailWizz records and the reasons for reporting-only exceptions.
- Scope each batch to its campaign and customer. Reimporting an identical batch is idempotent. Conflicting evidence is rejected. Recording a report does not dispatch callbacks, send messages or change subscriber status.
- Provide a synthetic reconciliation on the same report for authorized demo accounts.

## 1.3.1 - 2026-11-06

- Qualify a separate, exact-source MailWizz 2.8.1 policy scheduler profile for connection pairing; preserve the existing 2.7.3 readiness behavior.
- Recheck policy after rendering and before native send-group claims/quota debit on that profile. Late temporary holds and unavailable checks retain code-99 retryability without successful or terminal delivery records.
- Add dedicated source preparation, guarded deployment/rollback, actual native-method fixtures, target-runtime qualification and normal-page acceptance documentation. Unknown versions, source drift and custom selector overrides remain gated.
- Retain sending limits, native suppression, credentials and manual customer/server pairing. The release does not automatically create connections or send email.

## 1.1.5 - 2026-09-19

- Include the production-tested shared Retry-After cooldown, isolated by API endpoint and tenant key, without sleeping campaign workers.
- Retry explicit recovery concurrency refusals after 2-4 seconds when the API requests a short delay; retain longer existing pauses and the 60-second minimum for memory pressure, exhausted budgets, and unknown refusals.
- Keep campaign recipients retryable with exception code 99; handle connection exceptions and display temporary-delay details in interactive forms instead of a generic Error 500.
- Preserve campaign/subscriber idempotency and permanent-error handling. Include the cooldown helper in the installable package.
- Reconcile the stale installed version label with the packaged source. No admission thresholds, campaign state, provider rates or holds are changed.


- Explain successful Magic SMTP submissions in the campaign delivery report with an accessible tooltip: sending-server acceptance is separate from final recipient delivery. Status values, exports, and retry behavior are unchanged; no MailWizz core patch is required.

## 1.1.4 - 2026-09-02

- Propagate temporary API transport failures, explicit retryable responses, and HTTP 408/425/429/5xx responses using MailWizz's safe-retry exception code instead of recording immediate giveups.
- Keep non-retryable API rejections on the existing permanent-failure path.
- Document and include the narrow MailWizz 2.7.3 console-command bridge required to preserve the retry signal.

## 1.1.3 - 2026-08-28

- Add a deterministic, tenant-scoped idempotency key for each campaign/subscriber submission.
- Send the opaque key in both the `Idempotency-Key` header and API body fallback.
- Forward the MailWizz campaign UID to the Enterprise API for message correlation and tracking.
- Add runtime coverage for stable keys, identity separation, fallbacks, identifier privacy, and the final API request contract.

## 1.1.2 - 2026-08-28

- Register webhook processing through MailWizz's `dswh_process_map` filter.
- Use MailWizz's standard `/dswh/{delivery-server-id}` callback URL.
- Remove all runtime modification of MailWizz's `DswhController.php`.
- Render webhook responses through `controller()->renderJson()`.
- Document the callback migration required when upgrading from 1.1.1.

## 1.1.1 - 2026-08-27

- Publish the extension source for transparent review.
- Set the verified MailWizz compatibility floor to 2.7.3.
- Document PHP 8.1 web and CLI/cron verification.
- State the Omni Knoweth Enterprise SaaS dependency explicitly.
- Remove the unnecessary bundled copy of MailWizz's `DswhController.php`.
- Preserve the existing webhook compatibility method without redistributing MailWizz core source.

## 1.1.0

- Add direct KumoMTA Web API message submission.
- Add tenant API-key authentication.
- Add optional egress-pool metadata.
- Add KumoMTA webhook processing for bounce and complaint events.
# 1.2.0 — Recipient policy bridge (source candidate)

- Add signed, tenant/customer/server-bound policy suppression/release/probe callbacks and durable dispatch correlation, event deduplication and extension-owned effects.
- Preserve native blacklist/subscriber state, retain temporary queue work and deadlines, and display accurate policy status on the normal delivery report.
- Add hash-guarded candidate preparation, compatibility acceptance, installation/reversal tools for the verified MailWizz 2.7.3 scheduler; unknown versions and selector overrides remain gated.
- Treat missing/unknown legacy bounce classification as soft and require recipient/server match.
- Add isolated callback/store and real-candidate scheduler fixtures. No production installation or sending is performed by these checks.
