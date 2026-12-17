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
rm -rf dist && mkdir -p dist/headless-translations
rsync -a --exclude vendor --exclude node_modules --exclude tests --exclude dist \
  --exclude .git --exclude 'composer.*' --exclude 'phpunit.xml.dist' \
  --exclude 'phpcs.xml.dist' --exclude 'package*.json' \
  ./ dist/headless-translations/
( cd dist && zip -rq headless-translations.zip headless-translations )
```

## Notes

- Do not claim WordPress.org approval; submission and acceptance are a separate process.
- Confirm a distinctive public plugin name before any public release — "Headless Translations" may collide with existing plugins. Renaming the public name is safe; do **not** rename the stored identifiers (`_hlt_translations`, `_hlt_meta`, the `hlt_` options, the `hlt_jobs` table).
