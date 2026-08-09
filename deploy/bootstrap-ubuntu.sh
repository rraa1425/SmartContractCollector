#!/usr/bin/env bash
#
# First-time server setup for the Smart Contract Collector on Ubuntu /
# CyberPanel / OpenLiteSpeed. Safe to re-run (idempotent): it never
# duplicates a Supervisor program, never re-creates something that already
# exists, and never uses chmod 777.
#
# Usage:
#   deploy/bootstrap-ubuntu.sh [--project-path /path/to/smart-contract-collector] \
#                               [--site-user www-data] \
#                               [--php-bin /usr/local/lsws/lsphp83/bin/php]
#
# Root is only required for the Supervisor install step (step 11). Running
# this script as a normal deploy user does everything else and then prints
# the single command to run as root afterwards — it never fails silently
# and never attempts sudo on your behalf.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_PATH="$(cd "${SCRIPT_DIR}/.." && pwd)"
SITE_USER=""
PHP_BIN=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --project-path) PROJECT_PATH="$2"; shift 2 ;;
        --project-path=*) PROJECT_PATH="${1#*=}"; shift ;;
        --site-user) SITE_USER="$2"; shift 2 ;;
        --site-user=*) SITE_USER="${1#*=}"; shift ;;
        --php-bin) PHP_BIN="$2"; shift 2 ;;
        --php-bin=*) PHP_BIN="${1#*=}"; shift ;;
        *) echo "Unknown option: $1" >&2; exit 1 ;;
    esac
done

step() { echo ""; echo "==> $1"; }

# --- 1. Verify Ubuntu/Linux --------------------------------------------------

step "1/12 Checking operating system"
if [[ "$(uname -s)" != "Linux" ]]; then
    echo "ERROR: this script targets Ubuntu/Linux only (detected: $(uname -s))." >&2
    exit 1
fi
if [[ -f /etc/os-release ]] && grep -qi ubuntu /etc/os-release; then
    echo "Detected: $(grep PRETTY_NAME /etc/os-release | cut -d'"' -f2)"
else
    echo "Warning: /etc/os-release does not identify this as Ubuntu — continuing anyway (Debian-based systems are generally compatible)."
fi

# --- 2. Verify paths and required tools --------------------------------------

step "2/12 Checking project path and required tools"
if [[ ! -f "${PROJECT_PATH}/artisan" ]]; then
    echo "ERROR: ${PROJECT_PATH}/artisan not found. Pass the correct --project-path." >&2
    exit 1
fi
cd "${PROJECT_PATH}"
echo "Project path: ${PROJECT_PATH}"

if [[ -z "${PHP_BIN}" ]]; then
    for candidate in /usr/local/lsws/lsphp83/bin/php /usr/local/lsws/lsphp82/bin/php /usr/local/lsws/lsphp81/bin/php; do
        if [[ -x "${candidate}" ]]; then PHP_BIN="${candidate}"; break; fi
    done
fi
if [[ -z "${PHP_BIN}" ]] && command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
fi
if [[ -z "${PHP_BIN}" || ! -x "${PHP_BIN}" ]]; then
    echo "ERROR: no PHP CLI binary found. Pass --php-bin /path/to/php explicitly (e.g. /usr/local/lsws/lsphp83/bin/php)." >&2
    exit 1
fi
echo "PHP CLI: ${PHP_BIN} ($("${PHP_BIN}" -v | head -n1))"

if [[ -z "${SITE_USER}" ]]; then
    if [[ "$(id -u)" -eq 0 ]]; then
        SITE_USER="www-data"
        echo "Running as root with no --site-user given — defaulting to '${SITE_USER}'. Pass --site-user explicitly if this is wrong for your CyberPanel site."
    else
        SITE_USER="$(id -un)"
    fi
fi
echo "Site user for file ownership / Supervisor: ${SITE_USER}"

command -v composer >/dev/null 2>&1 || { echo "ERROR: composer not found on PATH." >&2; exit 1; }

# --- 3. composer install ------------------------------------------------------

step "3/12 Installing PHP dependencies (composer)"
composer install --no-dev --optimize-autoloader --no-interaction

