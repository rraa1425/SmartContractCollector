# معمارية النظام — Smart Contract Collector
## SYSTEM_ARCHITECTURE.md

**مثال على مسار التثبيت (Windows):** `cd SmartContractCollector` — المشروع قابل للتثبيت في أي مسار على أي جهاز؛ لا يعتمد الكود على مسار ثابت.
**تاريخ الإنشاء:** 2026-08-06
**الغرض:** شرح تدفق العمل من واجهة المستخدم إلى النتيجة النهائية، مع تحديد الـcomponents المنطقية، حدود المسؤوليات، ومواقع الاتصال. مرجع مرافق لـ`PROJECT_MAP.md` (الذي يصف *ما الموجود* على القرص) — هنا نصف *كيف يعمل*.

> جميع الأمثلة في هذه الوثيقة تلتزم بقاعدة المسارات في `docs/PROJECT_PLAN.md` قسم 6: يستخدم الكود دائمًا Helpers الخاصة بـLaravel (`base_path()`, `storage_path()`, ...)، ولا يُكتب مسار Windows ثابت، ولا `localhost`، ولا `/public` داخل Blade/JS.

---

## 1. مخطط التدفق الرئيسي (Collection → Analysis → Release)

```
                          ┌─────────────────────┐
                          │      Browser        │
                          │  (ar RTL / en LTR)  │
                          └──────────┬──────────┘
                                     │  HTTPS
                                     ▼
                          ┌─────────────────────┐
                          │     Laravel Web     │
                          │  (routes/web.php)   │
                          └──────────┬──────────┘
                                     │
        ┌────────────────────────────┼────────────────────────────┐
        │                            │                            │
        ▼                            ▼                            ▼
  ┌──────────────┐         ┌─────────────────┐         ┌─────────────────┐
  │   Collect    │         │     Import      │         │   Analysis      │
  │  Controller  │         │   Controller    │         │     Admin       │
  │  /collect/*  │         │ /import-sessions│         │ /admin/* + Run  │
  └──────┬───────┘         └────────┬─────────┘         └────────┬─────────┘
         │                          │                            │
         │ POST /start              │ POST (zip upload)          │ POST store
         ▼                          ▼                            ▼
  ┌──────────────┐         ┌─────────────────┐         ┌─────────────────┐
  │ Dataset DB   │         │ PreviewDataset   │         │ DispatchAnalysis │
  │ status=      │         │   ImportJob      │         │   RunJob         │
  │   queued     │         │ (queue)          │         │  (queue)         │
  └──────────────┘         └────────┬─────────┘         └────────┬─────────┘
         │                          │                            │
         │ dispatch                 │ dispatch                   │ dispatch (fan-out)
         ▼                          ▼                            ▼
  ┌────────────────────────────────────────────────────────────────────────┐
  │                  LARAVEL QUEUE (database driver)                      │
  │                  jobs + failed_jobs + job_batches                      │
  │                  Worker: queue:work / supervisor / schtasks            │
  └─────────┬────────────────────┬───────────────────────┬──────────────────┘
            │                    │                       │
            ▼                    ▼                       ▼
   RunCollectorJob     ImportDatasetBatchJob       AnalyzeContractWithToolJob
```

---

## 2. تدفق الجمع (Collection Flow) — تفصيلي

