# خريطة المشروع — Smart Contract Collector
## PROJECT_MAP.md

**مثال على مسار التثبيت (Windows):** `cd SmartContractCollector` — المشروع قابل للتثبيت في أي مسار على أي جهاز؛ لا يعتمد الكود على مسار ثابت (انظر `docs/PROJECT_PLAN.md` قسم 0.3).
**تاريخ الإنشاء:** 2026-08-06
**الغرض:** خريطة فعلية للمكونات (Routes / Controllers / Models / Jobs / Services / Views / Migrations / Python Collector / Queue / Analysis Tools / Benchmarks) — مرجع.Orientation للفريق لمعرفة ما هو مبرمج فعليًا لا ما هو مخطط له. تُحدّث هذه الخريطة مع كل تغيير برمجي لاحق في مكوناتها.

> الخريطة توثّق **الموجود** على القرص فقط. لا تعني الحصر أن المكوّن مكتمل الوظيفة — راجع `docs/AUDIT_REPORT_2026-07-31.md` و`docs/PROGRESS_LOG.md` للحالة الفعلية لكل جزء.

---

## 0. إحصاءات سريعة (آخر تحديث: 2026-08-06)

| المكوّن | العدد |
|---------|------|
| Models | 27 |
| Controllers (شامل Admin) | 30 |
| Jobs | 8 |
| Services (شامل Analysis، Imports، QueueWorker) | 51 |
| Console Commands | 8 |
| Migrations | 42 |
| Middleware | 2 |
| Rules | 1 |
| Support (Helpers) | 6 |
| Config files | 15 |
| Providers | 1 |
| Blade views | 43 |
| Feature tests | 56 |
| Unit tests | 4 |
| Tests/Support (Fakes) | 2 |
| Python collector scripts | 1 (`collect_etherscan.py`) |
| Lang files | 3 (`ar/app.php`, `en/app.php`, `ar/validation.php`) |
| Factories | 1 |
| Seeders | 1 |

---

## 1. الهيكل العام للمشروع

```
SmartContractCollector/
├── app/                       # كود Laravel
│   ├── Console/Commands/      # 8 أوامر Artisan
│   ├── Http/                  # Controllers, Middleware
│   ├── Jobs/                  # 8 Jobs (Collector, Import, Analysis)
│   ├── Models/                # 27 Eloquent Models
│   ├── Providers/             # AppServiceProvider (rate limiters + View composers)
│   ├── Rules/                 # PasswordPolicy
│   ├── Services/              # 51 Service (Collector, Imports, Analysis, QueueWorker, ...)
│   └── Support/               # 6 Helper (Path helpers, AtomicFile, ...)
├── bootstrap/app.php          # Application bootstrap (Middleware registration)
├── collector/                 # Python Collector
│   ├── collect_etherscan.py  # السكربت الرئيسي للجمع من Etherscan API V2
│   ├── requirements.txt
│   └── tests/                 # اختبارات Python
├── config/                    # 15 ملف إعداد
├── database/
│   ├── database.sqlite        # (لا يُرفع إلى Git — انظر .gitignore)
│   ├── factories/             # 1
│   ├── migrations/            # 42 ملف Migration
│   └── seeders/               # 1
├── deploy/                    # سكربتات مساعدة للنشر
├── docs/                      # التوثائق
├── lang/
│   ├── ar/                    # app.php + validation.php
│   └── en/                    # app.php
├── public/                    # Document Root
├── resources/
│   ├── css/app.css            # أنماط مخصصة فوق Tailwind
│   ├── js/app.js              # JS بسيط (قائمة جانبية للجوال)
│   └── views/                 # 43 ملف Blade
├── routes/
│   ├── web.php                # 334 سطر — جميع المسارات
│   └── console.php            # أمر واحد افتراضي (inspire) فقط
├── storage/
│   ├── app/datasets/          # نتائج الجمع (لا تُرفع — انظر .gitignore)
│   ├── app/import-sessions/  # ملفات الاستيراد المؤقتة
│   ├── app/dataset-releases/ # حزم الإصدارات المبنية
│   ├── app/analysis-releases/ # حزم إصدارات التحليل
│   ├── app/merged-exports/   # ZIP مدمج للتصدير (مؤقت)
│   ├── app/queue-worker/     # سكربتات Queue Worker (run-worker.bat...)
│   ├── framework/            # Cache/Sessions/Views (Laravel runtime)
│   └── logs/                 # laravel.log (لا يُرفع)
├── tests/
│   ├── Feature/               # 56 اختبار ميزة
│   ├── Unit/                  # 4 اختبارات وحدة
│   └── Support/               # Fakes (FakeAnalysisCommandRunner, FakeQueueWorkerCommandRunner)
├── .env.example               # قالب الإعدادات (لا يحوي أسرارًا)
├── .gitignore                 # حماية الاتساق
├── composer.json               # laravel/framework ^12.0 — لا حزم خارجية أخرى
├── package.json + vite.config.js
└── README.md                  # (لا يزال Laravel افتراضيًا — يُحدّث في المرحلة J)
```

---

## 2. المسارات (Routes)

المصدر الوحيد: `routes/web.php` (334 سطرًا). كل المسارات مسجّلة عبر أسماء (`->name('...')`) — يستخدم `route()` و`asset()` دائمًا في الـViews (انظر قاعدة المسارات في `docs/PROJECT_PLAN.md` قسم 6).

