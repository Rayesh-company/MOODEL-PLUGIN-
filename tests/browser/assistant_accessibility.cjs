const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const readline = require('node:readline');
const { chromium } = require(process.env.RAYESH_PLAYWRIGHT_MODULE || 'playwright');

const container = process.env.RAYESH_FIXTURE_MOODLE_CONTAINER || 'rayesh-qualification-web-1';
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
    const context = await browser.newContext({ baseURL: 'http://127.0.0.1:8093', locale: language, viewport: { width, height: 844 } });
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
    } finally {
        await context.close();
    }
}

async function main() {
    assert.ok(process.env.RAYESH_FIXTURE_PROCESSING_URL && process.env.RAYESH_FIXTURE_PROCESSING_SECRET,
        'Set the isolated processing fixture endpoint and installation credential.');
    const browser = await chromium.launch({ channel: 'msedge' });
    const cli = spawn('docker', ['exec', '-i', '--user', 'www-data', '-w', '/var/www/html',
        '-e', 'RAYESH_FIXTURE_PROCESSING_URL', '-e', 'RAYESH_FIXTURE_PROCESSING_SECRET', '-e', 'RAYESH_FIXTURE_TEST_ASSISTANT=1',
        '-e', 'RAYESH_FIXTURE_ASSISTANT_HTTP=1', '-e', 'RAYESH_FIXTURE_ASSISTANT_BROWSER=1',
        container, 'php', 'public/local/rayeshcore/tests/fixtures/course_knowledge.php'], { stdio: ['pipe', 'pipe', 'inherit'] });
    const exit = once(cli, 'close');
    const watchdog = setTimeout(() => cli.stdin.destroy(), 90_000);
    let runs = 0;
    try {
        for await (const line of readline.createInterface({ input: cli.stdout })) {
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