```
User presses "بدء الجمع"
  ↓
POST /collect/{dataset}/start
  ↓
CollectorController::start()
  ├─ DB::transaction + lockForUpdate() ─ يمنع بدء أكثر من عملية نشطة واحدة
  ├─ if status != draft → abort (لا يمكن بدء مكتملة/فاشلة)
  ├─ status = queued, started_at = null
  └─ RunCollectorJob::dispatch($dataset)
  ↓
Job يدخل جدول jobs ← ينتظر Worker
  ↓
Worker يلتقط Job
  ↓
RunCollectorJob::handle()
  ├─ DB::transaction: يتحقق أن status == queued (حارس سباق)
  │                  → status=collecting, started_at=now()
  ├─ CollectorService::isConfigured() (دفاعي)
  │    ├─ pythonExecutable: system_settings.collector_python أو .env COLLECTOR_PYTHON
  │    └─ scriptPath:      system_settings.collector_path  أو base_path('collector/collect_etherscan.py')
  ├─ CollectorService::start()
  │    ├─ buildCommand(): array — لا shell string (لا حقن)
  │    ├─ Process::start([...]) — Process facade (Symfony)
  │    ├─ environment: ETHERSCAN_API_KEY عبر env فقط، ليس سطر أوامر
  │    ├─ working_directory: base_path()
  │    └─ timeout: config('collector.process_timeout_seconds')
  ↓
Python Process يعمل في الخلفية (غير محجوب):
  collector/collect_etherscan.py
    ↓
  Etherscan API V2 (chainid=1)
    ↓
  Download + Validate Sources / ABI / Bytecode
    ↓
  storage/app/datasets/dataset_XXX/contracts/{addr}/sources/**/*.sol
                                       /abi.json
                                       /bytecode.hex
  storage/app/datasets/dataset_XXX/cache/*.json     (resumable cache)
  storage/app/datasets/dataset_XXX/state.json       (resume metadata)
  storage/app/datasets/dataset_XXX/dataset.json
  storage/app/datasets/dataset_XXX/quality_report.json
  storage/app/datasets/dataset_XXX/verification_report.json
  ↓
بينما Python يعمل: RunCollectorJob::syncProgress() كل 2 ثانية
  ├─ read state.json (لا قراءة DB من Python — القرص فقط)
  ├─ update Dataset.blocks_scanned, current_block, last_error
  └─ update Contract rows (deduplication قبل الإدخال)
  ↓
Python يخرج (exit code 0 = نجاح، ≠0 = فشل)
  ↓
RunCollectorJob::finalCounts():
  ├─ read quality_report.json + verification_report.json
  ├─ accepted_count, duplicate_count, rejected_count (إن متوفر)
  └─ status = completed
  ↓
أو عند الفشل / Timeout:
  ├─ status = failed
  ├─ Log::error() (تفاصيل داخلية في storage/logs/laravel.log فقط)
  └─ error_message = نص عام للواجهة (لا تسريب)
  ↓
صفحة collect/show.blade.php تقترن لـ Polling JS:
  ├─ fetch GET /collect/{dataset}/status كل 3 ثانية
  ├─ تحديث شريط التقدم + شارة الحالة + قائمة العقود
  └─ عند الحالة النهائية: إعادة تحميل الصفحة مرة واحدة
```

**نقاط أساسية:**
- لا يستدعي Controller سكربت Python مباشرة. كل شيء عبر Queue.
- لا يتصل Python بقاعدة البيانات. الاتصال عبر `state.json` على القرص.
- المفتاح لا يظهر سطر الأوامر، السجلات، أو الـLogs — Process env فقط.

---

## 3. تدفق الاستيراد (Import Flow) — بديل الجمع

```
User uploads ZIP على /import-sessions
  ↓
POST /import-sessions (throttle: 10/min)
  ↓
ImportSessionController::store()
  ├─ تحقق من سلامة ZIP (zip-bomb guard: DatasetZipInspector)
  ├─ ينشئ ImportSession (status=uploaded) على storage/app/import-sessions/
  └─ PreviewDatasetImportJob::dispatch()
  ↓
Worker يلتقط PreviewJob:
  ├─ ContractFileDiscovery: استخراج .sol + abi.json + bytecode.hex
  ├─ ImportSessionClassifier: تصنيف العقود (deduplication)
  ├─ ImportSessionReportWriter: كتابة تقرير المعاينة
  └─ status = previewing → previewed
  ↓
User يرى المعاينة على /import-sessions/{session}
  ↓
يضغط "استيراد الدفعة التالية" أو "استيراد كل الدفعات"
  ↓
POST /import-sessions/{session}/batches/{next|all}
  ↓
ImportSessionBatchService → ImportDatasetBatchJob::dispatch() لكل دفعة
  ↓
ImportRecordCollector: تجميع السجلات
GlobalContractDuplicateIndex: فحص شامل للتكرار
DatasetBatchPopulator: إنشاء Contract rows
ImportSessionEvent: سجل مراجعة (audit trail) لكل خطوة
  ↓
status = importing → completed (أو partial)
  ↓
Dataset الناتج: نفس بنية dataset_* المولّدة من Collector،
               لكن بدون حاجة Python أو Etherscan.
```

