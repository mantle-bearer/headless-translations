# WP SI Headless Translations

A free, general-purpose WordPress translation plugin with first-class REST support. It adds AI-assisted and manual translations to any public, REST-enabled post type and serves them through the REST API for a headless frontend (or any client). GPL-2.0-or-later, no Pro tier, no runtime dependencies.

You bring the translation engine — Azure Translator, Google Gemini (native), Anthropic (Messages), or any OpenAI-compatible chat API. Every plugin feature is free; external providers may charge their own costs and quotas.

It does **not** add frontend language routing, rewrites, redirects or a translation widget. Original content and URLs are left untouched.

## Install

Download **[`release/headless-translations.zip`](release/headless-translations.zip)**, then in WP Admin go to **Plugins → Add New → Upload Plugin**, choose the ZIP, install and activate. The installed plugin directory is `headless-translations`.

To rebuild the ZIP from source (runtime files only, no dev tooling):

```bash
bin/build-zip.sh        # writes release/headless-translations.zip
```

### Updates

After the first install, the plugin updates itself from its GitHub Releases — new
versions show up under **Dashboard → Updates** and in the plugins list with a
one-click **Update now**, no re-upload needed. It checks the public GitHub API
(cached six hours) and installs the release's `headless-translations.zip` asset in
place; your translations, settings and queue (all in the database) are preserved.
Point it elsewhere with the `HLT_UPDATE_REPO` constant or `hlt_update_repo` filter
(see [docs/hooks.md](docs/hooks.md)). You can still update by manual re-upload at
any time.

## Highlights

- **Structured pipeline** — extracts translatable text, protects markup/URLs/media/shortcodes/code, translates only the text, validates the response, and reinserts it. Whole HTML documents are never handed to a model to "preserve". Block and classic editor content supported.
- **Named connections** — multiple providers; keys stored apart and never exposed, with constant/env overrides and SSRF protection.
- **Durable queue** — custom table, atomic leasing, de-dup, retries with backoff, pause/resume/cancel/retry, WP-Cron and `wp hlt run-queue`. A late or failed result never overwrites newer work.
- **REST** — unchanged public `translations` field plus an authenticated, versioned `hlt/v2` namespace for translations, batches, jobs, connections and settings.
- **Automation** (opt-in) on publish, and **ACF** text/textarea/WYSIWYG translation (incl. nested fields) with a deliberate public allowlist.
- **Safe upgrades** — idempotent migration from 1.x; existing translations and settings preserved.

## Architecture

```text
headless-translations.php     bootstrap (headers, constants, autoloader)
includes/
  Support/       locales, post types, sanitize, fingerprint, lock
  Storage/       TranslationStore (versioned, locked, state)
  Providers/     interface, AzureTranslator, Gemini, Anthropic, OpenAICompatible, HttpClient (SSRF), Connections
  Content/       Pipeline, HtmlFragment (scanner), Protector
  ACF/           optional field discovery + nested extraction
  Queue/         JobsTable, JobStore, Worker, Scheduler, Batch, CLI
  Automation/    publish-time scheduling
  Admin/         menu, four screens, editor meta box
  Rest/          V1Compat + v2 controllers + permissions
  Migrations/    versioned migrator
assets/admin/    bundled JS/CSS (no build step, no CDN)
tests/           WP PHPUnit integration suite + fixtures
docs/            admin, rest, providers-privacy, queue, hooks, build
```

## Documentation

- [Administrator guide](docs/admin.md)
- [REST API](docs/rest.md)
- [Providers & privacy](docs/providers-privacy.md)
- [Queue & scheduler](docs/queue.md)
- [Developer hooks](docs/hooks.md)
- [Build, test & release](docs/build.md)

## Status

Backend, REST, queue, automation, ACF and admin UI are implemented; PHP is WordPress-Coding-Standards clean and JS is syntax-checked. The automated tests are WordPress integration tests (see [docs/build.md](docs/build.md)) — run them in a WordPress + MySQL environment.