| المجموعة | الطريقة | المسار | الاسم | الصلاحية |
|----------|--------|--------|------|---------|
| لوحة التحكم | GET | `/` | `dashboard` | `auth` |
| النتائج | GET | `/results` | `results.index` | عام |
| العقود | GET | `/contracts/{contract}` | `contracts.show` | عام |
| تنزيل مصدر | GET | `/contracts/{contract}/source/{index}` | `contracts.source.download` | عام (numeric index only) |
| تنزيل ABI | GET | `/contracts/{contract}/abi` | `contracts.abi.download` | عام |
| تنزيل Bytecode | GET | `/contracts/{contract}/bytecode` | `contracts.bytecode.download` | عام |
| الجمع | GET/POST | `/collect`, `/collect/{dataset}...` | `collect.*` | عام حاليًا (خارج نطاق المرحلة A) |
| تقرير الجودة | GET | `/collect/{dataset}/quality-report` | `quality-report.download` | عام |
| المخطط والـDatasheet | GET | `/collect/{dataset}/schema.json`, `/datasheet` | `dataset.schema.download`, `dataset.datasheet.download` | عام |
| إصدارات الـDataset | GET | `/dataset-releases/{release}/download` | `dataset-releases.download` | عام |
| إصدارات التحليل | GET | `/analysis-releases/{release}/download` | `analysis-releases.download` | عام |
| الاستيراد | POST/GET | `/import-sessions/...` | `import-sessions.*` | عام (`throttle:import-session-upload` على الرفع) |
| التحقق | GET | `/verify`, `/verify/{dataset}` | `verify.index`, `verify.show` | عام |
| التحققق من الأدوات | GET | `/tool-validation`, `/tool-validation/{benchmarkDataset}`, `/tool-validation-reports/{report}/download.{csv,json}` | `tool-validation.*` | عام |
| حالة/نتائج Run واحد | GET | `/analysis-runs/{run}` | `analysis-runs.show` | عام |
| خرج خام لعقد | GET | `/analysis-contract-runs/{contractRun}/raw` | `analysis-contract-runs.download-raw` | عام |
| نتائج التحليل | GET | `/analysis-results`, `/analysis-results/export.{csv,json}` | `analysis-results.*` | عام |
| قائمة النزاعات | GET | `/conflict-queue`, `/conflict-queue/{item}` | `conflict-queue.index`, `.show` | عام |
| تعيين/فصل نزاع | POST | `/conflict-queue/{item}/assign`, `/adjudicate` | `conflict-queue.assign`, `.adjudicate` | `auth` + `throttle:conflict-queue-adjudicate` |
| التصدير | GET/POST | `/export`, `/export/{dataset}/{csv\|json\|zip}`, `/export/merged/...` | `export.*` | عام (merge مُقنّن)التصدير المدمج: `throttle:merged-export` |
| السجلات | GET | `/logs` | `logs.index` | عام |
| الحساب | GET/PUT | `/account`, `/account/profile`, `/account/password` | `account.*` | `auth` |
| تشغيل Queue Worker | POST | `/queue-worker/start`, `/queue-worker/install` | `queue-worker.*` | `auth` + throttle مخصص |
| لوحة الأدمن | GET | `/admin`, `/admin/settings`, `/admin/members`, `/admin/analysis-tools`, `/admin/benchmarks` | `admin.*` | `admin` |
| إدارة الأعضاء | PUT/POST | `/admin/members/{user}/*` | `admin.members.*` | `admin` |
| روابط الانضمام | POST | `/admin/members/join-link`, `/join/{token}` | `admin.members.join-link.*`, `join.*` | انظر Routes (join مع throttle منفصل) |
| حذف Dataset (نهائي) | DELETE | `/admin/datasets/{dataset}` | `admin.datasets.destroy` | `admin` |
| حذف ImportSession | DELETE | `/admin/import-sessions/{importSession}` | `admin.import-sessions.destroy` | `admin` |
| إعادة إرسال Preview | POST | `/admin/import-sessions/{importSession}/resend-preview` | `admin.import-sessions.resend-preview` | `admin` |
| تحليل أداة فردي | POST | `/admin/analysis-tools/{tool}/check` | `admin.analysis-tools.check` | `admin` |
| تثبيت أداة تحليل (D2 — Slither فقط) | POST | `/admin/analysis-tools/{tool}/install` | `admin.analysis-tools.install` | `admin` + `throttle:analysis-tool-install` |
| حالة تثبيت أداة (قراءة فقط) | GET | `/admin/analysis-tools/{tool}/install-status` | `admin.analysis-tools.install-status` | `admin` |
| استيراد Benchmark | POST | `/admin/benchmarks`, `/admin/benchmarks/{bd}/validate` | `admin.benchmarks.*` | `admin` + throttle |
| بدء/إلغاء/إعادة/استئناف تحليل | POST | `/collect/{dataset}/analysis-runs`, `/analysis-runs/{run}/{cancel\|retry\|resume}` | `dataset-analysis.*` | `admin` + throttle |
| تحليل عقد واحد ("تحليل العقد") | GET/POST | `/contracts/{contract}/analyze` | `admin.contract-analysis.create`, `.store` | `admin` + `throttle:analysis-run-start` |
| إعادة توليد Quality Report | POST | `/admin/datasets/{dataset}/quality-report/regenerate` | `admin.datasets.quality-report.regenerate` | `admin` |
| إصدارات Dataset (create/retry) | POST | `/collect/{dataset}/releases`, `/dataset-releases/{release}/retry` | `dataset-releases.store`, `.retry` | `admin` + throttle |
| إصدارات التحليل (create/retry) | POST | `/collect/{dataset}/analysis-releases`, `/analysis-releases/{release}/retry` | `analysis-releases.*` | `admin` + throttle |
| تبديل اللغة | GET | `/language/{locale}` | `language.switch` | عام (`ar`/`en` فقط؛ غير ذلك 404) |
| تسجيل الدخول/الخروج | GET/POST | `/login`, `/logout` | `login.*`, `logout` | guest / auth |
| حول | GET | `/about` | `about.index` | عام |