**نقطة:** الاستيراد **لا يحذف** أبدًا Dataset أنتجها —
`datasets.import_session_id = nullOnDelete` (وليس `cascadeOnDelete`).
حذف الـimport session يحذف مجلد staging فقط.

---

## 4. تدفق التحليل الأمني (Phase 2 — Analysis Flow)

```
Admin يفتح /admin/analysis-tools
  ↓
AnalysisToolRegistry::ensureSeeded() — يضمن وجود 6 أدوات
  (Slither, SmartCheck, Solhint, Mythril, Securify, ConFuzzius)
  معطّلة افتراضيًا
  ↓
Admin يضبط executable_path (Local) أو docker_image (Docker) لكل أداة
  ↓
POST /admin/analysis-tools/{tool}/check (throttle: 10/min)
  ↓
AnalysisToolRegistry::checkAvailability(tool)
  ├─ يستدعي version_command فقط (لا تحليل حقيقي)
  ├─ يخزّن النتيجة على model_row، لكن يتطلب refresh
  └─ status: available / missing / error
  ↓
[D2] بديلاً عن الضبط اليدوي: زر "تثبيت" (Slither فقط حاليًا)
  ↓
POST /admin/analysis-tools/{tool}/install (throttle: 5/min، admin فقط)
  ├─ AnalysisToolsController::install() يتحقق: الأداة مدعومة من AnalysisToolInstaller؟
  │    وليس هناك تثبيت نشط (pending/installing/verifying) لنفس الأداة؟
  ├─ يسجّل الحالة pending في analysis_tools.config['install'] (JSON، بلا migration)
  └─ InstallAnalysisToolJob::dispatch(tool->id) — لا تنفيذ داخل الطلب نفسه
  ↓
Queue Worker يلتقط InstallAnalysisToolJob:
  ├─ Cache::lock('analysis-tool-install-{key}') — يمنع تثبيتين متزامنين لنفس الأداة
  ├─ AnalysisToolRegistry::checkAvailability(tool) — إعادة تحقق حيّة؛ إن كانت متوفرة فعلًا
  │    ينهي الـJob بنجاح دون إعادة التثبيت (status=installed)
  └─ وإلا: AnalysisToolInstaller::install(tool, onStageChange)
       ├─ installing: اكتشاف Python (Windows: py -3 → python → python3،
       │    Linux: python3 → python) + التحقق من `-m pip --version`
       ├─ `<python> -m pip install --user slither-analyzer` (array args فقط)
       ├─ verifying: اكتشاف مسار slither عبر `<python> -m site --user-base`
       │    (Windows: {base}\Scripts\slither.exe، Linux: {base}/bin/slither)
       └─ التحقق النهائي: `{path} --version` — النجاح لا يُعتمد قبل نجاح هذه الخطوة
  ↓
عند النجاح فقط: executable_path/last_checked_status/version/at تُحدَّث على الصف
  (is_enabled لا يُفعَّل تلقائيًا أبدًا — قرار إداري منفصل كما في D1)
عند الفشل: config['install'] فقط يُحدَّث (status=failed + failure_reason آمن مُرمَّز +
  manual_command للعرض فقط) — لا شيء آخر على الصف يتغيّر
  ↓
واجهة /admin/analysis-tools تستطلع GET .../install-status كل 3 ثوانٍ فقط أثناء
  pending/installing/verifying، وتتوقف فور الوصول لـinstalled أو failed
  ↓
[D2 — دورة حياة الفشل والاستعادة، أُضيفت بعد حادثة إنتاج حقيقية: قفل SQLite
  "database is locked" أثناء كتابة الحالة الأولى ترك التثبيت عالقًا على pending
  للأبد بلا أي مسار للأمام]
  ├─ **المسار السريع — `InstallAnalysisToolJob::failed()`:** Laravel يستدعيها
  │    تلقائيًا كلما استُنفدت المحاولة الوحيدة ($tries=1) لأي سبب — استثناء غير
  │    ملتقَط في أي نقطة من handle() (حتى قبل بدء العمل الفعلي)، أو Timeout.
  │    تُعيد قراءة الأداة (fresh)، تأخذ نفس قفل `Cache::lock('analysis-tool-
  │    install-{key}')` بلا انتظار (إن كان محجوزًا لمحاولة أخرى فعلية تتركه
  │    كما هو)، ثم تستدعي `AnalysisToolInstallFailureRecorder::
  │    recordFailureIfActive($tool, 'job_failed')` — لا تُسجَّل رسالة/Trace
  │    الاستثناء أبدًا في حالة التثبيت، فقط رمز الفشل الآمن `job_failed`
  │    (رسالة الاستثناء نفسها تُسجَّل في Log::error بصنف الاستثناء فقط، بلا
  │    Stack Trace ولا محتوى الرسالة)
  ├─ **`AnalysisToolInstallFailureRecorder`:** خدمة مشتركة تُستخدَم من
  │    `failed()` وأيضًا من الاستعادة أدناه — تنقل حالة نشطة فقط
  │    (pending/installing/verifying) إلى failed؛ حالة installed أو failed
  │    مسبقًا لا تُلمَس أبدًا حتى لو وصل استدعاء متأخر. الكتابة نفسها محاطة
  │    بإعادة محاولة محدودة (3 محاولات، backoff قصير) لتحمّل قفل SQLite عابر
  │    أثناء الكتابة نفسها — بلا حلقة لا نهائية؛ إن فشلت كل المحاولات، تُترك
  │    الحالة كما هي ليتولاها مسار الاستعادة اللاحق
  └─ **`AnalysisToolInstallStateRecovery` (شبكة الأمان الثانية، بلا Cron/
       جدولة — تعمل فقط عند قراءة الصفحة عبر `index()`/`install()`/
       `installStatus()`):** تغطي الحالة التي لم يصلها `failed()` إطلاقًا
       (توقف عملية الـWorker بالكامل، أو استُنفدت إعادة محاولات الكتابة في
       `failed()` نفسها). لا تستعيد إلا عند تحقق **كلا** الشرطين معًا:
       1. الحالة النشطة عمرها ≥ **900 ثانية** (Threshold ثابت، أعلى بأمان من
          Timeout الخاص بالـJob نفسه 360 ثانية + `retry_after` الافتراضي
          للطابور 90 ثانية — لا يمكن أن تكون حالة نشطة حقيقية لا تزال قيد
          التنفيذ بهذا العمر)
       2. **لا يوجد صف Queued أو Reserved مطابق** لهذه الأداة تحديدًا في
          جدول `jobs` (اتصال الطابور `database` المُهيَّأ فعليًا — فحص ثابت
          البيئة، بلا اعتماد على `queue.default` النشط حاليًا)؛ عند أي شك
          (اتصال غير قابل للتحقق، خطأ استعلام، Timestamp غير قابل للتحليل)
          تفترض الدالة **دائمًا** أن هناك محاولة حقيقية قد تكون لا تزال تعمل
          ولا تستعيد شيئًا — محافظة بتصميمها
       عند تحقق الشرطين: تأخذ نفس قفل التثبيت غير المحجوز (`Cache::lock`)
       أولًا (إن كان محجوزًا فعليًا الآن، تترك الحالة لمن يملك القفل)، ثم
       تستدعي نفس `AnalysisToolInstallFailureRecorder` برمز الفشل الآمن
       `stale_no_active_job` — والذي تُترجمه الواجهة كرسالة توضّح أن المحاولة
       السابقة توقفت دون اكتمال وأن بإمكان الأدمن إعادة المحاولة فورًا
  ↓
