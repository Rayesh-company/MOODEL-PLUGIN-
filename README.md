# 🎓 Moodle AI Quiz Generator Plugin (`local_aiquizgen`)

افزونهٔ آزمون‌ساز دانشگاهی مودل با مسیرهای تولید AvalAI و گردش کار Mastra.

---

## 🌟 ویژگی‌های کلیدی (Key Features)

1. **طراحی اختصاصی برای استاد (Teacher-First Workflow)**:
   - افزودن تب اختصاصی «آزمون‌ساز هوشمند» در نوار ناوبری درس (Secondary Navigation).
   - فرآیند ۴ مرحله‌ای شفاف، ساختاریافته و هدایت‌شده (Wizard).

2. **خواندن مستقیم منابع درسی (Direct Course Resource Ingestion)**:
   - اسکن خودکار فایل‌های درسی (PDF، اسلایدهای PPTX، جزوات DOCX، فایل‌های متنی) از طریق Moodle File Storage API (`mod_resource` و `mod_folder`).
   - استخراج‌کننده متنی مستقل در PHP بدون نیاز به ابزارها یا باینری‌های جانبی سرور (`text_extractor.php`).
   - امکان افزودن یادداشت‌ها و دستورالعمل‌های خاص تدریس توسط استاد.

3. **پشتیبانی کامل از ۶ نوع سوال استاندارد دانشگاهی**:
   - چندگزینه‌ای (Multiple Choice) با بازخورد تشریحی برای هر گزینه
   - صحیح / غلط (True/False) با توجیه علمی
   - کوتاه‌پاسخ (Short Answer) با کلمات کلیدی مجاز
   - تشریحی تحلیلی (Essay) همراه با سنجه تصحیح استاد (Rubric)
   - تطبیقی / وصل‌کردنی (Matching)
   - مرتب‌سازی ترتیبی (Ordering)

4. **پیش‌نمایش، ویرایش مستقیم و بازتولید تک‌سوال (Review & Re-prompting)**:
   - ویرایش درجا (Inline ContentEditable) متن صورت سوال و گزینه‌ها.
   - چت‌باکس اختصاصی برای هر سوال جهت صدور دستور بازتولید به هوش مصنوعی (مثلاً «گزینه‌ها را تحلیلی‌تر کن»).
   - حذف سوالات نامطلوب با محاسبه خودکار مجدد بارم‌ها.

5. **دروازه تأیید انسانی (Human-in-the-Loop Gate)**:
   - ثبت سازمان‌یافته سوالات در دسته‌بندی مشخص در **بانک سوالات مودل (Question Bank)**.
   - ساخت خودکار ماژول آزمون (`mod_quiz`) در صفحه درس با تنظیمات زمانی، تعداد تلاش و نمره‌دهی.
   - آزمون تنها پس از فشردن دکمه «تأیید نهایی استاد» ساخته و منتشر می‌شود.

6. **داشبورد مانیتورینگ، روان‌سنجی و بازخورد هوش مصنوعی (Analytics & Psychometrics)**:
   - کارت‌های شاخص‌های کلیدی: تعداد آزمون‌ها، پاسخ‌های دانشجویان، میانگین نمرات و شاخص کیفیت پذیرش هوش مصنوعی.
   - دسترسی تک‌کلیکه به گزارش‌های نیتیو مودل:
     - 🎯 **تحلیل روان‌سنجی سوالات (`report_statistics`)**: ضریب تمایز (Discrimination Index)، ضریب دشواری (Facility Index) و کارایی گزینه‌های انحرافی.
     - 👥 **پاسخ‌های تفصیلی (`report_responses`)**: تفکیک انتخاب‌های تک‌تک فراگیران.
     - 📊 **کارنامه کلی و نمرات (`report_overview`)**.
     - ✍️ **رابط تصحیح دستی سوالات تشریحی (`report_grading`)** بر اساس رابریک‌های هوش مصنوعی.

---

## مسیر ارائه‌دهنده

تولید در نصب تازه غیرفعال است. مدیر سایت می‌تواند یک مسیر از AvalAI یا گردش کاری Mastra را انتخاب کند. هر مسیر به نشانی HTTPS و اعتبارنامهٔ پیکربندی‌شده نیاز دارد. خطای سرویس در همان مسیر به کاربر گزارش می‌شود.

## انتشار آزمون با Rayesh Core

