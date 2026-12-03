#!/usr/bin/env sh
# Idempotent local installation, run inside the app container by `make install`.
# Safe to run again: every step checks before it changes anything.
set -eu
cd "$(dirname "$0")/.."

# Read WP_HOME from our real configuration (config/application.php + .env).
WP_HOME=$(php -r 'require "vendor/autoload.php"; require "config/application.php"; echo WP_HOME;')

ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-admin}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@ticketforge.test}"

if wp core is-installed 2>/dev/null; then
	echo "WordPress is already installed."
else
	wp core install \
		--url="$WP_HOME" \
		--title="Ticketforge" \
		--admin_user="$ADMIN_USER" \
		--admin_password="$ADMIN_PASSWORD" \
		--admin_email="$ADMIN_EMAIL" \
		--skip-email
fi

wp rewrite structure '/%postname%/' --quiet

# Activate our plugin and theme (WP-CLI skips what is already active).
wp plugin activate action-scheduler redis-cache ticketforge

# Object cache drop-in: WordPress loads wp-content/object-cache.php (web/app here) before
# anything else. It is copied, not committed (.gitignore), so it always matches the plugin
# version Composer installed. `wp redis enable` would do the same, but it is blocked by
# DISALLOW_FILE_MODS, on purpose.
cp web/app/plugins/redis-cache/includes/object-cache.php web/app/object-cache.php
wp theme activate ticketforge-theme

# Bring the schema up to date and add demo data to an empty site.
wp ticketforge migrate
if [ "$(wp ticketforge ticket list --format=count)" = "0" ]; then
	wp ticketforge seed
fi
wp option update blogdescription 'Issue tracking for focused teams' --quiet

echo
echo "Ticketforge is ready:"
echo "  Site:    $WP_HOME"
echo "  Admin:   $WP_HOME/wp/wp-admin  ($ADMIN_USER / $ADMIN_PASSWORD)"
echo "  Mailpit: http://localhost:8025"
