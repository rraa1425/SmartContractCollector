# خطة المشروع — Smart Contract Collector
## نظام جمع العقود الذكية

**إعداد:** رنا الجهني
**تاريخ الإنشاء:** 2026-07-30
**تاريخ آخر تحديث:** 2026-08-06 (إضافة المرحلة الثانية + القرارات المعمارية للاستكمال)
**الحالة:** المرحلة الأولى (الجمع الأساسي) مكتملة؛ المرحلة الثانية (التحليل الأمني + الاستكمال) جارية

---

## 0. قرارات حاكمة (يجب قراءتها قبل أي تنفيذ لاحق)

### 0.1 المسار الرسمي للمشروع

**هذا قرار معتمد بتاريخ 2026-08-06 — يعلو على أي مرجع جغرافي سابق في هذه الوثيقة أو في غيرها:**

- **المشروع قابل للتثبيت في أي مسار على أي جهاز (Windows/Linux)** — لا يُعتمد على مسار تطوير ثابت واحد؛ مثال: `cd SmartContractCollector`
- **النسخ الأخرى تحت أي مسار سابق** (الاسم القديم للمشروع، الموثّق في الإدخالات المبكرة من `PROGRESS_LOG.md`) **تبقى نسخًا احتياطية فقط** — لا تُستخدم للتطوير المباشر.
- **السجل التاريخي داخل `docs/PROGRESS_LOG.md`** يُحافَظ عليه كما هو — المسارات القديمة فيه توثّق ما حدث وقتها، ولا تُعدَّل بأثر رجعي.
- **أي تعليمات لاحقة لنموذج التنفيذ (GLM-5.2) تشير دائمًا إلى المسار الرسمي الجديد**، ولا تكرر أي مسار سابق إلا في سياق استشهادي صريح.

### 0.2 المبادئ المعمارية المعتمدة

```
Minimal Code             → أقل عدد ممكن من الملفات والطبقات
Reuse Before Build       → إعادة استخدام الكود الحالي قبل بناء كود جديد
Portable Installation    → قابلية التثبيت في مسارات مختلفة على أجهزة متعددة
Environment-Based Config → الإعدادات عبر .env / config، لا من الكود
No Hardcoded Paths       → لا مسارات Windows ثابتة داخل الكود
```

### 0.3 قابلية النشر على أجهزة وبيئات متعددة

المشروع مفتوح المصدر وقابل للتثبيت في مسارات مختلفة:
```
C:\laragon\www\<project-root>            (Windows — Laragon)
D:\projects\<project-root>               (Windows — مسار مخصص)
/var/www/<project-root>                  (Linux — خادم)
/home/user/projects/<project-root>       (Linux — WSL أو مستخدم)
```

**يُمنع داخل الكود:**
- كتابة مسار `<project-root>\collector\collect_etherscan.py` أو أي مسار Windows ثابت مشابه.
- كتابة روابط `http://localhost/SmartContractCollector/...` أو أي دومين ثابت.
- استخدام `/public` في روابط Blade/JavaScript.

**المسموح (والإلزامي):**
- داخل PHP: `base_path()`, `app_path()`, `config_path()`, `database_path()`, `public_path()`, `resource_path()`, `storage_path()`
- داخل Blade: `route('route.name')`, `asset('path/to/file')`, `url('/path')`
- داخل JavaScript: تمرير المسارات من Laravel مسبقًا عبر `@json(route(...))` أو `window.appRoutes`
- المسارات المتغيرة (Python, أدوات التحليل) عبر `.env` مع اكتشاف تلقائي من `PATH` كخيار افتراضي.

تفاصيل كاملة في القسم 6 (قاعدة المسارات) والقسم 7 (النشر على الخادم) أدناه، وفي `docs/SYSTEM_ARCHITECTURE.md` قسم 9.

### 0.4 الوثائق الرسمية المعتمدة

| الملف | الوظيفة |
|------|--------|
| `docs/PROJECT_PLAN.md` | الخطة العامة، النطاق، المراحل، القرارات الرئيسية (هذا الملف) |
| `docs/PROGRESS_LOG.md` | السجل التنفيذي التفصيلي — لا يُكتب فيه "اكتملت" إلا بعد تنفيذ فعلي |
| `docs/AUDIT_REPORT_2026-07-31.md` | مرجع حالة المشروع لحظة التدقيκού |
| `docs/PROJECT_MAP.md` | خريطة الملفات والمكونات الفعلية على القرص (Routes/Controllers/Models/...) |
| `docs/SYSTEM_ARCHITECTURE.md` | شرح تدفق العمل والمعمارية (User → Laravel → Queue → Tool → Parser → Final Label) |