در نصب یکپارچه، `local_rayeshcore` را در مسیر جداگانهٔ `public/local/rayeshcore` نصب کنید. استاد از استودیوی رایش منبع را ثبت می‌کند و پیش‌نویس آزمون را در کتابخانه بررسی می‌کند. بازبین نسخهٔ مشخص را تأیید می‌کند. کاربر دارای مجوز انتشار بخش درس، بانک سؤال، مخاطب و شیوهٔ نمره‌دهی را تعیین می‌کند. سامانه ابتدا آزمون را به صورت پنهان در مودل می‌سازد و پس از بررسی دوبارهٔ مجوزها و تنظیمات آن را نمایش می‌دهد.

در نصب دارای Core، آزمون‌های پیشین از کتابخانهٔ رایش و گزارش‌ها از خود آزمون یا کارنامهٔ مودل در دسترس کاربران مجاز قرار می‌گیرند. برای راه‌اندازی پردازش محلی و بازآزمایی، [راهنمای آزمون و حفظ سوابق](docs/qualification/README.md) را ببینید.

---

## 🏗️ ساختار ماژول‌ها و فایل‌ها (Architecture)

```
public/local/aiquizgen/
├── version.php                  # نگارش پلاگین و حداقل نسخه (Moodle 5.3.0)
├── lib.php                      # توابع عمومی و هوک‌های ناوبری
├── settings.php                 # تنظیمات پلاگین در مدیریت سایت
├── view.php                     # صفحه اصلی آزمون‌ساز و داشبورد مانیتورینگ
├── db/
│   ├── access.php               # دسترسی‌ها و قابلیت‌ها (Capabilities)
│   ├── hooks.php                # اتصال به secondary_extend جهت ایجاد تب درس
│   ├── services.php             # وب‌سرویس‌های AJAX
│   └── install.xml              # جداول دیتابیس (sessions و questions)
├── classes/
│   ├── hook_callbacks.php       # اجرای افزودن تب به ناوبری مودل
│   ├── quiz_builder.php         # ثبت سوالات در Question Bank و ساخت mod_quiz
│   ├── ai_service.php           # انتخاب و فراخوانی مسیر پیکربندی‌شده
│   ├── text_extractor.php       # استخراج‌کننده بدون وابستگی متن از PDF, DOCX, PPTX
│   └── external/                # وب‌سرویس‌های AJAX
│       ├── scan_resources.php   # اسکن منابع و فایل‌های درس
│       ├── generate_questions.php # تولید ساختاریافته سوالات
│       ├── reprompt_question.php  # بازتولید تک‌سوال با پرامپت استاد
│       └── publish_quiz.php     # ایجاد آزمون، بانک سوالات و لاگ آنالیتیکس
├── templates/
│   └── wizard.mustache          # قالب تعاملی ویزارد و داشبورد مانیتورینگ
├── amd/
│   ├── src/wizard.js            # ماژول جاوااسکریپت فرانت‌اند
│   └── build/wizard.min.js      # نسخه کامپایل‌شده برای لود در پروداکشن
├── lang/
│   ├── en/local_aiquizgen.php   # رشته‌های متنی انگلیسی
│   └── fa/local_aiquizgen.php   # رشته‌های متنی فارسی
└── docs/
    ├── WAYFINDER_MAP.md         # نقشه معماری Wayfinder
    ├── MASTRA_WORKFLOW_INTEGRATION.md # مستند فنی ورک‌فلو مسترا
    ├── quiz-workflow.ts         # کد ورک‌فلو قابل استقرار مسترا
    └── quiz-wizard-prototype.html # پروتوتایپ گرافیکی تعاملی
```

---

## 🚀 نحوه نصب و راه‌اندازی (Installation)

حداقل نسخهٔ ثبت‌شده برای نصب، Moodle 5.3.0 است. محیط آزمون Rayesh بر پایهٔ Moodle 5.3.1 است. [راهنمای آزمون و حفظ سوابق](docs/qualification/README.md)

### ۱. بسته‌بندی افزونه‌ها از یک کامیت

از کامیتی که برای استقرار تأیید کرده‌اید یک پوشهٔ آمادهٔ نصب بسازید. این دستورها از داخل مخزن اجرا می‌شوند و فایل‌های هر افزونه را در مسیر مقصد آن زیر `public/` قرار می‌دهند.

