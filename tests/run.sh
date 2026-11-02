#!/bin/sh
# Starts a throwaway WordPress, connects AI Bridge to it, runs e2e.mjs, then removes everything.
# KEEP=1 leaves the site running for a look at the admin screens.
set -e
cd "$(dirname "$0")"
export MSYS_NO_PATHCONV=1

[ -n "$KEEP" ] || trap 'docker compose down -v' EXIT
docker compose up -d db wordpress

url=http://localhost:8089

# stdin is closed on purpose: an attached stdin makes "compose run" hang when there is no terminal.
wp() { docker compose run --rm -T cli wp "$@" </dev/null; }

echo "waiting for the site"
until curl -s -m 5 "$url/wp-login.php" >/dev/null; do sleep 2; done
until docker compose exec -T db healthcheck.sh --connect --innodb_initialized </dev/null >/dev/null 2>&1; do sleep 2; done
until docker compose exec -T wordpress test -f wp-config.php </dev/null >/dev/null 2>&1; do sleep 2; done

# The site URL names the published port. The .htaccess tools call the site from inside the container, so Apache listens there too.
docker compose exec -T wordpress sh -c "echo 'Listen 8089' >> /etc/apache2/ports.conf; sed -i 's/<VirtualHost \*:80>/<VirtualHost *:80 *:8089>/' /etc/apache2/sites-enabled/000-default.conf; apache2ctl graceful" </dev/null

echo "installing"
wp core install --url="$url" --title=Test --admin_user=admin --admin_password=test --admin_email=admin@example.test --skip-email
wp rewrite structure '/%postname%/'
wp plugin activate ai-bridge
wp option update ai_bridge_enabled 1

token() {
  wp eval "wp_set_current_user(1); echo AI_Bridge_Auth::create('$1', '$1', 1);" | grep -o 'aib_[0-9a-f]*'
}
full=$(token full)
read=$(token read)
content=$(token content)
app=$(wp user application-password create admin e2e --porcelain | tail -n 1 | tr -d '\r')

echo "running tests"
node e2e.mjs "$url/wp-json/ai-bridge/v1/mcp" "$full" "$read" "$content" "$app"
