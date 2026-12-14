const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const {chromium} = require(process.env.AUDIT_PLAYWRIGHT_CORE || 'playwright-core');

async function loginFixture(browser, origin, learner, password) {
    const context = await browser.newContext();
    const loginURL = new URL('/login/index.php', origin).href;
    const form = await context.request.get(loginURL);
    const token = (await form.text()).match(/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i);
    assert.ok(token, 'Moodle did not provide a login token.');
    const login = await context.request.post(loginURL, {form: {logintoken: token[1], username: learner, password}});
    assert.ok((await login.text()).includes('/login/logout.php'), 'The browser fixture learner could not sign in.');
    return context;
}

async function main() {
    const fixtures = JSON.parse(await fs.readFile(process.argv[2], 'utf8'));
    const audio = new URL(fixtures.audio);
    assert.match(audio.origin, /^http:\/\/127\.0\.0\.1:(8093|8097)$/);
    const password = process.env.RAYESH_CITATION_BROWSER_PASSWORD;
    assert.ok(password, 'Expected a disposable fixture learner password.');

    const mediaBrowser = await chromium.launch({
        executablePath: process.env.AUDIT_CHROMIUM || undefined,
    });
    try {
        const context = await loginFixture(mediaBrowser, audio, fixtures.learner, password);
        const page = await context.newPage();
        await page.addInitScript(() => {
            document.addEventListener('seeked', event => {
                if (event.target instanceof HTMLMediaElement) {
                    window.citedSeek ??= event.target.currentTime;
                    event.target.pause();
                }
            }, true);
        });
        const passage = new URL(audio);
        passage.searchParams.delete('source');
        passage.hash = '';
        await page.goto(passage.href);
        const link = page.locator('#citation-source-at');
        assert.equal(await link.getAttribute('href'), audio.href);
        await link.click();
        await page.waitForFunction(() => window.citedSeek !== undefined);
        const seek = await page.evaluate(() => window.citedSeek);
        assert.ok(Math.abs(seek - 2.2) < 0.02, `The native media viewer should seek to 2.200 seconds, got ${seek}.`);
        console.log(`Chromium ${mediaBrowser.version()} sought to ${seek.toFixed(3)} seconds.`);
    } finally {
        await mediaBrowser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
