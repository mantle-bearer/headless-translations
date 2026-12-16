# Headless Translations

A tiny WordPress plugin for headless sites: write a translated **title, excerpt and content** on each post, and read them from the REST API as `translations`. GPL-2.0-or-later, no Pro tier, no external service, no dependencies.

## Install

1. Zip this folder (or download it from GitHub) and upload it under **Plugins → Add New → Upload Plugin**, or copy it into `wp-content/plugins/`.
2. Activate it.
3. **Settings → General → Translation locales**: enter the extra languages, comma-separated (default `fr,es`, e.g. `fr,es,pt-BR`). Your posts stay in the site language; these are the additional ones.
4. Edit any post or page: a **Translations** box appears with one collapsible section per locale.

## REST API

`GET /wp-json/wp/v2/posts/123?_fields=id,translations`

```json
{
  "id": 123,
  "translations": {
    "fr": { "title": "Bonjour", "excerpt": "Résumé", "content": "<p>Salut</p>" },
    "es": { "title": "Hola", "excerpt": "", "content": "" }
  }
}
```

Posts with no translations return `"translations": {}`. Works on every public REST-enabled post type except media (change with the `hlt_post_types` filter).

Writing (needs normal WordPress auth, e.g. an Application Password) merges the locales you send and leaves the others alone, so scripts can push one language at a time:

```bash
curl -u user:app-password -X POST "https://example.com/wp-json/wp/v2/posts/123" \
  -H "Content-Type: application/json" \
  -d '{"translations":{"fr":{"title":"Bonjour","content":"<p>Salut</p>"}}}'
```

## Using it from Next.js

```ts
const post = await fetch(`${WP}/wp-json/wp/v2/posts?slug=${slug}&_fields=title,content,excerpt,translations`)
  .then((r) => r.json())
  .then((rows) => rows[0]);

const t = post.translations?.[locale];
const title = t?.title || post.title.rendered; // fall back to the original language
```

## Behaviour worth knowing

- Fields are sanitized on save: title as plain text, excerpt as plain text, content with `wp_kses_post` (the same HTML WordPress allows for editors). Locales not listed in settings are ignored.
- Translated content is a plain HTML textarea, not the block editor, and is returned as stored (no shortcode or block rendering).
- Uninstalling removes the setting but **keeps** saved translations in post meta (`_hlt_translations`).
- If you remove a locale from settings, its text disappears from the editor, but it is only deleted from a post the next time that post is saved. Re-add the locale first if you want to keep it.

## Contributing

Issues and pull requests welcome.
