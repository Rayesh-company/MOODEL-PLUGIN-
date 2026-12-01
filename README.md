# 🎓 Moodle AI Quiz Generator Plugin (`local_aiquizgen`)

افزونه پیشرفته، جامع و دانشگاهی آزمون‌ساز مودل متصل به موتور گردش کار **Mastra Agent Workflow** و زیرسیستم نیتیو هوش مصنوعی مودل (`core_ai`).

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

## ⚡ معماری موتور دوگانه (Dual-Engine Architecture)

این افزونه مجهز به سیستم پیشرفته Fallback است:
1. **موتور اصلی (Primary): Mastra Workflow Mode (`quiz-generation-v1`)**:
   - مبتنی بر گراف جهت‌دار بدون دور (DAG).
   - اجرای موازی تولید سوالات (`.parallel([generateMCQ, generateTrueFalse, generateEssay])`).
   - ماندگاری وضعیت در PostgreSQL و مکانیزم `step.suspend()` تا زمان تأیید استاد.
2. **موتور پشتیبان (Graceful Fallback): Moodle Native `core_ai`**:
   - در صورت در دسترس نبودن سرور مسترا، فرآیند فوراً و بدون وقفه از طریق هوش مصنوعی داخلی مودل پردازش می‌شود.

---

## 🏗️ ساختار ماژول‌ها و فایل‌ها (Architecture)

```
public/local/aiquizgen/
├── version.php                  # نگارش پلاگین و نیازمندی‌ها (Moodle 4.5+ / 6.0dev)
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
│   ├── ai_service.php           # دیسپچر موتور دوگانه (Mastra Workflow + core_ai)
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

### ۱. نصب افزونه در مودل
پوشه افزونه را در مسیر `local/aiquizgen` مودل کلون یا مستقر نمایید:
```bash
git clone https://github.com/Rayesh-company/MOODEL-PLUGIN-.git public/local/aiquizgen
```

### ۲. ارتقای دیتابیس و پاکسازی کش
دستورات زیر را در ریشه مودل اجرا کنید:
```bash
php admin/cli/upgrade.php
php admin/cli/purge_caches.php
```

### ۳. تنظیمات مدیریت (Site Administration)
به مسیر زیر بروید:
> **مدیریت سایت** ← **پلاگین‌ها** ← **پلاگین‌های محلی** ← **آزمون‌ساز هوشمند**
- انتخاب موتور هوش مصنوعی (`mastra_hybrid` یا `moodle_ai`)
- آدرس اندپوینت سرور مسترا (پیش‌فرض: `http://localhost:3000/api/workflows/quiz-generation-workflow`)
- حداکثر سوالات قابل تولید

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
