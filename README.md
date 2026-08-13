# Smart Contract Collector

A Laravel app that collects verified Ethereum smart contracts via the Etherscan API through a Python collector script (`collector/collect_etherscan.py`) run as a background Laravel Queue job. This section documents how to run it locally on Windows and deploy it to an Ubuntu/CyberPanel/OpenLiteSpeed server — see `docs/PROJECT_PLAN.md` and `docs/PROGRESS_LOG.md` for the full project history and decisions.

**Portability:** nothing in this project hardcodes a machine-specific path for the Python interpreter or the collector script. `App\Services\CollectorService` resolves both at *run time* in this order: (1) an explicit admin-panel setting, (2) the `COLLECTOR_PYTHON` / `COLLECTOR_SCRIPT` environment variables, (3) auto-detection (`App\Services\PythonInterpreterDetector`) — PATH search on Windows (with a safe `py -3` fallback), and on Linux a project-local virtual environment (`storage/app/collector-venv/bin/python`) first, then `/usr/bin/python3` / `/usr/local/bin/python3`, then a PATH search. Nothing auto-detected is ever written to the database, so moving the project between machines never requires editing a stored path by hand. Run `php artisan collector:doctor` any time to check what's actually ready.

**Requested contract count & collector timeout:** the per-dataset `target_count` limit is config-driven, not hardcoded — see `config/collector.php` (`max_target_count`, default 1000; `default_target_count`; `process_timeout_seconds`, default 3600), each overridable via `.env` (`COLLECTOR_MAX_TARGET_COUNT`, `COLLECTOR_DEFAULT_TARGET_COUNT`, `COLLECTOR_PROCESS_TIMEOUT_SECONDS`). The create/edit forms' HTML `max` attribute and helper text always mirror this same config value — never a separate hardcoded number. Raising the max well above what has been verified to finish within the timeout should be paired with raising the timeout too, based on real observed run times.

**Block-scan starting point:** when creating a dataset, the "search in blocks" source offers three starting-point modes (`App\Services\CollectorStartPointService`): **continue** (default) resumes from the last genuinely-scanned block of any previous dataset on the same network; **restart** always returns to that network's original starting point (`network_start_points` table, captured once on the network's first real run and never changed afterwards — never re-fetches the chain's latest block); **custom** lets the user specify a block, validated server-side against the real current chain tip. The chosen mode is only ever applied once, at a dataset's first real start (`resolved_start_block`) — retrying the same (failed/cancelled) dataset always resumes from that dataset's own `state.json` instead (`App\Jobs\RunCollectorJob`), never re-resolving the mode.

**Importing a previously-collected Dataset from a ZIP (batched Import Sessions):** the create-Dataset page's "استيراد Dataset سابقة" source uploads a `.zip` into an `ImportSession` (`App\Http\Controllers\ImportSessionController`) — never a synchronous single-shot import, and never running the Python collector. The flow is: **upload** (stores the ZIP under `storage/app/imports/sessions/{id}/`, computes its SHA-256, dispatches `PreviewDatasetImportJob`) → **Preview** (`App\Services\Imports\ImportSessionPreviewService`: validates + extracts the ZIP, reads `dataset.json`/`dataset.csv`/a bare `contracts/` folder in that priority order, classifies every candidate contract into one `App\Models\ImportSessionContract` row — accepted, a specific duplicate/invalid/missing-file reason, or `pending_next_batch`) → **batch import** (`App\Services\Imports\ImportSessionBatchService`: each explicit "Import next batch" click creates one new Dataset from up to `config('imports.max_import_contracts_per_batch')` still-pending contracts, reusing `App\Services\ContractImportService`; a partially-completed batch resumes into the same Dataset rather than starting over, and a batch that ends up with zero successfully-imported contracts never leaves an empty Dataset behind). ZIP validation (Zip Slip, absolute paths, symlinks, an extension allow-list, and four independent size/entry limits — see `config/imports.php` / `IMPORT_MAX_ZIP_SIZE_BYTES`, `IMPORT_MAX_ZIP_ENTRIES`, `IMPORT_MAX_ENTRY_SIZE_BYTES`, `IMPORT_MAX_UNCOMPRESSED_SIZE_BYTES`) happens once, during Preview — a large multi-file dataset never needs to be re-uploaded for later batches. The resulting Datasets work identically to a collected one with CSV/JSON/ZIP export and the verification page. `php artisan imports:cleanup` deletes a finished session's staging files after `IMPORT_TEMP_ZIP_RETENTION_HOURS`; `php artisan imports:doctor` is a read-only health check for the import pipeline (pending/failed jobs, sessions stuck on `uploaded`, storage writability). Uploading a ZIP whose SHA-256 matches an already-`completed` Import Session never creates a new session or re-scans anything — the upload page shows the previous session's number/date/imported count with a link to it instead (an active admin can override this with an explicit "force re-scan" checkbox). Independently of that, every contract classified during Preview is also checked against the entire `contracts` table (not just the current ZIP), so re-importing a dataset that overlaps with previously-imported data only ever imports the genuinely new contracts — the duplicate's existing Dataset/batch is recorded and shown in the removed-contracts report.

