#!/usr/bin/env bash
#
# Installs the Python dependencies collector/collect_etherscan.py needs,
# into a project-local virtual environment — never into the system Python,
# and never anywhere under public/. Safe to re-run: an existing venv is
# reused and requirements.txt is simply re-installed into it.
#
# Usage:
#   deploy/install-collector-dependencies.sh [--project-path /path/to/smart-contract-collector]
#
# Does NOT use sudo anywhere in this script. If system packages are
# missing (e.g. the "venv" module itself), this script prints the exact
# apt command to run as root and exits — it never runs it for you.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_PATH="$(cd "${SCRIPT_DIR}/.." && pwd)"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --project-path)
            PROJECT_PATH="$2"
            shift 2
            ;;
        --project-path=*)
            PROJECT_PATH="${1#*=}"
            shift
            ;;
        *)
            echo "Unknown option: $1" >&2
            exit 1
            ;;
    esac
done

REQUIREMENTS_FILE="${PROJECT_PATH}/collector/requirements.txt"
VENV_DIR="${PROJECT_PATH}/storage/app/collector-venv"

if [[ ! -f "${REQUIREMENTS_FILE}" ]]; then
    echo "ERROR: ${REQUIREMENTS_FILE} not found. Is --project-path correct? (${PROJECT_PATH})" >&2
    exit 1
fi

# --- 1. Find a python3 interpreter -----------------------------------------

PYTHON_BIN=""
for candidate in python3 python; do
    if command -v "${candidate}" >/dev/null 2>&1; then
        PYTHON_BIN="$(command -v "${candidate}")"
        break
    fi
done

if [[ -z "${PYTHON_BIN}" ]]; then
    echo "ERROR: no python3 (or python) interpreter found on PATH." >&2
    echo "  As root, install it first, e.g.: sudo apt-get update && sudo apt-get install -y python3 python3-venv python3-pip" >&2
    exit 1
fi

echo "Using system interpreter: ${PYTHON_BIN} ($("${PYTHON_BIN}" --version 2>&1))"

# --- 2. Create the venv (idempotent) ----------------------------------------

if [[ ! -x "${VENV_DIR}/bin/python" ]]; then
    echo "Creating virtual environment at ${VENV_DIR} ..."
    if ! "${PYTHON_BIN}" -m venv "${VENV_DIR}"; then
        echo "ERROR: failed to create the virtual environment." >&2
        echo "  The 'venv' standard-library module may be missing. As root:" >&2
        echo "    sudo apt-get install -y python3-venv" >&2
        exit 1
    fi
else
    echo "Reusing existing virtual environment at ${VENV_DIR}."
fi

VENV_PYTHON="${VENV_DIR}/bin/python"

# --- 3. Install requirements.txt into the venv ------------------------------

"${VENV_PYTHON}" -m pip install --upgrade pip --quiet
"${VENV_PYTHON}" -m pip install -r "${REQUIREMENTS_FILE}" --quiet

echo "Installed collector/requirements.txt into the virtual environment."

# --- 4. Report the final interpreter path -----------------------------------
#
# App\Services\PythonInterpreterDetector already prefers exactly this path
# (storage/app/collector-venv/bin/python) automatically when it exists, so
# no admin-settings or .env change is required after running this script.
# It is printed here anyway for anyone who wants to set COLLECTOR_PYTHON
# explicitly instead of relying on auto-detection.

echo ""
echo "Collector Python interpreter ready:"
echo "  ${VENV_PYTHON}"
echo ""
echo "No further configuration needed — the Collector auto-detects this venv."
echo "(Optional) to pin it explicitly instead, set in .env:"
echo "  COLLECTOR_PYTHON=${VENV_PYTHON}"