---


## 1. اسم المشروع

- الاسم الإنجليزي: Smart Contract Collector
- الاسم العربي: نظام جمع العقود الذكية

## 2. هدف المشروع

بناء تطبيق ويب باستخدام Laravel يسمح للمستخدم بتحديد عدد من العقود الذكية الموثقة (Verified Contracts) على شبكة Ethereum Mainnet، ثم جمعها تلقائيًا عبر Etherscan API V2 وحفظ بياناتها (كود Solidity، ABI، Bytecode) بشكل منظم على القرص، مع بناء dataset.json وquality_report.json، ومنع تكرار العقود، ودعم إيقاف/استئناف عملية الجمع، وعرض التقدم في واجهة Laravel.

هذا مشروع تدريب جامعي؛ النسخة الأولى تقتصر على وظيفة الجمع الأساسية فقط دون أي تحليل أمني أو تكامل خارجي إضافي.

## 3. التقنيات المستخدمة

- **Backend:** Laravel (أحدث إصدار مستقر متوافق مع PHP 8.3)
- **PHP:** يُكتشف تلقائيًا من الجهاز (PATH)، أو يُحدَّد صراحةً عبر `.env` (`QUEUE_WORKER_PHP_BINARY` اختياري) — لا مسار PHP ثابت داخل الكود لأي أمر PHP/Artisan/Composer
- **قاعدة البيانات:** SQLite (لتسهيل التشغيل في مرحلة التدريب)
- **الطابور (Queue):** Laravel Queue (driver: `database`) لتشغيل عملية الجمع في الخلفية دون حجب الواجهة
- **سكربت الجمع:** Python 3، الملف `collector\collect_etherscan.py`، يُستدعى من داخل Laravel Job عبر `Symfony Process` (أو `proc_open`) مع تمرير مجلد الإخراج عبر `--output` (لا مسار ثابت داخل السكربت)
- **مصدر البيانات:** Etherscan API V2 (Ethereum Mainnet, chainid=1)
- **الواجهة الأمامية:** Blade بسيطة (بدون إطار عمل JS إضافي في هذه النسخة)

## 4. بنية Laravel مع سكربت Python للجمع

```
SmartContractCollector/
├── app/
│   ├── Http/Controllers/CollectionController.php   # استقبال طلب الجمع من الواجهة
│   ├── Jobs/RunContractCollectionJob.php            # Job يُشغَّل عبر Queue، يستدعي سكربت Python
│   └── Models/CollectedContract.php                 # نموذج العقد المُجمَّع (اختياري لعرض التقدم)
├── database/
│   ├── database.sqlite
│   └── migrations/..._create_collected_contracts_table.php
│   └── migrations/..._create_collection_runs_table.php
├── collector/
│   └── collect_etherscan.py    # السكربت الرئيسي للجمع من Etherscan API V2 (تم إنشاؤه — انظر إدخال #4 في PROGRESS_LOG.md)
├── storage/app/datasets/
│   └── dataset_001/            # مجلد مستقل بمعرّف فريد لكل عملية جمع (dataset_002, ...)
│       ├── contracts/{address}/sources/**/*.sol
│       ├── contracts/{address}/abi.json
│       ├── contracts/{address}/bytecode.hex
│       ├── cache/*.json        # كاش محلي لاستدعاءات API لدعم الاستئناف
│       ├── dataset.json
│       ├── quality_report.json
│       ├── verification_report.json
│       └── state.json          # لدعم الإيقاف/الاستئناف — لا يُرفع إلى GitHub
├── resources/views/
│   ├── welcome.blade.php       # الصفحة الرئيسية: الاسم + "إعداد: رنا الجهني" + نموذج الإدخال
│   └── collection/status.blade.php  # عرض حالة وتقدّم الجمع
├── routes/web.php
├── .env                        # يحوي ETHERSCAN_API_KEY (لا يُرفع، لا يُطبع في السجلات)
└── .env.example                # ETHERSCAN_API_KEY= (بدون قيمة)
```