**Merged export (combining several Datasets into one download):** the `/export` page's **"دمج وتصدير Datasets"** button switches the same table into merge mode in place — no new page — showing a checkbox next to every currently-exportable Dataset and an action bar (`App\Http\Controllers\MergedExportController`, `App\Services\MergedExportService`) to pick a deduplication policy (by address — default, by `source_hash`, by `bytecode_hash`, or keep all) and download one combined CSV, JSON, or ZIP. A completed Import Session with more than one batch shows an **"تصدير جميع الدفعات"** shortcut that jumps to `/export` with all of its batches pre-selected. Merging never creates a Dataset, never modifies an existing one, and never touches the source ZIP-duplicate detection above. Everything is streamed (`cursor()`/generators — no dataset's full contract set is ever loaded into memory at once); the merged ZIP is built under `storage/app/exports/tmp/` and deleted immediately after download (`php artisan exports:cleanup` is the safety net for anything left behind by an interrupted request, after `MERGED_EXPORT_TEMP_RETENTION_HOURS`). The maximum number of Datasets selectable in one merge is `MERGED_EXPORT_MAX_DATASETS` (default 50). A same-address record whose `source_hash`/`bytecode_hash` genuinely differs from the one already kept is never silently dropped — it's kept as a recorded conflict in `export_manifest.json` inside the ZIP.

**Contract metadata fields (balance/transaction count/creation date):** every contract row also carries `balance_wei` (a validated base-10 digit string, up to 78 digits — never a float or a fixed-precision DECIMAL column, so a uint256-sized balance never loses precision; ETH is derived at display time only via bcmath, never stored), `transaction_count`, and `creation_date_utc` — gathered by `collector/collect_etherscan.py` on every run and normalized (with legacy field-name aliases accepted) through the single `App\Support\ContractMetadataFields` helper used by every import path (live collection, ZIP re-import, and the backfill command below). They appear on the contract details page, in every CSV/JSON export (single-dataset and merged), and in a completed dataset's schema/datasheet (see below). `php artisan datasets:backfill-contract-metadata [--dataset=ID] [--dry-run] [--force]` fills these fields in for contracts collected before this feature existed, by re-reading each dataset's own local `dataset.json` — no network access, no Etherscan calls, and by default it only fills genuinely empty fields (`--force` is required to overwrite an existing value).

**Data Quality report:** a completed dataset's page has a "جودة البيانات" section — one schema-versioned `quality_report.json` (contract totals/Ready/Needs Review/duplicates, missing-value counts, category/compiler/license/verification distributions, and source/ABI/bytecode file integrity), built fresh from the database by `App\Services\QualityReportService` and written atomically. This replaced two previously-competing report shapes (the raw Python-collector statistics file and a separate simplified one from ZIP batch imports) with one writer used by both paths. Anyone can download the report; an active admin can regenerate it on demand.

**Dataset Schema, content Fingerprint, and Datasheet:** the same page's "التوثيق" section documents the dataset: `App\Services\DatasetSchemaService` is the single central field-schema definition (downloadable as `schema.json`), `App\Services\DatasetFingerprintService` computes a deterministic SHA-256 over every contract's identity-defining fields (never order- or timestamp-dependent — the same content always fingerprints identically), and `App\Services\DatasetDatasheetGenerator` renders a full "Datasheet for Dataset"-style Markdown document (methodology, composition, quality checks, limitations, license, and more) — generated fresh on every view/download, in English (the research-document convention this format follows), never a stale cached copy.

