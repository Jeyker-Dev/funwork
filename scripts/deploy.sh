#!/usr/bin/env bash
# Deploys FunWork to the VPS without GitHub Actions or GHCR.
#
# Runs Pest and Pint in the local test container, then over SSH:
#   0. Runs Pest and Pint inside the local test container as your user (uid:gid),
#      so no root-owned files are created in storage/ or bootstrap/cache.
#   1. Updates the git checkout on the VPS (~/funwork/src) and builds funwork:<sha>.
#   2. Preflight: ensures MySQL is healthy before touching running containers.
#   3. Backs up MySQL to ~/funwork/backups (retaining the 10 newest backups).
#   4. Runs database migrations in a one-off container with the new image.
#   5. Restarts the stack with the new image (--remove-orphans).
#   6. Prunes old Docker images.
#
# docs/ reaches the FunWork "Docs" notebook through the repository connection
# webhook on each push, not through this script.
#
# Usage: scripts/deploy.sh [--skip-checks | --checks-only]
#   --checks-only  run Pest and Pint, then exit without deploying
#
# Settings (environment variables, or a gitignored .deploy.env at the repo root):
#   FUNWORK_DEPLOY_HOST      SSH destination, e.g. "deploy@1.2.3.4" or a ~/.ssh/config alias (required)
#   FUNWORK_DEPLOY_BRANCH    Branch to deploy (default: master)
#   FUNWORK_REPO_URL         Repository to clone on the VPS (default: public GitHub HTTPS URL)
#   FUNWORK_TEST_CONTAINER   Local container that runs Pest and Pint (default: funwork-laravel.test-1)
#
# One-time VPS setup: git and Docker installed, ~/funwork/.env present,
# ~/funwork/auth.json with the Flux Pro credentials for composer, and
# ~/funwork/backups for database dumps.

set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

if [[ -f .deploy.env ]]; then
    explicit_settings="$(env | grep -E '^FUNWORK_(DEPLOY_HOST|DEPLOY_BRANCH|REPO_URL|TEST_CONTAINER)=' || true)"
    # shellcheck disable=SC1091
    source .deploy.env
    while IFS= read -r setting; do
        if [[ -n "$setting" ]]; then
            export "$setting"
        fi
    done <<< "$explicit_settings"
fi

host="${FUNWORK_DEPLOY_HOST:-}"
branch="${FUNWORK_DEPLOY_BRANCH:-master}"
repo_url="${FUNWORK_REPO_URL:-https://github.com/Jeyker-Dev/funwork.git}"
skip_checks=false
checks_only=false
test_container="${FUNWORK_TEST_CONTAINER:-funwork-laravel.test-1}"

for arg in "$@"; do
    case "$arg" in
        --skip-checks) skip_checks=true ;;
        --checks-only) checks_only=true ;;
        *) echo "Unknown option: $arg" >&2; exit 2 ;;
    esac
done

if [[ -z "$host" ]]; then
    echo "FUNWORK_DEPLOY_HOST is empty. Set it in the environment or in .deploy.env." >&2
    exit 1
fi

git fetch --quiet origin "$branch"
if [[ "$(git rev-parse HEAD)" != "$(git rev-parse "origin/$branch")" ]]; then
    echo "Warning: local HEAD differs from origin/$branch. The VPS deploys origin/$branch, not your local checkout." >&2
fi

run_checks_in_container() {
    if [[ "$(docker inspect -f '{{.State.Running}}' "$test_container" 2>/dev/null)" != "true" ]]; then
        echo "The test container '$test_container' is not running. Start the local stack and retry, or pass --skip-checks." >&2
        exit 1
    fi

    local root_owned
    root_owned="$(find storage bootstrap/cache -uid 0 -print -quit 2>/dev/null)"
    if [[ -n "$root_owned" ]]; then
        echo "Root-owned files exist under storage/ or bootstrap/cache (for example: $root_owned)." >&2
        echo "Fix them once with: sudo chown -R $(id -un):$(id -gn) storage bootstrap/cache" >&2
        exit 1
    fi

    echo "==> Running Pest in $test_container"
    docker exec -u "$(id -u):$(id -g)" -w /var/www/html "$test_container" ./vendor/bin/pest
    echo "==> Running Pint in $test_container"
    docker exec -u "$(id -u):$(id -g)" -w /var/www/html "$test_container" ./vendor/bin/pint --test
}

if [[ "$skip_checks" == false ]]; then
    run_checks_in_container
fi

if [[ "$checks_only" == true ]]; then
    echo "==> Checks passed. Nothing deployed (--checks-only)."
    exit 0
fi