### ملاحظة أمان موثّقة في `AUDIT_REPORT_2026-07-31.md` (قسم و، 4):
> مسارات `/collect/*` و`/logs` لا تقع حاليًا تحت أي Middleware صلاحيات. العنوان كما هو خارج نطاق المرحلة A، وسيُعالج لاحقًا في المراحل D أو حينها.

---

## 3. Controllers

المسار: `app/Http/Controllers/`

### Top-level (15)
- `CollectorController.php` — Dataset CRUD، start/cancel/status، show (الأكبر)
- `ResultsController.php` — صفحة `/results`
- `ContractController.php` — تفاصيل العقد + تنزيل source/abi/bytecode
- `QualityReportController.php` — تنزيل/إعادة توليد quality_report.json
- `DatasetDocumentationController.php` — schema.json + datasheet.md
- `DatasetReleaseController.php` — إنشاء/إعادة/تنزيل إصدار Dataset
- `AnalysisReleaseController.php` — نفسه لإصدار التحليل
- `VerificationController.php` — `/verify`
- `ExportController.php` + `MergedExportController.php` — `/export` + الدمج
- `ImportSessionController.php` — استيراد ZIP دفعات
- `LogsController.php` — السجلات
- `QueueWorkerController.php` — تشغيل/تثبيت Queue Worker على Windows
- `ToolValidationController.php` — `/tool-validation` (ملخص Benchmarks ومقارنة أحدث Precision/Recall/F1 لكل أداة)
- `ConflictQueueController.php` — ملخص النزاعات وفلاترها + عرض الأدلة + assign/adjudicate
- `AnalysisResultsController.php` — نتائج التحليل: ملخص عقدي افتراضي + تبويب النتائج الأمنية المطبّعة الحالية + تصديرها
- `AnalysisRunController.php` — حالة/نتائج Run واحد (`show`، عام) + خرج خام
- `DashboardController.php` — الصفحة الرئيسية البحثية بعد الدخول (المؤشرات، تغطية الأدوات، الخطورة، الفئات، وحالة التشغيل الثانوية)
- `AccountController.php` — الحساب الشخصي
- `JoinController.php` — رابط الانضمام بالـToken
- `Auth/LoginController.php` — تسجيل الدخول

### Admin (تحت `Admin/`) — 9
- `DashboardController.php` — لوحة الأدمن
- `DatasetsController.php` — الحذف النهائي للمجموعات
- `SettingsController.php` — إعدادات النظام (Python, collector_path, etherscan key)
- `MembersController.php` — الأعضاء + روابط الانضمام
- `ImportSessionsController.php` — حذف/إعادة إرسال Preview
- `AnalysisToolsController.php` — قائمة الأدوات + فحص التوفر + (D2) تثبيت Slither التلقائي عبر Queue + قراءة حالة التثبيت
- `BenchmarkDatasetsController.php` — استيراد Benchmark + تشغيل تحقق
- `DatasetAnalysisController.php` — بدء/إلغاء/إعادة/استئناف تحليل Dataset (كامل)
- `ContractAnalysisController.php` — "تحليل العقد": بدء تحليل عقد واحد فقط (`create`/`store`)، يعيد استخدام `AnalysisRunService::createRun()`'s `$onlyContract`

### Controller مجرد
- `Controller.php` (يرجع لـ Laravel base)

---

## 4. Models (27)

المسار: `app/Models/`

| النموذج | الجدول | يربط |
|--------|-------|-----|
| `User` | users | hasMany Dataset, TeamJoinLink |
| `TeamJoinLink` | team_join_links | belongTo User |
| `SystemSetting` | system_settings | ( settings الكلية) |
| `Dataset` | datasets | hasMany Contract + ImportSession belongTo |
| `Contract` | contracts | belongTo Dataset |
| `NetworkStartPoint` | network_start_points | بداية المسح |
| `ImportSession` | import_sessions | hasMany ImportSessionContract + Events, belongTo Dataset |
| `ImportSessionContract` | import_session_contracts | belongTo ImportSession |
| `ImportSessionEvent` | import_session_events | belongTo ImportSession (audit trail) |
| `MergedExport` | merged_exports | سجل عمليات الدمج |
| `DatasetRelease` | dataset_releases | belongTo Dataset |
| `DatasetExport` | dataset_exports | سجل عمليات التصدير المفردة |
| `AnalysisTool` | analysis_tools | (Slither/SmartCheck/Solhint/Mythril/Securify/ConFuzzius) |
| `AnalysisRun` | analysis_runs | belongTo Dataset, hasMany AnalysisContractRun |
| `AnalysisContractRun` | analysis_contract_runs | belongTo AnalysisRun + Contract + Tool, hasMany ToolFindingRaw |
| `ToolFindingRaw` | tool_findings_raw | belongTo AnalysisContractRun + Tool |
| `NormalizedFinding` | normalized_findings | belongTo AnalysisContractRun + Tool + TaxonomyMapping |
| `TaxonomyMapping` | taxonomy_mappings | (SWC/DASP mapping table) |
| `AgreementRecord` | agreement_records | per-contract-run inter-tool agreement |
| `ConflictQueueItem` | conflict_queue_items | النزاعات المفتوحة |
| `Adjudication` | adjudications | قرار المراجع على نزاع |
| `ConsensusLabel` | consensus_labels | الـLabel النهائي بعد الفصل |
| `BenchmarkDataset` | benchmark_datasets | hasMany BenchmarkContract |
| `BenchmarkContract` | benchmark_contracts | belongTo BenchmarkDataset + Contract |
| `BenchmarkLabel` | benchmark_labels | Ground truth per contract |
| `ToolValidationReport` | tool_validation_reports | نتائج التحقق من الأداة |
| `AnalysisRelease` | analysis_releases | إصدار نهائي للتحليل |

