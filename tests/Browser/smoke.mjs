import assert from 'node:assert/strict';
import { mkdtemp, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';

const origin = process.env.MESSAGES_SMOKE_URL ?? 'http://127.0.0.1:8765';
const password = process.env.MESSAGES_SMOKE_PASSWORD ?? 'Local-smoke-only-017!';
const artifacts = await mkdtemp(join(tmpdir(), 'unknown017-browser-'));
const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.CHROME_EXECUTABLE || undefined,
    args: ['--disable-dev-shm-usage'],
});
const failures = [];
const pages = [];
const nonce = Date.now();

async function signIn(email, viewport) {
    const context = await browser.newContext({ viewport, acceptDownloads: true });
    const page = await context.newPage();
    pages.push(page);
    page.on('pageerror', error => failures.push(error.message));
    page.on('response', response => {
        if (response.status() >= 500) failures.push(response.status() + ' ' + new URL(response.url()).pathname);
    });
    await page.goto(origin + '/_messages-smoke/login');
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL('**/_messages-smoke/widget');
    await page.locator('.u17m-launcher').click();
    await page.getByRole('textbox', { name: 'Search messages or people' }).or(page.getByRole('searchbox', { name: 'Search messages or people' })).waitFor();

    return page;
}

try {
    const desktop = await signIn('amina@example.test', { width: 1280, height: 850 });
    const mobile = await signIn('bilal@example.test', { width: 390, height: 844 });
    const note = 'Browser smoke · ' + nonce;
    const groupName = 'Design crew ' + nonce;
    const draft = page => page.getByRole('textbox', { name: 'Write a message…' });
    const thread = page => page.locator('.u17m-timeline');
    const launchNew = page => page.getByRole('button', { name: 'New conversation', exact: true }).click();

    await launchNew(desktop);
    await desktop.getByRole('dialog').getByRole('button', { name: 'Bilal', exact: true }).click();
    await draft(desktop).fill(note);
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();
    await thread(desktop).getByText(note, { exact: true }).waitFor();

    await mobile.locator('.u17m-chat-row').filter({ hasText: 'Amina' }).click();
    await thread(mobile).getByText(note, { exact: true }).waitFor();
    await thread(desktop).getByText('Read', { exact: true }).waitFor({ timeout: 18000 });
    const mobileBounds = await mobile.locator('.u17m-panel').boundingBox();
    assert.equal(mobileBounds.width, 390);
    assert.equal(mobileBounds.height, 844);

    await thread(mobile).locator('summary').first().click();
    await thread(mobile).getByRole('button', { name: 'Reply', exact: true }).click();
    await draft(mobile).fill('Reply sent from the mobile widget');
    await mobile.getByRole('button', { name: 'Send', exact: true }).click();
    await thread(desktop).getByText('Reply sent from the mobile widget', { exact: true }).waitFor({ timeout: 18000 });

    await desktop.locator('.u17m-compose input[type="file"]').setInputFiles({
        name: 'private-note.txt', mimeType: 'text/plain', buffer: Buffer.from('Synthetic private download'),
    });
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();
    const download = await Promise.all([
        mobile.waitForEvent('download', { timeout: 18000 }),
        thread(mobile).getByRole('link', { name: 'private-note.txt' }).click({ timeout: 18000 }),
    ]).then(([file]) => file);
    assert.equal(await readFile(await download.path(), 'utf8'), 'Synthetic private download');

    await launchNew(desktop);
    const picker = desktop.getByRole('dialog');
    await picker.getByRole('button', { name: 'Create group', exact: true }).click();
    await picker.getByRole('textbox', { name: 'Group name' }).fill(groupName);
    await picker.getByRole('button', { name: 'Bilal', exact: true }).click();
    await picker.getByRole('button', { name: 'Create group', exact: true }).click();
    await desktop.locator('.u17m-peer').getByText(groupName, { exact: true }).waitFor();
    await desktop.getByRole('button', { name: 'Mention members' }).click();
    await desktop.getByRole('checkbox', { name: 'Bilal', exact: true }).check();
    await desktop.getByRole('button', { name: 'Done' }).click();
    await draft(desktop).fill('Group mention from Amina');
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();

    await mobile.getByRole('button', { name: 'Back to inbox' }).click();
    await mobile.locator('.u17m-chat-row').filter({ hasText: groupName }).click({ timeout: 18000 });
    await thread(mobile).getByText('You were mentioned', { exact: true }).waitFor();
    await mobile.screenshot({ path: join(artifacts, 'mobile.png') });
    await desktop.screenshot({ path: join(artifacts, 'desktop.png') });

    const search = desktop.getByRole('searchbox', { name: 'Search messages or people' });
    await search.fill(note);
    await desktop.locator('.u17m-inbox').getByRole('button', { name: note, exact: true }).click();
    await thread(desktop).getByText(note, { exact: true }).waitFor();

    await desktop.goto(origin + '/_messages-smoke/widget?mode=inline');
    await desktop.locator('[data-mode="inline"] .u17m-panel').waitFor({ state: 'visible' });
    assert.equal(await desktop.locator('.u17m-launcher').isVisible(), false);
    assert.deepEqual(failures, []);
    console.log('Browser smoke passed: authenticated desktop/mobile, direct send and reply, receipt, attachment download, group mention, search, and inline embed.');
    console.log('Screenshots: ' + artifacts);
} catch (error) {
    await Promise.allSettled(pages.map((page, index) => page.screenshot({ path: join(artifacts, 'failure-' + index + '.png') })));
    console.error('Browser artifacts: ' + artifacts);
    if (failures.length) console.error(failures.join('\n'));
    throw error;
} finally {
    await browser.close();
}
