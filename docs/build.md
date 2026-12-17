# Build, test & release

The plugin has **no runtime build step and no runtime dependencies** — it runs from source. Classes autoload from `includes/` via a small SPL autoloader. Admin JS/CSS in `assets/admin/` are hand-written and bundled as-is (no transpile), and no executable code is loaded from a CDN.

Composer and npm are used **only for development** (coding standards and tests).

## Development setup

```bash
composer install     # PHPCS/WPCS, PHPUnit, polyfills
```

## Static checks

```bash
# PHP syntax
find includes -name '*.php' -print0 | xargs -0 -n1 php -l

# WordPress Coding Standards
vendor/bin/phpcs          # must be clean
vendor/bin/phpcbf         # auto-fix

# JavaScript syntax
for f in assets/admin/*.js; do node --check "$f"; done
```

Run the WordPress **Plugin Check** plugin against the installed plugin in a WordPress site (it needs a WP runtime): install `plugin-check`, then `wp plugin check headless-translations`.

## Tests

The automated tests are WordPress integration tests (they use the WP PHPUnit test library and a MySQL database).

```bash
# Install the WP test library + a test database (needs svn or a download, and MySQL):
bin/install-wp-tests.sh wordpress_test root '' 127.0.0.1:3306 latest
# Then:
composer test        # runs phpunit
```

What they cover: migration preservation, storage versioning and the stale-result guard, locale-delete isolation, queue de-duplication / atomic claim / reclaim / cancel / retry, the REST public shape and v2 permissions (including that private posts and credentials are never leaked and public GETs never call a provider), the batch item limit, automation (draft vs publish vs scheduled triggering, unpublish cancellation, end-to-end commit), and pipeline structure preservation. Provider adapters are exercised offline with a mock provider and queued HTTP fixtures.

## Packaging

Produce a distributable ZIP without the dev tooling:

```bash
bin/build-zip.sh
```

This stages the runtime files (plugin bootstrap, `includes/`, `assets/`, `docs/`,
`readme.txt`, `README.md`, `LICENSE`) into `dist/headless-translations/` and
writes **`release/headless-translations.zip`**. The staging folder — and so the
installed plugin directory — is named `headless-translations` regardless of the
public display name, so the text domain and stored identifiers stay valid.

Everything used only for development (`vendor/`, `tests/`, `node_modules/`,
`bin/`, `composer.*`, `phpunit.xml.dist`, `phpcs.xml.dist`, `package*.json`,
`.eslintrc.json`, VCS metadata) is excluded.

`release/headless-translations.zip` is committed to the repository so it can be
downloaded and uploaded directly in **Plugins → Add New → Upload Plugin**. It is
a build artifact: regenerate it with `bin/build-zip.sh` after any change, or
distribute via a GitHub Release / CI artifact once the repository has a remote.

## Notes

- Do not claim WordPress.org approval; submission and acceptance are a separate process.
- Confirm a distinctive public plugin name before any public release — "Headless Translations" may collide with existing plugins. Renaming the public name is safe; do **not** rename the stored identifiers (`_hlt_translations`, `_hlt_meta`, the `hlt_` options, the `hlt_jobs` table).
