// Match explicit source locations only. Keep dates, dimensions, question
// numbers, coefficients and other values used by the assessment.
const number = String.raw`[\d۰-۹٠-٩]+`;
const range = String.raw`${number}(?:\s*(?:[,،\-–—]|تا|الی|و|إلى|\bto\b|\band\b)\s*${number})*`;
const page = String.raw`(?:صفحات|صفحه(?:‌های|‌ی|ٔ)?|اسلاید(?:ها(?:ی)?)?|الصفحات|الصفحة|الشريحة|الشرائح|\bpages?\b|\bslides?\b)\s*(?:شماره\s*)?${range}(?![\d۰-۹٠-٩])`;
const intro = String.raw`(?:طبق|مطابق(?: با)?|با استناد به|بر اساس|براساس|با توجه به|در|از|وفقاً? ل|حسب|according to|based on|as shown on|on|from)`;
const prefix = new RegExp(String.raw`^\s*(?:[•●]\s*)?(?:${intro}\s*)?${page}[\s،,:؛.]*`, 'iu');
const location = new RegExp(String.raw`\s*[(\[]\s*${page}\s*[)\]]|\s+(?:در|از|on|from)\s+${page}`, 'giu');

export function quizWording(text) {
    if (typeof text !== 'string') return text;
    const clean = text.replace(prefix, '').replace(location, '').trim();
    return clean && clean !== text.trim() ? clean.replace(/^[•●]\s*/u, '') : text;
}