```bash
set -euo pipefail
ref=$(git rev-parse --verify HEAD)
stage=$(mktemp -d)
mkdir -p "$stage/public/local/aiquizgen"
git archive "$ref" ':(glob)*.php' amd classes cli db lang study templates |
  tar -xf - -C "$stage/public/local/aiquizgen"

archive_plugin() {
  local source=$1 destination=$2
  mkdir -p "$stage/public/$destination"
  git archive "$ref:$source" -- . ':(exclude)tests' |
    tar -xf - -C "$stage/public/$destination"
}

archive_plugin plugins/local/rayeshcore local/rayeshcore
archive_plugin plugins/mod/mpassistant mod/mpassistant
archive_plugin plugins/mod/rayeshassistant mod/rayeshassistant
archive_plugin plugins/quizaccess/mpsolutions mod/quiz/accessrule/mpsolutions
printf '%s\n' "$ref" > "$stage/REVISION"

test -f "$stage/public/local/aiquizgen/moodleplus.php"
test -f "$stage/public/local/rayeshcore/studio.php"
test -f "$stage/public/mod/mpassistant/view.php"
test -f "$stage/public/mod/rayeshassistant/view.php"
test -f "$stage/public/mod/quiz/accessrule/mpsolutions/version.php"
printf 'Prepared %s at %s\n' "$ref" "$stage"
```

پوشه‌های افزونهٔ موردنیاز را از این بسته در مسیرهای متناظر نصب کنید. در نصب مستقل آزمون‌ساز، `local/aiquizgen` کافی است. در نصب کامل، هر پنج پوشه از همان کامیت روی سرور قرار می‌گیرند. در ارتقای یک سایت موجود، ابتدا از پایگاه داده و `moodledata` پشتیبان بگیرید.

### ۲. ارتقای دیتابیس و پاکسازی کش
دستورات زیر را در ریشه مودل اجرا کنید:
```bash
php admin/cli/upgrade.php
php admin/cli/purge_caches.php
```

### ۳. تنظیمات مدیریت (Site Administration)
به مسیر زیر بروید:
> **مدیریت سایت** ← **پلاگین‌ها** ← **پلاگین‌های محلی** ← **آزمون‌ساز هوشمند**
- انتخاب یک مسیر هوش مصنوعی از `avalai` و `mastra_hybrid`
- تنظیم نشانی HTTPS و اعتبارنامه برای مسیر مستقیم انتخاب‌شده
- حداکثر سوالات قابل تولید

برای Moodle Plus، شناسهٔ واقعی درس مقصد را در تنظیمات فعال کنید و [Gateway و Open Notebook](gateway/README.md) را برای همان شناسه راه بیندازید. درس‌ها، فایل‌های درس و ثبت‌نام‌ها از طریق پشتیبان Moodle و تنظیم نقش‌ها منتقل می‌شوند. داده‌های دفترچه و خروجی‌های Open Notebook در فضای ذخیره‌سازی پشتهٔ همان درس نگه‌داری می‌شوند. پس از انتقال، دسترسی به درس و فایل‌های منتشرشده را با حساب‌های مقصد بررسی کنید.

### ۴. استفاده در کلاس درس
با نام کاربری استاد وارد هر کلاسی شوید:
1. روی تب **«آزمون‌ساز هوشمند»** در نوار بالای درس کلیک کنید.
2. منابع را انتخاب و سطح دشواری را تنظیم نمایید.
3. سوالات تولیدشده را پیش‌نمایش و اصلاح کنید.
4. روی **«تأیید نهایی استاد و ساخت آزمون در مودل»** کلیک کنید.
5. پس از پاسخ‌دهی دانشجویان، از تب **«داشبورد و مانیتورینگ»** برای مشاهده تحلیل روان‌سنجی تک‌تک سوالات استفاده کنید.

---

## 📄 مجوز (License)
این نرم‌افزار تحت پروانه عمومی همگانی گنو نگارش ۳ (GNU GPL v3) منتشر شده است.
گروه رایانش دانشگاهی (Rayesh Company).

## Learning modules 03 & 15 / ماژول‌های یادگیری ۳ و ۱۵

This branch adds native course lecture transcription and a source-grounded student assistant to the same local_aiquizgen plugin. Both features are opt-in. See [installation, capabilities, architecture and validation](docs/MODULES_03_15.md). No Moodle core modifications or external AI API are required by the new modules.
