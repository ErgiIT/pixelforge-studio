# 0002: Exactly-once charging with at-least-once webhooks

Status: accepted · 2026-12-13

## Context

Pixelforge delivers webhooks at least once, maybe out of order, and maybe before the
`POST /v1/generations` response reaches us. Delivery can also fail completely. Submitting can
time out after Pixelforge already created the generation. The webhook, the poller and the
submit job can all update the same generation at the same moment.

The rule we must keep: every succeeded generation is charged exactly once; failed ones never.

## Decision

1. **Idempotency-Key on submit.** Each local generation gets a UUID once, at creation. Every retry
   of `SubmitGenerationJob` sends it with the same body (built only from stored fields), so
   Pixelforge returns the same generation instead of creating and billing a second one.
   `metadata.generation_id` carries our id.
2. **Event dedupe in the database.** `webhook_events.event_id` is unique. The handler does
   `insertOrIgnore`; 0 rows inserted means a duplicate, and we return 204 without doing anything.
3. **One transaction per event.** Recording the event and applying it commit together. If applying
   throws, the event row rolls back, we return 500, and Pixelforge's retry is processed normally.
4. **Never-go-back state machine** (`ApplyGenerationState`). It locks the generation row
   (`lockForUpdate`), ranks statuses (queued 0, processing 1, succeeded/failed 2) and ignores any
   update that isn't a higher rank. Final states never change. It decides by the generation's
   status, not by the event type, so a late `processing` after `succeeded` is ignored.
   The webhook, the poller and the submit job all go through it.
5. **Charge row as a database guarantee.** Charging inserts into `credit_transactions` with a
   unique index on `(generation_id, type)`. Even a bug that called "succeed" twice would fail
   on insert and roll back.
6. **Matching before `provider_id` is saved.** The webhook looks up the generation by `provider_id`,
   else by `metadata.generation_id` (only a row with no `provider_id` yet), and saves `provider_id`.
7. **Our own `submit_failed` is the one final state Pixelforge may overwrite.** If we gave up
   submitting but Pixelforge had accepted it, its events are the truth and we charge for it.
8. **Reconcile poller as the safety net.** Hourly (every minute locally): poll unfinished generations with no news for
   60 s (stop on 429), and resubmit ones never sent after 5 minutes (safe because of 1;
   `ShouldBeUnique` stops a second job while one is still retrying).

## Consequences

- Duplicates and races cost one cheap insert or one ignored update, never money.
- `webhook_events` grows by one row per event. It doubles as an audit log; prune it later if needed.
- Webhook handling is inline (DB work only), well inside the 10-second limit. If it ever gets slow,
  move step 3 into a queued job and keep step 2 inline.
- Balance can go negative in two rare cases. We always charge the real cost, because Pixelforge
  bills us and the user has the image; available credit is then below zero, so the next submit
  is refused until they top up.
  - Slightly: Pixelforge's prices rise between our estimate and its acceptance.
  - By up to one whole generation: we marked it `submit_failed` (which released its hold), the
    user spent that credit, and then Pixelforge reports it succeeded after all.
