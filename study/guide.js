import { topics } from './guide-content.js?v=1';

const teaching = 'intro book source ready talk search tools summary cards map makequiz teachchat publish limits reports';
const managing = 'admin models settings profiles site usage';
const routes = {
    teacher: teaching, both: teaching + ' ' + managing, admin: managing + ' limits',
    student: 'student reading cards map chat quiz', chat: 'chat reading', teachchat: 'teachchat preview chat feedback reports',
    reports: 'reports learners usage', learners: 'learners reports usage', site: 'site usage admin models profiles',
    preview: 'preview chat', feedback: 'feedback preview reports', quiz: 'quiz',
    flashcards: 'cards reading', reading: 'reading map', map: 'map reading', media: 'media reading',
};
const labels = {
    fa: ['راهنمای مودل پلاس','راهنمای تصویری','بعدی','قبلی','پایان','بستن','انتخاب گام','نمونه','مدارهای الکترونیکی',
         'دفترچهٔ جدید','افزودن منبع','پرسش','پاسخ','نمایش پاسخ','نمایش پرسش','واحد مقاومت چیست؟','اهم (Ω)','ولتاژ','جریان','مقاومت',
         'مدل','گفت‌وگو','تبدیل محتوا','بردارسازی','بازدید','پرسش','مستند','روز','بازبینی','انتشار','منابع پاسخ','فصل اول','آماده','انتخاب ابزار','شروع راهنما'],
    en: ['Moodle Plus guide','Visual guide','Next','Back','Finish','Close','Choose step','Example','Electronic Circuits',
         'New notebook','Add source','Question','Answer','Show answer','Show question','What is the unit of resistance?','Ohm (Ω)','Voltage','Current','Resistance',
         'Model','Chat','Transformation','Embedding','Views','Questions','Grounded','days','Review','Publish','Answer sources','Chapter one','Ready','Choose tool','Start guide'],
    ar: ['دليل مودل بلس','الدليل المصوّر','التالي','السابق','إنهاء','إغلاق','اختر خطوة','مثال','الدوائر الإلكترونية',
         'دفتر جديد','إضافة مصدر','سؤال','جواب','إظهار الإجابة','إظهار السؤال','ما وحدة المقاومة؟','الأوم (Ω)','الجهد','التيار','المقاومة',
         'نموذج','محادثة','تحويل المحتوى','التضمين','الزيارات','الأسئلة','موثّقة','يومًا','مراجعة','نشر','مصادر الإجابة','الفصل الأول','جاهز','اختر أداة','ابدأ الدليل'],
};

const paths = {
    book: 'M12 6Q7 3 2 5V20Q7 18 12 21Q17 18 22 20V5Q17 3 12 6V21',
    file: 'M5 2H14L20 8V22H5ZM14 2V8H20M8 12H16M8 16H14',
    chat: 'M5 3H19Q22 3 22 6V15Q22 18 19 18H9L4 22V18Q2 18 2 15V6Q2 3 5 3ZM7 9H17M7 13H13',
    quiz: 'M8 5H4V22H20V5H16M8 3H16V7H8ZM8 14L11 17L17 11',
    tools: 'M3 3H10V10H3ZM14 3H21V10H14ZM3 14H10V21H3ZM14 17H22M18 13V21',
    report: 'M3 3V21H22M8 16V10M13 16V5M18 16V8',
    cards: 'M2 9H19V21H2ZM5 6H22V18M10 15H11',
    map: 'M9 2H15V8H9ZM12 8V13M5 17V13H19V17M2 17H8V22H2ZM16 17H22V22H16Z',
};
function icon(kind) {
    return '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' + paths[kind] + '"/></svg>';
}