**آلية الربط بين Laravel وPython:**
1. المستخدم يُدخل عدد العقود المطلوب في الصفحة الرئيسية.
2. Controller ينشئ سجل `collection_runs` ويُرسل Job إلى Queue.
3. الـ Job يشغّل `collector\collect_etherscan.py` عبر Process مع تمرير: عدد العقود (`--count`)، مسار مجلد الحفظ (`--output storage\app\datasets\dataset_XXX`)، ومفتاح Etherscan (من env، وليس كـ argument ظاهر في السجلات).
4. سكربت Python يتصل بـ Etherscan API V2، يجمع العقود، يحفظ الملفات، ويحدّث `state.json` بعد كل عقد (لدعم الاستئناف).
5. Laravel يقرأ `state.json` أو جدول `collected_contracts` لعرض التقدم في الواجهة (polling بسيط).

## 5. مراحل التنفيذ

1. **المرحلة 0 — التحضير:** فحص المجلد، إنشاء docs، PROJECT_PLAN.md، PROGRESS_LOG.md (هذه المرحلة).
2. **المرحلة 1 — تهيئة المشروع:** إنشاء مشروع Laravel داخل جذر المشروع، ضبط `.env` وSQLite، تثبيت الاعتمادات.
3. **المرحلة 2 — قاعدة البيانات:** Migrations لجداول `collection_runs` و`collected_contracts`.
4. **المرحلة 3 — الواجهة الأساسية:** صفحة رئيسية بالاسمين (En/Ar) + "إعداد: رنا الجهني" + نموذج إدخال عدد العقود.
5. **المرحلة 4 — سكربت Python:** كتابة `collector.py` للاتصال بـ Etherscan API V2، جلب قائمة عقود موثقة، تحميل Source/ABI/Bytecode، حساب الهاشات لمنع التكرار، كتابة dataset.json وquality_report.json وstate.json.
6. **المرحلة 5 — تكامل Queue:** إنشاء Job وربطه بزر "بدء الجمع"، تشغيل `queue:work` أو `queue:listen`.
7. **المرحلة 6 — منع التكرار والاستئناف:** منطق التحقق من Contract Address / Source Hash / Bytecode Hash قبل الحفظ، وقراءة/تحديث state.json لدعم الاستئناف بعد الإيقاف.
8. **المرحلة 7 — عرض التقدم:** صفحة/جزء واجهة تعرض عدد العقود المجمّعة، الحالة الحالية، الأخطاء إن وجدت.
9. **المرحلة 8 — الاختبارات:** اختبارات Laravel (Feature/Unit) واختبار يدوي لسكربت Python.
10. **المرحلة 9 — المراجعة النهائية:** تحديث PROGRESS_LOG.md بالنتائج النهائية والتحقق من عدم تسرّب مفتاح API.

## 6. الملفات والجداول المتوقعة

**الملفات:**
- `.env`, `.env.example` (يحوي `ETHERSCAN_API_KEY=`)
- `collector/collect_etherscan.py` (تم إنشاؤه فعليًا — لا يحتاج `requirements.txt` حاليًا سوى مكتبة `requests`)
- `storage/app/datasets/dataset_XXX/dataset.json`
- `storage/app/datasets/dataset_XXX/quality_report.json`
- `storage/app/datasets/dataset_XXX/verification_report.json`
- `storage/app/datasets/dataset_XXX/state.json`
- `storage/app/datasets/dataset_XXX/cache/*.json`
- `storage/app/datasets/dataset_XXX/contracts/{address}/sources/**/*.sol`
- `storage/app/datasets/dataset_XXX/contracts/{address}/abi.json`
- `storage/app/datasets/dataset_XXX/contracts/{address}/bytecode.hex`

**جداول قاعدة البيانات (SQLite):**
- `collection_runs`: id, requested_count, status (pending/running/paused/completed/failed), started_at, finished_at
- `collected_contracts`: id, collection_run_id, contract_address (unique), source_hash, bytecode_hash, sol_path, abi_path, bytecode_path, collected_at

**قيود منع التكرار:** فهرس فريد (unique) على `contract_address`، وفحص إضافي على `source_hash` و`bytecode_hash` قبل الإدراج، وكذلك داخل `state.json` لسكربت Python نفسه.

