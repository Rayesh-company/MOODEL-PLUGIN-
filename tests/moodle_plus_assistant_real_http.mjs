// Run against the local Moodle Plus course 2 pilot with its real PDF activities.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { login } from './fixtures/moodle_login.mjs';

const [profile = 'electronics', origin = 'http://127.0.0.1:18880', username = 'student.a', activityId] = process.argv.slice(2);
const outlineQuestion = 'موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن.';
const configs = {
  damaged_equation: {
    cmid: 165,
    questions: ['رابطهٔ ۴٫۴۹ در صفحهٔ ۹۹ را توضیح بده.'],
  },
  outline_only: {
    cmid: 165,
    questions: [outlineQuestion],
  },
  equations: {
    cmid: 165,
    questions: ['در صفحه ۵۹ با استفاده از رابطه ۴٫۴ مقدار جریان IBQ چطور محاسبه شده است؟',
                'طبق بخش (d) حل در صفحه ۵۹، ولتاژ VBC چند ولت است و علامت آن چه معنایی دارد؟'],
  },
  contents: {
    cmid: 165,
    questions: [outlineQuestion,
                'در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟'],
  },
  electronics: {
    cmid: 165,
    questions: [
      'مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.',
      'تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده',
      'در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟',
    ],
  },
  large: {
    cmid: 0,
    questions: ['طبق صفحه ۱۵۰، ولتاژ آستانهٔ نمونه چند ولت است؟', 'ولتاژ آستانهٔ همین نمونه را دوباره بگو.'],
  },
  scan_unreviewed: {
    cmid: 0,
    questions: ['در صفحه ۱۶، مقاومت پیوند در بایاس مستقیم و معکوس چگونه است؟'],
  },
  scan_reviewed: {
    cmid: 0,
    questions: [
      'در صفحه ۱۶، مقاومت پیوند در بایاس مستقیم و معکوس چگونه است؟',
      'طبق فهرست در صفحه ۳ فایل، تنظیم‌کننده ولتاژ از کدام صفحهٔ چاپی کتاب شروع می‌شود؟',
    ],
  },
  mixed: {
    cmid: 0,
    questions: ['مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.'],
  },
  adaptive: {
    cmid: 0,
    questions: [
      'طبق کتاب اثر مقاومت بار بر روشن ماندن زنر را توضیح بده و یک مثال عددی فرضی جداگانه هم بساز.',
      'فقط طبق جزوه اثر مقاومت بار بر روشن ماندن زنر را توضیح بده، بدون مثال تکمیلی.',
    ],
  },
  fa94: {
    cmid: 159,
    questions: [
      'مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.',
      'در شبکهٔ CNN چرا تعداد فیلترها بیشتر می‌شود؟ طبق صفحه ۹۴ توضیح بده.',
      'On page 94, must every convolutional layer be followed immediately by pooling? Explain.',
      'طبق صفحه ۹۴ تاریخ دقیق پرتاب اولین ماهواره چه روزی بود؟',
    ],
  },
};
if (profile === 'revoked') {
  const auth = await login(origin, username);
  const runs = (await readFile(activityId, 'utf8')).trim().split(/\r?\n/).map(line => JSON.parse(line));
  assert.ok(runs.some(({ citations }) => citations.length), 'The recorded run contains citations to withdraw');
  for (const { citations } of runs) {
    for (const { url } of citations) {
      const response = await fetch(url, { headers: auth, redirect: 'manual', signal: AbortSignal.timeout(20_000) });
      assert.doesNotMatch(await response.text(), /<blockquote/);
    }
  }
  console.log('Saved citations withhold the withdrawn source.');
  process.exit(0);
}
const { cmid, questions } = configs[profile];
const activity = Number(activityId || cmid);
const auth = await login(origin, username);
const view = new URL('/mod/mpassistant/view.php', origin);
view.searchParams.set('id', activity);
view.searchParams.set('thread', 'new');

const decode = value => value.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#039;/g, "'")
  .replace(/&gt;/g, '>').replace(/&lt;/g, '<');
async function load(url) {
  const page = await fetch(url, { headers: auth, redirect: 'manual', signal: AbortSignal.timeout(20_000) });
  assert.equal(page.status, 200);
  return page.text();
}