---

## 5. Jobs (9)

المسار: `app/Jobs/`

| Job | يُطلق عبر | يفعل |
|-----|-------|-----|
| `RunCollectorJob` | CollectorController::start() | تشغيل Python، قراءة state.json، تحديث الدالة من القرص |
| `BuildDatasetReleaseJob` | DatasetReleaseController::store() | بناء ZIP النسخة النهائية |
| `PreviewDatasetImportJob` | ImportSessionController::store() | فحص ZIP + تصنيف العقود قبل الاستيراد |
| `ImportDatasetBatchJob` | startBatch/importAll | استيراد دفعة عقود واحدة |
| `Analysis\DispatchAnalysisRunJob` | DatasetAnalysisController::store() | تجهيز run + إرسال sub-jobs |
| `Analysis\AnalyzeContractWithToolJob` | DispatchAnalysisRunJob | تشغيل أداة واحدة على عقد واحد |
| `Analysis\FinalizeAnalysisRunJob` | كلما اكتملت sub-jobs | حساب Agreement + Conflict Queue |
| `Analysis\BuildAnalysisReleaseJob` | AnalysisReleaseController::store() | بناء ZIP إصدار التحليل |
| `Analysis\InstallAnalysisToolJob` (D2) | AnalysisToolsController::install() | تثبيت أداة واحدة (Slither فقط حاليًا) خلفيًا عبر `AnalysisToolInstaller`، بقفل `Cache::lock()` يمنع تثبيتين متزامنين لنفس الأداة |

---

## 6. Services (51)

المسار: `app/Services/`. مرتبة حسب المجلد:

### Top-level (20)
- `CollectorService.php` — ربط Laravel ↔ Python (Symfony Process)
- `CollectorStartPointService.php` — إدارة نقطة بداية المسح
- `PythonInterpreterDetector.php` — اكتشاف Python تلقائيًا من PATH
- `QueueWorkerUiStatusService.php` — كشف حقيقي على Windows Scheduled Task / Linux Supervisor
- `QueueWorkerInstaller.php` — تثبيت Scheduled Task على Windows
- `QueueWorkerPhpCliDetector.php` — اكتشاف php.exe (لم يستهلك PHP_BINARY على Apache)
- `QueueWorkerCommandRunner.php` / `QueueWorkerCommandResult.php` / `Contract*` (4) — seam للـDI قابل للـfake
- `QueueWorkerPhpCliNotFoundException.php` — استثناء
- `ContractFileService.php` — تنظيم ملفات المصدر داخل Contract
- `ContractImportService.php` — استيراد عقد داخل Dataset
- `DatasetDeletionService.php` — الحذف النهائي الآمن (Path Traversal guard)
- `DatasetReleaseService.php` — بناء الإصدار
- `DatasetFingerprintService.php` — Fingerprint قابل للتكرار للإصدار
- `DatasetSchemaService.php` — توليد schema.json
- `DatasetDatasheetGenerator.php` — توليد datasheet.md
- `ExportService.php` — تصدير CSV/JSON/ZIP لإصدار Dataset
- `MergedExportService.php` / `MergedExportZipBuilder.php` — الدمج
- `QualityReportService.php` — كتابة quality_report.json (atomic)
- `SystemSettingsService.php` — تخزين encrypted للإعدادات السرية
- `VerificationReportService.php` — التحقق من شروط الجاهزية
- `DashboardService.php` — تجميع بيانات الصفحة الرئيسية، بما فيها أحدث نتيجة حالية لكل (عقد، أداة) دون تضخيم إعادة التشغيل