// These miniatures contain only static examples, never real answers or learner data.
function illustrate(key, t, num) {
    const tag = text => '<span class="tag">' + text + '</span>';
    const row = (symbol, text) => '<div class="row">' + icon(symbol) + '<strong>' + text + '</strong></div>';
    const paper = body => '<div class="paper">' + body + '</div>';
    const trio = keys => '<div class="trio">' + keys.map(([symbol, text]) => row(symbol, text)).join('') + '</div>';
    const lines = '<div class="lines"><i></i><i></i><i></i></div>';
    switch (key) {
        case 'cards':
            return '<button class="flip" type="button" aria-expanded="false"></button>';
        case 'map':
            return '<div class="tree"><b dir="ltr">V = I × R</b><svg viewBox="0 0 300 44" preserveAspectRatio="none" aria-hidden="true"><path d="M150 0V44 M50 44V32Q50 20 62 20H238Q250 20 250 32V44" fill="none" stroke="#42968d" stroke-width="2"/></svg><div>' +
                [17,18,19].map(i => '<b>' + t[i] + '</b>').join('') + '</div></div>';
        case 'reports': case 'site': case 'usage': case 'learners':
            return paper('<div class="barhead">' + icon('report') + tag(num(30) + ' ' + t[27]) + '<b>CSV</b></div>' +
                [48,32,24].map((n,i) => '<div class="metric"><span>' + t[24+i] + '</span><meter min="0" max="48" value="' + n + '"></meter><b>' + num(n) + '</b></div>').join(''));
        case 'chat': case 'talk': case 'teachchat': case 'feedback': case 'preview':
            return '<div class="chat"><div>' + t[15] + '</div><div>' + icon('chat') + '<strong>' + t[16] + '</strong><small>' + t[30] + ' · ' + t[31] + '</small></div></div>';
        case 'quiz': case 'makequiz': case 'profiles':
            return paper(row('quiz', t[15]) + '<div class="choices"><b>○ V</b><b>○ A</b><b>● Ω</b></div>' + tag(t[28]));
        case 'settings': case 'models': case 'admin':
            return paper([21,22,23].map(i => '<div class="setting">' + t[i] + tag(t[20] + '  ﹀') + '</div>').join(''));
        case 'search': case 'reading': case 'summary': case 'ready':
            return paper(row('file', t[31]) + lines + tag(key === 'ready' ? '✓ ' + t[32] : t[30] + ' · 1'));
        case 'source': case 'limits': case 'media':
            return paper(row('book', t[8]) + '<div class="upload">' + icon('file') + ' ' +
                (key === 'limits' ? 'PDF · ' + num(500) : key === 'media' ? '▶  02:15  ━━━●────' : '+ ' + t[10]) + '</div>');
        case 'book':
            return paper(row('book', t[9]) + '<div class="field">' + t[8] + '</div>' + tag('+ ' + t[10]));
        case 'publish': return trio([['file',t[31]],['quiz',t[28]],['book',t[29]]]);
        case 'tools': case 'student': return trio([['cards',t[11]],['map','V = IR'],['chat',t[21]]]);
        default: return trio([['book',t[9]],['file',t[10]],['tools',t[33]]]);
    }
}

