# Headless Translations

A small WordPress plugin for headless sites. It **translates** each post's title, excerpt and content with an AI API of your choice, stores the result on the post, and serves it from the REST API as `translations`. GPL-2.0-or-later, no Pro tier, no dependencies.

You bring the translation engine (any OpenAI-compatible chat API, so Google Gemini's free tier works). The plugin has no paid features of its own.

## Install and set up

1. Upload the folder (Plugins → Add New → Upload Plugin, or copy to `wp-content/plugins/`) and activate.
2. **Settings → General**:
   - **Translation locales**: extra languages, comma-separated, e.g. `fr,es,pt-BR`.
   - **Translation API URL**: default is Google Gemini's OpenAI-compatible endpoint. Change it to use another provider.
   - **Translation API key**: for Gemini, create one at [aistudio.google.com](https://aistudio.google.com).
   - **Translation model**: the model id from your provider (see "Free providers" below).
3. Edit a post, save it, open the **Translations** box, expand a language and click **Translate from saved post**. The fields fill in; review them and click **Update** to store them. You can also type or edit translations by hand.

The button translates the last *saved* version of the post, so save your changes first.

## Free providers (check before relying on them)

Any service with an OpenAI-compatible `/chat/completions` API works: set its base URL, key and model id.

- **Google Gemini**: Google's pricing page lists several Flash and Flash-Lite models as "free of charge" on the free tier. Rate limits are shown in AI Studio. Google states that free-tier content is used to improve its products, so don't translate unpublished or confidential drafts with a free key. Free status of individual models changes (Google lists Gemini 3.8 Flash as free only until 31 December 2026), so prefer a Flash-Lite model and re-check the page occasionally.
- Others (Groq, Mistral, OpenRouter, a local Ollama server, ...) also work if they offer an OpenAI-compatible endpoint; their free limits are their own.

Machine translation is not perfect. Have a native speaker review anything important.

## REST API

Read (public, like the rest of the post):

`GET /wp-json/wp/v2/posts/123?_fields=id,translations`

```json
{
  "id": 123,
  "translations": {
    "fr": { "title": "Bonjour", "excerpt": "Résumé", "content": "<p>Salut</p>" }
  }
}
```

Posts with no translations return `"translations": {}`. Works on every public REST-enabled post type except media (change with the `hlt_post_types` filter).

Write (needs normal WordPress auth, e.g. an Application Password). Only the locales you send are changed:

```bash
curl -u user:app-password -X POST "https://example.com/wp-json/wp/v2/posts/123" \
  -H "Content-Type: application/json" \
  -d '{"translations":{"fr":{"title":"Bonjour","content":"<p>Salut</p>"}}}'
```

Translate from a script (returns the translation, does not store it; send it to the endpoint above to store):

```bash
curl -u user:app-password -X POST "https://example.com/wp-json/hlt/v1/translate" \
  -H "Content-Type: application/json" -d '{"post_id":123,"locale":"fr"}'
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

- Translation sends the post's title, excerpt and rendered HTML content to the API you configured. HTML tags, attributes and URLs are kept.
- Everything stored (typed or AI-generated) is sanitized: title and excerpt as plain text, content with `wp_kses_post`. Locales not listed in settings are ignored.
- Translated content is an HTML textarea, not the block editor, and is returned as stored.
- Very long articles can exceed a model's output limit; the plugin then shows an error instead of saving a cut-off translation.
- The API key is stored in the database like other plugin settings.
- Uninstalling removes the settings but **keeps** saved translations (post meta `_hlt_translations`).
- If you remove a locale from settings, its text disappears from the editor and is only deleted from a post the next time that post is saved.

## Contributing

Issues and pull requests welcome.