### Analysis/ (20)
- `AnalysisToolRegistry.php` — المنصة الوحيدة لتعريف الأدوات (Slither, SmartCheck, Solhint, Mythril, Securify, ConFuzzius)
- `AnalysisToolInstaller.php` + `AnalysisToolInstallerContract.php` + `AnalysisToolInstallOutcome.php` (D2) — تثبيت تلقائي حقيقي بنقرة واحدة، Slither فقط حاليًا: اكتشاف بيئة Python/pip، `pip install --user`، اكتشاف مسار التنفيذي، والتحقق النهائي بـ`slither --version` — عبر `AnalysisCommandRunnerContract` فقط (بلا shell، بلا sudo)
- `AnalysisToolInstallFailureRecorder.php` (D2) — نقل حالة تثبيت نشطة (pending/installing/verifying) إلى failed بأمان فقط، مع إعادة قراءة الأداة (fresh) والتحقق أنها لا تزال في حالة نشطة قبل الكتابة، وإعادة محاولة الكتابة نفسها 3 مرات (backoff قصير) لتحمّل قفل SQLite عابر دون تكرار لا نهائي — يستخدمها كلٌّ من `InstallAnalysisToolJob::failed()` و`AnalysisToolInstallStateRecovery`
- `AnalysisToolInstallStateRecovery.php` (D2) — شبكة أمان ثانية تعمل عند القراءة فقط (بلا Cron/جدولة): تحوّل حالة تثبيت نشطة عالقة إلى failed (برمز `stale_no_active_job`) فقط إن تجاوز عمرها 900 ثانية **و** لم يعد لها صف في `jobs` table (لا Queued ولا Reserved) — انظر تفاصيل الحادثة والإصلاح في `PROGRESS_LOG.md` إدخال #88
- `AnalysisRunService.php` — orchestrator لتحليل Dataset كامل
- `AnalysisResultsService.php` — إسقاط صفحة النتائج: أحدث تنفيذ حالي لكل (عقد، أداة)، التغطية والحالات والنتائج المطبّعة دون تكرار المحاولات التاريخية
- `AnalysisReportService.php` — توليد تقرير التحليل
- `AnalysisReleaseService.php` — بناء إصدار التحليل
- `AnalysisReleaseFingerprintService.php` — fingerprint لإصدار التحليل
- `AnalysisCommandRunner.php` + `Contract` + `Result` — seam للـDI
- `AgreementRecordService.php` — بناء سجلات Agreement بين الأدوات
- `AgreementMetricService.php` — حساب Precision/Recall/F1 per tool
- `AdjudicationService.php` — فصل النزاعات يدويًا
- `ConsensusLabelService.php` — بناء Label نهائي بعد الفصل
- `ConsensusDatasetExportService.php` — تصدير إصدار بـLabels إجماعية
- `BenchmarkImportService.php` — استيراد Benchmark محليًا
- `FindingNormalizationService.php` — تطبيع النتائج الخام
- `ToolRawOutputParser.php` — تف breakup خرج JSON/CSV من الأداة
- `ToolValidationMetricService.php` — مقاييس التحقق من الأداة

### Imports/ (10)
- `DatasetBatchPopulator.php` — تحويل ImportSession → Contracts
- `ImportSessionBatchService.php` — تنفيذ دفعة واحدة
- `ImportSessionClassifier.php` — تصنيف العقود من ZIP
- `ImportSessionPreviewService.php` — معاينة قبل الاستيراد
- `ImportSessionProgressService.php` — تتبع التقدم (Timeline)
- `ImportSessionReportWriter.php` — كتابة تقرير الجلسة
- `ContractFileDiscovery.php` — اكتشاف .sol / abi / bytecode داخل ZIP
- `DatasetZipInspector.php` — فحص ZIP قبل الاستخراج (zip-bomb guard)
- `ImportRecordCollector.php` — تجميع سجلات الاستيراد
- `GlobalContractDuplicateIndex.php` — فهرس فريد للعقود المكررة

---

## 7. Console Commands (8)

المسار: `app/Console/Commands/`

| الأمر | الـSignature | الغرض |
|-----|--------|-----|
| `CreateAdminUser` | `admin:create` | إنشاء/ترقية حساب أدمن (secret password input) |
| `CollectorDoctor` | `collector:doctor` | فحص جاهزية Collective + Queue (read-only) |
| `CollectorWindowsWorker` | `collector:windows-worker` | تشغيل Queue Worker على Windows (helper) |
| `CollectorSupervisorConfig` | `collector:supervisor-config` | توليد إعداد Supervisor لـLinux |
| `BackfillContractMetadata` | `datasets:backfill-contract-metadata` | إعادة تعبئة بيانات وصفية للعقود القديمة |
| `ExportsCleanup` | `exports:cleanup` | تنظيف ZIP المؤقتة من `merged-exports` |
| `ImportsCleanup` | `imports:cleanup` | تنظيف ZIP المؤقتة من `import-sessions` |
| `ImportsDoctor` | `imports:doctor` | فحص جاهزية الاستيراد |

`routes/console.php` يحتوي فقط أمر `inspire` الافتراضي — كل الأوامر مسجّلة عبر `$signature` في الـCommands أنفسها (Laravel 12 auto-discovery).

---

## 8. Migrations (42)

المسار: `database/migrations/` — مرتبة زمنيًا:

### Laravel内核 (3)
- `0001_01_01_000000_create_users_table.php`
- `0001_01_01_000001_create_cache_table.php`
- `0001_01_01_000002_create_jobs_table.php` (jobs + failed_jobs)

### Phase 0-1 — الجمع الأساسي (5)
- `2026_07_30_133720_create_datasets_table.php`
- `2026_07_30_134235_create_contracts_table.php`
- `2026_07_30_160100_add_progress_fields_to_datasets_table.php`
- `2026_07_30_180100_add_is_admin_to_users_table.php`
- `2026_07_30_180200_create_system_settings_table.php`

### العضويات والروابط (3)
- `2026_07_31_140800_add_role_to_users_table.php`
- `2026_07_31_150000_add_is_active_to_users_table.php`
- `2026_07_31_150100_create_team_join_links_table.php`

