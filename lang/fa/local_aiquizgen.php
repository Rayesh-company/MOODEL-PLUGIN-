<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'آزمون‌ساز هوشمند';
$string['aiquizgen:view'] = 'مشاهده آزمون‌ساز هوشمند';
$string['aiquizgen:generate'] = 'تولید آزمون با هوش مصنوعی';
$string['aiquizgen:manage'] = 'مدیریت تنظیمات آزمون‌ساز هوشمند';
$string['settings_general'] = 'تنظیمات عمومی';
$string['settings_general_desc'] = 'پیکربندی عمومی آزمون‌ساز مبتنی بر هسته هوش مصنوعی مودل.';
$string['enablecoursetab'] = 'نمایش تب اختصاصی در صفحه درس';
$string['enablecoursetab_desc'] = 'در صورت فعال بودن، تب «آزمون‌ساز هوشمند» در نوار ناوبری درس به اساتید نمایش داده می‌شود.';
$string['maxquestions'] = 'حداکثر تعداد سوال در هر درخواست';
$string['maxquestions_desc'] = 'سقف تعداد سوالاتی که استاد می‌تواند در یک مرحله از هوش مصنوعی درخواست کند.';
$string['settings_avalai'] = 'سرویس هوش مصنوعی AvalAI (دسترسی مستقیم)';
$string['settings_avalai_desc'] = 'اتصال به پلتفرم AvalAI جهت دسترسی به مدل‌های پیشرفته DeepSeek V4 Flash، Gemini Flash و OpenAI بدون نیاز به پراکسی خارجی.';
$string['engine_avalai'] = 'سرویس AvalAI (مدل پیشنهادی: DeepSeek V4.1 Flash)';
$string['avalai_api_key'] = 'کلید دسترسی (API Key) سرویس AvalAI';
$string['avalai_api_key_desc'] = 'کلید معتبر دریافتی از پنل avalai.ir یا avalai.org.';
$string['avalai_model'] = 'شناسه مدل انتخابی (Model ID)';
$string['avalai_model_desc'] = 'نام دقیق مدل در AvalAI (پیش‌فرض پیشنهادی: deepseek-v4.1-flash).';
$string['avalai_endpoint'] = 'آدرس اندپوینت AvalAI';
$string['avalai_endpoint_desc'] = 'آدرس پایه API (پیش‌فرض: https://api.avalai.org/v1).';
$string['avalai_api_error'] = 'خطا در ارتباط با سرویس AvalAI: {$a}';
$string['settings_mastra'] = 'موتور ارکستراسیون ایجنت مَسرا (Mastra AI Workflow)';
$string['settings_mastra_desc'] = 'پیکربندی اتصال به موتور ایجنت پیشرفته Mastra جهت اجرای پایدار، گام‌به‌گام و تایید تعاملی (HITL) آزمون‌سازی.';
$string['ai_engine'] = 'موتور پردازش آزمون‌ساز';
$string['ai_engine_desc'] = 'انتخاب موتور هوش مصنوعی: هایبرید مَسرا با فال‌بک خودکار به مودل، یا فقط هوش مصنوعی داخلی مودل.';
$string['engine_mastra_hybrid'] = 'ایجنت مَسرا (Mastra Workflow) با فال‌بک خودکار به مودل AI';
$string['engine_moodle_ai'] = 'فقط هسته هوش مصنوعی داخلی مودل (core_ai)';
$string['mastra_endpoint'] = 'آدرس اندپوینت ورک‌فلو مَسرا';
$string['mastra_endpoint_desc'] = 'آدرس کامل سرویس ایجنت مَسرا (مثال: http://localhost:3000/api/workflows/quiz-generation-workflow)';
$string['default_category_name'] = 'سوالات تولیدی هوش مصنوعی';
$string['default_quiz_intro'] = 'این آزمون توسط هوش مصنوعی طراحی شده و پس از بازبینی و تأیید استاد در سامانه قرار گرفته است.';
$string['publish_success_message'] = 'سوالات با موفقیت به بانک سوالات درس اضافه شدند و ماژول آزمون در درس فعال گردید.';
$string['ai_generation_failed'] = 'خطا در ارتباط با سرویس هوش مصنوعی: {$a}';
$string['json_parse_error'] = 'پاسخ هوش مصنوعی در قالب استاندارد JSON دریافت نشد. لطفاً مجدداً تلاش فرمایید.';
$string['invalid_questions_payload'] = 'داده‌های ارسالی سوالات نامعتبر است.';