**Dataset Releases:** an active admin can publish a completed, verified dataset as a numbered release (strict `major.minor.patch` SemVer, e.g. `1.0.0`) from the same page's "الإصدارات" section. `App\Services\DatasetReleaseService` builds a self-contained ZIP (`contracts.csv`/`contracts.json`, the `contracts/` files, `datasheet.md`, `quality_report.json`, `verification_report.json`, `schema.json`, `release_manifest.json` with a SHA-256 checksum for every file it contains, `README.md`, `LICENSE`) under `storage/app/releases/`, reusing the existing export/quality/schema/datasheet services rather than a third export system. The build runs through the existing queue (`App\Jobs\BuildDatasetReleaseJob`, `WithoutOverlapping` per release) and never marks a release `released` until the ZIP is written, hashed, and test-opened successfully — any failure leaves the release `failed` (with a safe message; an admin can retry) and no partial package on disk. A dataset with a `released` release can never be permanently deleted.

**Queue worker status banner/card (real, read-only detection):** a banner (shared layout, signed-in users only) and a compact card on `/collect` show a `healthy`/`stopped`/`missing`/`unsupported`/`unknown` snapshot computed by `App\Services\QueueWorkerUiStatusService`, which actually queries the configured Windows Scheduled Task (`schtasks /Query /TN "<name>" /FO LIST /V`) or Linux Supervisor program (`supervisorctl status <name>`) — never a manually-set value, and never inferred from rows in the `jobs` table (a queued job proves nothing about whether a worker is consuming it). The task/program name is entirely config/env-driven (`config/queue_worker_ui.php`, `QUEUE_WORKER_WINDOWS_TASK_NAME` / `QUEUE_WORKER_SUPERVISOR_NAME`) and never taken from a request. All process execution goes through `App\Services\QueueWorkerCommandRunnerContract` (array-only arguments, a short ~3s timeout, no shell string concatenation, no `sudo`); the snapshot is cached 5-10s (`cache_ttl_seconds`) so rendering the banner/card/Dashboard chip on one page never runs the external command more than once. On Windows, a stopped-but-installed task shows a real "تشغيل Queue Worker" button (`POST /queue-worker/start`, auth + active-user + rate-limited, `schtasks /Run /TN "<name>"`) available to every active signed-in user; it re-verifies the status server-side before running (never restarts an already-running worker) and never surfaces raw command output to the user, only a safe translated reason. Linux never gets a start button — active admins see a copyable (never executed) `sudo supervisorctl start <name>` command instead. A host that is neither Windows nor a checkable Linux Supervisor environment (e.g. typical shared hosting) always reports `unsupported`, with a hint to configure Cron instead.

**Dashboard ("الرئيسية"):** the homepage after login (`/`, route `dashboard`, signed-in + active users only — `App\Http\Controllers\DashboardController` / `App\Services\DashboardService`) is a real, deliberately compact summary, never a replacement for the specialized pages: a system-status panel (Queue Worker via the existing `QueueWorkerUiStatusService`, Collector/Python via `CollectorService`, a safe `DB::select('select 1')` check, and `is_writable()` storage checks, shown as compact horizontal status chips rather than one card per service — every check is individually wrapped so one failure never 500s the page) next to a latest-operation panel, 5 KPI cards (contracts/datasets/import sessions/ready contracts, plus one "Exclusions" card merging duplicates and rejected — reusing the same trusted `Dataset` sum aggregates `ResultsController` already uses), a currently-running-operations panel that only takes space when something is genuinely running (`Dataset::genuinelyActive()` + `ImportSession::ACTIVE_STATUSES`) next to a recent-activity feed synthesized from existing timestamped records (no new Activity table — it spans the full row when nothing is running), the latest Dataset as one compact horizontal line with state-appropriate action buttons, 4 quick-action links (Collect/Import/Verify/Export — Results/Logs/Administration are not duplicated here since they already live in the sidebar), and a single contract-category/compiler/license breakdown card with mini bars per category. The Queue Worker banner shown elsewhere in the app collapses to a single short line on the Dashboard specifically (or disappears entirely when healthy/unknown), with the full explanation staying on `/collect`. The Results page kept its route name (`results.index`) but moved from `/` to `/results`; login and "already authenticated" redirects now point at `route('dashboard')` instead of the admin dashboard.

