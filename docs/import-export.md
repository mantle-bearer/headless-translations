# Import &amp; Export (free translation packages)

This workflow lets you translate content with **any** external AI tool or a human
translator and import the results — with no configured API key and no cost inside the
plugin. It reuses the same structured extraction pipeline and the same per-locale,
versioned storage that the public REST fields read from, so imported translations behave
exactly like generated ones.

Everything here is free. Exporting, validating and importing never contact an AI provider.

## The workflow

1. **Translations → Import / Export → Export.** Choose a content type, optional
   taxonomy/term and status, the target languages, and whether to include only items
   missing a translation or all selected items. Click **Preview selection** to see the
   number of source items, item-language combinations, approximate text volume, whether
   draft/private content is included, and how many items were skipped for lack of
   permission.
2. **Create export.** The plugin builds one JSON file per target language (splitting large
   languages into numbered parts by text volume) plus an `INSTRUCTIONS-<locale>.md` file and
   the JSON Schema. Download the individual files, or download a per-language **ZIP bundle**
   that holds that language's JSON part(s), its `INSTRUCTIONS` and the schema in one archive.
3. **Translate.** Give each language's JSON file and its `INSTRUCTIONS` file to your AI tool
   or translator. They fill each segment's `translation` value and return a valid JSON file.
4. **Import tab → Upload &amp; validate.** Upload one completed language at a time — either its
   JSON file or the ZIP bundle you downloaded for it (re-zipped with the translations filled
   in). Uploading only validates it and shows a per-item preview; nothing is saved yet.
