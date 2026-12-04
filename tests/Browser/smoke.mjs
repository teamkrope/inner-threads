import assert from 'node:assert/strict';
import { mkdtemp, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';

const origin = process.env.INNER_THREADS_SMOKE_URL ?? 'http://127.0.0.1:8765';
const password = process.env.INNER_THREADS_SMOKE_PASSWORD ?? 'Local-inner-threads-smoke!';
const artifacts = await mkdtemp(join(tmpdir(), 'inner-threads-browser-'));
const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.CHROME_EXECUTABLE || undefined,
    args: ['--disable-dev-shm-usage'],
});
const failures = [];
const pages = [];
const nonce = Date.now();

async function signIn(email, viewport) {
    const context = await browser.newContext({ viewport, acceptDownloads: true, hasTouch: viewport.width < 500 });
    const page = await context.newPage();
    pages.push(page);
    page.on('pageerror', error => failures.push(error.message));
    page.on('response', response => {
        if (response.status() >= 500) failures.push(response.status() + ' ' + new URL(response.url()).pathname);
    });
    await page.goto(origin + '/_inner-threads-smoke/login');
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL('**/_inner-threads-smoke/widget');
    await page.locator('.inner-threads-launcher').click();
    await page.getByRole('searchbox', { name: 'Search', exact: true }).waitFor();

    return page;
}