**Queue worker reliability (Windows):** `queue-worker.bat` (and `php artisan collector:windows-worker`, which generates it) wraps `queue:work --max-time=3600` in a `:loop`/`goto loop` — `--max-time` makes the worker exit cleanly every hour on purpose (so it always picks up new code), but a clean exit is not a Task Scheduler "failure", so `RestartOnFailure` alone never restarts it, and with only a `LogonTrigger` nothing else would either. The loop closes that gap: the worker restarts itself immediately, indefinitely, without depending on Task Scheduler's trigger granularity at all. A session stuck on `status=uploaded` almost always means this loop is missing on the deployed `queue-worker.bat` (or no worker is running at all) — check with `php artisan imports:doctor`, and an active admin can press "إعادة إرسال الفحص" (resend preview) on the session's page to redispatch its preview job without re-uploading the ZIP.

## Phase 2 — security analysis pipeline

A separate, optional layer on top of the dataset pipeline above — it never modifies a Phase 1 dataset, contract, or release.

**Analysis tools:** an active admin sees the known tool catalogue at **الإدارة → أدوات التحليل** (`/admin/analysis-tools`) — each tool's group, type, driver, configured timeout, and live-detected availability (`available`/`missing`/`misconfigured`/`unsupported`/`unknown`, checked on demand with a "فحص التوفر" button that only ever runs the tool's version command, never an analysis). A tool with no local installation simply shows as `missing` — nothing in the platform assumes every tool is present, and no tool is ever installed automatically. Executable paths and Docker images are configured once, server-side, and never accepted from a request. **Solhint** is the one exception that needs no admin-configured path at all: it ships as a pinned npm runtime dependency (see "Node.js / npm dependency (Solhint)" below) and is auto-detected from this project's own `node_modules/.bin/` the moment `npm ci`/`npm install` has been run — an admin-configured `executable_path` still overrides it when set, exactly like every other tool.

**Running an analysis:** a completed dataset's page has a "التحليل الأمني" section (admin-only) to start a run with one or more enabled tools against that dataset's own contracts, and to cancel/retry/resume an in-progress or partially-failed run. Every run executes in the background through the same Queue worker used for collection (see below) — never inside an HTTP request — and results build up automatically: raw findings → normalized findings (mapped to the SWC/DASP taxonomy) → agreement/conflict detection between tools → the Conflict Queue.

**Benchmark import (measuring tool accuracy):** an active admin can import a locally-prepared benchmark ZIP at **الإدارة → Benchmark Datasets** (`/admin/benchmarks`) — never downloaded automatically from the internet — and run any tool against it to get real, measured Precision/Recall/F1 per category, viewable at **التحقق من الأدوات** (`/tool-validation`, public).

**Conflict Queue and adjudication:** cases where tools disagree (or a whole tool-group disagrees with another) appear at **قائمة النزاعات** (`/conflict-queue`, public read access). A member granted the "reviewer" permission (toggled by an admin at **إدارة الأعضاء**) or any admin can assign items and record a decision with a written rationale; a final decision is never edited in place — reopening one requires admin permission and is always recorded as a supervisor override.

**Analysis Release (labeled dataset package):** once a dataset's analysis reaches a stable point, an admin can publish an **إصدار تحليلي** from the same dataset page (separate from, and never mixed with, a Phase 1 Dataset Release) — a checksummed ZIP containing the tool findings, normalized findings, final consensus labels, four research reports (tool accuracy, disagreement, audit execution, consensus labels), and documentation (datasheet, methodology, taxonomy mapping, schema). Download is public once a release is actually built; creating/retrying one is admin-only.

## Windows local deployment

Local development runs exactly as before, with no change required:

```
composer install
npm install && npm run build
php artisan migrate
php artisan collector:doctor
```

