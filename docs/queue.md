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
  wp hlt status
  ```

## Health

The **Jobs** admin screen shows status counts, stalled (expired-lease) jobs, and lets you pause/resume the queue and retry/cancel jobs. Stalled jobs are automatically reclaimed to `pending` on the next run (until they exceed the attempt ceiling, after which they fail).

## Caveats

Exactly-once billing cannot be promised: if a worker crashes after a provider call but before committing, the job may run again (providers are not assumed to be idempotent). Crash recovery favors not losing or corrupting a translation over avoiding a repeat request.

## Filters

- `hlt_batch_limit` — items per batch (default 10).
- `hlt_max_attempts` — retry ceiling (default 5).
- `hlt_lease_ttl` — lease seconds (default 300).
- `hlt_batch_per_run` — jobs per cron tick (default 10).