try {
    const desktop = await signIn('amina@example.test', { width: 1280, height: 850 });
    const mobile = await signIn('bilal@example.test', { width: 390, height: 844 });
    const note = 'Browser smoke · ' + nonce;
    const groupName = 'Design crew ' + nonce;
    const reply = 'Mobile reply · ' + nonce;
    const privateFile = 'private-note-' + nonce + '.txt';
    const draft = page => page.getByRole('textbox', { name: 'Write a message…' });
    const thread = page => page.locator('.inner-threads-timeline');
    const messageContaining = (page, text) => thread(page).locator('article').filter({ has: page.getByText(text, { exact: true }) });
    const inboxMenu = page => page.getByRole('button', { name: 'Inbox options', exact: true }).click();
    const openStars = async page => {
        await inboxMenu(page);
        await page.getByRole('button', { name: 'Starred messages', exact: true }).click();
        return page.getByRole('dialog', { name: 'Starred messages' });
    };
    const search = desktop.getByRole('searchbox', { name: 'Search', exact: true });

    await search.fill('Bilal');
    const openingThread = desktop.waitForResponse(response =>
        response.request().method() === 'GET' && new URL(response.url()).pathname.endsWith('/messages') && response.ok());
    await desktop.locator('.inner-threads-inbox').getByRole('button', { name: 'Bilal', exact: true }).click();
    await openingThread;
    await desktop.locator('.inner-threads-timeline[aria-busy="false"]').waitFor();
    await draft(desktop).fill(note);
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();
    await thread(desktop).getByText(note, { exact: true }).waitFor();

    const ownMessage = messageContaining(desktop, note);
    const quick = ownMessage.getByRole('button', { name: 'Reply to message' });
    assert.equal(await quick.evaluate(node => getComputedStyle(node).opacity), '0');
    await ownMessage.hover();
    await quick.evaluate(node => Promise.all(node.getAnimations().map(animation => animation.finished)));
    assert.equal(await quick.evaluate(node => getComputedStyle(node).opacity), '1');
    await ownMessage.getByRole('button', { name: 'More message options' }).click();
    await desktop.getByRole('button', { name: 'Star message', exact: true }).click();
    await ownMessage.locator('.inner-threads-starred-marker').waitFor();
    await desktop.reload();
    await desktop.locator('.inner-threads-launcher').click();
    await messageContaining(desktop, note).locator('.inner-threads-starred-marker').waitFor();
    const saved = await openStars(desktop);
    await saved.locator('article').filter({ hasText: note }).getByRole('button', { name: /^Show original message/ }).click();
    await messageContaining(desktop, note).locator('.inner-threads-starred-marker').waitFor();
    await desktop.getByRole('button', { name: 'Back to latest', exact: true }).click();

    const amina = mobile.locator('.inner-threads-chat-title').filter({ hasText: /^Amina$/ });
    await mobile.locator('.inner-threads-chat-row').filter({ has: amina }).click();
    await thread(mobile).getByText(note, { exact: true }).waitFor();
    assert.equal(await messageContaining(mobile, note).locator('.inner-threads-starred-marker').count(), 0);
    await messageContaining(desktop, note).getByText('Read', { exact: true }).waitFor({ timeout: 18000 });
    const mobileBounds = await mobile.locator('.inner-threads-panel').boundingBox();
    assert.equal(mobileBounds.width, 390);
    assert.equal(mobileBounds.height, 844);

    const sentMessage = messageContaining(mobile, note);
    assert.equal(await sentMessage.getByRole('button', { name: 'Reply to message' }).evaluate(node => getComputedStyle(node).opacity), '1');
    await sentMessage.getByRole('button', { name: 'Reply to message', exact: true }).click();
    await draft(mobile).fill(reply);
    await mobile.getByRole('button', { name: 'Send', exact: true }).click();
    await thread(desktop).getByText(reply, { exact: true }).waitFor({ timeout: 18000 });

    await desktop.locator('.inner-threads-attach').click();
    const chooser = desktop.waitForEvent('filechooser');
    await desktop.getByRole('button', { name: 'Documents', exact: true }).click();
    const filePicker = await chooser;
    assert.equal(await filePicker.element().evaluate(input => input.accept), '');
    await filePicker.setFiles({
        name: privateFile, mimeType: 'text/plain', buffer: Buffer.from('Synthetic private download'),
    });
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();
    const attachmentLink = thread(mobile).getByRole('link', { name: 'Download ' + privateFile, exact: true });
    await attachmentLink.waitFor({ timeout: 18000 });
    assert.equal(await attachmentLink.locator('.inner-threads-file-download svg').count(), 1);
    assert.match(await attachmentLink.locator('small').textContent(), /^TXT · \d+ B$/);
    const download = await Promise.all([
        mobile.waitForEvent('download', { timeout: 18000 }),
        attachmentLink.click({ timeout: 18000 }),
    ]).then(([file]) => file);
    assert.equal(await readFile(await download.path(), 'utf8'), 'Synthetic private download');

    await inboxMenu(desktop);
    await desktop.getByRole('button', { name: 'New group', exact: true }).click();
    const picker = desktop.getByRole('dialog', { name: 'New group' });
    await picker.getByRole('textbox', { name: 'Group name' }).fill(groupName);
    await picker.getByRole('button', { name: 'Bilal', exact: true }).click();
    await picker.getByRole('button', { name: 'Create group', exact: true }).click();
    await desktop.locator('.inner-threads-peer').getByText(groupName, { exact: true }).waitFor();
    await draft(desktop).fill('@Bil');
    await desktop.getByRole('option', { name: 'Bilal', exact: true }).waitFor();
    await draft(desktop).press('Tab');
    assert.equal(await draft(desktop).inputValue(), '@Bilal ');
    await draft(desktop).press('End');
    await draft(desktop).pressSequentially('Group mention from Amina');
    await desktop.getByRole('button', { name: 'Send', exact: true }).click();

    await mobile.getByRole('button', { name: 'Back to inbox' }).click();
    await mobile.locator('.inner-threads-chat-row').filter({ hasText: groupName }).click({ timeout: 18000 });
    await thread(mobile).getByText('You were mentioned', { exact: true }).waitFor();
    const groupEntry = messageContaining(mobile, 'You were mentioned');
    assert.equal(await groupEntry.locator('.inner-threads-bubble > .inner-threads-message-author').textContent(), 'Amina');
    await mobile.screenshot({ path: join(artifacts, 'mobile.png') });
    await desktop.screenshot({ path: join(artifacts, 'desktop.png') });

    await search.fill(note);
    await desktop.locator('.inner-threads-inbox').getByText('No matching results.', { exact: true }).waitFor();
    const savedAgain = await openStars(desktop);
    await savedAgain.locator('article').filter({ hasText: note }).getByRole('button', { name: /^Show original message/ }).click();
    const original = thread(desktop).locator('article').filter({ has: desktop.locator('.inner-threads-message-text').getByText(note, { exact: true }) });
    await original.getByRole('button', { name: 'Unstar this message', exact: true }).click();
    await original.locator('.inner-threads-starred-marker').waitFor({ state: 'detached' });
    const starListResponse = desktop.waitForResponse(response => response.url().endsWith('/starred-messages') && response.ok());
    const updatedStars = await openStars(desktop);
    const starList = await (await starListResponse).json();
    assert.ok(starList.messages.every(message => message.text !== note));
    assert.equal(await updatedStars.locator('article').filter({ hasText: note }).count(), 0);

    await updatedStars.getByRole('button', { name: 'Close starred messages' }).click();
    await desktop.getByRole('button', { name: 'Back to latest', exact: true }).click();
    await thread(desktop).getByRole('link', { name: 'Download ' + privateFile, exact: true }).waitFor();

    const selectNote = async () => {
        await original.hover();
        await original.getByRole('button', { name: 'More message options' }).click();
        await desktop.getByRole('button', { name: 'Delete', exact: true }).click();
    };
    const selectionButton = desktop.getByRole('button', { name: 'Delete selected messages' });
    await draft(desktop).fill('Draft kept during selection');
    await selectNote();
    await desktop.getByText('1 selected', { exact: true }).waitFor();
    assert.equal(await draft(desktop).isVisible(), false);
    await desktop.getByRole('checkbox', { name: new RegExp(reply) }).check();
    await selectionButton.click();
    assert.equal(await desktop.getByRole('button', { name: 'Delete for everyone', exact: true }).count(), 0);
    await desktop.getByRole('button', { name: 'Delete for me', exact: true }).waitFor();
    await desktop.getByRole('button', { name: 'Cancel', exact: true }).click();
    await desktop.getByRole('button', { name: 'Cancel selection' }).click();
    assert.equal(await draft(desktop).inputValue(), 'Draft kept during selection');

    await selectNote();
    await desktop.getByRole('checkbox', { name: new RegExp(privateFile) }).check();
    await selectionButton.click();
    await desktop.getByRole('button', { name: 'Delete for everyone', exact: true }).click();
    await draft(desktop).waitFor();
    assert.equal(await draft(desktop).inputValue(), 'Draft kept during selection');
    assert.equal(await original.count(), 0);
    assert.equal(await thread(desktop).getByRole('link', { name: 'Download ' + privateFile, exact: true }).count(), 0);

    await desktop.goto(origin + '/_inner-threads-smoke/widget?mode=inline');
    await desktop.locator('[data-mode="inline"] .inner-threads-panel').waitFor({ state: 'visible' });
    assert.equal(await desktop.locator('.inner-threads-launcher').isVisible(), false);
    assert.deepEqual(failures, []);
    console.log('Browser smoke passed: authenticated desktop/mobile, direct send and reply, receipt, attachment download, group mention, user search, private stars, bulk deletion, and inline embed.');
    console.log('Screenshots: ' + artifacts);
} catch (error) {
    await Promise.allSettled(pages.map((page, index) => page.screenshot({ path: join(artifacts, 'failure-' + index + '.png') })));
    console.error('Browser artifacts: ' + artifacts);
    if (failures.length) console.error(failures.join('\n'));
    throw error;
} finally {
    await browser.close();
}
