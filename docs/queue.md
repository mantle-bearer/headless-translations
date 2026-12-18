# Queue & scheduler

Translations run as durable background jobs, never synchronously inside a publish/save request.

## How it works

- A job is one `(post, locale, source revision)` stored in the `{prefix}hlt_jobs` custom table (a table, not the object cache, so it survives regardless of caching).
- Active jobs are de-duplicated per post+locale (unique key), claimed atomically with a lease, and run one provider request at a time by default.
- Failures: authentication/invalid-request errors fail terminally; transient errors (rate limit with `Retry-After`, 5xx, timeouts) retry with backoff up to a bounded attempt count. A failed or late result never overwrites newer work — jobs carry the translation version they started from and are refused if that version has advanced.
- Cancelling a job (or unpublishing/deleting its post) prevents a late result from being committed. One language failing does not stop the others.

## Running the queue

The worker is triggered by a WP-Cron event. **WP-Cron only fires on site traffic.** For low-traffic or headless installs, use one of:

- **System cron** hitting WP-Cron, e.g. every minute:
  ```
  * * * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1
  ```
  (and define `DISABLE_WP_CRON` true in `wp-config.php` so it is not also run on traffic).
- **WP-CLI**:
  ```
  wp hlt run-queue --max=100
  wp hlt run-queue --drain --seconds=300
  wp hlt status
  ```

## Throughput & manual runs

Each cron tick handles up to **Jobs per run** jobs — set it under Translations →
Settings → Queue (1–200, default 10), or override with the `hlt_batch_per_run`
filter. **Process now** uses that setting, capped at 50 jobs per click. Web runs
also stop claiming new jobs after 20 seconds; an individual in-flight provider
call may finish later. The Jobs screen can advance the queue immediately without
waiting for WP-Cron or using WP-CLI.

## Provider fallback

Configure ordered **Fallback connections** under Translations → Settings → Queue.
When a job hits a *transient* provider error (overloaded, rate limited, network),
the worker advances it to the next connection in the chain for the retry, instead
of only retrying the same provider. Terminal errors (out of quota, invalid key,
unusable output) do not fail over — they stop immediately so the real cause is
visible. The Jobs screen shows a small "→ connection" marker when a job has failed
over.

## The Jobs dashboard

The **Jobs** admin screen is a queue dashboard. Across the top, clickable status
cards (**All / Pending / Running / Done / Failed / Cancelled**) show queue counts
and filter the list; stalled (expired-lease) jobs are flagged. Each row shows the
post (linked to the editor), language, a coloured status pill, attempts, the
provider used (with a "→ connection" marker when a job has failed over), the
relative time it last changed, and a plain-language error with the full provider
message on hover. The list is paginated and can **auto-refresh**.
The link shown after starting a batch opens this dashboard filtered to that batch,
with its own progress and a link back to all jobs.

Actions:

- **Process now** — run a bounded batch immediately (no WP-Cron/WP-CLI needed).
- **Retry all failed** / per-row **Retry** — requeue failed jobs.
- **Clear finished** — remove done and cancelled rows from the list.
- **Pause / Resume** the queue, and per-row **Cancel** for active jobs.

Stalled jobs are automatically reclaimed to `pending` on the next run (until they
exceed the attempt ceiling, after which they fail).

A batch cannot be started against an AI connection that has no API key, is
disabled, or has no model — the Translate screen reports the problem instead of
queuing jobs that would only fail. Configure and **Test** the connection under
Translations → AI connections first.

## When a translation fails

Every failed (or retrying) job records a **reason** category alongside the
provider's own message. The Jobs screen shows the category as a badge, with the
full message on hover; the same category is returned by the connection **Test**
button. This makes AI/API problems — especially running out of quota or credit —
legible without reading raw provider payloads.

| Reason | Meaning | Retried? |
| --- | --- | --- |
| `quota` | Out of quota / credit, or a billing problem (OpenAI `insufficient_quota`, Gemini `RESOURCE_EXHAUSTED`, Anthropic low credit balance, HTTP 402). | No — only the account owner can fix it, so retrying is pointless. |
| `auth` | Authentication failed — the API key is missing, wrong or revoked (401/403). | No. |
| `rate_limited` | A transient rate limit (429 with no quota marker). Honors `Retry-After`. | Yes, with backoff. |
| `server` | The provider returned a 5xx. | Yes, with backoff. |
| `network` | DNS/TLS/timeout or other transport failure. | Yes, with backoff. |
| `request` | The provider rejected the request (a 4xx that is not auth/quota). | No. |
| `content` | The model reply was unusable (empty, non-JSON, truncated, refused, or lost a protected placeholder). The previous translation is kept. | No. |
| `config` | The connection is missing, disabled, has no key, or the target equals the source language. | No. |
| `stalled` | A claimed job exceeded its lease and the attempt ceiling. | No. |

A quota or auth failure therefore fails **fast and once** rather than burning
the whole retry budget, so the real cause is visible immediately. Retryable
categories are attempted up to `hlt_max_attempts` (default 5) before becoming a
terminal `failed`. A failed job never overwrites an existing translation; fix
the cause (add credit, correct the key) and press **Retry**.

## Caveats

Exactly-once billing cannot be promised: if a worker crashes after a provider call but before committing, the job may run again (providers are not assumed to be idempotent). Crash recovery favors not losing or corrupting a translation over avoiding a repeat request.

## Filters

- `hlt_batch_limit` — posts per translation batch (default 10, configurable up to 200 under **Translations → Settings → Queue**).
- `hlt_max_attempts` — retry ceiling (default 5).
- `hlt_lease_ttl` — lease seconds (default 300).
- `hlt_batch_per_run` — jobs per cron tick (default 10).