## 7. طريقة تشغيل سكربت الجمع

- **من الواجهة:** المستخدم يُدخل عدد العقود ويضغط "بدء الجمع" → Laravel يُنشئ Job في Queue.
- **تشغيل Queue Worker (Windows):**
  ```
  php artisan queue:work
  ```
  (يعتمد على `php` من PATH — أو استخدم `queue-worker.bat` المتولّد عبر `php artisan collector:windows-worker`)
- **تشغيل مباشر لسكربت Python (لأغراض الاختبار فقط):**
  ```
  set ETHERSCAN_API_KEY=... (أو تمريره عبر --api-key)
  python collector\collect_etherscan.py --count 10 --output storage\app\datasets\dataset_001
  ```
  (مفتاح Etherscan يُقرأ من `.env` عبر Laravel عند التمرير كمتغير بيئة للعملية الفرعية، وليس كوسيط سطر أوامر ظاهر؛ `--output` إلزامي ولا يوجد مسار افتراضي مثبَّت داخل السكربت)

## 8. طريقة تسجيل التقدم

- **على مستوى المشروع (توثيق):** كل خطوة برمجية تُسجَّل في `docs/PROGRESS_LOG.md` قبل التنفيذ (الهدف، الملفات المتوقعة) وبعد التنفيذ (ما تم فعليًا، الأوامر، نتيجة الاختبار، الأخطاء، الخطوة التالية).
- **على مستوى التشغيل (state.json):** بعد كل عقد يتم جمعه، يُحدَّث `state.json` بـ: آخر عقد تمت معالجته، عدد العقود المجمّعة حتى الآن، قائمة العناوين/الهاشات المعالجة (لمنع التكرار وللاستئناف).
- **في واجهة Laravel:** صفحة حالة تعرض: عدد العقود المطلوب، عدد ما تم جمعه، الحالة (قيد التشغيل/متوقف/مكتمل)، آخر خطأ إن وجد — عبر قراءة دورية (polling) لجدول `collection_runs`/`collected_contracts` أو state.json.

## 9. الاختبارات المطلوبة

- **اختبارات Laravel:**
  - Feature test: تحميل الصفحة الرئيسية وظهور العنوانين + "إعداد: رنا الجهني" + النموذج.
  - Feature test: إرسال النموذج بعدد صحيح ينشئ `collection_run` ويُرسل Job للـ Queue.
  - Unit test: منطق منع التكرار (Contract Address / Source Hash / Bytecode Hash) على مستوى النموذج/الخدمة.
