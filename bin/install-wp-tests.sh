#!/usr/bin/env bash
# Install the WordPress PHPUnit test library and a test database.
#
# Usage: bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version] [skip-db-create]
#
# Example: bin/install-wp-tests.sh wordpress_test root '' 127.0.0.1:3306 latest
#
# Adapted from the standard WordPress plugin test scaffold.
set -euo pipefail

DB_NAME=${1-wordpress_test}
DB_USER=${2-root}
DB_PASS=${3-}
DB_HOST=${4-localhost}
WP_VERSION=${5-latest}
SKIP_DB_CREATE=${6-false}

WP_TESTS_DIR=${WP_TESTS_DIR-/tmp/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-/tmp/wordpress}

download() { curl -fsSL "$1" -o "$2"; }

if [ "$WP_VERSION" = "latest" ]; then
	WP_VERSION=$(curl -s https://api.wordpress.org/core/version-check/1.7/ | grep -oE '"version":"[0-9.]+"' | head -1 | grep -oE '[0-9.]+')
fi
echo "Using WordPress ${WP_VERSION}"

install_wp() {
	mkdir -p "$WP_CORE_DIR"
	download "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" /tmp/wordpress.tar.gz
	tar --strip-components=1 -zxmf /tmp/wordpress.tar.gz -C "$WP_CORE_DIR"
}

install_test_suite() {
	mkdir -p "$WP_TESTS_DIR"

	if command -v svn >/dev/null 2>&1; then
		svn export --quiet --force "https://develop.svn.wordpress.org/tags/${WP_VERSION}/tests/phpunit/includes/" "${WP_TESTS_DIR}/includes" || \
			svn export --quiet --force "https://develop.svn.wordpress.org/trunk/tests/phpunit/includes/" "${WP_TESTS_DIR}/includes"
		svn export --quiet --force "https://develop.svn.wordpress.org/tags/${WP_VERSION}/tests/phpunit/data/" "${WP_TESTS_DIR}/data" || \
			svn export --quiet --force "https://develop.svn.wordpress.org/trunk/tests/phpunit/data/" "${WP_TESTS_DIR}/data"
		download "https://develop.svn.wordpress.org/tags/${WP_VERSION}/wp-tests-config-sample.php" "${WP_TESTS_DIR}/wp-tests-config.php" || \
			download "https://develop.svn.wordpress.org/trunk/wp-tests-config-sample.php" "${WP_TESTS_DIR}/wp-tests-config.php"
	else
		# No Subversion: fetch the develop repo as a tarball from GitHub.
		local tmp ref
		tmp=$(mktemp -d)
		for ref in "tags/${WP_VERSION}" "tags/${WP_VERSION}.0" "heads/trunk"; do
			if download "https://github.com/WordPress/wordpress-develop/archive/refs/${ref}.tar.gz" "${tmp}/d.tgz"; then
				if tar -tzf "${tmp}/d.tgz" >/dev/null 2>&1; then break; fi
			fi
		done
		tar -xzf "${tmp}/d.tgz" -C "$tmp"
		local src
		src=$(find "$tmp" -maxdepth 1 -type d -name 'wordpress-develop-*' | head -1)
		cp -r "${src}/tests/phpunit/includes" "${WP_TESTS_DIR}/includes"
		cp -r "${src}/tests/phpunit/data" "${WP_TESTS_DIR}/data"
		cp "${src}/wp-tests-config-sample.php" "${WP_TESTS_DIR}/wp-tests-config.php"
		rm -rf "$tmp"
	fi

	local cfg="${WP_TESTS_DIR}/wp-tests-config.php"
	sed -i "s:dirname( __FILE__ ) . '/src/':'${WP_CORE_DIR}/':" "$cfg"
	sed -i "s/youremptytestdbnamehere/${DB_NAME}/" "$cfg"
	sed -i "s/yourusernamehere/${DB_USER}/" "$cfg"
	sed -i "s/yourpasswordhere/${DB_PASS}/" "$cfg"
	sed -i "s|localhost|${DB_HOST}|" "$cfg"
}

create_db() {
	[ "$SKIP_DB_CREATE" = "true" ] && return
	local host port
	host=${DB_HOST%%:*}
	port=${DB_HOST#*:}
	[ "$port" = "$DB_HOST" ] && port=3306
	if command -v mysqladmin >/dev/null 2>&1; then
		mysqladmin create "$DB_NAME" --user="$DB_USER" --password="$DB_PASS" --host="$host" --port="$port" || true
	else
		mysql --user="$DB_USER" --password="$DB_PASS" --host="$host" --port="$port" \
			-e "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\`;" || true
	fi
}

install_wp
install_test_suite
create_db
echo "Done. WP_TESTS_DIR=${WP_TESTS_DIR} WP_CORE_DIR=${WP_CORE_DIR}"