بعد توفر الأدوات، Admin يستخدم "التحليل الأمني" في صفحة Dataset:
  ↓
POST /collect/{dataset}/analysis-runs (throttle: 15/min)
  ↓
DatasetAnalysisController::store()
  ├─ تحقق Dataset status == completed (مطلوب)
  ├─ ينشئ AnalysisRun (status=dispatching)
  └─ DispatchAnalysisRunJob::dispatch()
  ↓
Job يفصّل: لكل (Contract × Tool enabled):
  AnalyzeContractWithToolJob::dispatch()
  ↓
كل Job يلتقطه Worker:
  ├─ AnalysisToolRegistry::baseCommand(tool): array (Local أو Docker)
  ├─ AnalysisCommandRunner::run() (seam قابل للـfake في اختبارات)
  │    ├─ Tool: --output=json (حسب الأداة)
  │    ├─ Timeout: tool.default_timeout_seconds (overrideable per run)
  │    └─ يعيد AnalysisCommandResult (stdout, stderr, exit_code)
  ↓
AnalysisContractRun row: تدوين المخرج الخام
  ├─ ToolFindingRaw: تف breakup كل finding في الخرج
  ↓
عند اكتمال كل Contract-Runs لـAnalysisRun:
  FinalizeAnalysisRunJob::dispatch() (في job_batches)
  ↓
