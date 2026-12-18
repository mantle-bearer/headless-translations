# Providers & privacy

## Connections

A connection is a named provider configuration:

- **Display name** and **ID**
- **Provider type**: `azure`, `gemini`, `anthropic`, `groq`, or `openai` (OpenAI-compatible)
- **Model identifier** (from the provider; not used by Azure Translator)
- **Base URL** (optional; defaults per provider)
- **Azure resource region** (for regional or multi-service Azure resources)
- **Credential** (stored apart from the record, or supplied by constant/env)
- **Timeout**, **enabled** flag, and an **allow-local** flag
- A **Test** action

Manage connections under **Translations → AI connections** or the `hlt/v2/connections` routes. You can set one default connection, override the connection per batch, and (via options) configure automation's connection.

### Credentials

- Stored in the database separately from the connection record and **never returned** in REST, JavaScript, logs or rendered HTML — the UI only shows whether a key is set and where it comes from.
- A blank key field **keeps** the existing key; use the explicit remove action to clear it.
- Server-side override: define `HLT_CONNECTION_KEY_<ID>` (constant) or set the `HLT_CONNECTION_KEY_<ID>` environment variable, where `<ID>` is the uppercased connection id. These take precedence over the stored value.
- Masking a field in the UI does not encrypt the database value; treat the database as sensitive.

### Security of outbound requests

Requests use the WordPress HTTP API. Destinations must be HTTPS and pass WordPress's SSRF validation (loopback, private ranges and unusual ports are rejected). Redirects are not followed, so credentials are never forwarded to an unexpected host. Local/self-hosted endpoints (e.g. Ollama) are allowed only when a connection explicitly opts in, which relaxes the check for that connection alone.

## Supported providers

The plugin ships adapters only; it makes no claims about current model availability, free tiers or pricing — check each provider's own documentation.

- **Google Gemini** — native `generateContent` API. Docs: https://ai.google.dev/
- **Azure Translator** — Text Translation REST API v3.0. Works with both F0 and S1 Translator resources. No model deployment is required. Docs: https://learn.microsoft.com/en-us/azure/ai-services/translator/text-translation/quickstart/rest-api
- **Anthropic** — Messages API. Docs: https://docs.anthropic.com/
- **Groq** — Groq's OpenAI-compatible API (default base `https://api.groq.com/openai/v1/`). Docs: https://console.groq.com/docs/
- **OpenAI-compatible** — any `/chat/completions` endpoint (OpenAI, Mistral, OpenRouter, Ollama, …). Set the base URL per service.

## Error handling

Adapters classify failures: authentication and invalid-request errors are terminal (never retried); rate limits (honoring `Retry-After`), server errors and timeouts are retried with backoff; refusals, malformed JSON and truncated responses are rejected without overwriting an existing translation.

## Privacy

No data leaves the site until a connection is configured and a translation is started. At that point the selected content (title, excerpt, visible text and any selected custom fields) is sent to the configured provider over HTTPS. The plugin adds no telemetry and makes no other third-party requests. Logs are bounded and never contain credentials or full article text. See `readme.txt` for suggested privacy-policy wording.

The free [Import &amp; Export workflow](import-export.md) needs no provider at all: building, downloading, validating and importing translation packages never contact an AI service. If you translate an exported package with an external AI tool, you share that content with the tool yourself, outside the plugin.
