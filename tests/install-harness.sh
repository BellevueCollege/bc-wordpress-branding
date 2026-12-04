#!/usr/bin/env bash
# Install a local multisite WordPress used only by the password-lock tests.
# The plugin under test is symlinked from this repository. No product code is modified.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
HARNESS="${WORDPRESS_PATH:-/tmp/bc-wordpress-harness}"
WP_VERSION="${WORDPRESS_VERSION:-7.1.5}"
DB_NAME="${WORDPRESS_DB_NAME:-bc_branding_tests}"
DB_USER="${WORDPRESS_DB_USER:-bc_branding_tests}"
DB_PASSWORD="${WORDPRESS_DB_PASSWORD:-placeholder-db-password}"
DB_HOST="${WORDPRESS_DB_HOST:-127.0.0.1}"
SITE_URL="${WORDPRESS_SITE_URL:-http://127.0.0.1:8089}"
ADMIN_USER="${WORDPRESS_ADMIN_USER:-harness-super-admin}"
ADMIN_EMAIL="${WORDPRESS_ADMIN_EMAIL:-harness-super-admin@example.com}"
ADMIN_PASSWORD="${WORDPRESS_ADMIN_PASSWORD:-placeholder-install-password}"

if [[ -f "${HARNESS}/wp-load.php" && -f "${HARNESS}/wp-content/plugins/bc-wordpress-branding/bc-wordpress-branding.php" && -d "${HARNESS}/wp-content/uploads" ]]; then
	echo "Harness already present at ${HARNESS}"
	exit 0
fi

mkdir -p "${HARNESS}"
TMP_ZIP="$(mktemp /tmp/wordpress-XXXXXX.zip)"
curl -fsSL -o "${TMP_ZIP}" "https://downloads.wordpress.org/release/wordpress-${WP_VERSION}.zip"
unzip -q "${TMP_ZIP}" -d "$(dirname "${HARNESS}")"
rm -rf "${HARNESS}"
mv "$(dirname "${HARNESS}")/wordpress" "${HARNESS}"
rm -f "${TMP_ZIP}"

sudo mysql --protocol=socket <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\`;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

WP_CLI="${WP_CLI:-/tmp/wp-cli.phar}"
if [[ ! -f "${WP_CLI}" ]]; then
	curl -fsSL -o "${WP_CLI}" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
fi

php "${WP_CLI}" core config \
	--path="${HARNESS}" \
	--dbname="${DB_NAME}" \
	--dbuser="${DB_USER}" \
	--dbpass="${DB_PASSWORD}" \
	--dbhost="${DB_HOST}" \
	--skip-check

php "${WP_CLI}" core multisite-install \
	--path="${HARNESS}" \
	--url="${SITE_URL}" \
	--base=/ \
	--subdomains=false \
	--title="BC branding password tests" \
	--admin_user="${ADMIN_USER}" \
	--admin_password="${ADMIN_PASSWORD}" \
	--admin_email="${ADMIN_EMAIL}" \
	--skip-email

ln -sfn "${ROOT}" "${HARNESS}/wp-content/plugins/bc-wordpress-branding"
php "${WP_CLI}" plugin activate bc-wordpress-branding --path="${HARNESS}" --network --url="${SITE_URL}"

echo "Harness ready at ${HARNESS}"