AgreementRecordService:
  ├─ لكل (contract, swc_id, location):
  │    هل اتفقت الأدوات؟ → Consensus
  │    └─ أو ConflictQueueItem → قائمة النزاعات
  ├─ FindingNormalizationService: التطبيع + إزالة التكرار
  └─ TaxonomyMapping: SWC-Registry + DASP لكل finding
  ↓
status = completed (analysis_run) → Dashboard يظهر النتائج
  ↓
صفحات العرض:
  /analysis-results — كل NormalizedFinding للتصدير CSV/JSON
  /conflict-queue   — النزاعات المفتوحة للمراجعة
  /tool-validation  — مقاييس Precision/Recall/F1 لكل (tool, benchmark)
  /analysis-contract-runs/{id}/raw — الخرج الخام لأداة واحدة على عقد واحد
```

### تعرّف النزاع (Conflict Definition)

يُعتبر نقطة تعارض عند اختلاف الأدوات في أحد:
- وجود الثغرة (yes/no)
- نوعها (SWC-IDs مختلفة)
- موقعها (Line/Offset)
- خطورتها (Severity)
- SWC Mapping
- DASP Mapping
- Label النهائي (Severity/Confidence)

أي نزاع مفتوح في `conflict_queue_items` يمنع اعتماد Label نهائي تلقائيًا،
ما لم توجد قاعدة قرار موثّقة. الفصل الحالي يدوي (admin/reviewer) عبر
`/conflict-queue` (`AdjudicationService`).

---

## 5. التحقق من الأدوات (Tool Validation Flow)

```
Admin يستورد Benchmark (ZIP محلي) عبر /admin/benchmarks
  ↓
BenchmarkImportService:
  ├─ استيراد benchmark_contracts (عقود)
  ├─ استيراد benchmark_labels (Ground truth: swc_id + is_true_positive)
  └─ BenchmarkDataset record
  ↓
يضغط "Validate with Tool" على BenchmarkDataset:
  ↓
POST /admin/benchmarks/{bd}/validate (throttle: 6/min)
  ↓
AnalysisRunService (نفس مسار Batch 3 لكن لمجموعة BenchmarkDataset):
  ├─ For each Contract × Tool: تحليل كأنه Dataset عادي
  └─ المخرج الخام → ToolFindingRaw → NormalizedFinding
  ↓
ToolValidationMetricService:
  ├─ للمجموعة (Tool, BenchmarkDataset):
  │    └─ لكل contract: قارن NormalizedFinding بـBenchmarkLabel
  │         ├─ TP: tool وجد ثغرة موجودة فعلاً في Ground truth
  │         ├─ FP: tool وجد ثغرة غير موجودة في Ground truth
  │         ├─ FN: tool فوت ثغرة موجودة في Ground truth
  │         └─ TN: tool لم يجد ثغرة غير موجودة في Ground truth
  ├─ Aggregate:
  │    Precision = TP / (TP + FP)
  │    Recall    = TP / (TP + FN)
  │    F1        = 2 × P × R / (P + R)  (لو P+R > 0)
  ├─ Timeout Rate, Parse Failure Rate (per tool / per benchmark)
  └─ ToolValidationReport row (per (tool, benchmark))
  ↓
/tool-validation, /tool-validation-reports/{report}/download.{csv,json}
```

> النموذج منذ البداية مقاوم للادعاءات: لا يقبل قول "هذه أداة دقيقة" دون
> قياس فعلي — كل تقييم للأداة مربوط Benchmark محدد + Solidity version +
> Tool version + محتوى الـdataset.

---

## 6. الإصدار النهائي (Release Flow)

```
Dataset completed → يظهر زر "إنشاء إصدار" (admin فقط) على /collect/{dataset}
  ↓
POST /collect/{dataset}/releases (throttle: 10/min)
  ↓
DatasetReleaseController::store():
  ├─ DatasetRelease row (status=pending)
  └─ BuildDatasetReleaseJob::dispatch()
  ↓