# --- 4. npm ci && npm run build (optional) -----------------------------------

step "4/12 Building frontend assets (npm)"
if command -v npm >/dev/null 2>&1; then
    npm ci
    npm run build
else
    echo "Node/npm not found on PATH — skipping asset build."
    echo "The site will keep serving whatever is already in public/build/ (if any)."
    echo "Install Node.js (e.g. via nvm or NodeSource) and re-run this script to build assets."
fi

# --- 5. Migrate ---------------------------------------------------------------

step "5/12 Running database migrations"
"${PHP_BIN}" artisan migrate --force

# --- 6. optimize:clear --------------------------------------------------------

step "6/12 Clearing cached bootstrap files"
"${PHP_BIN}" artisan optimize:clear

# --- 7. Storage directories and permissions (no chmod 777) -------------------

step "7/12 Preparing storage directories and permissions"
mkdir -p storage/app/datasets storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chmod -R 775 storage bootstrap/cache
if command -v chown >/dev/null 2>&1; then
    if chown -R "${SITE_USER}" storage bootstrap/cache 2>/dev/null; then
        echo "Ownership set to ${SITE_USER} for storage/ and bootstrap/cache/."
    else
        echo "Could not chown storage/bootstrap/cache to '${SITE_USER}' (needs root or matching ownership) — run manually if needed:"
        echo "  sudo chown -R ${SITE_USER} \"${PROJECT_PATH}/storage\" \"${PROJECT_PATH}/bootstrap/cache\""
    fi
fi

# --- 8. Python dependencies (venv) -------------------------------------------

step "8/12 Installing Python collector dependencies"
"${SCRIPT_DIR}/install-collector-dependencies.sh" --project-path "${PROJECT_PATH}"

# --- 9. collector:doctor ------------------------------------------------------

step "9/12 Running php artisan collector:doctor"
set +e
"${PHP_BIN}" artisan collector:doctor
DOCTOR_EXIT=$?
set -e
if [[ ${DOCTOR_EXIT} -ne 0 ]]; then
    echo "collector:doctor reported at least one failing check (see above) — bootstrap will continue, but fix these before relying on collection running in production."
fi

# --- 10. Generate Supervisor config -------------------------------------------

step "10/12 Generating Supervisor config"
"${PHP_BIN}" artisan collector:supervisor-config --user="${SITE_USER}" --php-bin="${PHP_BIN}"
GENERATED_CONF="${PROJECT_PATH}/deploy/generated/smart-contract-collector-worker.conf"

# --- 11/12. Install into Supervisor if root and Supervisor is present --------

step "11/12 Installing the Supervisor program (requires root)"
if [[ "$(id -u)" -eq 0 ]] && command -v supervisorctl >/dev/null 2>&1; then
    cp "${GENERATED_CONF}" /etc/supervisor/conf.d/smart-contract-collector-worker.conf
    supervisorctl reread
    supervisorctl update
    supervisorctl restart smart-contract-collector-worker:* || true
    step "12/12 Supervisor status"
    supervisorctl status smart-contract-collector-worker:* || true
    echo ""
    echo "Bootstrap complete — the queue worker is managed by Supervisor as 'smart-contract-collector-worker'."
else
    step "12/12 Root step required to finish installing the queue worker service"
    if [[ "$(id -u)" -eq 0 ]]; then
        echo "Running as root, but 'supervisorctl' was not found — install Supervisor first:"
        echo "  apt-get update && apt-get install -y supervisor"
        echo "Then re-run this script (it is safe to run again)."
    else
        echo "This script cannot install a system service without root — that step was intentionally NOT run automatically."
        echo "Everything else above (composer, npm build, migrations, Python venv, generated Supervisor config) is already done."
        echo ""
        echo "Run this single command as root to finish installing the queue worker:"
        echo ""
        echo "  sudo cp \"${GENERATED_CONF}\" /etc/supervisor/conf.d/smart-contract-collector-worker.conf && sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl restart smart-contract-collector-worker:*"
        echo ""
    fi
fi
