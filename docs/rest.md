# REST API

Two surfaces: the **public field** (unchanged from 1.x) and the **authenticated `hlt/v2` namespace**.

## Authentication

- Browser/admin calls use cookie auth with a REST nonce (`X-WP-Nonce`). The admin screens do this automatically via `wp.apiFetch`.
- External clients use core **Application Passwords** over HTTPS.
- Capabilities are enforced on every route independently of the nonce. Settings and connection routes require `manage_options` (filter: `hlt_manage_capability`); translation edits and batches require edit access to each post.

## Public read (unchanged)

The `translations` field is added to every public, REST-enabled post type and follows the post's own read permissions (drafts, private and password-protected posts are not exposed to anonymous readers). Reading it never calls an AI provider.

```
GET /wp-json/wp/v2/posts/123?_fields=id,translations
```
```json
{
  "id": 123,
  "translations": {
    "fr": { "title": "Bonjour", "excerpt": "Résumé", "content": "<p>Salut</p>" }
  }
}
```

Posts with no translations return `"translations": {}`. Writing via the core endpoint still merges only the locales you send (omitted locales are kept):

```bash
curl -u user:app-password -X POST ".../wp-json/wp/v2/posts/123" \
  -H "Content-Type: application/json" \
  -d '{"translations":{"fr":{"title":"Bonjour","content":"<p>Salut</p>"}}}'
```

Allowlisted translated custom fields (if any are configured for public exposure) appear in a separate read-only field, leaving `translations` untouched:

```
GET /wp-json/wp/v2/posts/123?_fields=translation_fields
```

## `hlt/v1/translate` (unchanged)

Returns a translation of the saved post without storing it. Requires `edit_post`.

```bash
curl -u user:app-password -X POST ".../wp-json/hlt/v1/translate" \
  -H "Content-Type: application/json" -d '{"post_id":123,"locale":"fr"}'
```

## `hlt/v2` endpoints

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/hlt/v2/posts/{id}/translations` | edit_post | List translations + state (version, provenance, manual, outdated) |
| POST | `/hlt/v2/posts/{id}/translations` | edit_post | Merge one or more locales (omitted locales kept) |
| DELETE | `/hlt/v2/posts/{id}/translations/{locale}` | edit_post | Delete one locale only |
| POST | `/hlt/v2/batches` | edit_posts (+ per-post) | Start a batch (≤ item limit) |
| GET | `/hlt/v2/jobs` | edit_posts | List jobs (filtered to editable posts) |
| GET | `/hlt/v2/jobs/{id}` | edit_post | Job detail |
| POST | `/hlt/v2/jobs/{id}/retry` | edit_post | Retry a failed job |
| POST | `/hlt/v2/jobs/{id}/cancel` | edit_post | Cancel an active job |
| GET/POST | `/hlt/v2/connections` | manage | List / create-update connections |
| DELETE | `/hlt/v2/connections/{id}` | manage | Remove a connection |
| POST | `/hlt/v2/connections/{id}/test` | manage | Test connectivity |
| GET/POST | `/hlt/v2/settings` | manage | Read / update settings |
| POST | `/hlt/v2/io/exports/preview` | edit_posts (+ per-post) | Preview an export selection (no side effects) |
| POST | `/hlt/v2/io/exports` | edit_posts (+ per-post) | Create &amp; start an export |
| GET | `/hlt/v2/io/exports/{id}` | creator or manage | Export progress &amp; file list |
| GET | `/hlt/v2/io/exports/{id}/download?file=…` | creator or manage | Download one package file (auth; no public URL) |
| GET | `/hlt/v2/io/exports/{id}/download?bundle=<locale>` | creator or manage | Download a language's ZIP bundle (auth; no public URL) |
| POST | `/hlt/v2/io/exports/{id}/cancel` | creator or manage | Cancel an export |
| POST | `/hlt/v2/io/imports` | edit_posts (+ per-post) | Upload a package file; validate (no save) |
| GET | `/hlt/v2/io/imports/{id}` | creator or manage | Validation results &amp; import progress |
| POST | `/hlt/v2/io/imports/{id}/start` | creator or manage | Commit the ready records |
| POST | `/hlt/v2/io/imports/{id}/cancel` | creator or manage | Cancel an import |
| GET | `/hlt/v2/io/imports/{id}/report` | creator or manage | Import result report (no secrets) |

GET never mutates state or calls a provider. Connection responses report `has_key` and `key_from` but never the key itself. The export/import routes power the free [Import &amp; Export workflow](import-export.md); per-object edit permission is enforced for every item, package files are served only through the authenticated download endpoint (never a public URL), and private content is never leaked through status, validation results, download URLs or reports.

### Start a batch

```bash
curl -u user:app-password -X POST ".../wp-json/hlt/v2/batches" \
  -H "Content-Type: application/json" \
  -d '{"posts":[12,34],"locales":["fr","es"],"connection":"default","replace":false,"protect_manual":true}'
```
```json
{ "batch": "b_ab12…", "created": 3, "skipped": 1, "duplicate": 0, "jobs": [7,8,9] }
```

The item limit (default 10, maximum 200) is a workload safeguard — adjust it under **Translations → Settings → Queue** or with the `hlt_batch_limit` filter. It does not limit how many translations may be stored.

## Caching

When a translation is saved, updated or deleted, the plugin fires `hlt_translation_saved` / `_updated` / `_deleted` with the post ID and locale so you can invalidate your own caches. The plugin only invalidates its own cached results; it does not purge unrelated caches. For a REST cache in front of the site, vary on the authenticated vs public response and on query parameters, and invalidate on those hooks.