DatasetReleaseService:
  ├─ Snapshot من Dataset + كل Contracts (حتى لو حُذفت لاحقًا)
  ├─ DatasetSchemaService: schema.json
  ├─ DatasetDatasheetGenerator: datasheet.md
  ├─ DatasetFingerprintService: SHA-256 شامل (يمكن التحقق منه لاحقًا)
  ├─ كتابة ZIP في storage/app/dataset-releases/{release}/package.zip
  │    محتويات: contracts/ + dataset.json + quality_report.json +
  │             verification_report.json + schema.json + datasheet.md
  └─ status = released (أو failed مع error_message)
  ↓
تنزيل عام (لا auth): /dataset-releases/{release}/download
  ↓
فحص fingerprint عند فتحه (user-side) يمكنه التحقق من سلامة الإصدار.
```

نفس النمط يتبع لـ **AnalysisRelease** (`/analysis-releases/*`) لكن يحوي
NormalizedFindings + ToolValidationReports + ConflictQueueItems +
Adjudications + ConsensusLabels.

---

## 7. تدفق التصدير (Export Flow)

```
صفحة /export
  ↓
يمكن: تصدير مفرد (Dataset واحد) أو مدمج (Dataset متعدد)
  ↓
تصدير مفرد:
  GET /export/{dataset}/{csv|json|zip}
  ↓
ExportService (دفق مباشر — لا كتابة على القرص لـ CSV/JSON، ZIP مؤقت)
  ↓
تصدير مدمج:
  POST /export/merged/{csv|json|zip} (throttle: 6/min)
  ↓
MergedExportService:
  ├─ Deduplication by Contract Address (يحفظ الأول uniqueness)
  ├─ منع الخلط: contracts.dataset_id = nullOnDelete في MergedExport
  ├─ MergedExport row يوثّق العملية (كائن مراجعة)
  └─ ZIP: يُكتب في storage/app/merged-exports/{export}/
        (CSV/JSON streamed، no disk write)
  ↓
ExportsCleanup command ينظف ZIP المؤقتة بعد
MERGED_EXPORT_TEMP_RETENTION_HOURS.
```

---

## 8. المصادقة، الصلاحيات، والوصول (Auth + RBAC)

```
User Model: is_admin + role (admin/member/viewer) + is_active + is_reviewer
  ↓
Middleware:
  ├─ web middleware group (default):
  │    └─ SetLocale (ar افتراضيًا، ينعكس RTL)
  └─ 'admin' alias → EnsureUserIsAdmin (admin && active)
  ↓
Routes Groups:
  ├─ Public (no auth): /, /results, /collect/*, /verify/*, /export/*,
  │                     /analysis-results/*, /tool-validation/*,
  │                     /conflict-queue/{index,show}, /logs, /about,
  │                     /login, /join/{token}, /language/{locale}
  ├─ auth (any signed-in user): /account/*, /queue-worker/{start,install},
  │                              /conflict-queue/{assign,adjudicate}, /logout
  └─ admin middleware group: /admin/* (everything destructive)
       ├─ Delete dataset (نهائي)
       ├─ Delete import session
       ├─ Resend preview
       ├─ Manage members + join links
       ├─ Analysis tools config + availability check
       ├─ Benchmarks import + validation
       ├─ Start/cancel/retry/resume analysis runs
       ├─ Regenerate quality report
       ├─ Build/retry Dataset + Analysis releases
```

**ملاحظة:** `/collect/*` و`/logs` لا تزال عامة — ملاحظة أمان موثّقة في
`AUDIT_REPORT_2026-07-31.md` (قسم و-4). ستُحرس في مراحل لاحقة.

**Reviewer role** (`is_reviewer` على User): يمكنه، مع admin، تعيين/فصل نزاعات
(`User::canAdjudicate()`). يُمنح عبر `/admin/members/{user}/reviewer`.

---

## 9. النشر والقابلية للنقل (Deployment & Portability)

### المبدأ المعماري المعتمد:
```
Minimal Code → Reuse Before Build → Portable Installation
Environment-Based Configuration → No Hardcoded Machine Paths
```

### مسارات المشروع (دائمًا عبر Laravel helpers في الكود، لا ثابتًا):
- **Project scripts:** `base_path('collector/collect_etherscan.py')`
- **Dataset storage:** `storage_path('app/datasets')`
- **Import sessions:** `storage_path('app/import-sessions')`
- **Releases:** `storage_path('app/dataset-releases')`
- **Merged exports:** `storage_path('app/merged-exports')` (مؤقت)
- **Cache, sessions, views:** Laravel داخليًا (storage/framework/)
- **Logs:** `storage_path('logs/laravel.log')`

### إعدادات البيئة (تحرّر عبر `.env`، لا تُلمس من الكود):
- `ETHERSCAN_API_KEY` — مفتاح API (سرّي)
- `COLLECTOR_PYTHON` — مسار Python (افتراضي: autodetect من PATH)
- `COLLECTOR_SCRIPT` — مسار سكربت الجمع
  (افتراضي: `base_path('collector/collect_etherscan.py')`)
- `COLLECTOR_PROCESS_TIMEOUT_SECONDS` — مهلة العملية
- `QUEUE_CONNECTION=database` (إلزامي فعليًا للتشغيل غير المتزامن)
- `QUEUE_WORKER_WINDOWS_TASK_NAME` / `QUEUE_WORKER_SUPERVISOR_NAME`
- متغيرات الأدوات (لاحقًا): `SLITHER_BINARY`، `MYTHRIL_BINARY`، إلخ.

### النشر على خادم — الحالتان المدعومتان:

#### Case 1: نطاق مستقل (مستحسنة للإنتاج)
```
DocumentRoot → SmartContractCollector/public
APP_URL=https://collector.example.com
```
كل المسارات (`route()`, `asset()`, `url()`) تعمل بلا أي تعديل كود.

#### Case 2: مجلد فرعي
```
DocumentRoot → / (root of the domain)
APP_URL=https://example.com/collector
```
**تحذير:** بعض موارد `asset()` قد تحتاج مراجعة بعد المرحلة B
(تدقيق قابلية النقل). مستحسن للإنتاج: نطاق مستقل.

### جذر المشروع (Document Root):
- الإنتاج يجب أن يشير إلى `SmartContractCollector/public` فقط.
- لا يُسمح أبدًا بخدمة `storage/` أو `vendor/` أو `.env` مباشرة من الويب.
- ملفات `public/storage` هي symlink (Laravel storage:link) — آمنة.

---

## 10. المنع والتزامات لاكتشاف الأدوات (Tool Availability Guard)

```
لكل أداة عند أول استخدام (أو عند "check availability"):
  ↓
AnalysisToolRegistry::checkAvailability(tool):
  ├─ Driver = Local: شغّل version_command (مثل slither --version)
  │    ├─ exit code 0 + إصدار مقروء → status=available + version_parsed
  │    └─ exit ≠0 أو timeout → status=missing أو error
  ├─ Driver = Docker: شغّل docker image inspect <image>
  │    ├─ موجود → status=available
  │    └─ غير موجود → status=missing
  └─ لا يخدم الخدمة (لن تُستخدَم الأداة في أي Run)
  ↓
تأثير على النظام:
  ├─ أداة missing لا تمنع بقية النظام
  ├─ أداة disabled لا تُشغّل أبداً (is_enabled=false افتراضيًا)
  ├─ Admin يرى الحالة في /admin/analysis-tools
  └─ كل DatasetAnalysisRun يتخطى الأدوات غير available/ unavailable تلقائيًا
```

> **مبدأ:** على جهاز فريق تشغيل Slither فقط، بينما يشغل جهاز آخر أدوات Docker،
> تبقى واجهة المشروع نفسها تعمل على الاثنين — لا حاجة لتعديل كود بين الأجهزة.

---

## 11. Queue Worker — التشغيل الإنتاجي

### محليًا على Windows
```
php artisan queue:work
```
أو (مستحسن) استخدام `queue-worker.bat` المتولّد عبر
`QueueWorkerInstaller` — يسجّله كـ Windows Scheduled Task.

### في الإنتاج (Linux)
- **Supervisor** (مستحسن): `php artisan collector:supervisor-config` يولّد الإعداد.
- أو **systemd** service يدوي.
- أو **Docker Compose** مع worker service مستقل.

### معرفات الحالة في الواجهة (`QueueWorkerUiStatusService::snapshot()`):
- `healthy` — Worker يعمل
- `stopped` — موجود لكن غير مشغّل
- `missing` — غير مُثبّت على النظام
- `unsupported` — نظام تشغيل غير معروف (لا Windows ولا Linux)
- `unknown` — فشل الكشف

زر "تشغيل Queue Worker" في الواجهة ليس البديل الأساسي في الإنتاج —
هو أداة استكشاف. الـWorker الدائم على مستوى الخادم (Supervisor / Scheduled
Task / systemd).

---

## 12. المخطط الكامل لتدفق النتائج (Pipeline النهائي)

```
Contract (on-chain)
  ↓
[Collection] Python ← Etherscan API V2
  ↓
Raw Files (.sol, abi.json, bytecode.hex, state.json)
  ↓
[Parser] Python: dataset.json + quality_report.json + verification_report.json
  ↓
[Normalized Results] Laravel: Contract rows (dedup via source_hash, bytecode_hash)
  ↓
[Analysis Tools] Slither / SmartCheck / Solhint / Mythril / Securify / ConFuzzius
  ↓
[Raw Output] ToolFindingRaw (JSON/CSV per tool per contract)
  ↓
[Parser] ToolRawOutputParser → NormalizedFinding (per contract × swc_id × location)
  ↓
[Taxonomy Mapping] SWC-Registry + DASP (TaxonomyMapping table)
  ↓
[Conflict Review] AgreementRecordService + ConflictQueueItem
  ↓
[Adjudication] (admin/reviewer) → Adjudication row + ConsensusLabel
  ↓
[Final Label] ConsensusLabel (عقد × swc_id × severity × confidence)
  ↓
[Export] CSV / JSON على /analysis-results
  ↓
[Release] AnalysisRelease (ZIP مع fingerprint) للنشر النهائي
```

كل خطوة يمكن أن تُفسَد بمعزل، تُعاد، ولا تؤثر على ما بعدها (نمط idempotent).

---

## 13. ملاحظات معمارية نهائية

1. **لا Service per Tool.** كل الأدوات تشترك في AnalysisToolRegistry + AnalysisCommandRunner + ToolRawOutputParser. إضافة أداة = إضافة row في `AnalysisToolRegistry::knownTools()` + parser match case — لا Controller جديد، لا Service جديد. **[D2]** نفس المبدأ في `AnalysisToolInstaller`: تعريفات التثبيت في `INSTALL_SPECS` (مصفوفة ثابتة بالكود، ليست من المستخدم أو القاعدة) + جدول استراتيجيات صغير حسب `type` بدل شرط `switch` متضخّم — إضافة أداة/طريقة تثبيت جديدة = سطر جديد في المصفوفة (+ دالة استراتيجية جديدة إن اختلفت الآلية)، لا Controller ولا Job جديد.
2. **لا تكرار منطق تصدير.** كل تصدير (Dataset / Analysis / Merged) يعيد استخدام نفس استراتيجية stream — لا كتابة على القرص لـ CSV/JSON ما أمكن، ZIP مؤقت مع تنظيف آلي.
3. **كل الـJobs قابلة للاستئناف.** لا حذف جزئي — إما تنجح بالكامل أو تترك سجل failed_jobs ولا تكتب حالة وسيطة. الاستثناء: RunCollectorJob يكتب `state.json` (لكنه ملف تشغيلي مؤقت لا يُحفَظ في DB).
4. **لا مسار Windows مكتوب في أي كود.** استخدم `grep` للتحقق بعد كل تعديل برمجي مهم (المرحلة B تفعل هذا).
5. **القرارات المعمارية المهمة موثّقة في `docs/PROJECT_PLAN.md`** (القسم 14 من النسخة المحدّثة) — أي قرار جديد يُضاف هناك قبل تنفيذه.

---

## مراجع

- `docs/PROJECT_PLAN.md` — الخطة العامة، النطاق، المراحل، القرارات
- `docs/PROJECT_MAP.md` — ما الموجود على القرص (ملفات وجداول)
- `docs/PROGRESS_LOG.md` — سجل تنفيذي تفصيلي (84 إدخالاً)
- `docs/AUDIT_REPORT_2026-07-31.md` — حالة المشروع وقت التدقيق
- `.env.example` — قالب الإعدادات مع توثيق inline
- `app/Services/Analysis/AnalysisToolRegistry.php` — تعريفات الأدوات
- `routes/web.php` — كل المسارات المُسجّلة بأسمائها
