#!/usr/bin/env bash
set -euo pipefail
umask 077

server_name=$(hostname)
if [[ ${server_name%%.*} != indecs-st ]]; then
    echo 'This script only runs on indecs-st.' >&2
    exit 1
fi

cd "$HOME/indecs-staging/app"
if [[ ! -f artisan || ! -f vendor/autoload.php ]] || ! grep -qx 'APP_ENV=staging' .env; then
    echo 'Expected an iNDECS checkout with dependencies installed and APP_ENV=staging.' >&2
    exit 1
fi
chmod 600 .env

network=indecs-staging
database_container=indecs-staging-db
database_image=indecs-staging-postgres:16
database_volume=indecs-staging-pgdata
database_user=indecs_staging
admin_env="$HOME/indecs-staging/postgres.env"
app_password_file="$HOME/indecs-staging/postgres-app-password"
label=mbsp.indecs.staging-db-setup

sudo -v

if sudo docker container inspect "$database_container" >/dev/null 2>&1; then
    if [[ $(sudo docker inspect --format "{{index .Config.Labels \"$label\"}}" "$database_container") != true ]]; then
        echo 'A database container with this name already exists. Check it before rerunning.' >&2
        exit 1
    fi
    sudo docker start "$database_container" >/dev/null
else
    if sudo docker volume inspect "$database_volume" >/dev/null 2>&1 &&
        [[ $(sudo docker volume inspect --format "{{index .Labels \"$label\"}}" "$database_volume") != true ]]; then
        echo 'A database volume with this name already exists. Check it before rerunning.' >&2
        exit 1
    fi

    if [[ ! -s $admin_env ]]; then
        printf 'POSTGRES_PASSWORD=%s\n' "$(openssl rand -hex 32)" > "$admin_env"
    fi

    sudo docker build -t "$database_image" - <<'DOCKERFILE'
FROM postgis/postgis:16-3.7
RUN apt-get update \
    && apt-get install -y --no-install-recommends postgresql-16-pgvector \
    && rm -rf /var/lib/apt/lists/*
DOCKERFILE

    if ! sudo docker network inspect "$network" >/dev/null 2>&1; then
        sudo docker network create "$network" >/dev/null
    fi
    sudo docker volume create --label "$label=true" "$database_volume" >/dev/null
    sudo docker run -d --name "$database_container" --label "$label=true" \
        --restart unless-stopped --network "$network" --env-file "$admin_env" \
        -v "$database_volume:/var/lib/postgresql/data" "$database_image" >/dev/null
fi

for attempt in {1..30}; do
    if sudo docker exec "$database_container" pg_isready -qh 127.0.0.1; then
        break
    fi
    sleep 2
done
sudo docker exec "$database_container" pg_isready -h 127.0.0.1

postgres() {
    sudo docker exec "$database_container" psql -X -U postgres -v ON_ERROR_STOP=1 "$@"
}

role_exists=$(postgres -Atqc "SELECT 1 FROM pg_roles WHERE rolname = 'indecs_staging'")
if [[ $role_exists != 1 ]]; then
    if [[ ! -s $app_password_file ]]; then
        openssl rand -hex 32 > "$app_password_file"
    fi
    app_password=$(< "$app_password_file")
    printf '%s\n%s\n' "$app_password" "$app_password" |
        sudo docker exec -i "$database_container" createuser -U postgres -P "$database_user"
    unset app_password
fi
test -s "$app_password_file"

database_exists=$(postgres -Atqc "SELECT 1 FROM pg_database WHERE datname = 'indecs_staging'")
if [[ $database_exists != 1 ]]; then
    sudo docker exec "$database_container" createdb -U postgres -O "$database_user" "$database_user"
fi
postgres -d "$database_user" -c 'CREATE EXTENSION IF NOT EXISTS postgis; CREATE EXTENSION IF NOT EXISTS pg_trgm; CREATE EXTENSION IF NOT EXISTS vector;'

env_tmp=$(mktemp .env.stage.XXXXXX)
trap 'rm -f -- "$env_tmp"' EXIT
awk -v host="$database_container" -v db_user="$database_user" '
    NR == FNR { password = $0; next }
    {
        key = $0
        sub(/=.*/, "", key)
        if (key !~ /^(DB_CONNECTION|DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|DB_PASSWORD|DB_TIMEZONE|DB_URL)$/) print
    }
    END {
        print "DB_CONNECTION=pgsql"
        print "DB_HOST=" host
        print "DB_PORT=5432"
        print "DB_DATABASE=" db_user
        print "DB_USERNAME=" db_user
        print "DB_PASSWORD=" password
        print "DB_TIMEZONE=UTC"
    }
' "$app_password_file" .env > "$env_tmp"
mv -- "$env_tmp" .env

artisan() {
    sudo docker run --rm --network "$network" --user "$(id -u):$(id -g)" \
        -e HOME=/tmp -v "$PWD:/app" -w /app indecs-staging-php:8.5 php artisan "$@"
}

artisan config:clear
if ! grep -Eq '^APP_KEY=.+$' .env; then
    artisan key:generate
fi
artisan tinker --execute='dump(\Illuminate\Support\Facades\DB::selectOne("select current_database() as database, current_user as username, postgis_version() as postgis"));'
