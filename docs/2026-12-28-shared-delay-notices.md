# Shared delay notices

A confirmed HTTP 429 sender budget refusal now shows the reason and the expected UTC reset. The time uses the full upstream delay and the HTTP response date when available. Hourly and daily budget boundaries use UTC. If the delay does not identify a boundary, the message gives the upstream retry time or states that a reset is unavailable. The shorter local cooldown has a separate meaning. It never restores sender capacity.

A shared cooldown records a fixed reason code, numeric HTTP status and bounded timestamps. The reader never displays arbitrary upstream text or persists message details in the notice. Existing cooldowns without metadata retain their original wait. They cannot reconstruct the cause of an old refusal. A local interactive rejection makes no request. A campaign worker still raises code 99. No changes to caps, retry scheduling, suppression checks, short retry eligibility or idempotency.

## Verification and rollback

Run the cooldown and transient-send PHP tests without an external transport. Check a long server interval when 240 seconds remain locally, a second key, a shorter overlapping refusal, expiry, an older state file and an unconfirmed response. Check that the initial interactive response, the later pre-request message and code 99 are distinct. Verify the existing and fresh demo workspaces separately. No new data, expiry, or execution permissions are required for demos.

Back up both model files outside the document root. Install MagicSmtpCooldown.php first, then DeliveryServerMagicSmtpWebApi.php. Verify hashes and the synthetic form fixture. For rollback restore the delivery model first and then the helper after confirming both current hashes. Keep existing cooldown files, queue records, usage counters and callbacks. Do not retry a prior message as part of this change.
