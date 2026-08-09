#!/usr/bin/env bash
#
# Deploys a code update to an already-bootstrapped server (see
# deploy/bootstrap-ubuntu.sh for the one-time first setup). Does NOT
# install or reinstall the Supervisor service — it only restarts the queue
# worker that bootstrap already set up.
#
# Usage:
#   deploy/update-ubuntu.sh [--project-path /path/to/smart-contract-collector] \
#                            [--php-bin /usr/local/lsws/lsphp83/bin/php]

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_PATH="$(cd "${SCRIPT_DIR}/.." && pwd)"
PHP_BIN=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --project-path) PROJECT_PATH="$2"; shift 2 ;;
        --project-path=*) PROJECT_PATH="${1#*=}"; shift ;;
        --php-bin) PHP_BIN="$2"; shift 2 ;;
        --php-bin=*) PHP_BIN="${1#*=}"; shift ;;
        *) echo "Unknown option: $1" >&2; exit 1 ;;
    esac
done

step() { echo ""; echo "==> $1"; }

if [[ ! -f "${PROJECT_PATH}/artisan" ]]; then
    echo "ERROR: ${PROJECT_PATH}/artisan not found. Pass the correct --project-path." >&2
    exit 1
fi
cd "${PROJECT_PATH}"

if [[ -z "${PHP_BIN}" ]]; then
    for candidate in /usr/local/lsws/lsphp83/bin/php /usr/local/lsws/lsphp82/bin/php /usr/local/lsws/lsphp81/bin/php; do
        if [[ -x "${candidate}" ]]; then PHP_BIN="${candidate}"; break; fi
    done
fi
if [[ -z "${PHP_BIN}" ]] && command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
fi
if [[ -z "${PHP_BIN}" || ! -x "${PHP_BIN}" ]]; then
    echo "ERROR: no PHP CLI binary found. Pass --php-bin /path/to/php explicitly." >&2
    exit 1
fi
echo "Project path: ${PROJECT_PATH}"
echo "PHP CLI: ${PHP_BIN}"

step "1/6 Installing PHP dependencies (composer)"
composer install --no-dev --optimize-autoloader --no-interaction

step "2/6 Building frontend assets (npm), if Node is available"
if command -v npm >/dev/null 2>&1; then
    npm ci
    npm run build
else
    echo "Node/npm not found on PATH — skipping asset build (public/build/ stays as-is)."
fi

step "3/6 Running database migrations"
"${PHP_BIN}" artisan migrate --force

step "4/6 Clearing cached bootstrap files"
"${PHP_BIN}" artisan optimize:clear

step "5/6 Restarting the queue worker"
"${PHP_BIN}" artisan queue:restart
if command -v supervisorctl >/dev/null 2>&1; then
    supervisorctl status smart-contract-collector-worker:* || echo "Note: 'smart-contract-collector-worker' is not registered with Supervisor yet — run deploy/bootstrap-ubuntu.sh first."
else
    echo "Note: supervisorctl not found — queue:restart signals a graceful restart, but confirm your worker process actually picked it up."
fi

step "6/6 Running php artisan collector:doctor"
set +e
"${PHP_BIN}" artisan collector:doctor
DOCTOR_EXIT=$?
set -e
if [[ ${DOCTOR_EXIT} -ne 0 ]]; then
    echo ""
    echo "collector:doctor reported at least one failing check (see above)."
    exit "${DOCTOR_EXIT}"
fi

echo ""
echo "Update complete."
