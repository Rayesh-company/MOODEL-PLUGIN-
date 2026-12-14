const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const readline = require('node:readline');
const { chromium } = require(process.env.RAYESH_PLAYWRIGHT_MODULE || 'playwright');

const container = process.env.RAYESH_FIXTURE_MOODLE_CONTAINER || 'rayesh-qualification-web-1';
const moodleUrl = process.env.RAYESH_FIXTURE_MOODLE_URL || 'http://127.0.0.1:8093';
const checkGenerated = process.env.RAYESH_FIXTURE_ASSISTANT_BROWSER_GENERATED === '1';
const deadlineMs = 30_000;

async function tabTo(page, control) {
    for (let index = 0; index < 100; index++) {
        await page.keyboard.press('Tab');
        if (await control.evaluate((element) => element === document.activeElement)) {
            assert.ok(await control.evaluate((element) => {
                const style = getComputedStyle(element);
                return element.matches(':focus-visible') && (style.boxShadow !== 'none'
                    || (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0));
            }), 'Keyboard focus needs a visible indicator.');
            return;
        }
    }
    assert.fail('Tab navigation did not reach a required control.');
}

async function contrast(control) {
    return control.evaluate((element) => {
        const luminance = (css) => css.match(/[\d.]+/g).map(Number).slice(0, 3).map((value) => {
            const channel = value / 255;
            return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        }).reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
        const style = getComputedStyle(element);
        if (style.backgroundImage !== 'none' || style.backgroundColor.match(/[\d.]+/g).length !== 3 || style.opacity !== '1') {
            return null;
        }
        const values = [luminance(style.color), luminance(style.backgroundColor)];
        return (Math.max(...values) + 0.05) / (Math.min(...values) + 0.05);
    });
}

async function journey(browser, fixture, language, width) {
    const persian = language === 'fa';
    const context = await browser.newContext({ baseURL: moodleUrl, locale: language, viewport: { width, height: 844 } });
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(7500);
        await page.goto(`/login/index.php?lang=${language}`);
        await page.locator('#username').fill(fixture.username);
        await page.locator('#password').fill(fixture.password);
        await page.locator('#loginbtn').press('Enter');
        await page.waitForURL((url) => !url.pathname.endsWith('/login/index.php'));
        const cmid = persian ? fixture.practiceId : fixture.explainId;
        await page.goto(`/mod/rayeshassistant/view.php?id=${cmid}&lang=${language}`);
        const main = page.getByRole('main');
        const question = main.getByRole('textbox', { name: persian ? 'پرسش شما دربارهٔ درس' : /question/i });
        const ask = main.getByRole('button', { name: persian ? 'پرسیدن' : 'Ask', exact: true });
        assert.match(await question.ariaSnapshot(), /textbox/);
        const cq = await contrast(ask);
        assert.ok(cq >= 4.5, `Action contrast was ${cq}.`);
        await tabTo(page, question);
        await question.fill(persian ? 'كيـفِيت' : 'Area');
        await tabTo(page, ask);
        const started = performance.now();
        await page.keyboard.press('Enter');
        const evidence = main.locator('blockquote[lang][dir=auto]').first();
        const citation = main.getByRole('link', { name: persian ? /00:00\.000 – 00:00\.400/ : /00:00\.600 – 00:01\.000/ });
        const expected = persian ? fixture.persianEvidence : 'Example of group evidence. Area A = πr².';
        await evidence.filter({ hasText: expected }).waitFor();
        assert.equal(await evidence.innerText(), expected);
        assert.equal(await evidence.evaluate((node) => getComputedStyle(node).direction), persian ? 'rtl' : 'ltr');
        assert.equal(await evidence.getAttribute('lang'), language);
        const target = new URL(await citation.getAttribute('href'), page.url());
        assert.equal(target.pathname, '/mod/resource/view.php');
        assert.equal(target.searchParams.get('id'), String(fixture.sourceId));
        assert.match(await main.ariaSnapshot(), persian ? /با بیان خودتان/u : /address your question/i);
        await page.waitForFunction(() => document.getElementById('assistant-response') === document.activeElement);
        const elapsed = performance.now() - started;
        assert.ok(elapsed < deadlineMs, 'The browser answer missed the local deadline.');
        assert.ok((await page.request.get(target.toString())).ok(), 'The learner could not open the cited Moodle File.');
        const published = await page.request.get(target.toString(), { params: { redirect: 1 } });
        assert.ok(published.ok() && (await published.text()).includes(expected), 'The native citation did not resolve to the exact approved passage.');
        const layout = await page.locator('html').evaluate((node) => [node.lang, getComputedStyle(node).direction, node.scrollWidth, innerWidth]);
        assert.deepEqual(layout, [language, persian ? 'rtl' : 'ltr', width, width]);

        await question.fill('unknownmatterzxy');
        await ask.press('Enter');
        await main.locator('#assistant-response + [role=status]').waitFor();
        assert.match(await main.ariaSnapshot(), persian ? /status:.*شواهد تأییدشده‌ای/u : /status:.*could not find approved course evidence/i);
        assert.equal(await main.locator('#assistant-response + p + ol').count(), 0);
        console.log(`${language} ${width}px citation exact; contrast ${cq.toFixed(2)}:1; native answer ${(elapsed / 1000).toFixed(2)} s`);
        await page.goto(`/mod/rayeshassistant/view.php?id=${fixture.hintsId}&lang=${language}`);
        const getHint = main.getByRole('button', { name: persian ? 'دریافت راهنمایی' : 'Get a hint' });
        await question.fill('كيـفِيت');
        await getHint.press('Enter');
        await main.locator('#assistant-response').waitFor();
        await main.getByRole('link', { name: /00:00\.000 – 00:00\.400/ }).waitFor();
        assert.equal(await main.locator('blockquote').count(), 0, 'Hints first should omit source excerpts.');
        assert.ok(!(await main.innerText()).includes(fixture.persianEvidence), 'Hints first printed the approved source passage.');
        console.log(`${language} ${width}px Hints first showed an approved source pointer and no excerpt.`);
    } finally {
        await context.close();
    }
}