class MoodleGuide extends HTMLElement {
    async connectedCallback() {
        if (this.shadowRoot) return;
        const mode = this.getAttribute('mode');
        if (!Object.hasOwn(routes, mode)) return;
        const lang = (this.lang || document.documentElement.lang).split('-')[0];
        const t = labels[lang] || labels.en;
        const offset = lang === 'fa' ? 0 : lang === 'ar' ? 4 : 2;
        const num = new Intl.NumberFormat(t === labels.en ? 'en' : lang).format;
        const steps = routes[mode].split(' ');
        const variant = this.getAttribute('variant');
        const root = this.attachShadow({mode:'open'});
        const css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = new URL('./guide.css?v=1', import.meta.url).href;
        const styled = new Promise(resolve => { css.onload = () => resolve(true); css.onerror = () => resolve(false); });
        const inline = variant === 'inline';
        root.innerHTML = `
          <button class="launch" type="button" aria-haspopup="dialog">${icon('book')}${inline ? t[34] : t[1]}</button>
          <dialog aria-labelledby="heading" aria-describedby="explain">
            <header>${icon('book')}<strong>${t[0]}</strong><button class="close" type="button" aria-label="${t[5]}">×</button></header>
            <div class="body">
              <div class="stage"><small class="sample">${t[7]}</small><div class="example"></div></div>
              <section aria-live="polite" aria-atomic="true">
                <h2 tabindex="-1" id="heading"></h2>
                <p id="explain"></p>
              </section>
            </div>
            <footer>
              <progress max="${steps.length}"></progress>
              <div class="controls">
                <select aria-label="${t[6]}"></select>
                <button type="button" class="back">${t[3]}</button>
                <button type="button" class="next"></button>
              </div>
            </footer>
          </dialog>`;
        root.prepend(css);
        this.dir = t === labels.en ? 'ltr' : 'rtl';
        const find = selector => root.querySelector(selector);
        const dialog = find('dialog');
        const launch = find('.launch');
        const picker = find('select');
        const next = find('.next');
        const back = find('.back');
        let index = 0;
        let storageKey;
        for (const [i, key] of steps.entries()) {
            picker.add(new Option(num(i + 1) + ' · ' + topics[key][offset], String(i)));
        }
        picker.hidden = steps.length === 1;
        const render = i => {
            index = i;
            const key = steps[i];
            const data = topics[key];
            find('#heading').textContent = data[offset];
            find('#explain').textContent = data[offset + 1];
            find('.example').innerHTML = illustrate(key, t, num);
            find('.stage').dataset.key = key;
            const flip = find('.flip');
            if (flip) {
                const face = reveal => {
                    flip.setAttribute('aria-expanded', String(reveal));
                    flip.innerHTML = '<small>' + t[reveal ? 12 : 11] + '</small><strong>' +
                        t[reveal ? 16 : 15] + '</strong><span>↻  ' + t[reveal ? 14 : 13] + '</span>';
                };
                face(false);
                flip.onclick = () => face(flip.getAttribute('aria-expanded') !== 'true');
            }
            picker.selectedIndex = i;
            back.disabled = i === 0;
            back.hidden = steps.length === 1;
            next.textContent = i === steps.length - 1 ? t[4] : t[2];
            find('progress').value = i + 1;
            find('progress').setAttribute('aria-label', num(i + 1) + ' / ' + num(steps.length));
            find('.body').scrollTop = 0;
        };
        const open = () => {
            if (dialog.open || !this.isConnected) return;
            const section = location.pathname.split('/').filter(Boolean).at(-1);
            const context = { transformations:'profiles', models:'models', settings:'settings', advanced:'settings', search:'search' };
            const first = inline || variant === 'header' ? steps.indexOf(context[section]) : -1;
            render(Math.max(0, first));
            dialog.showModal();
            find('#heading').focus({preventScroll:true});
        };
        launch.onclick = open;
        const remember = () => {
            if (storageKey) {
                try { localStorage.setItem(storageKey, 'seen'); } catch { /* Optional preference. */ }
            }
        };
        // The native close event is queued and can be lost on immediate navigation.
        const finish = () => { remember(); dialog.close(); };
        find('.close').onclick = finish;
        dialog.oncancel = remember;
        picker.onchange = () => render(picker.selectedIndex);
        next.onclick = () => index === steps.length - 1 ? finish() : render(index + 1);
        back.onclick = () => { if (index > 0) render(index - 1); };
        dialog.onclose = () => launch.focus({preventScroll:true});
        if (inline || this.getAttribute('auto') === '0' || !await styled) return;
        let account = this.getAttribute('account');
        if (!account && this.hasAttribute('course')) {
            try {
                const url = new URL('../guide.php', import.meta.url);
                url.searchParams.set('id', this.getAttribute('course'));
                url.searchParams.set('key', '1');
                const response = await fetch(url, {cache:'no-store'});
                if (response.ok) account = (await response.json()).account;
            } catch { /* Manual launch stays available. */ }
        }
        if (!account || !this.isConnected || document.querySelector('dialog[open],[role="dialog"][data-state="open"]')) return;
        storageKey = 'mp:guide:1:' + account + ':' + mode;
        try { if (localStorage.getItem(storageKey)) return; } catch { return; }
        open();
    }
}

if (!customElements.get('mp-guide')) customElements.define('mp-guide', MoodleGuide);
const script = document.querySelector('script[data-mp-mode]');
if (script) {
    const host = document.createElement('mp-guide');
    host.setAttribute('mode', script.dataset.mpMode);
    host.setAttribute('account', script.dataset.mpAccount);
    host.setAttribute('auto', script.dataset.mpAuto);
    (document.querySelector('#mp-guide-home') || document.querySelector('#region-main') || document.body).prepend(host);
}