### العقود والبحث (3)
- `2026_08_01_000000_add_unique_dataset_address_index_to_contracts_table.php`
- `2026_08_01_000001_add_search_indexes_to_contracts_table.php`
- **`2026_08_01_000001_create_dataset_exports_table.php`** ⚠️ *تواريخ متطابقة مع ما سبق، أسماء مختلفة — لا تعارض في Laravel لكن تستحق المتابعة*

### نقاط البداية (2)
- `2026_08_02_000000_add_start_point_fields_to_datasets_table.php`
- `2026_08_02_000001_create_network_start_points_table.php`

### الاستيراد (6)
- `2026_08_03_000000_create_import_sessions_table.php`
- `2026_08_03_000001_create_import_session_contracts_table.php`
- `2026_08_03_000002_add_import_session_fields_to_datasets_table.php`
- `2026_08_03_000003_add_preview_timestamps_to_import_sessions_table.php`
- `2026_08_03_000004_create_import_session_events_table.php`
- `2026_08_03_000005_create_merged_exports_table.php`

### أ Walters العقد (2)
- `2026_08_04_000000_add_metadata_fields_to_contracts_table.php`
- `2026_08_04_000001_create_dataset_releases_table.php`
- `2026_08_04_000002_add_proxy_metadata_fields_to_contracts_table.php`

### التحليل — Batch 1 (4)
- `2026_08_05_000000_create_analysis_tools_table.php`
- `2026_08_05_000001_create_analysis_runs_table.php`
- `2026_08_05_000002_create_analysis_contract_runs_table.php`
- `2026_08_05_000003_create_tool_findings_raw_table.php`

### Benchmarks + التحقق (4)
- `2026_08_05_100000_create_benchmark_datasets_table.php`
- `2026_08_05_100001_create_benchmark_contracts_table.php`
- `2026_08_05_100002_create_benchmark_labels_table.php`
- `2026_08_05_100003_add_benchmark_targets_to_analysis_tables.php`
- `2026_08_05_100004_create_tool_validation_reports_table.php`

### التحليل — Batch 4-7 (5)
- `2026_08_07_000000_create_taxonomy_mappings_table.php`
- `2026_08_07_000001_create_normalized_findings_table.php`
- `2026_08_08_000000_create_agreement_records_table.php`
- `2026_08_08_000001_create_conflict_queue_items_table.php`
- `2026_08_09_000000_create_adjudications_table.php`
- `2026_08_09_000001_create_consensus_labels_table.php`
- `2026_08_09_000002_add_is_reviewer_to_users_table.php`
- `2026_08_10_000000_create_analysis_releases_table.php`

⚠️ **ملاحظة توثيقية (لا تتطلب إجراء في المرحلة A):** اسم `2026_08_01_000001` مستخدم لملفين مختلفين (`add_search_indexes_to_contracts` + `create_dataset_exports`). Laravel يتحمّله (أسماء مختلفة)، لكن يستحق الإصلاح في migrًا لاحق لتفادي أي التباس. خارج نطاق هذه المرحلة.

---

## 9. Python Collector

المسار: `collector/`

| الملف | الحجم | الغرض |
|-----|------|-----|
| `collect_etherscan.py` | ~30.5 KB | السكربت الرئيسي للجمع من Etherscan API V2 |
| `requirements.txt` | — | `requests` فقط |
| `tests/` | — | اختبارات Python للسكربت |
| `__pycache__/` | — | (متجاهل عبر `.gitignore`) |

**المسار لا يُكتب ثابتًا داخل الكود** — يستخدم `CollectorService` في Laravel:
- `base_path('collector/collect_etherscan.py')` (fallback)
- أو `system_settings.collector_path` (إعداد بكل أداة — admin-only)

`--output` إلزامي؛ لا يوجد مسار افتراضي داخل السكربت.

---

## 10. Queue

- **Driver الافتراضي:** `database` (من `.env`: `QUEUE_CONNECTION=database`)
- **الجداول:** `jobs`, `failed_jobs`, `job_batches` (موجودة بالفعل في SQLite عبر `0001_01_01_000002_create_jobs_table.php`)
- **الـJobs المُطلقة:** 8 (انظر القسم 5)
- **تشغيل Worker:**
  - محليًا: `php artisan queue:work` (أو `php artisan collector:windows-worker` على Windows)
  - إنتاجًا: Supervisor على Linux (`php artisan collector:supervisor-config` يولّد الإعداد)
- **حالة Worker في الواجهة:** `QueueWorkerUiStatusService::snapshot()` يكشف حقيقيًا Windows Scheduled Task أو Linux Supervisor (read-only، cached).
- **زر "تشغيل Queue Worker" في الواجهة:** مساعد، وليس البديل المنتج. تشغيل خدمة دائمة يبقى على مستوى الخادم.
- **تقرير التدقيق 2026-07-31:** لا يوجد Worker كان يعمل وقتها → سبب تعطل الجمع. لا خلل برمجي.

---

## 11. Analysis Tools (الموجودة كتعريفات)

المسار: `app/Services/Analysis/AnalysisToolRegistry.php`

| المفتاح | الاسم | المجموعة | النوع | الـDriver | Timeout |
|--------|-----|---------|-----|----------|---------|
| `slither` | Slither | A | static | Local Process | 120s |
| `smartcheck` | SmartCheck | A | static | Local Process | 120s |
| `solhint` | Solhint | A | linter | Local Process | 60s |
| `mythril` | Mythril | B | symbolic | Local Process | 300s |
| `securify` | Securify 2.0 | B | static | Docker | 300s |
| `confuzzius` | ConFuzzius | B | fuzzer | Docker | 600s |