5. **Import ready items.** Choose whether to replace existing translations and whether to
   protect manually edited ones, then import. Only complete, valid item-language records are
   saved. Each saved translation is immediately readable through the existing public REST
   fields (subject to the source object's normal visibility).

## Package format

A package is a versioned, UTF-8 JSON file for one target language. The authoritative schema
is [`schema/translation-package-1.schema.json`](schema/translation-package-1.schema.json);
see [`examples/source-example-fr.json`](examples/source-example-fr.json) and
[`examples/completed-example-fr.json`](examples/completed-example-fr.json).

Top level: `format_version`, `package_id`, `origin` (an opaque per-installation id — not your
domain), `exported_at`, `source_locale`, `target_locale`, `extraction_version`, optional
`part`/`parts`, and `items`. Each item has `item_id`, `object_type`, `object_id`,
`source_fingerprint`, `base_version`, `fields`, and `segments`. Each segment has `source`
(the text to translate — do not change), an informational `context`, and `translation`
(what you fill; `null` means "not translated yet", never a deletion).

Only `translation` values may change. Source text may contain **protected placeholders** —
a run of characters framed by the Unicode markers U+E000 and U+E001 — which stand in for
shortcodes and HTML entities and must be copied verbatim, in place. All HTML, block
structure, links, image/media URLs, slugs, permalinks, IDs and non-translatable attributes
are rebuilt from the live source, never from the uploaded file.

## What is protected

Translations are reconstructed from validated segments and the **trusted live source
structure**, not from any HTML in the upload. The importer re-extracts the current source
object and refuses the import unless the package's segments still match it exactly, so
markup, URLs, media, shortcodes, code and relationships are always preserved and only
editorial text changes. Optional captions and alt text follow the plugin's existing field
configuration (`hlt_translate_alt`).

## ZIP bundles

A package is still **one language per archive**. A downloaded bundle contains that language's
JSON file (or its numbered part files), its `INSTRUCTIONS` and the schema. On upload the plugin
reads the archive entirely in memory — it never writes entries to disk — and reassembles a
language that was split into parts into a single package before validating it.

An uploaded archive is refused if it: is not a valid ZIP; contains more than one target
language (upload each language separately); mixes files from different exports; has an entry
name that is absolute, contains `..`, or is a symbolic link; exceeds the entry-count limit; or
expands beyond the total-size limit or shows an abnormal compression ratio (a decompression
bomb). Support files (`INSTRUCTIONS*.md`, the schema) inside the archive are ignored on import;
only the JSON package files are read. If PHP's `zip` extension is unavailable, upload the JSON
files directly instead.

## Validation and preview statuses

Uploads are untrusted even when they came from an export. Each item-language record is
checked for: supported format/extraction version, matching origin and authoritative
snapshot, that the source exists and is the expected type, your current permission to edit
it, that the target language is configured, source fingerprint, base translation version,
selected-field eligibility, the expected segments, value types and size limits, intact
protected placeholders, required non-empty text, and that it reconstructs and sanitizes
safely. None of this certifies linguistic accuracy; it is technical validation only.

Per-item statuses: **ready**, **already_imported** (unchanged), **would_replace** (an
existing translation would be overwritten — requires the explicit Replace choice),
**source_changed** (the source changed since export — re-export this item),
**translation_changed** (the stored translation changed since export), **incomplete** (not
fully translated), **unsupported**, **permission_denied**, and **invalid**.

Each item-language record is atomic: a half-translated article is never saved as complete,
and a failure on one item never blocks the others. Importing the same completed file twice
is a no-op (the version guard prevents a duplicate version bump).

## Safety, provenance and concurrency

- Importing one language never touches another language or the original source fields.
- Commits go through the same version-guarded storage path as generated translations
  (`TranslationStore::commit_imported()`), so a concurrent editor save or a late background
  job can never be silently overwritten; such a record is skipped and reported.
- Imports are **not** automatically marked as manually authored. Use the "Mark imported
  translations as protected" option to set the manual-protection flag explicitly.
- Provenance is recorded truthfully: workflow `import`, timestamp, package/item ids, source
  fingerprint, and any translator/provider name you supply (marked as user-provided).
- Large exports and imports are processed incrementally by a background worker with a
  persistent cursor, so they resume after an interruption and stop promptly when cancelled.

## Cross-installation imports

For this release, a package must be imported into the **same** installation that produced it
(matched by the opaque `origin` id — numeric post IDs alone are never enough). A package from
another site is refused with a clear message. An explicit cross-site object mapping is a
documented future extension point (filter the origin/id resolution).

## Storage, security and retention

Package files are written to a private directory under
`wp-content/uploads/hlt-packages/<random>/`, protected by a deny-all `.htaccess` and an empty
`index.php`, with non-guessable names. They are **only** served through the authenticated REST
download endpoint (cookie + nonce, or Application Password), which checks that you created the
operation or can manage the plugin — never by a public URL.

> On nginx, `.htaccess` is ignored. The download endpoint still protects the files (it streams
> them server-side after an authorization check and never exposes a public URL), and the random
> directory names are unguessable, but if you want belt-and-braces you can block
> `location ~ /uploads/hlt-packages/` in your server config.

Operations and their files are removed automatically after a retention period (default 7 days,
`hlt_io_retention_days`). Uninstalling the plugin with data removal enabled deletes the
operations table and the package directory.

## Supported content and extension points

Supported today: the post types and taxonomies the plugin already discovers, with classic and
block content, the plugin's supported core blocks, and the ACF text/textarea/WYSIWYG fields you
have selected (including nested group/repeater/flexible-content). Unsupported blocks and
non-text fields are preserved untouched and reported in the export. Menus, taxonomy term
labels and site options are not translated by this workflow.

Extension filters: `hlt_package_char_budget` (per-file split size), `hlt_export_limit`
(objects per export operation), `hlt_import_max_bytes` / `hlt_import_max_items` /
`hlt_import_max_segments` (upload safeguards), `hlt_import_zip_max_entries` /
`hlt_import_zip_max_total_bytes` / `hlt_import_zip_max_ratio` (ZIP intake safeguards),
`hlt_export_chunk` / `hlt_import_chunk` (records per worker tick), `hlt_io_retention_days`.

## Privacy

This workflow sends nothing anywhere on its own. Whether exported content is shared with a
third-party AI tool is entirely your choice, made outside the plugin when you hand over the
files. There is no telemetry and no automatic upload of site content.