// Modules 03 and 15.
$string['learning_heading'] = 'ابزارهای یادگیری (ماژول ۳ و ۱۵)';
$string['enabletranscripts'] = 'فعال‌سازی رونویسی درس';
$string['enabletranscripts_desc'] = 'آماده‌سازی و انتشار متن توسط استاد؛ پیش‌فرض غیرفعال.';
$string['enableassistant'] = 'فعال‌سازی دستیار دانشجو';
$string['enableassistant_desc'] = 'پرسش از منابع قابل دسترسی درس؛ پیش‌فرض غیرفعال.';
$string['enablelocalrerank'] = 'انتخاب شواهد با مدل محلی';
$string['enablelocalrerank_desc'] = 'نیازمند کارگر محلی و مدل Ollama محلی؛ فقط متن عین منبع نمایش داده می‌شود.';
$string['lectureworker'] = 'مسیر برنامه اجرایی محلی';
$string['lectureworker_desc'] = 'مسیر مطلق برنامه نصب‌شده توسط مدیر، خارج از ریشه وب و بدون کلید سرویس ابری.';
$string['aiquizgen:lecturemanage'] = 'آماده‌سازی، بازبینی و انتشار منابع';
$string['aiquizgen:lectureview'] = 'مشاهده رونویسی منتشرشده';
$string['aiquizgen:assistantuse'] = 'استفاده از دستیار درس';
$string['transcripts'] = 'رونویسی صوت و ویدیو';
$string['assistant'] = 'دستیار هوشمند دانشجو';
$string['transcripts_intro'] = 'رونویسی قابل جستجوی درس؛ فقط متن تأییدشده استاد از فایل قابل دسترسی به دانشجو نمایش داده می‌شود.';
$string['assistant_intro'] = 'از منابع همین درس سؤال بپرسید. پاسخ شامل بخش‌هایی از منبع است و از دانش بیرونی استفاده نمی‌شود. ممکن است همه شواهد پیدا نشوند. سؤال در این ماژول ذخیره نمی‌شود.';
$string['managesources'] = 'مدیریت منابع توسط استاد';
$string['choosesource'] = 'انتخاب منبع';
$string['transcriptlanguage'] = 'زبان درس';
$string['languageauto'] = 'تشخیص خودکار';
$string['prepare'] = 'آماده‌سازی در پس‌زمینه';
$string['nofiles'] = 'فایل پشتیبانی‌شده در درس یافت نشد. ابتدا منبع فایل یا پوشه اضافه کنید.';
$string['sourcequeued'] = 'منبع در صف قرار گرفت. کرون مودل پیش‌نویس را آماده می‌کند.';
$string['sourceupdated'] = 'منبع به‌روزرسانی شد.';
$string['reviewtext'] = 'بازبینی و اصلاح متن قبل از انتشار';
$string['save'] = 'ذخیره پیش‌نویس منتشرنشده';
$string['publish'] = 'تأیید و انتشار';
$string['deletesource'] = 'حذف منبع آماده‌شده';
$string['status_queued'] = 'در صف یا در حال پردازش';
$string['status_draft'] = 'پیش‌نویس منتشرنشده';
$string['status_published'] = 'منتشرشده';
$string['status_failed'] = 'پردازش ناموفق؛ بعد از رفع مشکل، حذف و دوباره آماده کنید.';
$string['stalesource'] = 'منبع حذف شده، تغییر کرده یا در دسترس نیست';
$string['publishedsources'] = 'منابع قابل دسترسی درس';
$string['nosources'] = 'هنوز منبع قابل دسترسی وجود ندارد.';
$string['allsources'] = 'همه منابع قابل دسترسی';
$string['askquestion'] = 'سؤال شما درباره درس';
$string['searchtranscripts'] = 'جستجو در متن درس';
$string['ask'] = 'یافتن پاسخ';
$string['search'] = 'جستجو';
$string['matchingexcerpts'] = 'بخش‌های مرتبط از منبع';
$string['selectedevidence'] = 'شواهد انتخاب‌شده توسط دستیار محلی';
$string['noevidence'] = 'شاهد مرتبطی در منابع قابل دسترسی پیدا نشد. با عبارت دیگری جستجو کنید یا از استاد بپرسید.';
$string['originalsource'] = 'مشاهده منبع اصلی درس';
$string['invalidsource'] = 'منبع در دسترس نیست، تغییر کرده یا پشتیبانی نمی‌شود.';
$string['invalidbody'] = 'متن خالی است یا از اندازه مجاز بیشتر است.';
$string['learningbusy'] = 'منبع در حال پردازش است؛ پس از اتمام دوباره تلاش کنید.';
$string['workernotconfigured'] = 'برنامه محلی تنظیم نشده یا قابل اجرا نیست.';
$string['workerfailed'] = 'پردازش محلی ناموفق بود یا از محدودیت عبور کرد.';
$string['moduledisabled'] = 'این ماژول برای دسترسی شما فعال نیست.';
