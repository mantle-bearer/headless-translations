# Administrator guide

All screens live under the **Translations** menu.

## Settings

- **Languages** — target locales (comma-separated), source locale (blank = site language), and whether to translate image `alt` text.
- **Automatic translation** — off by default. Enable it, choose eligible post types, target languages (blank = all configured), a connection, whether to retranslate when published source text changes, and whether to protect manually edited translations.
- **Queue** — pause/resume.
- **Custom fields (ACF)** — a JSON map of post type → ACF field keys to translate, and a separate map of fields exposed publicly over REST. Selecting a field for translation does not expose it; public exposure needs the second list.
- **Maintenance** — opt in to deleting all plugin data on uninstall (off by default, so uninstalling never loses translations).

## AI connections

Add a connection (type, model, key, optional base URL). The key is write-only — leave it blank to keep the existing one. Use **Test** to verify. You can mark one connection the default and enable a local/self-hosted endpoint per connection.

## Translate (batch)

1. Pick a content type, optionally filter by taxonomy/term, status and search, then **Load content**.
2. Select up to the batch limit (default 10) items.
3. Choose target languages and a connection. By default only missing languages are translated; tick **Replace existing** to redo them, and keep **Protect manually edited** on to avoid overwriting hand-edited translations.
4. **Start translation** queues background jobs and returns a count. Watch progress on the **Jobs** screen.

## Jobs

Status counts, stalled-job health, pause/resume, and per-job retry/cancel. See `queue.md` for how the queue is driven on low-traffic/headless sites.

## Post editor

The **Translations** meta box works in the block and classic editors. Translate all languages at once or one at a time; each language shows progress and errors, and `manual`/`outdated` badges. Translation uses the last **saved** version of the post, so save first. Generated text fills the fields for review — update the post to store it. A later save from an already-open editor cannot overwrite a newer background translation.

Field visibility can be hidden globally or by capability; hiding never deletes data or disables automation.
