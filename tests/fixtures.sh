#!/usr/bin/env bash
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true ]] || exit 2
root="$PWD"
for db in tiny dest; do
    mkdir "/tmp/$db"
    cd "/tmp/$db"
    wp core download
    wp config create --dbname="$db" --dbhost=127.0.0.1:3306 --dbuser=root --dbpass=fixture --skip-check
    wp db create
    wp config set DISABLE_WP_CRON true --raw
    port=8201
    if [[ $db == dest ]]; then
        port=8202
        wp config set WP_ENVIRONMENT_TYPE staging
    fi
    wp core install --url=http://127.0.0.1:$port --title="$db" --admin_user=tester --admin_password=localtest123 --admin_email=test@example.org --skip-email
    cp -r "$root/client-clone" wp-content/plugins/
    wp plugin activate client-clone
    php -S 127.0.0.1:$port >"/tmp/$db.log" 2>&1 &
done
cd /tmp/tiny
TEST_ARCHIVE=$(echo temporary-test-password | wp client-clone export)
export TEST_ARCHIVE
cd /tmp/dest
wp eval-file "$root/tests/rollback.php"
/tmp/venv/bin/python "$root/tests/roundtrip.py"