const results = [];
let page = await load(view);
for (const question of questions) {
  const sesskey = page.match(/name="sesskey" value="([^"]+)"/)?.[1];
  assert.ok(sesskey && page.includes('ask-course'), 'The account can submit an Assistant question with the published source');
  const start = performance.now();
  const response = await fetch(view, {
    method: 'POST',
    redirect: 'manual',
    signal: AbortSignal.timeout(150_000),
    headers: { ...auth, origin },
    body: new URLSearchParams({ id: activity, thread: view.searchParams.get('thread'), sesskey, reviewnotice: '1', question }),
  });
  assert.equal(response.status, 303, 'Student question saved');
  const redirected = new URL(response.headers.get('location'), origin);
  assert.match(redirected.searchParams.get('thread') || '', /^[a-f0-9]{32}$/);
  view.searchParams.set('thread', redirected.searchParams.get('thread'));
  page = await load(view);
  const elapsed = Math.round(performance.now() - start);
  const turn = page.split(/<div[^>]*id="mp-turn-/).at(-1);
  assert.ok(turn.includes(question));
  const answer = decode(turn.match(/<div class="mp-answer"[^>]*>([\s\S]*?)<\/div>/)?.[1] || '');
  const links = [...turn.matchAll(/href="([^"]*\/mod\/mpassistant\/citation\.php[^"]+)"/g)]
    .map(match => new URL(decode(match[1]), origin));
  const refs = await Promise.all(links.map(async link => {
    const evidence = await load(link);
    const quote = decode(evidence.match(/<blockquote[^>]*>([\s\S]*?)<\/blockquote>/)?.[1] || '');
    assert.ok(quote, 'Citation opens an authorized original excerpt');
    return { quote, url: link.href, reviewed: /متن تطبیق‌داده‌شده با تصویر صفحه/.test(evidence) };
  }));
  const result = { question, answer, elapsedMs: elapsed, citations: refs, thread: view.href };
  console.log(JSON.stringify(result));
  results.push(result);
}
if (profile === 'damaged_equation') {
  const [result] = results;
  assert.match(result.answer, /خوانا نیست/);
  assert.match(result.answer, /99/);
  assert.equal(result.citations.length, 1);
  assert.match(result.citations[0].quote, /^\(4\.49\) The resulting equation.*VBE\.$/);
  assert.doesNotMatch(result.answer + result.citations[0].quote, /\uFFFD/);
  process.exit(0);
}
if (profile === 'equations') {
  const [bias, voltage] = results;
  const normalize = s => s.replace(/[۰-۹]/g, c => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/٫/g, '.');
  assert.match(normalize(bias.answer), /47\.08/);
  assert.match(bias.answer, /میکرو|[μµu]A/i);
  assert.ok(bias.citations.some(({quote}) => quote.includes('(12 V − 0.7 V)/(240 kΩ)')));
  assert.match(normalize(voltage.answer), /6\.13/);
  assert.match(voltage.answer, /منفی|[−-]/);
  assert.match(voltage.answer, /معکوس|وارون/);
  assert.ok(voltage.citations.some(({quote}) => quote.includes('−6.13 V')));
  process.exit(0);
}
if (profile === 'contents' || profile === 'outline_only') {
  const [outline, followup] = results;
  assert.deepEqual([...outline.answer.matchAll(/صفحه (\d+) —/gu)].map(match => Number(match[1])),
    [1, 2, 5, 8, 14, 23, 23, 24, 24, 26, 30, 31, 38, 39, 41, 45, 47, 49, 51, 54, 54, 55, 57, 64, 68, 76, 79, 85, 91, 96, 99]);
  assert.equal(outline.citations.length, 31);
  assert.ok(outline.citations.every(({ quote }) => outline.answer.includes(quote)));
  assert.match(outline.citations.at(-1).quote, /4\.11 PNP TRANSISTORS/);
  if (profile === 'outline_only') process.exit(0);
  assert.ok(followup.citations.some(({ quote }) => /Z2.*turn on/i.test(quote)));
  assert.match(followup.answer, /Z[۲2]/i);
  assert.match(followup.answer.normalize("NFD").replace(/\p{M}/gu, ""), /روشن|هدایت|فعال|وارد حالت زنر|شکست/);
  process.exit(0);
}
if (profile === 'scan_unreviewed') {
  assert.match(results[0].answer, /اسکن تصویری/);
  assert.equal(results[0].citations.length, 0);
  process.exit(0);
}
if (profile === 'scan_reviewed') {
  assert.match(results[0].answer, /مقاومت.{0,30}(کم|پایین)/);
  assert.match(results[0].answer, /(بسیار بزرگ|زیاد|بالا)/);
  assert.match(results[1].answer, /۸۵|85/);
  for (const result of results) assert.ok(result.citations.some(ref => ref.reviewed));
  assert.ok(results[0].citations.some(({ quote }) => /مقاومت پیوند بسیار بزرگ/.test(quote)),
    'Reverse-bias quote matches the teacher-checked page');
  process.exit(0);
}
if (profile === 'mixed') {
  assert.ok(results[0].citations.length >= 5, 'Two long readable sources receive multiple teaching points');
  assert.ok(results[0].citations.some(({ quote }) => /[a-z]{3}/i.test(quote)));
  assert.ok(results[0].citations.some(({ quote }) => /[\u0621-\u06d3]{3}/u.test(quote)));
  assert.doesNotMatch(results[0].answer, /پوشش داده نشد/);
  process.exit(0);
}
if (profile === 'large') {
  for (const result of results) {
    assert.match(result.answer, /۳۷|37/);
    assert.ok(result.citations.some(({ quote }) => /threshold is 37 volts/i.test(quote)));
  }
  process.exit(0);
}
if (profile === "adaptive") {
  assert.ok(results.every(result => result.citations.length));
  assert.match(results[0].answer, /مثال فرضی/);
  assert.doesNotMatch(results[1].answer, /مثال فرضی|توضیح تکمیلی/);
  process.exit(0);
}
assert.equal(results[0].citations.length, 5, 'Review covers all five groups with citations');
assert.doesNotMatch(results[0].answer, /پوشش داده نشد/);
if (profile === 'fa94') {
  const [review, filters, pooling, unknown] = results;
  const normalize = s => s.replaceAll('ي', 'ی').replaceAll('ك', 'ک').replaceAll('\u200c', ' ');
  const themes = [/عامل.*هوشمند/, /فعال.*خروجی/, /نورون.*(?:خروجی|پیش بینی)/,
    /انتشار.*گرادیان/, /کانولوشن.*تصاویر/];
  const points = [...normalize(review.answer).matchAll(/^\d+\. (.+)$/gm)];
  assert.equal(points.length, themes.length);
  themes.forEach((theme, i) => {
    assert.match(points[i][1], theme);
    assert.match(normalize(review.citations[i].quote), theme);
  });
  assert.match(normalize(filters.answer), /ویژگی.*(?:متنوع|گوناگون)/);
  assert.ok(filters.citations.some(c => /ویژگی.*متنوع/.test(normalize(c.quote))));
  assert.match(pooling.answer, /\b(no|not|isn't|needn't)\b/i);
  assert.match(pooling.answer, /multiple|several|consecutive/i);
  assert.ok(pooling.citations.some(c => /خیر.*چند.*لایه/.test(normalize(c.quote))));
  assert.equal(unknown.citations.length, 0);
  assert.match(unknown.answer, /پاسخ روشنی پیدا نشد/);
  assert.doesNotMatch(unknown.answer, /1957|۱۹۵۷/);
}
if (profile === 'electronics') {
  const followup = results[1];
  assert.match(followup.answer.normalize('NFKD').replace(/\p{M}/gu, ''), /[زذ]ی?نر/);
  assert.match(followup.answer, /ولتاژ|جریان|بار/);
  assert.ok(followup.citations.length && followup.citations.some(({ quote }) =>
    /Zener|load resistance|output voltage/i.test(quote)));
  const exact = results.at(-1);
  assert.match(exact.answer, /۲۰|20/);
  assert.match(exact.answer, /Z[2۲٢][\s\S]{0,80}(روشن|هدایت|ناحیهٔ زنری)|(?:روشن|هدایت)[\s\S]{0,50}Z2/);
  assert.doesNotMatch(exact.answer, /Z[2۲٢].{0,30}(خاموش|روشن نمی)/);
  assert.ok(exact.citations.some(({ quote }) => /Z2.*turn on/i.test(quote)));
}