echo "==> Deploying origin/$branch to $host"

# Values are quoted with printf %q so they reach the remote shell unchanged.
# shellcheck disable=SC2029  # client-side expansion is intended here
ssh "$host" "BRANCH=$(printf %q "$branch") REPO_URL=$(printf %q "$repo_url") bash -s" <<'REMOTE'
set -euo pipefail

# bash -s reads this script from stdin as it runs, and docker compose exec
# keeps stdin attached, so it would swallow the remaining lines. Wrapping
# everything in a function makes bash parse it all before running anything.
main() {
    cd ~/funwork

    if [[ ! -f auth.json ]]; then
        echo "~/funwork/auth.json is missing (Flux Pro credentials for composer)." >&2
        exit 1
    fi

    # Dedicated checkout used only for builds; local edits there are discarded.
    if [[ ! -d src/.git ]]; then
        git clone --quiet "$REPO_URL" src
    fi
    git -C src fetch --quiet origin "$BRANCH"
    git -C src reset --quiet --hard "origin/$BRANCH"

    sha="$(git -C src rev-parse --short HEAD)"
    echo "==> Building funwork:$sha"

    cp src/compose.prod.yml compose.prod.yml

    # Vite values are compiled into the frontend, so they come from the server .env at build time.
    vite_build_args=()
    for key in VITE_REVERB_APP_KEY VITE_REVERB_HOST VITE_REVERB_PORT VITE_REVERB_SCHEME; do
        value="$(grep -E "^${key}=" .env | tail -n 1 | cut -d= -f2- || true)"
        vite_build_args+=(--build-arg "${key}=${value}")
    done

    DOCKER_BUILDKIT=1 docker build \
        --secret id=composer_auth,src="$HOME/funwork/auth.json" \
        "${vite_build_args[@]}" \
        -t "funwork:$sha" \
        -t funwork:latest \
        src

    export APP_IMAGE="funwork:$sha"

    echo "==> Ensuring MySQL is healthy"
    docker compose -f compose.prod.yml up -d mysql

    mysql_ready=false
    for _ in {1..30}; do
        if docker compose -f compose.prod.yml exec -T mysql sh -c 'mysqladmin ping -h 127.0.0.1 -u root -p"$MYSQL_ROOT_PASSWORD" --silent' </dev/null >/dev/null 2>&1; then
            mysql_ready=true
            break
        fi
        sleep 2
    done

    if [[ "$mysql_ready" != true ]]; then
        echo "Error: MySQL did not become healthy within 60 seconds. Aborting deploy." >&2
        exit 1
    fi

    echo "==> Backing up database"
    backup_dir="$HOME/funwork/backups"
    mkdir -p "$backup_dir"
    backup_file="$backup_dir/backup_$(date -u +%Y%m%d_%H%M%S)_$sha.sql.gz"
    backup_tmp="$backup_file.tmp"

    if ! docker compose -f compose.prod.yml exec -T mysql sh -c 'mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction --quick --routines --triggers --no-tablespaces "$MYSQL_DATABASE"' </dev/null | gzip > "$backup_tmp"; then
        rm -f "$backup_tmp"
        echo "Database backup failed. Aborting deploy." >&2
        exit 1
    fi
    mv "$backup_tmp" "$backup_file"

    # shellcheck disable=SC2012
    (ls -1t "$backup_dir"/backup_*.sql.gz 2>/dev/null || true) | tail -n +11 | xargs -r -d '\n' rm -f

    echo "==> Running migrations with funwork:$sha"
    docker compose -f compose.prod.yml run --rm --no-deps -T app php artisan migrate --force </dev/null

    previous_image="$(docker compose -f compose.prod.yml ps -q app | xargs -r docker inspect --format '{{.Config.Image}}' 2>/dev/null || true)"
    previous_tag="${previous_image#funwork:}"

    echo "==> Starting production stack"
    docker compose -f compose.prod.yml up -d --remove-orphans

    # Keep the running build, latest, and the previous image so rollback works (one prior version only).
    keep_pattern="latest|$sha"
    if [[ -n "$previous_tag" && "$previous_tag" != "$sha" && "$previous_tag" != "latest" ]]; then
        keep_pattern="latest|$sha|$previous_tag"
        echo "==> Previous image kept for rollback: funwork:$previous_tag"
    fi

    docker images funwork --format '{{.Tag}}' \
        | grep -vxE "$keep_pattern" \
        | xargs -r -I{} docker rmi "funwork:{}" >/dev/null 2>&1 || true
    docker image prune -f >/dev/null

    echo "==> Deployed funwork:$sha"
}

main
REMOTE