async function generatedJourney(browser, fixture) {
    const context = await browser.newContext({ baseURL: moodleUrl, locale: 'fa', viewport: { width: 390, height: 844 } });
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(7500);
        await page.goto('/login/index.php?lang=fa');
        await page.locator('#username').fill(fixture.username);
        await page.locator('#password').fill(fixture.password);
        await page.locator('#loginbtn').press('Enter');
        await page.waitForURL((url) => !url.pathname.endsWith('/login/index.php'));
        await page.goto(`/mod/rayeshassistant/view.php?id=${fixture.pilotId}&lang=fa`);

        const main = page.getByRole('main');
        const question = main.getByRole('textbox', { name: 'پرسش شما دربارهٔ درس' });
        const explain = main.getByRole('button', { name: 'توضیح بده', exact: true });
        const references = main.getByRole('button', { name: 'یافتن منابع', exact: true });
        async function post(action, label) {
            try {
                await action.waitFor();
                const [response] = await Promise.all([
                    page.waitForResponse((response) =>
                        response.request().method() === 'POST' && new URL(response.url()).pathname === '/mod/rayeshassistant/view.php'),
                    action.evaluate((button) => button.form.requestSubmit(button)),
                ]);
                await response.finished();
                await page.waitForLoadState('domcontentloaded');
            } catch (error) {
                throw new Error(`${label}: ${error.message}`);
            }
        }
        async function submit(action, text, label) {
            await question.fill(text);
            await post(action, label);
        }
        const pending = main.locator('[data-region="assistant-pending"]');
        async function collect() {
            const checkAnswer = pending.getByRole('button', { name: 'بررسی پاسخ' });
            for (let attempt = 0; attempt < 15 && await pending.isVisible(); attempt++) {
                await post(checkAnswer, 'Collect Generated Explain');
                if (await pending.isVisible()) {
                    await new Promise((resolve) => setTimeout(resolve, 150));
                }
            }
            assert.equal(await pending.isVisible(), false, 'The buffered answer stayed pending after its provider completed.');
        }
        await submit(explain, 'این پرسش برای شبیه‌سازی قطعی است؟', 'Unavailable Explain');
        await pending.waitFor();
        await collect();
        assert.match(await main.locator('#assistant-response + [role=status]').innerText(), /توضیح در حال حاضر در دسترس نیست/);
        assert.equal(await main.locator('[data-region="assistant-directanswer"]').count(), 0);

        await submit(references, 'کیفیت', 'Find References');
        assert.equal(await main.locator('blockquote').first().innerText(), fixture.reference);
        assert.equal(await main.locator('[data-region="assistant-directanswer"]').count(), 0);

        await submit(explain, 'برداشت کوتاه این متن آموزشی چیست؟', 'Generated Explain');
        await pending.waitFor();
        assert.match(await main.locator('#assistant-response + [role=status]').innerText(), /در حال آماده کردن توضیح/);
        assert.equal(await main.locator('[data-region="assistant-directanswer"]').count(), 0);
        await page.goto(`/mod/rayeshassistant/view.php?id=${fixture.pilotId}&lang=fa`);
        await pending.waitFor();
        await collect();
        const answer = main.locator('[data-region="assistant-directanswer"]');
        const explanation = main.locator('[data-region="assistant-explanation"]');
        assert.equal(await answer.locator('p[lang=fa][dir=auto]').innerText(), 'این پاسخ کوتاه آزمایشی است.');
        assert.equal(await explanation.locator('p[lang=fa][dir=auto]').innerText(), 'این توضیح بر بخش تأییدشدهٔ متن تکیه دارد.');
        assert.ok(await answer.evaluate((node) =>
            node.nextElementSibling?.getAttribute('data-region') === 'assistant-explanation'), 'The answer must precede the explanation.');
        const summary = answer.locator('summary');
        assert.match(await summary.innerText(), /00:00\.000 – 00:00\.050/);
        const excerpt = answer.locator('blockquote[lang=fa][dir=auto]');
        assert.equal(await excerpt.isVisible(), false);
        await tabTo(page, summary);
        await page.keyboard.press('Enter');
        assert.ok(await excerpt.isVisible());
        assert.equal(await excerpt.innerText(), fixture.evidence);
        assert.equal(await excerpt.evaluate((node) => getComputedStyle(node).direction), 'rtl');
        assert.equal(await page.locator('html').evaluate((node) => node.scrollWidth), 390);
        const link = answer.getByRole('link', { name: 'باز کردن رونوشت تأییدشدهٔ «Generated Explain evidence»' });
        const target = new URL(await link.getAttribute('href'), page.url());
        assert.equal(target.pathname, '/mod/rayeshassistant/transcript.php');
        assert.equal(target.searchParams.get('id'), String(fixture.pilotId));
        const published = await page.request.get(target.toString());
        assert.ok(published.ok() && (await published.text()).includes(fixture.evidence), 'The authorized transcript link did not open.');
        await submit(explain, 'برداشت کوتاه این متن آموزشی چیست؟', 'Generated Explain before withdrawal');
        await pending.waitFor();
        return { context, page, target, fixture, collect };
    } catch (error) {
        await context.close();
        throw error;
    }
}