**كل الأدوات مُعطّلة افتراضيًا** (`is_enabled = false`) في `analysis_tools` — يجب أن يفعّلها الأدمن صراحة بعد ضبط `executable_path` (للأدوات Local) أو `docker_image` (للأدوات Docker).

**لا يُفترض أن أي أداة مثبّتة** — حالة `missing` تشخيصٌ سليم تمامًا، لا فشل. تفاصيل التشغيل في `docs/PROGRESS_LOG.md` إدخالات المرحلة الثانية (Phase 2 Batches 1-7).

**D2 — تثبيت تلقائي حقيقي بنقرة واحدة (Slither فقط):** زر "تثبيت" في `/admin/analysis-tools` يرسل الطلب إلى Queue (`InstallAnalysisToolJob`) بدل تنفيذه داخل الطلب. يتطلب وجود Python 3 و pip صالحَين على الجهاز مسبقًا — لا يثبّت Python نفسه. حالة التثبيت (`pending/installing/verifying/installed/failed`) تُخزَّن في `analysis_tools.config['install']` (بدون migration جديدة). باقي الأدوات (SmartCheck, Solhint, Mythril, Securify, ConFuzzius) وDocker/WSL **لا تدعم تثبيتًا تلقائيًا بعد** — مراحل لاحقة.

---

## 12. Benchmarks

المسار: `app/Models/BenchmarkDataset.php` وخدمات `Analysis/BenchmarkImportService.php` + `Analysis/ToolValidationMetricService.php`.

**لا توجد Benchmark مستوردة افتراضيًا** — استيرادها عملية أدمن يدوية (via `/admin/benchmarks`).

مخطط الجداول:
- `benchmark_datasets`: id, name, source_path, ...
- `benchmark_contracts`: benchmark_dataset_id, contract_id
- `benchmark_labels`: contract_id, swc_id/label, is_true_positive
- `tool_validation_reports`: لكل (tool, benchmark) — TP/FP/FN/TN/Precision/Recall/F1

---

## 13. Views (43)

المسار: `resources/views/`. مرتبة حسب المجلد:

| المجلد/الملف | الصفحات/الغرض |
|------------|------------|
| `welcome.blade.php` | صفحة Laravel الافتراضية (غير مستخدمة بعد إقامة Results) |
| `about.blade.php` | صفحة حول |
| `layouts/app.blade.php` | Layout ثنائي اللغة (RTL/LTR) — قائمة جانبية مقسمة إلى البيانات، التحليل، التقييم البحثي، المخرجات، وإدارة النظام المقيّدة بالمدير + Banner Queue Worker |
| `partials/` | Banner حالة Queue Worker + Status card + عناصر مكررة |
| `placeholders/` | صفحات قديمة (verify, export قديم) — بعضها استُبدل، يُنظف لاحقًا |
| `dashboard/` | لوحة المشروع البحثية: رحلة النظام، KPIs، تغطية Slither/Solhint، توزيع النتائج، مخرجات التقييم، والتشغيل |
| `auth/` | login (بريد + كلمة مرور) |
| `account/` | الحساب الشخصي |
| `admin/` | الصفحات الإدارية (settings, members, analysis-tools, benchmarks, datasets, import-sessions) |
| `collect/` | إنشاء/تعديل/عرض Dataset — Polling JS لـstatus |
| `results/` | جدول العقود |
| `contracts/` | تفاصيل العقد |
| `export/` | تصدير + دمج |
| `verify/` | التحقق |
| `analysis-results/` | نتائج التحليل |
| `tool-validation/` | ملخص Benchmarks ومقارنة مقاييس تقييم الأدوات |
| `conflict-queue/` | ملخص النزاعات، تصويت الأدوات، ومسار المراجعة البشرية |
| `import-sessions/` | عرض جلسة الاستيراد |
| `logs/` | السجلات |

**دعم اللغة:** `<html dir="rtl|ltr" lang="ar|en">` محسوب من `app()->getLocale()`. كل النصوص عبر `__('app.key')` — لا نص ظاهر مكتوب مباشرة.

---

## 14. Config (15)

المسار: `config/`

| الملف | الغرض |
|-----|-----|
| `app.php` | Name, timezone=Asia/Riyadh, locale=ar default |
| `auth.php` | guards, providers (Eloquent + users) |
| `cache.php` | default=database |
| `database.php` | sqlite default + WAL/busy_timeout (انظر `.env.example`) |
| `filesystems.php` | local default |
| `logging.php` | single channel لـLOG_STACK |
| `mail.php` | log mailer (افتراضي) |
| `queue.php` | database default — لا sync |
| `session.php` | database default |
| `services.php` | فارغ افتراضيًا |
| `collector.php` | default_target_count, max_target_count, process_timeout_seconds |
| `analysis.php` | benchmark zip limits, default contract timeout, taxonomy_version |
| `imports.php` | حد ZIP entries/sizes، retention hours، batch sizes |
| `export.php` | معاملات التصدير والدمج |
| `queue_worker_ui.php` | إعدادات كشف Queue Worker (Windows task name, Supervisor name) |