(Uses `php` from PATH. If your Windows PHP install isn't on PATH, either add it or call the full path to your own `php.exe` instead.)

The queue worker runs via `queue-worker.bat` (already present at the project root) registered as a **local, per-machine** Windows Task Scheduler job — Task Scheduler is not part of the deployable project and is not reconfigured by any script here; it must be set up again on each Windows machine that needs it. To regenerate `queue-worker.bat` itself from this machine's real PHP path instead of hand-editing it:

```
php artisan collector:windows-worker
```

This refuses to overwrite an existing `queue-worker.bat` unless you pass `--force` (so it never silently changes the file the current Task Scheduler job depends on).

### Node.js / npm dependency (Solhint)

**`git clone` alone never installs anything** — `node_modules/` is deliberately untracked (`.gitignore`), exactly like `vendor/`. After cloning, `composer install` gets the PHP dependencies and `npm ci` (or `npm install`, see below) gets the Node ones — including **Solhint**, one of Phase 2's analysis tools, which is declared as a normal, exact-pinned **runtime** dependency in `package.json`'s `"dependencies"` (not `"devDependencies"` — it is needed to actually run a lint pass, not just to build frontend assets):

```
npm ci
```

`npm ci` installs the *exact* versions recorded in `package-lock.json` (deleting and reinstalling `node_modules/` from scratch) — the reproducible choice for a fresh clone or a deployment, since it can never silently drift to a newer version within a `^`/`~` range the way `npm install` can for the `^`-ranged `devDependencies` above it. `npm install` (used in the four-line Windows quick-start above) still works for day-to-day local development and will not change Solhint's version either, since it is pinned with no range (`"solhint": "6.2.3"`, no `^`/`~`) — `npm ci` is only the stronger guarantee for a clean/CI/production install.

Once installed, Solhint is auto-detected with no extra configuration: `App\Services\Analysis\AnalysisToolRegistry::resolvedExecutablePath()` looks for `node_modules/.bin/solhint.cmd` on Windows or `node_modules/.bin/solhint` on Linux/macOS, built from Laravel's own `base_path()` (never a hard-coded drive letter or project path), so the exact same code works on a Windows Laragon checkout and an Ubuntu server alike. An admin-configured `executable_path` in **الإدارة → أدوات التحليل** always takes precedence over this auto-detection when set (e.g. to point at a system-wide install instead) — the two are never mixed mid-run: whichever one the "فحص التوفر" availability check resolves is exactly the one a queued analysis run will actually invoke. `node_modules/` itself is never uploaded to the repository or a release ZIP — running `npm ci` after `git clone` (or after `git pull` when `package-lock.json` changed) is always required, on every machine.

Installing the npm package itself never touches the database. A separate, optional step — `php artisan db:seed --class=SolhintTaxonomyMappingSeeder` — adds a small, conservative set of SWC taxonomy mappings for six well-known Solhint security rule IDs (`reentrancy`→SWC-107, `avoid-tx-origin`→SWC-115, `not-rely-on-time`→SWC-116, `not-rely-on-block-hash`→SWC-120, `check-send-result`→SWC-104, `compiler-version`→SWC-102), so those specific findings show up normalized/categorized instead of "unmapped" in the Conflict Queue and reports. It is idempotent (`firstOrCreate`, safe to run more than once) and purely additive — it never runs automatically as part of `npm ci`, `composer install`, or either deploy script, and skipping it never breaks anything; Solhint still runs and its raw findings are still stored either way, just without that specific SWC categorization until an admin chooses to run it.

## Ubuntu production deployment

Target stack: Ubuntu + CyberPanel + OpenLiteSpeed, PHP CLI typically at `/usr/local/lsws/lsphp83/bin/php`. All commands below are run from the project root on the server (or point `--project-path` at it).

### First server bootstrap

One command does everything from `composer install` through generating (and, as root, installing) the Supervisor-managed queue worker:

```
deploy/bootstrap-ubuntu.sh --project-path /path/to/SmartContractCollector --site-user <linux-user> --php-bin /usr/local/lsws/lsphp83/bin/php
```

It is idempotent — safe to run again (it never duplicates a Supervisor program or corrupts an existing config). It runs, in order: OS check → composer install → `npm ci` + `npm run build` (skipped with a clear message if Node isn't installed) → `migrate --force` → `optimize:clear` → storage directories/permissions (no `chmod 777`) → Python venv + `collector/requirements.txt` install → `collector:doctor` → generate the Supervisor config (`deploy/generated/smart-contract-collector-worker.conf`). `npm ci` already installs Solhint (a pinned runtime dependency — see "Node.js / npm dependency (Solhint)" above) along with the frontend build tooling; no separate install step is needed. If Node/npm genuinely is not available on the server, this step is skipped with a clear warning and the deploy continues — Solhint then simply shows as not configured/available on **الإدارة → أدوات التحليل** until Node is installed and this script (or `npm ci` directly) is run again; the application itself never fails to boot because of it.

**Root is only required for the last step** (installing the generated config into `/etc/supervisor/conf.d/`). If you run the script as a non-root deploy user, everything else still completes, and the script prints the exact single command to run as root to finish:

```
sudo cp deploy/generated/smart-contract-collector-worker.conf /etc/supervisor/conf.d/smart-contract-collector-worker.conf && sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl restart smart-contract-collector-worker:*
```

No route, controller, or artisan command in this project ever runs `sudo` or installs a system service on its own — installing the Supervisor program is always this one explicit, separate root step.

### Subsequent updates

For every later deployment (code already bootstrapped once) — does **not** reinstall Supervisor:

```
deploy/update-ubuntu.sh --project-path /path/to/SmartContractCollector --php-bin /usr/local/lsws/lsphp83/bin/php
```

Runs: `composer install --no-dev --optimize-autoloader` → `npm ci && npm run build` (if Node is available) → `migrate --force` → `optimize:clear` → `queue:restart` → Supervisor status → `collector:doctor` (exits non-zero if any check fails, so it fails a deploy pipeline loudly instead of silently).

### Queue status and restart

```
php artisan queue:restart          # graceful — current job finishes, worker restarts
sudo supervisorctl status smart-contract-collector-worker:*
sudo supervisorctl restart smart-contract-collector-worker:*
tail -f storage/logs/queue-worker.log
```

### Troubleshooting

Start with the one command that checks everything without collecting anything:

```
php artisan collector:doctor
```

| Symptom | Likely cause | Fix |
|---|---|---|
| `collector:doctor` fails "Python executable" | No Python installed, or not on PATH | Install Python 3, or set `COLLECTOR_PYTHON` in `.env`, or run `deploy/install-collector-dependencies.sh` (creates a project-local venv the detector prefers automatically) |
| Fails "Python \"requests\" module" | `requests` not installed for *that* interpreter | `deploy/install-collector-dependencies.sh` (Ubuntu), or `python -m pip install -r collector/requirements.txt` for the interpreter shown by `collector:doctor` |
| Fails "QUEUE_CONNECTION" | `.env` has `QUEUE_CONNECTION=sync` (or unset) | Set `QUEUE_CONNECTION=database` in `.env` — collection runs in the background via the queue worker |
| A dataset stays stuck on "queued"/"collecting" | No queue worker is actually running | Windows: check the Task Scheduler job is enabled and `queue-worker.bat` runs. Ubuntu: `sudo supervisorctl status smart-contract-collector-worker:*`; if missing, finish the root step printed by `deploy/bootstrap-ubuntu.sh` |
| An import session stays stuck on "uploaded" (queue wait) *even though the worker is running* | A job died on a transient `database is locked` before ever reaching a status the old `failed()` guard checked for | Run `php artisan imports:doctor`; check `storage/logs/laravel.log` for `database is locked`. Fixed at the root by `busy_timeout`/`journal_mode` in `config/database.php` (`DB_BUSY_TIMEOUT`/`DB_JOURNAL_MODE`/`DB_SYNCHRONOUS`) plus a widened `failed()` guard on both import jobs — see `docs/PROGRESS_LOG.md` entry #53. An admin can press "إعادة إرسال الفحص" on the stuck session to retry without re-uploading |
| Fails a "Writable: ..." check | Wrong ownership/permissions on `storage/` or `bootstrap/cache/` | `chown -R <site-user> storage bootstrap/cache && chmod -R 775 storage bootstrap/cache` — never `chmod 777` |
| Fails "PHP ZipArchive extension" | `php-zip` not installed (breaks `/export` ZIP downloads) | `apt install php8.3-zip` (or your lsphp equivalent) and restart PHP |
| Supervisor config has the wrong PHP path | `collector:supervisor-config` was run on the wrong machine or with the wrong `--php-bin` | Re-run `deploy/bootstrap-ubuntu.sh --php-bin /path/to/real/php` on the actual server |

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