async function main() {
    assert.ok(process.env.RAYESH_FIXTURE_PROCESSING_URL && process.env.RAYESH_FIXTURE_PROCESSING_SECRET,
        'Set the isolated processing fixture endpoint and installation credential.');
    const browser = await chromium.launch({ channel: 'msedge' });
    const generatedFlags = checkGenerated ? ['-e', 'RAYESH_FIXTURE_ASSISTANT_BROWSER_GENERATED=1'] : [];
    const cli = spawn('docker', ['exec', '-i', '--user', 'www-data', '-w', '/var/www/html',
        '-e', 'RAYESH_FIXTURE_PROCESSING_URL', '-e', 'RAYESH_FIXTURE_PROCESSING_SECRET', '-e', 'RAYESH_FIXTURE_TEST_ASSISTANT=1',
        '-e', 'RAYESH_FIXTURE_ASSISTANT_HTTP=1', '-e', 'RAYESH_FIXTURE_ASSISTANT_BROWSER=1',
        ...generatedFlags,
        container, 'php', 'public/local/rayeshcore/tests/fixtures/course_knowledge.php'], { stdio: ['pipe', 'pipe', 'inherit'] });
    const exit = once(cli, 'close');
    const watchdog = setTimeout(() => cli.stdin.destroy(), 90_000);
    let runs = 0;
    let generated = null;
    let generatedRuns = 0;
    try {
        for await (const line of readline.createInterface({ input: cli.stdout })) {
            if (line.startsWith('GENERATED ')) {
                const fixture = JSON.parse(line.slice('GENERATED '.length));
                try {
                    generated = await generatedJourney(browser, fixture);
                    cli.stdin.write('revoke\n');
                } catch (error) {
                    throw new Error(error.message.replaceAll(fixture.password, '<fixture password>'));
                }
                continue;
            }
            if (line === 'GENERATED_REVOKED') {
                assert.ok(generated, 'Expected a previous authorized answer and transcript link.');
                const { page, context, target, fixture, collect } = generated;
                await collect();
                const main = page.getByRole('main');
                assert.match(await main.locator('#assistant-response + [role=status]').innerText(), /توضیح در حال حاضر در دسترس نیست/);
                assert.equal(await main.locator('[data-region="assistant-directanswer"]').count(), 0,
                    'Collecting after withdrawal released a buffered answer.');
                const revoked = await page.request.get(target.toString());
                assert.ok(!(await revoked.text()).includes(fixture.evidence), 'The old link exposed the now unavailable transcript.');
                const native = await page.request.get('/mod/resource/view.php', { params: { id: fixture.sourceId, redirect: 1 } });
                assert.ok((await native.text()).includes(fixture.evidence), 'The native File should remain visible in this case.');
                await context.close();
                generated = null;
                generatedRuns += 1;
                console.log('Generated Explain polled privately and preserved Persian reading order, keyboard access, and revocation.');
                cli.stdin.write('done\n');
                continue;
            }
            if (!line.startsWith('BROWSER ')) {
                console.log(line);
                continue;
            }
            const fixture = JSON.parse(line.slice('BROWSER '.length));
            try {
                await journey(browser, fixture, 'fa', 390);
                await journey(browser, fixture, 'en', 1280);
                runs += 1;
                cli.stdin.end('done\n');
            } catch (error) {
                throw new Error(error.message.replaceAll(fixture.password, '<fixture password>'));
            }
        }
        const [code] = await exit;
        assert.equal(code, 0, 'The isolated Moodle course and Assistant fixture failed.');
        assert.equal(runs, 1, 'Expected one native browser qualification run.');
        assert.equal(generatedRuns, checkGenerated ? 1 : 0, 'Expected the requested Generated Explain browser run.');
    } finally {
        clearTimeout(watchdog);
        cli.stdin.destroy();
        await browser.close();
        await exit;
    }
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
});