**نقطة:** `README.md` لأجل `.env.example` يبرز الكثير من المتغيرات المدعومة. كلها optional ما لم تُوثّق خلاف ذلك.

---

## 15. Middleware (2)

المسار: `app/Http/Middleware/`

- `SetLocale.php` — يضبط اللغة من `session('locale')`، الافتراضي `ar`. يُطبّق على كل web routes (مُسجّل في `bootstrap/app.php` ضمن `web(append:[...])`).
- `EnsureUserIsAdmin.php` — alias `admin`. يفحص `is_admin && is_active` على المستخدم المسجّل دخول.

**Rules:** `app/Rules/PasswordPolicy.php` — قاعدة كلمة مرور قابلة للترجمة.

**Support (6):** `app/Support/` — `AnalysisStoragePath.php`, `DatasetStoragePath.php`, `ImportSessionStoragePath.php` (كلها helpers لمسارات آمنة تحت `storage_path('app/...')` — لا مسارات Windows ثابتة)، `AtomicFile.php`, `ContractMetadataFields.php`, `DetectedPython.php`.

---

## 16. Tests (62 + 5 جديدة من D2 — مُشغَّلة ومؤكَّدة محليًا، انظر الملاحظة أسفل القسم)

المسار: `tests/`

### Feature (56 + 5 من D2)
تشمل: DashboardTest, AdminAccessTest, CollectorServicePathResolutionTest, CollectorDoctorCommandTest, QueueWorkerUiTest, DatasetReleaseTest, ImportDatasetZipTest, DatasetDeletionTest, AccountManagementTest, AnalysisRunTest، AgreementMetricTest، TaxonomyMappingTest، ToolValidationMetricTest، ... إلخ. — كل ميزة رئيسية مغطاة باختبار.
D2 (تثبيت Slither التلقائي + دورة حياة الفشل/الاستعادة) أضافت:
- `AnalysisToolInstallTest.php` (طبقة HTTP/الواجهة)
- `AnalysisToolInstallerTest.php` (اكتشاف Python/pip والتثبيت الفعلي عبر Fake)
- `InstallAnalysisToolJobTest.php` (الـJob: القفل، عدم إعادة التثبيت، عدم تسريب تفاصيل الفشل)
- `InstallAnalysisToolJobFailedTest.php` (D2 — إصلاح الحادثة) — يغطي `InstallAnalysisToolJob::failed()`: تحويل pending/installing/verifying إلى failed، عدم الكتابة فوق installed، إعادة محاولة الكتابة عبر `AnalysisToolInstallFailureRecorder` مع توقف محدود، وعدم اللمس أثناء انشغال القفل بمحاولة أخرى
- `AnalysisToolInstallStateRecoveryTest.php` (D2 — إصلاح الحادثة) — يغطي `AnalysisToolInstallStateRecovery`: عتبة الـ900 ثانية، فحص وجود صف Queued/Reserved مطابق في `jobs` table قبل الاستعادة، عدم لمس حالة installed، واحترام قفل التثبيت

### Unit (4)
- `ExampleTest.php`
- `QueueWorkerInstallerTest.php`
- `QueueWorkerPhpCliDetectorTest.php`
- `PythonInterpreterDetectorTest.php`

### Support (3) — للاختبارات فقط
- `tests/Support/FakeAnalysisCommandRunner.php`
- `tests/Support/FakeQueueWorkerCommandRunner.php`
- `tests/Support/FakeAnalysisToolInstaller.php` (D2 — لعزل اختبارات الـJob عن تفاصيل الاكتشاف الفعلي عند الحاجة)

**اختبار Python:** `python -m py_compile collector/collect_etherscan.py` — فحص صياغة (محدود، لا يحل محل تشغيل فعلي ضد API).

**عدد الاختبارات المعتمد من المستخدم سابقًا** (آخر تحديث في `PROGRESS_LOG.md`): 56 passed in feature tests. **تحديث D2 (مؤكَّد محليًا من المستخدم بعد المراجعة النهائية):** مجموعة اختبارات D2 (`--filter=AnalysisToolInstall` + ملفَي الـJob): **31 passed, 90 assertions**. مجموعة اختبارات المشروع الكاملة بعد دمج D2: **894 passed, 2 skipped, 4128 assertions**. فحص PHP lint و`git diff --check` نجحا بلا أخطاء. D2 تُعتبر مغلقة ومؤكَّدة فعليًا (لم تعد تعتمد على المراجعة اليدوية فقط).

---

## 17. ملاحظات على هذه الخريطة

1. الأرقام محسوبة فعليًا من على القرص في 2026-08-06، ليست توقعات.
2. لا يُكتب هنا "ما يجب عمله" — يُكتب هنا "ما هو موجود". الأهداف المستقبلية في `docs/PROJECT_PLAN.md`، الإنجازات التفصيلية في `docs/PROGRESS_LOG.md`.
3. أي إضافة/حذف ملف يجب أن يُعكس هنا في نفس الإدخال لاحقًا.
4. لا توجد أدوات تحليل مثبّتة فعليًا على الجهاز — التعريفات هي الـCatalogue فقط. الحالة الفعلية تُكشف live-time عبر `AnalysisToolRegistry::availability()` (لا تُخزّن مخrefreshها).
5. مشروع مستقل بذاته — لا حزم Composer خارجية عدا `laravel/framework ^12.0` + `laravel/tinker`. لا موارد CDN، لا مكتبات JS خارجية.
