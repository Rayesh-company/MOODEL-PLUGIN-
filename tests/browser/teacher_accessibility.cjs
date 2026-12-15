const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { chromium } = require(process.env.RAYESH_PLAYWRIGHT_MODULE || 'playwright');

const baseURL = 'http://127.0.0.1:8093';
const run = randomBytes(6).toString('hex');
const password = `${randomBytes(18).toString('hex')}Aa9!`;
const container = process.env.RAYESH_FIXTURE_MOODLE_CONTAINER || 'rayesh-qualification-web-1';
const fixture = 'public/local/aiquizgen/tests/fixtures/accessibility_browser.php';
const issues = [];

function cli(mode, language) {
    const result = spawnSync('docker', [
        'exec', '--user', 'www-data', '-w', '/var/www/html', '--env', 'RAYESH_FIXTURE_TEACHER_PASSWORD', container,
        'php', fixture, mode, run, language,
    ], { encoding: 'utf8', env: { ...process.env, RAYESH_FIXTURE_TEACHER_PASSWORD: password }, timeout: 30_000 });
    if (result.status !== 0) {
        throw new Error(`Synthetic Moodle ${mode} failed (${result.status}): ${result.stderr.trim()}`);
    }
    return JSON.parse(result.stdout);
}

async function login(page, username) {
    try {
        await page.goto('/login/index.php');
        await page.locator('#username').fill(username);
        await page.locator('#password').fill(password);
        await page.locator('#loginbtn').press('Enter');
        await page.waitForURL((url) => !url.pathname.endsWith('/login/index.php'));
    } catch {
        throw new Error('The synthetic teacher could not sign in through Moodle.');
    }
}

async function keyboardFocus(page, target) {
    for (let index = 0; index < 120; index++) {
        await page.keyboard.press('Tab');
        if (await target.evaluate((element) => element === document.activeElement)) {
            assert.ok(await target.evaluate((element) => {
                const style = getComputedStyle(element);
                const indicator = (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) || style.boxShadow !== 'none';
                return element.matches(':focus-visible') && indicator;
            }), 'The keyboard-focused control has no visible outline or focus shadow.');
            return;
        }
    }
    throw new Error('Tab navigation did not reach the control.');
}

async function field(page, selector) {
    const element = page.locator(selector);
    await element.waitFor();
    assert.ok(await element.evaluate((input) => Array.from(input.labels || []).some((label) => label.textContent.trim())),
        `No native label for ${selector}.`);
    return element;
}

