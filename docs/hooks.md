# Developer hooks & extension points

## Content & languages

- `hlt_post_types` (filter) — array of post type slugs that receive translations.
- `hlt_locales` is an option (`fr,es,…`); `hlt_source_locale` (filter) overrides the source language, optionally per post: `apply_filters('hlt_source_locale', $source, $post_id)`.
- `hlt_locale_label` (filter) — human-readable label for a locale code.
- `hlt_supported_blocks` (filter) — block names whose text is translated; containers must be listed so their children are reached. Unsupported blocks are preserved untouched and reported.
- `hlt_protect_patterns` (filter) — regular expressions whose matches (shortcodes, entities, …) are masked before translation and restored after.

## Providers

- `hlt_provider_types` (filter) — map of `type => AdapterClass`. Implement `HLT\Providers\ProviderInterface` to add a provider. Provider-specific request/response handling must stay inside the adapter.

## Translation state & caching

- `hlt_translation_saved`, `hlt_translation_updated`, `hlt_translation_deleted` (actions) — fired with `($post_id, $locale)` when a translation changes. Use these to invalidate your own caches.
- `hlt_fingerprint_parts` (filter) — the data hashed to detect source changes. Only translation-relevant fields are fingerprinted, so unrelated metadata edits do not mark translations outdated.

## Queue

- `hlt_batch_limit`, `hlt_max_attempts`, `hlt_lease_ttl`, `hlt_batch_per_run` — see `queue.md`. `hlt_batch_per_run` overrides the "Jobs per run" setting (`hlt_batch_per_run` option).
- `hlt_fallbacks` (option) — ordered list of fallback connection ids tried after a transient provider error (configured under Settings → Queue). See `queue.md`.
- `POST hlt/v2/jobs/run` — process a bounded batch immediately (the "Process now" button); requires `edit_posts`.
- `POST hlt/v2/jobs/retry-all` — requeue every failed job; `POST hlt/v2/jobs/clear` (`statuses`: done/cancelled/failed) — delete finished rows. Both require `edit_posts`.
- `GET hlt/v2/jobs` returns `jobs`, global `counts`, filtered `total`, `page`, `per_page` and `stalled` for the dashboard.
- A batch (`POST hlt/v2/batches`) is rejected with `hlt_connection_not_ready` when the chosen connection has no key, is disabled, or has no model.

## Admin & capabilities

- `hlt_manage_capability` (filter) — capability for settings/connections (default `manage_options`).
- `hlt_manual_fields_capability` (filter) and `hlt_show_manual_fields` (filter/option) — control visibility of the editor translation fields. Hiding the fields never deletes data or disables automation.

## SEO & custom fields

ACF text/textarea/WYSIWYG fields (including nested group/repeater/flexible-content) can be selected for translation; translated values are stored separately from the originals and exposed publicly only through a deliberate allowlist (`hlt_acf_public`). Only ACF is implemented as a first-party integration. For other SEO/custom-field plugins, use the provider/pipeline extension points above and the `hlt_fingerprint_parts` filter; the plugin never overwrites original SEO metadata.

## Updates

The plugin can update itself from its GitHub Releases, so new versions appear in
the dashboard without being on the WordPress.org directory. When active, the site
periodically calls the public GitHub API (`api.github.com`, cached for six hours)
to read the latest release, and installs the release's `headless-translations.zip`
asset.

- `HLT_UPDATE_REPO` (constant) — override the source repository, as `"owner/repo"`.
- `hlt_update_repo` (filter) — same, at runtime. Return `''` to disable update
  checks entirely. A private repository is not supported (the API is called
  unauthenticated).

## Storage identifiers (stable)

Meta keys `_hlt_translations` (usable translations) and `_hlt_meta` (state), options prefixed `hlt_`, and the `{prefix}hlt_jobs` table. These are intentionally stable; do not rename them.
