const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.EMAILER_PLAYWRIGHT_MODULE || 'playwright-core');
const config = JSON.parse(fs.readFileSync(process.env.EMAILER_BROWSER_CONFIG, 'utf8'));
const credentials = JSON.parse(fs.readFileSync(config.credentials, 'utf8'));
const result = { status: 'RUNNING', cases: [], production_accessed: false };
let browser, phase = 'launch';
(async () => {
    try {
        const args = ['--no-proxy-server'];
        if (config.port) args.push('--host-resolver-rules=MAP ' + new URL(config.url).hostname + ' 127.0.0.1:' + config.port);
        if (config.spki) args.push('--ignore-certificate-errors-spki-list=' + config.spki);
        browser = await chromium.launch({ executablePath: process.env.EMAILER_CHROMIUM_EXECUTABLE, headless: true, args });
        const context = await browser.newContext({ viewport: { width: 1366, height: 900 } });
        const page = await context.newPage();
        phase = 'login and open the template editor';
        await page.goto(config.url + '/login');
        await page.locator('[name=login_identifier]').fill(credentials.email);
        await page.locator('[name=password]').fill(credentials.password);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await page.waitForURL('**/admin');
        await page.goto(config.url + '/admin/templates');
        await page.locator('[data-template-enhanced=true]').waitFor();
        const field = name => page.locator('[data-template-editor] [name=' + name + ']');
        const save = async (notice = 'Template draft saved.') => {
            const [response] = await Promise.all([
                page.waitForResponse(response => response.request().method() === 'POST' && /\/admin\/templates\/.*(?:create|edit)$/.test(new URL(response.url()).pathname)),
                page.locator('[data-template-save]').click(),
            ]);
            assert.equal(response.status(), 200);
            await page.getByRole('status').filter({ hasText: notice }).waitFor();
            return response.json();
        };
        const original = 'Synthetic template original';
        const copy = 'Synthetic template copy';
        await field('name').fill(original);
        await field('subject').fill('Synthetic subject');
        const html = '<p>Unsaved {{ recipient.first_name }}.</p><table><tr><td><a href="https://example.test/join" style="display:inline-block;background:rgb(18,86,183);color:white;padding-left:4px;padding:8px 14px;padding-left:20px;position:fixed">Join</a></td></tr></table><script>window.syntheticExecuted = true</script>';
        await field('html_body').fill(html);

        phase = 'unsaved synthetic preview in a separate tab';
        const editorUrl = page.url();
        const [preview] = await Promise.all([context.waitForEvent('page'), page.getByRole('button', { name: 'Preview', exact: true }).click()]);
        await preview.waitForLoadState();
        const canvas = preview.frameLocator('[data-email-canvas]');
        assert.deepEqual(await canvas.locator('p').allTextContents().then(values => values.map(value => value.trim())), ['Unsaved Alex.', 'Unsubscribe']);
        const button = canvas.getByRole('link', { name: 'Join', exact: true });
        assert.deepEqual(await button.evaluate(node => {
            const style = getComputedStyle(node);
            return [style.backgroundColor, style.color, style.paddingLeft, style.position];
        }), ['rgb(18, 86, 183)', 'rgb(255, 255, 255)', '20px', 'static']);
        for (const width of [1366, 390]) {
            await preview.setViewportSize({ width, height: 900 });
            assert(await canvas.locator('table').evaluate(node => getComputedStyle(node).display === 'table' && node.offsetWidth < 160));
        }
        await preview.getByText('Removed position', { exact: false }).waitFor();
        const unsubscribe = 'https://example.test/r/synthetic/unsubscribe';
        assert.equal(await canvas.getByRole('link', { name: 'Unsubscribe', exact: true }).getAttribute('href'), unsubscribe);
        assert.equal((await preview.locator('pre').innerText()).split(unsubscribe).length - 1, 1);
        assert.equal(await canvas.locator('script').count(), 0);
        assert.equal(await preview.locator('[data-email-canvas]').getAttribute('sandbox'), '');
        assert.equal(await preview.evaluate(() => window.opener), null);
        await preview.close();
        assert.equal(page.url(), editorUrl);
        assert.equal(await field('html_body').inputValue(), html);
        assert.equal(await page.locator('[data-template-list]').getByText(original, { exact: true }).count(), 0);
        assert.equal(await page.locator('[data-template-publication]').isVisible(), false);
        result.cases.push({ name: phase, status: 'PASS' });

        phase = 'save a new template';
        const receipt = await save('Draft saved with formatting changes.');
        assert(receipt.formatting.some(item => item.kind === 'removed' && item.message.includes('position')));
        assert.equal(await field('html_body').inputValue(), html);
        assert.equal(await page.locator('[data-template-saved-html]').inputValue(), receipt.saved_html);
        assert.match(receipt.saved_html, /color:#ffffff/);
        assert.doesNotMatch(receipt.saved_html, /position:|<script/);
        const originalPath = new URL(page.url()).pathname;
        assert.match(originalPath, /\/admin\/templates\/[a-f0-9-]{36}\/edit$/);
        result.cases.push({ name: phase, status: 'PASS' });
        phase = 'save over the current name';
        await field('html_body').fill('<p>Edited body.</p>');
        await save();
        assert.equal(new URL(page.url()).pathname, originalPath);
        assert.equal(await field('html_body').inputValue(), '<p>Edited body.</p>');
        result.cases.push({ name: phase, status: 'PASS' });
        phase = 'save under a unique name';
        await field('name').fill(copy);
        await field('html_body').fill('<p>Separate copy.</p>');
        await save();
        const copyPath = new URL(page.url()).pathname;
        assert.notEqual(copyPath, originalPath);
        result.cases.push({ name: phase, status: 'PASS' });
        phase = 'reject a conflicting name';
        await field('name').fill(original);
        await field('html_body').fill('<p>Keep the conflicting entry.</p>');
        await page.locator('[data-template-save]').click();
        await page.getByRole('alert').filter({ hasText: 'already in use' }).waitFor();
        assert.equal(await field('name').inputValue(), original);
        assert.equal(await field('html_body').inputValue(), '<p>Keep the conflicting entry.</p>');
        assert.equal(new URL(page.url()).pathname, copyPath);
        const saved = await context.newPage();
        await saved.goto(config.url + originalPath);
        assert.equal(await saved.locator('[name=html_body]').inputValue(), '<p>Edited body.</p>');
        await saved.goto(config.url + copyPath);
        assert.equal(await saved.locator('[name=html_body]').inputValue(), '<p>Separate copy.</p>');
        assert(await saved.getByRole('button', { name: 'Publish saved draft', exact: true }).isEnabled());
        await saved.close();
        result.cases.push({ name: phase, status: 'PASS' });

        for (const [width, kind] of [[1366, 'desktop'], [390, 'mobile']]) {
            phase = kind + ' editor actions';
            await page.setViewportSize({ width, height: 900 });
            const actions = page.locator('.template-editor-save-actions');
            assert(await actions.evaluate(node => node.scrollWidth <= node.clientWidth + 1));
            await actions.screenshot({ path: path.join(config.output, 'template-actions-' + kind + '.png') });
            result.cases.push({ name: phase, status: 'PASS' });
        }
        result.status = 'PASS';
    } catch (error) {
        result.status = 'FAIL'; result.failedPhase = phase; result.error = error.message; process.exitCode = 1;
    } finally {
        if (browser) await browser.close();
        fs.writeFileSync(path.join(config.output, 'template-actions-result.json'), JSON.stringify(result, null, 2) + '\n');
        console.log('Template actions: ' + result.status + ' at ' + phase);
    }
})();