async function contrast(element) {
    return element.evaluate((node) => {
        const rgba = (css) => css.match(/[\d.]+/g).map(Number);
        const over = (front, back) => {
            const alpha = front[3] ?? 1;
            return back.map((value, index) => front[index] * alpha + value * (1 - alpha));
        };
        const weights = [0.2126, 0.7152, 0.0722];
        const luminance = (rgb) => rgb.reduce((sum, channel, index) => {
            const value = channel / 255;
            return sum + weights[index] * (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
        }, 0);
        const backgrounds = [];
        for (let current = node; current; current = current.parentElement) {
            const style = getComputedStyle(current);
            if (style.backgroundImage !== 'none' || Number(style.opacity) !== 1) {
                return null;
            }
            backgrounds.unshift(rgba(style.backgroundColor));
        }
        const background = backgrounds.reduce((back, front) => over(front, back), [255, 255, 255]);
        const foreground = over(rgba(getComputedStyle(node).color), background);
        const [dark, light] = [luminance(background), luminance(foreground)].sort((a, b) => a - b);
        return (light + 0.05) / (dark + 0.05);
    });
}

async function observe(page, language, name, sample) {
    const state = await page.locator('html').evaluate((html) => ({
        language: html.lang, direction: getComputedStyle(html).direction, width: innerWidth, contentWidth: html.scrollWidth,
    }));
    assert.ok(state.language.startsWith(language), `${name} did not retain the selected Moodle language.`);
    assert.equal(state.direction, language === 'fa' ? 'rtl' : 'ltr', `${name} document direction.`);
    if (state.contentWidth > state.width + 1) {
        issues.push(`${language} ${name} overflows horizontally (${state.contentWidth}px at ${state.width}px).`);
    }
    const ratio = await contrast(sample);
    if (ratio === null || ratio < 4.5) {
        issues.push(`${language} ${name} control contrast was ${ratio === null ? 'unmeasurable' : ratio.toFixed(2)}.`);
    }
    console.log(`${language} ${name} ${state.width}px ${state.direction}, contrast ${ratio?.toFixed(2) ?? 'unmeasurable'}`);
}

async function journey(browser, language, viewport) {
    const { courseId, username } = cli('seed', language);
    const context = await browser.newContext({ baseURL, locale: language, viewport });
    const page = await context.newPage();
    const main = page.getByRole('main');
    page.setDefaultTimeout(7500);
    try {
        await login(page, username);
        await page.goto(`/local/rayeshcore/studio.php?id=${courseId}`);
        const source = await field(page, 'select[name=source]');
        const sourceSubmit = page.locator('form:has(select[name=source]) input[type=submit]');
        await observe(page, language, 'source registration', sourceSubmit);
        await keyboardFocus(page, source);
        await source.press('Home');
        await source.press('ArrowDown');
        assert.match(await source.evaluate((element) => element.selectedOptions[0].textContent), /geometry\.txt/u);
        await keyboardFocus(page, sourceSubmit);
        await page.keyboard.press('Enter');
        const selectedSource = main.locator('#rayesh-selected-source');
        await selectedSource.waitFor();
        const nextPackage = selectedSource.locator('a[href*="/packages.php"]');
        if (await nextPackage.count()) {
            await nextPackage.click();
        } else {
            await main.locator('.rayesh-studio details summary').click();
            await main.locator('.rayesh-studio details a[href*="/packages.php"]').click();
        }

        const packageName = language === 'fa' ? 'هندسه Geometry' : 'Geometry هندسه';
        await (await field(page, 'input[name=name]')).fill(packageName);
        await (await field(page, 'textarea[name=objective]')).fill('مساحت دایره A = πr²');
        await page.locator('form:has(input[name=name]) input[type=submit]').press('Enter');
        if (page.url().includes('/packages.php')) {
            await page.getByRole('link', { name: packageName, exact: true }).click();
        }

        const title = `${packageName} · ${run}`;
        const jobTitle = await field(page, '#quizdraft-title');
        const jobLanguage = await field(page, '#quizdraft-language');
        const jobCount = await field(page, '#quizdraft-count');
        const jobSource = await field(page, '#menu-source');
        const jobsURL = page.url();
        const preferredLanguage = language === 'fa' ? 'en' : 'fa';
        await jobTitle.fill(title);
        await jobLanguage.selectOption(preferredLanguage);
        const jobsSubmit = page.locator('form:has(#quizdraft-title) button[type=submit]');
        const [currentSource] = await jobSource.selectOption({ index: 1 });
        const typeAlert = main.locator('#quizdraft-error[role=alert]');
        for (const [description, count, types] of [['no types', '4', []], ['too many types', '1', ['truefalse', 'multichoice']]]) {
            await jobCount.fill(count);
            for (const type of ['truefalse', 'multichoice']) {
                await page.locator(`#quizdraft-${type}`).setChecked(types.includes(type));
            }
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                jobsSubmit.press('Enter'),
            ]);
            if (await typeAlert.count()) {
                assert.match(await typeAlert.innerText(), language === 'fa' ? /دست‌کم یک نوع پرسش/u : /at least one question type/);
                assert.equal(await jobTitle.inputValue(), title, `${description} lost the draft title.`);
                assert.equal(await jobLanguage.inputValue(), preferredLanguage, `${description} lost the generation language.`);
                assert.equal(await jobCount.inputValue(), count, `${description} lost the question count.`);
                assert.equal(await jobSource.inputValue(), currentSource, `${description} lost the source selection.`);
                assert.deepEqual(await main.locator('fieldset input[name="types[]"]:checked').evaluateAll(
                    (inputs) => inputs.map((input) => input.value),
                ), types, `${description} did not preserve the checked types.`);
                assert.ok(await typeAlert.evaluate((alert) => alert === document.activeElement), `${description} did not focus the alert.`);
                assert.equal(await main.locator('fieldset').getAttribute('aria-describedby'), 'quizdraft-error');
            } else {
                issues.push(`${language} generation form did not recover from ${description}.`);
                await page.goto(jobsURL);
                await jobTitle.fill(title);
                await jobLanguage.selectOption(preferredLanguage);
                await jobSource.selectOption(currentSource);
            }
        }
        await jobLanguage.selectOption(language);
        await jobCount.fill('1');
        await page.locator('#quizdraft-truefalse').check();
        await page.locator('#quizdraft-multichoice').uncheck();
        await observe(page, language, 'generation form', jobsSubmit);
        cli('disabledtype', language);
        await jobsSubmit.press('Enter');
        const statusText = language === 'fa' ? 'درخواست در صف قرار گرفت.' : 'The processing request was queued.';
        const status = page.getByText(statusText);
        await status.waitFor();
        if (!await status.evaluate((node) => Boolean(node.closest('[role=status], [role=alert], [aria-live=polite], [aria-live=assertive]')))) {
            issues.push(`${language} queued receipt has no status or alert semantics.`);
        }

        cli('draft', language);
        await page.reload();
        await main.locator('a[href*="/review.php"]').click();
        assert.match(await main.innerText(), /مساحت دایره A = πr²/u);
        await main.locator('a[href*="/edit.php"]').click();
        const editURL = page.url();
        const edited = 'مساحت دایره A = πr² · radius r';
        await (await field(page, '#draftedit-questiontext')).fill(edited);
        const mark = await field(page, '#draftedit-mark');
        await mark.fill('0');
        const save = page.locator('button[name=action][value=save]');
        await observe(page, language, 'draft editor', save);
        await keyboardFocus(page, save);
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 3500 }).catch(() => undefined),
            page.keyboard.press('Enter'),
        ]);
        const retained = page.locator('#draftedit-questiontext');
        if (await retained.count() && await retained.inputValue() === edited) {
            if (!await mark.evaluate((input) => !input.validity.valid && input === document.activeElement)) {
                issues.push(`${language} native mark validation did not focus the invalid field.`);
            }
        } else {
            issues.push(`${language} invalid mark replaces the draft editor and discards unsaved question text.`);
            console.log(issues.at(-1));
            await page.goto(editURL);
            await page.locator('#draftedit-questiontext').fill(edited);
        }
        // Exercise the server's validation as well as native browser constraints.
        await mark.fill('0');
        await save.evaluate((button) => { button.form.noValidate = true; });
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            save.press('Enter'),
        ]);
        const error = main.getByRole('alert').filter({ hasText: language === 'fa' ? 'بیشتر از صفر' : 'positive mark' });
        if (await error.count() && await retained.count() && await retained.inputValue() === edited) {
            if (!await error.evaluate((node) => document.activeElement === node)) {
                issues.push(`${language} server validation preserved the edit but did not focus the error alert.`);
            }
        } else {
            issues.push(`${language} server validation did not retain the edit with an accessible alert.`);
            await page.goto(editURL);
            await page.locator('#draftedit-questiontext').fill(edited);
        }
        await mark.fill('2.5');
        await save.press('Enter');
        await page.waitForURL('**/review.php?*');
        assert.match(await main.innerText(), /مساحت دایره A = πr² · radius r/u);
        const savedReview = page.url();
        const regenerate = main.locator('button[name=action][value=regenerate]');
        assert.equal(await regenerate.count(), 1, 'The question card should offer regeneration from the saved draft.');
        await regenerate.press('Enter');
        await page.waitForURL('**/jobs.php?*queued=*');
        await main.getByText(statusText).waitFor();
        await page.goto(savedReview);
        assert.match(await main.innerText(), /مساحت دایره A = πr² · radius r/u);

        await main.locator('a[href*="/release.php"]').click();
        await main.locator('form:has(input[name=approve]) button[type=submit]').press('Enter');
        const purpose = await field(page, 'select[name=purpose]');
        await purpose.selectOption('graded');
        await field(page, 'select[name=bankcmid]');
        await field(page, 'select[name=sectionid]');
        const authorization = page.locator('form:has(select[name=purpose]) input[type=submit]');
        await observe(page, language, 'native release form', authorization);
        await authorization.press('Enter');
        await main.locator('form[action*="/publish.php"] button[type=submit]').press('Enter');
        await page.waitForURL('**/local/aiquizgen/publish.php?*');
        const publishURL = page.url();
        const publish = main.locator('form button[type=submit]');
        await keyboardFocus(page, publish);
        await page.keyboard.press('Enter');
        await page.waitForURL('**/mod/quiz/view.php?*');
        const nativeURL = page.url();
        assert.ok((await page.title()).includes(title), 'The native Quiz title lost the bilingual text.');
        await page.goto(publishURL);
        await publish.press('Enter');
        await page.waitForURL('**/mod/quiz/view.php?*');
        assert.equal(page.url(), nativeURL, 'Retry changed the published native quiz identity.');
        const previewLabel = language === 'fa' ? 'پیش‌نمایش آزمون' : 'Preview quiz';
        await main.getByRole('button', { name: previewLabel, exact: true }).press('Enter');
        await page.getByText(edited, { exact: true }).waitFor();
        console.log(`${language} ${viewport.width}px native Quiz recovery kept the activity and mixed-script equation.`);
    } finally {
        await context.close();
    }
}

async function main() {
    const channel = process.env.RAYESH_BROWSER_CHANNEL || (process.platform === 'win32' ? 'msedge' : undefined);
    const browser = await chromium.launch({ channel });
    console.log(`Moodle Boost browser verification using Chromium ${browser.version()}.`);
    const lanes = [
        ['en', { width: 1280, height: 900 }],
        ['fa', { width: 1280, height: 900 }],
        ['en', { width: 390, height: 844 }],
        ['fa', { width: 390, height: 844 }],
    ];
    try {
        for (const [language, viewport] of lanes) {
            try {
                await journey(browser, language, viewport);
            } catch (error) {
                issues.push(`${language} journey: ${error.message}`);
            } finally {
                cli('clean', language);
            }
        }
    } finally {
        await browser.close();
    }
    if (issues.length) {
        throw new Error(issues.join('\n'));
    }
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
});
