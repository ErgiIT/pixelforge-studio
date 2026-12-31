# Pixelforge Studio

Generate images through the [Pixelforge API](https://pixelforge.promptedit.dev/docs) and pay
Pixelforge's cost plus 25%. Laravel 12, Vue 3, Inertia, Tailwind. Tests with Pest.

- **Generate:** prompt, size, quality and up to 4 reference image URLs. A live price estimate
  ("About $0.07221875 · at most $0.0862875") before you submit.
- **History:** live status, estimated vs. charged cost, the image, and plain-language errors.
- **Credits:** a balance, a fake "Buy credits" button, and generation blocked when you can't afford
  the maximum.
- **Admin report** (`/admin/report`): per UTC day and per user, credits charged, provider cost
  and profit, checked against Pixelforge's `GET /v1/usage` to the nanodollar.

## Run it locally

Needs PHP 8.3, Composer, Node 20+.

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed   # seeds test@example.com / password
composer dev   # server, queue worker, scheduler, logs and Vite together
```

Fill in `.env`:

```dotenv
PIXELFORGE_API_KEY=pf_...           # one key per environment
PIXELFORGE_WEBHOOK_SECRET=whsec_... # the signing secret of that same key
```

Admins: `php artisan users:make-admin you@example.com` (the user must register first;
`--revoke` removes it). The seeded `test@example.com` is already an admin. It is for local use
only: never run the seeder in production (the deploy only runs `migrate --force`).

Webhooks need a public URL. Run `ngrok http 8000`, then set the **local** key's webhook URL in the
Pixelforge dashboard to `https://<id>.ngrok.app/webhooks/pixelforge`. Without webhooks the app still
works: the reconcile poller picks results up within about a minute.

```bash
php artisan test   # Pest; every Pixelforge call is faked, no real API calls
```

## How a generation flows

1. `POST /generations` validates, estimates the cost, locks the user row, checks
   **available credit ≥ maximum cost**, and saves the generation as `queued` (no `provider_id` yet).
2. `SubmitGenerationJob` sends it with `Idempotency-Key` and `metadata.generation_id`.
   On 429 or 503 it waits `Retry-After` (plus jitter, growing backoff) and tries again, up to 10 times.
3. Pixelforge sends webhooks (`processing`, `succeeded`, `failed`). Each goes through
   `ApplyGenerationState`, which charges exactly once when the generation succeeds.
4. `generations:reconcile` runs hourly (every minute locally) as a safety net for lost webhooks and
   lost jobs. Hourly lets the app and the database sleep between runs.

## Decisions

Longer write-ups: [ADR 0001: money](docs/decisions/0001-money-in-nanodollars.md),
[ADR 0002: webhooks and the state machine](docs/decisions/0002-webhook-idempotency-and-state-machine.md).

- **Money in integer nanodollars.** Every amount is a `bigint` ($1 = 1,000,000,000). Pixelforge
  reports exactly 9 decimals, so converting is lossless. Maths uses `brick/math`; no floats in PHP.
  The browser uses `BigInt` for the live estimate and only displays server-formatted strings.
- **Cost uses the rates on the generation**, fixed by Pixelforge when it was created, never today's
  price list: Σ tokens × rate.
- **Markup rounds up:** `ceil(cost × 125 / 100)`. We never charge less than 25%; the most rounding
  adds is $0.000000001 per generation.
- **Estimate.** Expected: `ceil(chars / 4)` text tokens (Unicode characters), 765 per reference image,
  exact output tokens from the pricing table, the middle of the reasoning range. Maximum: text tokens +15%
  and the top of the reasoning range. We check the balance against the **maximum**, so a finished
  generation never costs more than the user could pay. The estimate is computed in PHP (authoritative,
  stored on the generation) and mirrored in TypeScript for live updates.
- **Idempotency key.** Each generation gets a UUID once, when it is created. Every retry sends the same key and
  the same body, so a timeout followed by a retry can never create or bill a second generation.
- **Event dedupe.** `webhook_events.event_id` has a unique index. The handler inserts first; 0 rows
  inserted means "already seen", so we return 204 and do nothing. Insert and apply share one transaction:
  if applying fails, the event row rolls back and Pixelforge's retry is processed normally.
- **Never-go-back state machine.** The generation row is locked (`lockForUpdate`); statuses only move up
  (queued → processing → succeeded/failed); final states never change. It goes by status, not event
  type, so a late `processing` after `succeeded` is ignored. A unique index on
  `credit_transactions (generation_id, type)` makes a second charge impossible even if code tried.
- **`metadata.generation_id` for the race.** A webhook can arrive before the POST response. The handler
  finds the generation by `provider_id`, or else by our id in metadata, and saves the `provider_id`.
  If we had given up submitting (`submit_failed`) but Pixelforge accepted it, Pixelforge's events win.
- **Reconcile poller.** Every minute (overlap lock expires after 5 minutes):
  - poll unfinished generations with no news for 60 s, 20 per run, stopping on 429. Each polled row
    goes to the back of the line, so rows Pixelforge never resolves take turns instead of blocking
    the rest. They are never auto-failed, because Pixelforge may still finish and bill them;
  - find `submit_failed` generations from the last 24 h that Pixelforge did create, in
    `GET /v1/generations`. The list covers every API key on the account, and ids restart at 1 in each
    environment, so a match needs both `metadata.generation_id` and `metadata.idempotency_key` (a UUID).
    Up to 3 pages a run; the next run resumes from the saved cursor. Never by resending the POST: if
    Pixelforge never created it, that would create and bill it now;
  - resubmit ones never sent after 5 minutes (safe thanks to the idempotency key; `ShouldBeUnique`
    prevents a second job while one is still retrying).
  One unreadable Pixelforge object is logged and skipped; it doesn't stop the run.
- **Admin is a flag, not an email list.** Only `users:make-admin` sets `users.is_admin`. An email
  allow-list let anyone register (or change their email to) an operator address not yet claimed.
- **Reserved credit is calculated, not stored:** available = balance − Σ maximum cost of queued and
  processing generations. When a generation finishes or fails, its hold disappears without any extra code.
- **Admin report by completion day.** Pixelforge bills a generation on the UTC day it completed, so we
  group by `completed_at`, not `created_at`. `/v1/usage` is per API key, so the comparison only holds for
  the key of the environment you are looking at.

## What I'd do next

- Copy finished images to S3: Pixelforge links expire after 24 hours.
- Retry `internal_error` failures automatically (Pixelforge says retrying usually works).
- A real payments provider (for example Stripe Checkout) behind "Buy credits", with its own webhook.
- Move webhook processing to a queued job if it ever gets slow (today it is a few quick queries).

## Deploying (Laravel Cloud)

1. New app from this repository, with a **Postgres** database, **queue worker on** and **scheduler on**.
2. Environment: `APP_URL`, and the **production** key's `PIXELFORGE_API_KEY` and
   `PIXELFORGE_WEBHOOK_SECRET`.
3. Deploy command includes `php artisan migrate --force`.
   After you register, run `php artisan users:make-admin you@example.com` from Cloud's Commands tab.
4. In the Pixelforge dashboard, set the production key's webhook URL to
   `https://<app>.laravel.cloud/webhooks/pixelforge` and use "Send test event".

## Manual checks

Prompt keywords: `[succeed]`, `[fail]`, `[slow]`, `[duplicate]`, `[overloaded]`, `[blocked]`.

- Resend an old event from the Pixelforge dashboard: nothing changes.
- Submit 5 generations at once: Pixelforge allows 3 at a time, so 2 wait and then go through.
- `[duplicate]`: charged once. `[fail]` and `[blocked]`: free, with a clear message.
- The admin report matches `GET /v1/usage` for the production key, to the nanodollar.