- **اختبار سكربت Python (`collector/collect_etherscan.py`):**
  - فحص خلو الملف من أخطاء بايثون عبر `python -m py_compile collector\collect_etherscan.py` (تم تنفيذه — انظر إدخال #4 في PROGRESS_LOG.md).
  - اختبار يدوي/سكربتي لجلب عقد واحد فعلي من Etherscan API V2 والتحقق من إنشاء ملفات `sources/*.sol` وabi.json وbytecode.hex بشكل صحيح، وأن العقد يُرفض إذا كان ABI مفقودًا أو غير صالح.
  - اختبار الاستئناف: إيقاف السكربت يدويًا في المنتصف، ثم إعادة تشغيله بخيار `--resume` والتحقق أنه يكمل من state.json دون إعادة تحميل عقود سبق جمعها.
  - اختبار dataset.json وquality_report.json وverification_report.json: التحقق من صحة بنية JSON الناتجة، وأن dataset.csv لا يُنشأ إطلاقًا.
  - اختبار أن `--output` إلزامي (لا قيمة افتراضية) وأن السكربت يرفض العمل بدونه.

---

## Data Storage and GitHub Export

**اعتماد رسمي:** 2026-07-30 — هذا القسم يوثّق سياسة حفظ الداتا محليًا وسياسة التصدير إلى GitHub كقرار معتمد ضمن خطة المشروع. **لم يبدأ تنفيذها بعد**؛ التنفيذ الفعلي (Laravel، أزرار الواجهة، أوامر Git) يأتي في مراحل لاحقة بعد هذه المرحلة التوثيقية.

**بيانات المستودع المعتمد:**
- المستودع: `AbuHusam/contract-collector`
- الرابط: https://github.com/AbuHusam/contract-collector
- الفرع الرئيسي: `main`

### 1. مكان حفظ الداتا محليًا

تُحفظ جميع عمليات جمع العقود الذكية داخل:
```
storage/app/datasets
```
(عبر `storage_path('app/datasets')` — داخل جذر المشروع أينما كان مثبّتًا، وليس مسارًا ثابتًا)
لا يجوز حفظ ملفات الداتا داخل مجلد `public` مباشرة.

### 2. مجلد مستقل لكل عملية جمع

لكل عملية جمع (Dataset) مجلد مستقل تحت `storage\app\datasets`، مثل:
```
storage\app\datasets\dataset_001
storage\app\datasets\dataset_002
```
معرّف المجلد (`dataset_XXX`) يجب أن يكون فريدًا وواضحًا لكل عملية جمع، ولا يعتمد على اسم العقد أو اسم المستخدم فقط.

### 3. محتويات كل Dataset

كل مجلد Dataset يحتوي على الأقل على:
```
storage\app\datasets\dataset_001\
    contracts\
    dataset.json
    quality_report.json
    state.json
    verification_report.json
```

### 4. مجلد contracts

يحتوي `contracts\` على ملفات Solidity الموثقة بصيغة `.sol`. يُفضَّل تنظيم كل عقد باستخدام عنوان العقد كمعرّف أساسي لمنع الالتباس، مثل:
```
contracts\0xContractAddress\
```
**التصميم النهائي المعتمد (مطبَّق فعليًا في `collector/collect_etherscan.py`):** `contracts\0xContractAddress\sources\**\*.sol` (قد يحتوي العقد الواحد أكثر من ملف Solidity)، إضافة إلى `contracts\0xContractAddress\abi.json` و`contracts\0xContractAddress\bytecode.hex` بجانبه.

### 5. وظيفة الملفات

- **dataset.json** — يحتوي البيانات المنظمة لجميع العقود المقبولة في عملية الجمع.
- **quality_report.json** — يحتوي إحصاءات الجودة: عدد العقود المطلوبة، عدد العقود المقبولة، عدد العقود المرفوضة، عدد التكرارات، عدد الملفات المفقودة، نتائج فحوص الجودة.
- **state.json** — ملف داخلي لحفظ حالة عملية الجمع ودعم الإيقاف/الاستكمال فقط. **ليس جزءًا من الداتا النهائية المنشورة، ولا يُرفع إلى GitHub.**
- **verification_report.json** — يحتوي نتيجة التحقق النهائي من العقود والبيانات بعد اكتمال الجمع.

### 6. دورة حياة الداتا

الدورة المعتمدة رسميًا:
```
Collect → Save Locally → Verify → Generate Reports → Export to GitHub
```
بالتفصيل:
1. يبدأ Python Collector بجمع العقود.
2. تُحفظ النتائج أولًا محليًا داخل `storage\app\datasets`.
3. يُستخدم `state.json` أثناء عملية الجمع والاستكمال.
4. بعد اكتمال العدد المطلوب تبدأ مرحلة التحقق.
5. يُنشأ `quality_report.json`.
6. يُنشأ `verification_report.json`.
7. بعد نجاح التحقق، تصبح الداتا جاهزة للتصدير.
8. تُرفع النسخة النهائية المعتمدة فقط إلى GitHub.

### 7. مستودع GitHub

تُصدَّر الداتا النهائية المعتمدة إلى: `AbuHusam/contract-collector` (https://github.com/AbuHusam/contract-collector)، الفرع `main`.

التنظيم المقترح داخل المستودع:
```
datasets\
    dataset_001\
        contracts\
        dataset.json
        quality_report.json
        verification_report.json
docs\
README.md
```

### 8. الملفات المسموح برفعها إلى GitHub

- `contracts\`
- `dataset.json`
- `quality_report.json`
- `verification_report.json`
- `README.md`
- ملفات التوثيق العامة داخل `docs`

### 9. الملفات الممنوع رفعها إلى GitHub

- `.env`
- مفاتيح Etherscan
- `state.json`
- `cache`
- `logs`
- `vendor`
- `node_modules`
- `storage\logs`
- ملفات الجلسات (sessions)
- ملفات Queue المؤقتة
- أي بيانات سرية
- أي ملفات تشغيل مؤقتة خاصة بعملية الجمع

### 10. شروط السماح بالتصدير إلى GitHub

لا يُسمح بتصدير أي Dataset إلى GitHub إلا بعد تحقق **جميع** الشروط التالية:
- اكتمال العدد المطلوب من العقود.
- نجاح مرحلة التحقق.
- عدم وجود Contract Address مكرر.
- عدم وجود Source Hash مكرر.
- عدم وجود Bytecode Hash مكرر.
- عدم وجود ملف Solidity مفقود.
- عدم وجود ABI مفقود.
- عدم وجود deployed bytecode مفقود.
- نجاح إنشاء `quality_report.json`.
- نجاح إنشاء `verification_report.json`.

إذا فشل أي شرط من الشروط أعلاه، تكون حالة الـDataset: **Needs Review**، ولا يُسمح بتصديرها إلى GitHub حتى تتم معالجة المشكلة.

### 11. التصدير إلى GitHub

في النسخة الأولى من المشروع:
- التصدير إلى GitHub خطوة **يدوية** من داخل واجهة Laravel.
- يظهر زر باسم: **Export to GitHub**.
- الزر لا يظهر أو لا يكون مفعّلًا إلا بعد نجاح التحقق (حالة الـDataset ليست Needs Review).
- عند الضغط عليه تظهر نافذة تأكيد.
- يتم تصدير الـDataset المحددة فقط؛ لا يُرفع جميع عمليات الجمع معًا.
- تُستخدم رسالة Commit واضحة تتضمن معرّف الـDataset وعدد العقود، مثال:
  ```
  Export dataset_001 with 30 verified contracts
  ```
- الرفع يكون إلى الفرع `main`.

### 12. تنزيل ZIP

بعد اكتمال أي Dataset، يُخطَّط لإتاحة زر **Download ZIP** يُنشئ ملف ZIP يحتوي فقط على:
- `contracts\`
- `dataset.json`
- `quality_report.json`
- `verification_report.json`

ولا يحتوي على: `state.json`، cache، logs، مفاتيح API، أو ملفات التشغيل المؤقتة.

الغرض من ZIP: الاحتفاظ بنسخة محلية، مشاركة الداتا، ورفعها يدويًا (مثلًا لمراجعة خارجية عند الحاجة).

### 13. مسؤولية GitHub

GitHub **ليس** مكان العمل المؤقت أثناء الجمع. الحفظ المحلي داخل `storage\app\datasets` هو المصدر التشغيلي أثناء الجمع والتحقق. أما GitHub فهو مستودع للنسخة النهائية المعتمدة فقط.

### 14. حالة التنفيذ الحالية

هذا القسم **توثيقي فقط** بتاريخ 2026-07-30. لم يُنفَّذ أي مما ورد أعلاه بعد: لا Clone، لا `git init`، لا `git add`، لا `git commit`، لا `git push`، ولا إنشاء لمشروع Laravel أو قاعدة بيانات أو أي كود. التنفيذ الفعلي مؤجَّل لمراحل لاحقة بعد اعتماد المستخدم.

---

## نطاق النسخة الأولى (مؤكد وفق طلب المستخدم)

**ضمن النطاق:** تطبيق Laravel بسيط، صفحة رئيسية بالاسمين + "إعداد: رنا الجهني"، نموذج إدخال عدد العقود، جمع من Ethereum Mainnet عبر Etherscan API V2، تشغيل Python عبر Laravel Queue، حفظ .sol/ABI/bytecode، dataset.json، quality_report.json، منع تكرار (Address/Source Hash/Bytecode Hash)، دعم إيقاف/استئناف عبر state.json، عرض حالة وتقدم الجمع في الواجهة.

**خارج النطاق حاليًا (لن يُنفَّذ):** تصدير CSV، تحليل Slither/Mythril/SmartCheck، استيراد مستودعات GitHub، تصدير تلقائي إلى GitHub، نظام مستخدمين وصلاحيات، أي ميزة غير مذكورة أعلاه.

## قواعد ملزمة

> هذه القائمة مُحدَّثة بتاريخ 2026-08-06 لتعكس المسار الرسمي الجديد وقواعد قابلية النقل.
> القواعد الأقدم (الـ5 الأولى أدناه) تبقى سارية المبدأ لكن بمسار جديد.
> - العمل فقط داخل جذر المشروع الحالي أينما كان مثبّتًا (المشروع قابل للتثبيت في أي مسار — لا الاعتماد على أي مسار ثابت أو اسم مجلد قديم).
> - لا حذف لأي ملف موجود دون توضيح وموافقة صريحة من المستخدم.
> - استخدام PHP المتوفر على الجهاز — يُكتشف تلقائيًا، أو يُمرَّر صراحةً عبر `.env` (`QUEUE_WORKER_PHP_BINARY` اختياري). لا كتابة مسار `C:\laragon\bin\php\...` في الكود.
> - SQLite كقاعدة بيانات ابتدائية (قابلة للتغيير عبر `.env` دون تعديل كود).
> - مفتاح Etherscan في `.env` فقط؛ `.env.example` يحوي `ETHERSCAN_API_KEY=` بدون قيمة؛ ممنوع ظهور المفتاح في الكود أو السجلات.
> - لا توسيع لنطاق المشروع دون طلب صريح من المستخدم.
> - **[جديد 2026-08-06]** لا مسارات Windows ثابتة داخل الكود — استخدم Helpers الخاصة بـLaravel (`base_path()`, `storage_path()`, ...).
> - **[جديد 2026-08-06]** لا روابط `localhost` ولا `/public` ولا دومين ثابت داخل Blade/JS — استخدم `route()`, `asset()`, `url()`.
> - **[جديد 2026-08-06]** لا تعديلات معمارية واسعة (broad refactor)، لا تثبيت حزم جديدة، لا حذف ملفات دون تعليمات صريحة.
> - **[جديد 2026-08-06]** لا Commit وPush ما لم يُطلبا صراحةً.
> - **[جديد 2026-08-06]** قراءة `PROJECT_MAP.md` و`SYSTEM_ARCHITECTURE.md` قبل أي تعديل برمجي على مكون موجود.
> - **[جديد 2026-08-06]** تحديث `PROJECT_MAP.md` و`PROGRESS_LOG.md` في نفس الإدخال عند إضافة/حذف مكون من المشروع.

---

## المرحلة الثانية — خطة الاستكمال (المعتمدة 2026-08-06)

> **تمهيد:** المرحلة الأولى (الجمع الأساسي، الإدخالات #1-#34 في `PROGRESS_LOG.md`)
> أنجزت نظام جمع العقود من Etherscan، واجهة ثنائية اللغة، Queue، نظام المستخدمين
> والصلاحيات. تقرير التدقيق `AUDIT_REPORT_2026-07-31.md` أكد أن الكود من الواجهة
> إلى Python مربوط فعليًا، وأن نقطة الانقطاع الوحيدة كانت غياب Worker — لا خلل
> برمجي. المرحلة الثانية تبني فوق هذا الأساس: تدقيق قابلية النقل، تشغيل Queue
> بصورة صحيحة، تشغيل أدوات التحليل، قائمة النزاعات، Benchmarks، ثم الإصدار
> العام للمصدر المفتوح.

### القائمة المعتمدة (A → J)

| المرحلة | المحتوى | النطاق |
|--------|--------|--------|
| **A. تثبيت المرجعية والتوثيق** | تحديث المسار الرسمي في الوثائق (لا يمس PROGRESS_LOG التاريخي)، إنشاء `PROJECT_MAP.md` + `SYSTEM_ARCHITECTURE.md`، تحديث هذا الملف. **لا كود وظيفي.** | توثيقي |
| **B. تدقيق قابلية النقل** | مراجعة Read-only لاكتشاف: مسارات Windows ثابتة، روابط `localhost`، روابط تحتوي `/public`، مسارات Python وأدوات التحليل المكتوبة يدويًا، افتراضات Laragon، مسارات JavaScript مكتوبة يدويًا. **تعديل الضروري فقط.** | تحقيق + إصلاح جراحي محدود |
| **C. تشغيل Queue بصورة صحيحة** | فحص إعداد Queue، فحص جدول `jobs` و`failed_jobs`، اختبار Worker على Dataset اختباري جديد وصغير، توثيق طريقة التشغيل المحلي والإنتاجي. | تشغيلي + اختبار |
| **D. مراجعة أدوات التحليل الموجودة** | تحديد ما هو مبرمج فعليًا (المعرف في `AnalysisToolRegistry`)، ما هو واجهة فقط، فحص Driver لكل أداة، اختبار فحص التوفر. **لا تثبيت جميع الأدوات دفعة واحدة.** | تحقيق |
| **E. تشغيل Slither أولًا** | اختبار المسار الكامل: Contract → Queue → Slither → Raw Output → Parser → Normalization → Mapping → Result. | تنفيذ + اختبار |
| **F. المجموعة أ** | إضافة أو تفعيل SmartCheck + Solhint، اختبار الدمج والنزاعات. | تنفيذ + اختبار |
| **G. المجموعة ب** | إضافة أو تفعيل Mythril + Securify 2.0 + ConFuzzius (Docker عند الحاجة، عزل الموارد). | تنفيذ + اختبار |
| **H. قائمة النزاعات والنتائج** | تفعيل الفلاتر، اعتماد حالات النزاع، حفظ القرار والمراجع، اختبار تصدير CSV وJSON، **إعادة استخدام الصفحات الحالية دون بناء صفحات جديدة**. | تنفيذ + اختبار |
| **I. Benchmark** | اختيار Benchmark موثق، استيراده، تثبيت Ground Truth، تشغيل الأدوات، حساب المقاييس (TP/FP/FN/TN/Precision/Recall/F1/Timeout Rate/Parse Failure Rate)، إظهار الأداء الفعلي، إصدار قرار اعتماد لكل أداة. | تنفيذ + قياس |
| **J. تجهيز المصدر المفتوح والنشر** | README حقيقي، دليل تثبيت Windows، دليل تثبيت Linux، `.env.example` كامل، دليل إعداد Queue، دليل إعداد الأدوات، ترخيص، GitHub Actions (إن اعتمد)، دليل نشر الخادم، إصدار أول Release مستقر. | توثيق + بنية تحتية |

### قواعد المرحلة الثانية

1. كل مهمة تُرسل لنموذج التنفيذ (GLM-5.2) تتبع قالب المهمة في القسم 16
   من الخطة الاستكمالية المعتمدة (المسار، قراءة الوثائق، الملفات المسموح/
   الممنوع، الهدف، Minimal Code، منع Broad Refactor، أوامر الفحص، تقرير
   نهائي، منع Commit).
2. **لا كود وظيفي في المرحلة A.** بعدها تُنفذ مراجعة Read-only في المرحلة B
   لتحديد أول تعديل برمجي صغير بناءً على نتائج حقيقية.
3. **تشغيل الأدوات قطعي (E → G):** لا يُدّعى دعم أداة قبل اختبار المسار
   الكامل فعليًا على عقد حقيقي.
4. **قائمة النزاعات (H) لا تُبنى بصفحة جديدة** — تعاد استخدام صفحة
   `/conflict-queue` الحالية (الموجودة في `PROJECT_MAP.md`).
5. **Benchmark (I):** لا يُوصف أي أداة بأنها "دقيقة" دون قياس فعلي على
   Benchmark محدد + إصدار أداة + إصدار Solidity + عدد عقود/حالات.
6. **تجهيز المصدر المفتوح (J):** يبدأ فقط بعد نجاح المرحلة I، ولا يُطلق
   Release قبل نجاح الفحوصات الكاملة.

### ملاحظة حول الحالة الحالية للأنظمة الفرعية (2026-08-06)

تم تنفيذ أجزاء كبيرة من المرحلة الثانية **بالفعل** خلال الإدخالات #35-#83
في `PROGRESS_LOG.md` (Phase 2 Batches 1-7: Analysis Run + Normalization + Taxonomy
+ Agreement + Conflict Queue + Adjudication + Reports + Final Labeled Release).
ما تبقى من خطة الاستكمال أعلاه يتمحور في:
- ضبط المسار الرسمي والتوثيق (المرحلة A — هذه المرحلة الآن).
- تدقيق قابلية النقل (المرحلة B).
- تشغيل دورة كاملة على أدوات حقيقية بعد إصلاح البيئة (المراحل C-G).
- اعتماد Benchmarks ومقاييس فعلية (المرحلة I).
- التجهيز النهائي للمصدر المفتوح (المرحلة J).

تفاصيل كل إنجاز في موضعه داخل `PROGRESS_LOG.md`. هذه الخطة لا تكررها، بل ترسم
خريطة القرارات والمراحل فقط.
