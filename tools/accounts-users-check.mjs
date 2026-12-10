// Accounts & Users admin: screenshot check against the prototype, and a smoke test at three widths.
//
//   npm i --no-save playwright          (once; also needs a Chromium: npx playwright install chromium)
//   ADMIN_EMAIL=... ADMIN_PASSWORD=... [BASE_URL=http://127.0.0.1:8000] [CHROME_PATH=...] [OUT=tools/shots] \
//     node tools/accounts-users-check.mjs
//
// For each page it saves <OUT>/prototype-<name>.png and <OUT>/live-<name>.png (1440 px, full height) to compare
// by eye or with any image diff, then loads every page at 1440, 1280 and 1024 px and reports console errors,
// failed requests and horizontal overflow. Exit code 1 if the smoke test finds anything.
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const BASE = process.env.BASE_URL || 'http://127.0.0.1:8000';
const OUT = process.env.OUT || 'tools/shots';
const PROTO = pathToFileURL(resolve('changes/Accounts & Users Dashboard 3.html')).href;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || undefined, headless: true });

// 1. the prototype
const proto = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
await proto.goto(PROTO); await proto.waitForTimeout(1500);
const protoPages = { dashboard: 'dashboard', accounts: 'accounts', account: 'account-a1', reminders: 'reminders', users: 'users' };
for (const [name, hash] of Object.entries(protoPages)) {
  await proto.evaluate(h => (location.hash = h), hash); await proto.waitForTimeout(600);
  await proto.screenshot({ path: `${OUT}/prototype-${name}.png`, fullPage: true });
}

// 2. the live pages
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
const problems = [];
page.on('pageerror', e => problems.push('page error: ' + e.message.slice(0, 160)));
page.on('console', m => { if (m.type() === 'error') problems.push('console: ' + m.text().slice(0, 160)); });
page.on('response', r => { if (r.status() >= 400 && !r.url().includes('favicon')) problems.push(r.status() + ' ' + r.url().slice(0, 100)); });

await page.goto(BASE + '/login');
const form = page.locator('form').filter({ has: page.locator('input[type=password]') }).first();
await form.locator('input[type=email]').first().fill(process.env.ADMIN_EMAIL);
await form.locator('input[type=password]').first().fill(process.env.ADMIN_PASSWORD);
await form.locator('button[type=submit]').first().click();
await page.waitForTimeout(2500);

const firstId = async (list, re) => page.evaluate(async ([u, r]) => (((await (await fetch(u)).text()).match(new RegExp(r)) || [])[1]), [list, re]);
const accountId = await firstId('/admin/accounts', String.raw`/admin/accounts/(\d+)`);
const userId = await firstId('/admin/users', String.raw`/admin/users/(\d+)/edit`);
const live = { dashboard: '/admin/accounts/dashboard', accounts: '/admin/accounts', account: `/admin/accounts/${accountId}`, reminders: '/admin/intake-reminders', users: '/admin/users', user: `/admin/users/${userId}/edit` };

for (const [name, url] of Object.entries(live)) {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(BASE + url); await page.waitForTimeout(1500);
  await page.screenshot({ path: `${OUT}/live-${name}.png`, fullPage: true });
}
for (const width of [1440, 1280, 1024]) {
  await page.setViewportSize({ width, height: 900 });
  for (const [name, url] of Object.entries(live)) {
    problems.length = 0;
    await page.goto(BASE + url); await page.waitForTimeout(1500);
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (over > 0) problems.push(`horizontal overflow of ${over}px`);
    console.log(`${width} ${name}: ${problems.length ? problems.join(' | ') : 'ok'}`);
    if (problems.length) process.exitCode = 1;
  }
}
await browser.close();
