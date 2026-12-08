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
$string['ai_engine_desc'] = 'مسیر تأییدشده برای تولید مستقل آزمون را انتخاب کنید. سایت‌های دارای هستهٔ رایش از سرویس پردازش تنظیم‌شدهٔ آن استفاده می‌کنند.';
$string['engine_disabled'] = 'غیرفعال';
$string['engine_mastra_hybrid'] = 'گردش کار مَسرا';
$string['mastra_api_key'] = 'کلید دسترسی مَسرا';
$string['mastra_api_key_desc'] = 'کلید دسترسی برای نشانی HTTPS تأییدشدهٔ گردش کار.';
$string['mastra_http_error'] = 'درخواست به گردش کار مَسرا ناموفق بود. {$a}';
$string['ai_route_unconfigured'] = 'مسیر سرویس هوش مصنوعی غیرفعال است یا تنظیمات آن کامل نیست. با مدیر سایت تماس بگیرید.';
$string['ai_request_invalid'] = 'آماده‌سازی درخواست هوش مصنوعی ممکن نبود یا اندازهٔ آن از حد مجاز بیشتر است.';
$string['ai_moodle_disabled'] = 'مسیر هوش مصنوعی مودل برای تولید آزمون غیرفعال است. از مدیر سایت بخواهید یک مسیر مستقیم تأییدشده را انتخاب کند.';
$string['mastra_endpoint'] = 'آدرس اندپوینت ورک‌فلو مَسرا';
$string['mastra_endpoint_desc'] = 'نشانی HTTPS تأییدشدهٔ گردش‌کار آزمون مَسرا را وارد کنید و توکن دسترسی آن را تنظیم کنید.';
$string['mastra_reprompt_unsupported'] = 'گردش‌کار مَسرا برای تولید آزمون جدید است. ویرایش یک سؤال با هوش مصنوعی به مسیر تأییدشدهٔ دیگری نیاز دارد.';
$string['default_category_name'] = 'سوالات تولیدی هوش مصنوعی';
$string['default_quiz_intro'] = 'این آزمون توسط هوش مصنوعی طراحی شده و پس از بازبینی و تأیید استاد در سامانه قرار گرفته است.';
$string['publish_success_message'] = 'سوالات با موفقیت به بانک سوالات درس اضافه شدند و ماژول آزمون در درس فعال گردید.';
$string['legacystudiorequired'] = 'در این سایت برای انتخاب منابع، تولید، بازبینی و انتشار آزمون‌ها از استودیوی رایش استفاده کنید.';
$string['privacy:busy'] = 'داده‌های آزمون رایش در حال استفاده است. دوباره تلاش کنید.';
$string['privacy:sessionerased'] = 'این نشست تولید آزمون حذف شده است.';
$string['privacy:metadata:actor'] = 'کاربری که تولید یا انتشار آزمون را درخواست کرده است.';
$string['privacy:metadata:configuration'] = 'تنظیمات یا اطلاعات ویرایش نشست تولید.';
$string['privacy:metadata:prompt'] = 'دستورهای نشست یا بازنویسی که مدرس وارد کرده است.';
$string['privacy:metadata:provider'] = 'ارائه‌دهندهٔ تأییدشده برای تولید مستقل آزمون.';
$string['privacy:metadata:providercontext'] = 'شناسه‌های درس و در درخواست‌های گردش کار، شناسهٔ مدرس برای تولید مستقل.';
$string['privacy:metadata:question'] = 'پرسش تولیدشده و داده‌های تدوین آن.';
$string['privacy:metadata:questionid'] = 'پرسش مرتبط در مودل.';
$string['privacy:metadata:questions'] = 'داده‌های پرسش نگهداری‌شده در نشست‌های تولید مستقل.';
$string['privacy:metadata:quiz'] = 'آزمون مرتبط در مودل.';
$string['privacy:metadata:sessionid'] = 'نشست تولیدی که پرسش در آن ثبت شده است.';
$string['privacy:metadata:sessions'] = 'نشست‌های تولید و انتشار مستقل آزمون.';
$string['privacy:metadata:sources'] = 'متن استخراج‌شده از فایل‌های درسی انتخاب‌شده توسط مدرس.';
$string['privacy:metadata:status'] = 'وضعیت نشست تولید.';
$string['privacy:metadata:time'] = 'زمان ایجاد یا به‌روزرسانی نشست تولید.';
$string['json_parse_error'] = 'پاسخ هوش مصنوعی در قالب استاندارد JSON دریافت نشد. لطفاً مجدداً تلاش فرمایید. {$a}';
$string['ai_quiz_response_truncated'] = 'پیش از تکمیل آزمون، پاسخ هوش مصنوعی به حد مجاز رسید. تعداد سؤال‌ها را کمتر کنید و دوباره تلاش کنید. {$a}';
$string['invalid_questions_payload'] = 'داده‌های ارسالی سوالات نامعتبر است.';
$string['source_unavailable'] = 'یکی از فایل‌های انتخاب‌شدهٔ درس در دسترس نیست. فهرست منابع را تازه کنید و فایل‌ها را دوباره انتخاب کنید.';
$string['source_required'] = 'برای تولید سوال‌های آزمون، دست‌کم یک فایل از منابع درس انتخاب کنید.';
$string['source_extraction_failed'] = 'از فایل «{$a}» متن خوانا به دست نیامد. این فایل را جایگزین یا از انتخاب حذف کنید و دوباره تلاش کنید.';
$string['source_pdf_preparation_required'] = 'فایل «{$a}» به تشخیص متن نیاز دارد. آن را در استودیوی رایش انتخاب کنید و «استخراج و بازبینی متن» را بزنید. پس از پایان استخراج، «ساخت آزمون از این منبع» را انتخاب کنید.';
$string['prepare_pdf_in_studio'] = 'آماده‌سازی فایل پی‌دی‌اف اسکن‌شده در استودیوی رایش';
$string['quizpublicationheading'] = 'انتشار آزمون در مودل';
$string['quizpublicationsummary'] = '{$a->title} · نسخهٔ {$a->revision} · {$a->purpose}';
$string['quizpublication_practice'] = 'تمرینی';
$string['quizpublication_graded'] = 'نمره‌دار';
$string['quizpublicationactivate'] = 'انتشار آزمون تأییدشده';
$string['quizpublicationinvalid'] = 'اعتبارسنجی انتشار انجام نشد. تأیید و تنظیمات آزمون مودل را بررسی کنید.';
$string['quizpublicationunsupportedtype'] = 'یکی از انواع پرسش انتخاب‌شده در این نصب مودل قابل انتشار نیست.';
$string['quizpublicationinvalidmark'] = 'پیش از انتشار، برای سؤال بارم مثبت با حداکثر پنج رقم اعشار وارد کنید.';
$string['quizpublicationbusy'] = 'آزمون در حال انتشار است. دوباره تلاش کنید.';
