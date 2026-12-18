=== WP SI Headless Translations ===
Contributors: (your wordpress.org username)
Tags: translation, rest-api, headless, i18n, ai
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 2.3.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate content with your own AI provider, store it on the post, and serve it through the REST API. Free, with no premium tier or quotas of its own.

== Description ==

Headless Translations adds AI-assisted and manual translations to any public, REST-enabled post type and exposes them through the WordPress REST API, so a headless frontend (or any client) can read them. It is general purpose: it discovers your post types and taxonomies dynamically and hard-codes nothing about your site.

You bring the translation engine. The plugin ships adapters for Azure Translator (F0 or S1), Google Gemini's native API, Anthropic's Messages API, Groq, and any OpenAI-compatible chat API (OpenAI, Mistral, a local Ollama server, and others). Every feature in the plugin — REST, the background queue, all providers, automation and ACF support — is free. There are no license checks, premium gates, artificial quotas or time-limited features.

External AI services are not part of the plugin and may impose their own costs, rate limits and data-use terms. The plugin never promises free or unlimited AI generation; review each provider's pricing and terms before use.

**What it does**

* Store translations manually, or generate them with a configured AI provider.
* Translate several languages in one action, and selected content in bounded batches.
* Optionally translate automatically when content is published.
* Optionally translate selected ACF text, textarea and WYSIWYG fields (including nested group/repeater/flexible-content fields).
* Read translations publicly over REST (following the post's own read permissions) and manage them with authenticated REST routes.
* Export content as versioned JSON packages to translate with any external AI tool or a human translator, then import the completed files back — free, with no API key required.

**What it deliberately does not do**

It does not add frontend language routing, rewrite rules, redirects or a browser translation widget. Your original content and URLs are untouched; how you present translations is up to your frontend.

**How content is translated**

The plugin does not send a whole HTML document to a model and hope it preserves the structure. It extracts the translatable text segments, protects markup, URLs, shortcodes and entities, sends only the text, validates the response, and reinserts the translations into the original structure. Links, images, `src`/`srcset`, block structure, shortcodes and code are preserved; malformed or truncated responses are rejected rather than saved over a good translation.

== Installation ==

1. Upload the plugin to `wp-content/plugins/` and activate it (or install the ZIP via Plugins → Add New → Upload).
2. Go to **Translations → Settings** and add your target languages.
3. Go to **Translations → AI connections** and add a provider connection (type, API key, and a model for model-based providers). Use the **Test** button to verify it.
4. Use **Translations → Translate** to run a batch, or open a post and use the **Translations** meta box.

== Frequently Asked Questions ==

= Is it really free? =
Yes. The plugin has no paid features, license checks or quotas. The AI provider you connect to may charge you; that is between you and the provider.

= Which data is sent to the AI provider, and when? =
Only when you (or an enabled automation) start a translation. At that point the post's title, excerpt, visible text, and any selected custom fields are sent to the connection you chose. Reading a stored translation over REST never contacts a provider. See the privacy section below.

= Does it work without ACF? =
Yes. ACF support is entirely optional and the plugin never fatals if ACF is absent.

= Does WP-Cron reliably run the queue? =
WP-Cron only fires on site traffic. On low-traffic or headless sites, drive the queue with a real system cron hitting `wp-cron.php`, or run `wp hlt run-queue` from WP-CLI.

== Privacy ==

This plugin does not send any data anywhere until you configure a connection and start a translation. When you do, the selected content is sent to the external AI provider you configured, over HTTPS, using the credentials you supplied. The plugin makes no other third-party requests and includes no telemetry.

The free Import/Export workflow sends nothing anywhere on its own: building, downloading, validating and importing packages never contact an AI service. If you choose to translate an exported package with an external AI tool, you share that content with the tool yourself, outside the plugin — that choice is yours. Exported package files are stored privately on your server and removed after a retention period.

Suggested privacy-policy text: "When an administrator translates content, the text of that content is sent to the third-party AI provider configured in the Headless Translations plugin for the purpose of machine translation. See that provider's privacy policy for how they handle it. If an administrator instead exports content for translation with an external tool, that content is shared with whichever tool the administrator chooses."

== Changelog ==

= 2.3.4 =
* Select up to 200 posts per translation batch from the Queue settings; the default remains 10.
* Follow each batch's progress on the Jobs screen, with per-batch status counts.
* Bound web queue runs by elapsed time and add a WP-CLI drain mode for faster processing on managed servers.
* Reuse translation state across languages when creating a batch.

= 2.3.3 =
* Added Azure Translator Text support for both free F0 and paid S1 resources, with regional authentication and model-free connections.

= 2.3.2 =
* Updates now appear far more reliably on low-traffic/headless sites: the GitHub release lookup is cached for one hour instead of six, and is refreshed every time the Dashboard → Updates screen loads, so "Check again" always re-reads GitHub.

= 2.3.1 =
* Jobs dashboard polish: the status cards now colour their count instead of using a side accent bar, for a cleaner, more consistent look.

= 2.3.0 =
* Redesigned the Jobs screen as a proper queue dashboard: clickable status cards (All/Pending/Running/Done/Failed/Cancelled) that filter the list, coloured status pills, post titles linked to the editor, language labels, the provider used (with a fail-over marker), relative "updated" times, pagination, and auto-refresh.
* Added "Retry all failed" and "Clear finished" bulk actions, alongside per-job Retry/Cancel and the existing "Process now".
* Batches are now refused up front when the chosen AI connection has no API key, is disabled, or has no model — with a clear message — so jobs are no longer created only to fail immediately. Automatic translation skips a misconfigured connection for the same reason.

= 2.2.1 =
* Corrected the plugin's display name capitalisation to "WP SI Headless Translations".
* The dashboard update "View details" popup now shows the full changelog and a description inline — parsed from the release notes, with the bundled readme.txt as a fallback — instead of only linking out to GitHub.
* Release notes published to GitHub are now built from this changelog, so each release carries real detail.

= 2.2.0 =
* Free Import/Export workflow: export selected content and target languages as versioned, UTF-8 JSON translation packages (one file per language, split by text volume), hand them to any external AI tool or human translator, then upload the completed files to validate, preview and import. No API key or paid service is required for export, validation or import.
* Each package bundles concise AI/translator instructions and a JSON Schema; generating or downloading them never contacts an AI service. Download a language as a single ZIP bundle and upload the same ZIP back after translating; archives are read in memory with path-traversal, symlink, entry-count, size and decompression-ratio safeguards.
* Imports reuse the existing structured pipeline and per-locale versioned storage: translations are reconstructed from validated segments and the trusted live source (never from uploaded HTML), committed with the same concurrency guard so importing one language cannot erase another, and are immediately readable through the existing public REST fields.
* New authenticated `hlt/v2/io/*` REST endpoints for creating exports, downloading packages (authenticated, never a public URL), uploading for validation, previewing results, and starting/cancelling imports, with a downloadable result report.
* Uploads are treated as untrusted: size/UTF-8/JSON/duplicate-key/id checks and bounded workload safeguards; private package files are stored outside public reach and removed after a retention period (default 7 days).

= 2.1.0 =
* Throughput control: a configurable "Jobs per run" setting, and a "Process now" button on the Jobs screen to drain the queue immediately without WP-Cron or WP-CLI.
* Provider fallback: optional ordered fallback connections; a transient provider error (overloaded, rate limited, network) advances the job to the next provider instead of only retrying the same one.
* Progress visibility: a per-post "Translations" column showing available vs. target languages (with outdated flagged), and a completion progress bar on the Jobs screen.

= 2.0.0 =
* New multi-file architecture under the `HLT\` namespace (behaviour of existing installs preserved).
* Named AI connections with adapters for Gemini (native), Anthropic (Messages), Groq and OpenAI-compatible APIs; credentials stored separately and never exposed, with constant/environment overrides and SSRF protection.
* Structured extraction/reconstruction pipeline that preserves markup, URLs, media, block structure, shortcodes and code, and validates provider output.
* Durable background job queue (custom table) with atomic leasing, de-duplication, retries with backoff, pause/resume/cancel/retry, WP-Cron and a `wp hlt run-queue` WP-CLI command.
* Versioned REST API (`hlt/v2`) for translations, batches, jobs, connections and settings, alongside the unchanged public `translations` field.
* Optional automatic translation on publish, and optional ACF field translation with a deliberate public allowlist.
* Admin screens for translating, jobs, connections and settings.
* Clear failure categories — out of quota/credit, invalid key, rate limited, server, network, bad output and more — shown on the Jobs screen and the connection test, so AI/API problems (especially running out of credit) are obvious; quota and auth failures fail fast instead of exhausting retries.
* One-click updates from GitHub Releases (no WordPress.org listing required); data is preserved in place.
* Versioned, idempotent migration from 1.x data.

= 1.1.0 =
* Single-file OpenAI-compatible translation with a `translations` REST field.

== Upgrade Notice ==

= 2.3.2 =
Makes in-dashboard updates surface reliably on low-traffic/headless sites. No data or behaviour changes.

= 2.3.1 =
Cosmetic polish of the Jobs dashboard status cards. No data or behaviour changes.

= 2.3.0 =
A redesigned Jobs dashboard, bulk retry/clear, and a guard that stops batches running against an unconfigured AI connection. Safe in-place update; no data changes.

= 2.2.1 =
Cosmetic and update-experience fixes only: corrected plugin name capitalisation and a detailed in-dashboard changelog. No data or behaviour changes.

= 2.2.0 =
Adds a free export/import workflow for translating with external AI tools or human translators. Safe in-place update; a new operations table is created and existing translations are unchanged.

= 2.1.0 =
Adds throughput controls, provider fallback and per-post translation progress. Safe in-place update; no data changes.

= 2.0.0 =
Existing translations and settings are preserved and migrated automatically. Your old provider settings become a "Default (migrated)" connection; review it under Translations → AI connections.
