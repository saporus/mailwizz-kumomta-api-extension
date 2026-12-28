# Recognizing a sender reset in MailWizz

A blocked sender may still have a local wait after an administrator resets usage. This optional CLI job checks a current, confirmed sender-budget hold. It does not submit or retry email, change campaign state, call the reset API, or change counters. The next ordinary campaign attempt or user-initiated test goes through the full authorization and admission path.

## Behavior and boundaries

* A one-recipient refusal for the authenticated key's default rotation groups includes the time Kumo checked the budget. Only an explicit retryable HTTP 429 with false acceptance, no dispatch, and a valid timestamp can qualify. Older markers expire normally.
* The job runs separately from the delivery model. With no eligible active marker it returns without loading MailWizz or calling Kumo. With an active marker it considers only paired, enabled, customer-owned Web API servers on explicitly approved HTTPS origins. It skips demo accounts and requires a qualified scheduler. An installed Magic Engagement extension must still approve the owner and the source receipt.
* A send-scoped API key may read GET `/ui/api/ingest/sender-reset-status`. The normal proxy and credential checks still apply. Status queries include the original millisecond observation and a unique nonce. The response returns a correlated boolean, never a list of senders, tenant identifiers, usage, delivery history, or credentials. Standard key last-use metadata may update. The endpoint has no reset or delivery authority.
* Kumo compares current gross charges both with and without the later applicable adjustments under the sender transaction lock. At least one authorized address in the assigned groups must have become available. All matching address, domain, family and administrator limits are checked together. Unsettled charges remain counted. This is a sender budget check only. It does not guarantee later acceptance or inbox delivery.
* The checker releases the file lock before making the HTTP request. It rechecks the original file and generation under lock before expiring a hold. Missing proof, overlapping active failures, unsupported releases, storage or network failures and newer markers keep the normal retry schedule. Separate API keys have separate holds. The confirmation never clears a rate limit, maintenance wait, provider block or temporary infrastructure failure.

## Installation

Install the matching Kumo API and normal MagicSMTP integration. Use the 1.3.5 or later cooldown helper. Preserve any site-specific delivery model, protected scheduler, previously reviewed Engagement files and authentication settings. Revalidate any changed protected files before publishing a new transport. The CLI tools are separate from the extension ZIP.

Install `MagicSmtpBudgetProbe.php` and `reconcile-sender-cooldowns.php` side by side in a root-controlled directory outside the web root. The site service identity must be able to read the tools, bootstrap its installation, and update its own cooldown files. Do not grant permission to edit application code, and do not put API keys in arguments, environment variables or logs. Use the installation's approved API base and existing protected policy binding.

Use PHP 8.1 or newer with cURL, DNS and CA verification. Validate the installation with `php reconcile-sender-cooldowns.php /absolute/mailwizz/root --check=SERVER_ID` under the application user. This checks the real connection and never releases a hold. A successful check accepts either a verified positive or negative result. Use the same command without the check option as an operator-controlled one-shot task. Run it about ten seconds after the previous invocation finishes. Avoid overlapping runs and enforce an outer process timeout because a DNS resolver may block. The companion systemd templates use placeholders for your PHP binary, application owner, group, tools directory and MailWizz root. Review permissions, paths and the intended account scope before enabling the timer. Do not install those templates unedited.

The helper updates only an existing confirmed cooldown. New tests are always a user decision. No scheduled task calls a campaign command. Other applications and unpaired installations retain ordinary retry behavior. Existing and newly created demo workspaces do not need migration.

## Verification and rollback

Test synthetic positive, stale, failed, out-of-scope, newer and overlapping refusals before rollout. Check both existing and new demos through the normal tenant UI with edits, reload and expiry. Never use a real campaign, customer reset or real email to manufacture a positive result. Verify the timer is enabled, repeated invocations complete, and no active exceptions or admission issues remain.

To roll back, stop and disable only the checker timer, then let a running checker finish. Retain the cooldown files and adjustment history. Restore the previously verified helper bytes under normal release controls if necessary. The old schedule works on its own. Revert the API separately using a normal drained maintenance window. Never requeue prior submissions or erase submission history as a rollback.
