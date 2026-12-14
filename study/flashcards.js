// Enhance the published Moodle Page in place. Keep native disclosures as the
// fallback for older browsers and for pages with a different structure.
const labels = {
    fa: ['کارت', 'پرسش', 'پاسخ', 'نمایش پاسخ', 'نمایش پرسش', 'قبلی', 'بعدی', 'از ابتدا'],
    ar: ['بطاقة', 'السؤال', 'الإجابة', 'عرض الإجابة', 'عرض السؤال', 'السابق', 'التالي', 'من البداية'],
    en: ['Card', 'Question', 'Answer', 'Show answer', 'Show question', 'Previous', 'Next', 'Start over'],
};

function element(tag, className, text) {
    const node = document.createElement(tag);
    node.className = className;
    if (text) node.textContent = text;
    return node;
}

function startDeck(root) {
    const cards = Array.from(root.querySelectorAll(':scope > .card[id^="practice-"]'));
    const contents = cards.map(card => ({
        question: card.querySelector('h4 bdi'),
        answer: card.querySelector('details > div'),
    }));
    if (!cards.length || contents.some(item => !item.question || !item.answer)) return;
    const lang = root.lang.split('-')[0];
    const [card, question, answer, show, hide, previous, next, restart] = labels[lang] || labels.en;
    const format = new Intl.NumberFormat(labels[lang] ? lang : 'en');
    const reviewLabels = {
        en: ['Mark for review', 'Marked for review', 'Review marked cards', 'Full deck'],
        fa: ['برای مرور', 'برای مرور انتخاب شد', 'مرور کارت‌های انتخابی', 'همهٔ کارت‌ها'],
        ar: ['تحديد للمراجعة', 'محدد للمراجعة', 'مراجعة البطاقات المحددة', 'كل البطاقات'],
    };
    const [markText, markedText, retryText, allText] = reviewLabels[lang] || reviewLabels.en;
    const marked = new Set();
    const all = contents.map((_, id) => id);
    let order = all;
    let index = 0;
    let revealed = false;
    const deck = element('section', 'mp-deck');
    const status = element('div', 'mp-status');
    const count = element('span', 'mp-count');
    count.setAttribute('aria-live', 'polite');
    const progress = element('progress', 'mp-progress');
    progress.setAttribute('aria-label', card);
    progress.max = cards.length;
    status.append(count, progress);
    const face = element('div', 'mp-face');
    const side = element('span', 'mp-side');
    const copy = element('div', 'mp-copy');
    const flip = element('button', 'btn btn-primary mp-flip');
    flip.type = 'button';
    const live = element('div', 'mp-live');
    live.setAttribute('aria-live', 'polite');
    live.setAttribute('aria-atomic', 'true');
    live.append(side, copy);
    face.append(live, flip);
    const nav = element('div', 'mp-nav');
    const back = element('button', 'btn btn-outline-primary', previous);
    const forward = element('button', 'btn btn-outline-primary', next);
    back.type = forward.type = 'button';
    const mark = element('button', 'btn btn-outline-secondary mp-mark');
    const retry = element('button', 'btn btn-primary');
    const reset = element('button', 'btn btn-outline-secondary', allText);
    mark.type = retry.type = reset.type = 'button';
    nav.append(back, forward, mark, retry, reset);
    deck.append(status, face, nav);
    const hint = root.querySelector(':scope > p.text-muted');
    if (hint) hint.hidden = true;
    cards[0].before(deck);
    for (const original of cards) original.hidden = true;

    function render() {
        const position = element('bdi', '', format.format(index + 1) + ' / ' + format.format(order.length));
        position.dir = 'ltr';
        count.replaceChildren(card + ' ', position);
        progress.max = order.length;
        progress.value = index + 1;
        const id = order[index];
        const current = contents[id];
        mark.hidden = !revealed;
        mark.setAttribute('aria-pressed', String(marked.has(id)));
        mark.textContent = marked.has(id) ? markedText : markText;
        retry.hidden = !marked.size;
        retry.textContent = retryText + ' (' + format.format(marked.size) + ')';
        reset.hidden = order === all;
        side.textContent = revealed ? answer : question;
        copy.replaceChildren(revealed ? current.answer : current.question);
        face.classList.toggle('mp-revealed', revealed);
        flip.textContent = revealed ? hide : show;
        flip.setAttribute('aria-expanded', String(revealed));
        back.disabled = index === 0;
        forward.textContent = index === order.length - 1 ? restart : next;
        back.hidden = forward.hidden = order.length === 1;
    }

    function move(to) {
        index = to;
        revealed = false;
        render();
        deck.scrollIntoView({block: 'nearest'});
    }
    back.addEventListener('click', () => move(index - 1));
    forward.addEventListener('click', () => move((index + 1) % order.length));
    mark.addEventListener('click', () => {
        const id = order[index];
        if (marked.has(id)) marked.delete(id);
        else marked.add(id);
        render();
    });
    retry.addEventListener('click', () => {
        order = all.filter(id => marked.has(id));
        move(0);
        flip.focus();
    });
    reset.addEventListener('click', () => {
        order = all;
        move(0);
        flip.focus();
    });
    face.addEventListener('click', event => {
        if (event.target.closest('a, input, select, textarea')) return;
        if (!event.target.closest('button') && !window.getSelection()?.isCollapsed) return;
        revealed = !revealed;
        render();
        deck.scrollIntoView({block: 'nearest'});
    });
    function returnToCard() {
        const target = cards.findIndex(node => '#' + node.id === location.hash);
        if (target >= 0) {
            if (!order.includes(target)) order = all;
            index = order.indexOf(target);
            revealed = true;
        }
        render();
    }
    window.addEventListener('hashchange', returnToCard);
    returnToCard();
}

const root = document.querySelector('#region-main .card[id^="practice-"]')?.parentElement;
if (root) startDeck(root);
