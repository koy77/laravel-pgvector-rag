#!/usr/bin/env bash
# Container entrypoint: wait for PostgreSQL, migrate, seed the demo corpus,
# index it, then serve. Idempotent, so restarts do not duplicate data.
set -euo pipefail

host="${DB_HOST:-db}"
port="${DB_PORT:-5432}"
user="${DB_USERNAME:-kb}"
database="${DB_DATABASE:-kb}"
password="${DB_PASSWORD:-secret}"

echo "Waiting for PostgreSQL at ${host}:${port} ..."

for attempt in $(seq 1 60); do
    if php -r '
        $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s", $argv[1], $argv[2], $argv[3]);
        new PDO($dsn, $argv[4], $argv[5]);
    ' "$host" "$port" "$database" "$user" "$password" >/dev/null 2>&1; then
        echo "PostgreSQL is ready."
        break
    fi

    if [ "$attempt" -eq 60 ]; then
        echo "PostgreSQL did not become ready in time." >&2
        exit 1
    fi

    sleep 2
done

# A container has no .env; make one, give it a key and write the connection
# settings into it. Laravel does not read every container env var depending on
# the PHP build (variables_order), so relying on env-over-.env was fragile:
# the app fell back to 127.0.0.1:5439 and the page reported a dead database.
if [ ! -f .env ]; then
    cp .env.example .env
fi

write_env() {
    key="$1"
    value="$2"

    if grep -q "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

write_env DB_CONNECTION pgsql
write_env DB_HOST "${DB_HOST:-db}"
write_env DB_PORT "${DB_PORT:-5432}"
write_env DB_DATABASE "${DB_DATABASE:-kb}"
write_env DB_USERNAME "${DB_USERNAME:-kb}"
write_env DB_PASSWORD "${DB_PASSWORD:-secret}"
write_env APP_URL "${APP_URL:-http://localhost:8000}"
write_env SESSION_DRIVER database
write_env CACHE_STORE database

php artisan key:generate --force --no-interaction >/dev/null

php artisan migrate --force
php artisan db:seed --class=KbDemoSeeder --force
php artisan kb:index --sync

exec "$@"
