// Chooza AI-Ready Catalog (OSL-3.0).
//
// CI only: screenshots of the module's admin screens, 1440px wide, on the CI store (Luma
// sample data and the synthetic catalog, never a real store). Run after the scan and the feed
// build:
//
//   ADMIN_PASSWORD=... node Test/Ci/screenshots.mjs <admin-url> <out-dir> [main|llms-refused]
//
// main (the default) takes every screen but one; llms-refused turns llms.txt on in the settings
// while another llms.txt module is on, and captures the refusal.
//
// Nothing secret may be readable in an image. Before each capture the feed address is blurred
// (anyone with it can download the feed), and the visible text is checked for the admin
// password, the form key and the feed addresses: the capture fails if any is there.
/* global document, window -- page.evaluate() and waitForFunction() callbacks run in the browser. */
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright';

const [adminUrl, outDir, part = 'main'] = process.argv.slice(2);
const user = process.env.ADMIN_USER ?? 'admin';
const password = process.env.ADMIN_PASSWORD ?? '';
if (!adminUrl || !outDir || password === '' || !['main', 'llms-refused'].includes(part)) {
  console.error(
    'usage: ADMIN_PASSWORD=... node screenshots.mjs <admin-url> <out-dir> [main|llms-refused]',
  );
  process.exit(2);
}
const base = adminUrl.replace(/\/+$/, '');
mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({
  viewport: { width: 1440, height: 900 },
  deviceScaleFactor: 1,
});
page.setDefaultTimeout(120_000);
const BLUR = '.chooza-arc code';
let feedUrls = [];

/** Waits for the page and its grid to finish loading, and closes any popup Magento opens. */
async function settle() {
  await page.waitForLoadState('networkidle');
  await page.waitForFunction(() =>
    [...document.querySelectorAll('.admin__data-grid-loading-mask, .loading-mask')].every(
      (e) => e.offsetParent === null,
    ),
  );
  for (const close of await page.locator('.modal-popup._show .action-close').all()) {
    await close.click().catch(() => {});
  }
}

async function open(path) {
  await page.goto(`${base}/${path}`);
  await settle();
}

/** The top and bottom of an element, in page coordinates. */
async function box(locator) {
  return locator.first().evaluate((e) => {
    const r = e.getBoundingClientRect();
    return { top: r.top + window.scrollY, bottom: r.bottom + window.scrollY };
  });
}

/** Blurs the feed address and fails if a secret is readable. */
async function guard() {
  await page.addStyleTag({ content: `${BLUR} { filter: blur(7px); }` });
  const { text, blurred, formKey } = await page.evaluate(
    (selector) => ({
      text: document.body.innerText,
      blurred: [...document.querySelectorAll(selector)].map((e) => e.innerText),
      formKey: window.FORM_KEY ?? '',
    }),
    BLUR,
  );
  let visible = text;
  for (const b of blurred) visible = visible.split(b).join('');
  const secrets = [
    ['the admin password', password],
    ['the form key', formKey],
    ...feedUrls.map((u) => ['a feed address', u]),
  ];
  for (const [what, value] of secrets) {
    if (value !== '' && visible.includes(value))
      throw new Error(`${what} is readable on ${page.url()}`);
  }
}

/** A capture 1440px wide: the whole page, or from the top of `from` to the bottom of `to`. */
async function shot(name, from, to) {
  await guard();
  const path = join(outDir, `${name}.png`);
  if (!from) {
    await page.screenshot({ path, fullPage: true });
  } else {
    const a = await box(from);
    const b = to ? await box(to) : a;
    const y = Math.max(0, Math.floor(a.top) - 16);
    await page.screenshot({
      path,
      fullPage: true,
      clip: { x: 0, y, width: 1440, height: Math.ceil(b.bottom) + 16 - y },
    });
  }
  console.log(`saved ${path}`);
}

async function login() {
  await page.goto(`${base}/`);
  await page.fill('#username', user);
  await page.fill('#password', password);
  await page.click('.action-login');
  await page
    .locator('.admin__menu')
    .waitFor()
    .catch(async () => {
      const error = await page.locator('.message-error').allInnerTexts();
      throw new Error(`admin login failed: ${error.join(' ') || page.url()}`);
    });
  await settle();
}

/** Opens the grid's filters, sets one select filter to the option named `label`, and applies it. */
async function filter(name, label) {
  await page.click('button[data-action="grid-filter-expand"]');
  const select = page.locator(`.admin__data-grid-filters select[name="${name}"]`);
  const options = await select
    .locator('option')
    .evaluateAll((os) => os.map((o) => ({ value: o.value, label: o.textContent.trim() })));
  const option = options.find((o) => o.value !== '' && o.label === label);
  if (!option)
    throw new Error(
      `no "${label}" in the ${name} filter: ${options.map((o) => o.label).join(' | ')}`,
    );
  await select.selectOption(option.value);
  await page.click('button[data-action="grid-filter-apply"]');
  await settle();
  console.log(
    `filter ${name} = ${option.label}: ${await page.locator('.admin__control-support-text').first().innerText()}`,
  );
}

async function clearFilters() {
  const reset = page.locator('button[data-action="grid-filter-reset"]:visible');
  if (await reset.count()) {
    await reset.first().click();
    await settle();
  }
}

const grid = page.locator('.admin__data-grid-header');
const rows = page.locator('.admin__data-grid-wrap tbody tr.data-row');

async function llmsGroup() {
  await open('admin/system_config/edit/section/chooza_arc/');
  const group = page.locator('#chooza_arc_llms');
  if (!(await group.isVisible())) {
    await page.click('#chooza_arc_llms-head');
    await group.waitFor();
  }
  return group;
}

await login();

if (part === 'main') {
  // The feed addresses first, so every capture is checked for them.
  await open('chooza_arc/feed/index/');
  feedUrls = (await page.locator(BLUR).allInnerTexts()).map((u) => u.trim()).filter(Boolean);
  if (feedUrls.length === 0)
    throw new Error('no feed address on the feed page (is the feed address on?)');

  // 1. The report summary.
  await open('chooza_arc/report/index/');
  await clearFilters();
  await shot('01-report-summary', page.locator('.page-wrapper'), page.locator('.chooza-arc'));

  // 2. The products grid, filtered by the first "fix first" issue of the first store view.
  const issue = (await page.locator('.chooza-arc section tbody tr td').first().innerText()).trim();
  await filter('issue_rules', issue);
  await shot('02-grid-filtered-by-issue', grid, page.locator('.admin__data-grid-wrap'));

  // 3. The CSV export (opened) and the edit links.
  await clearFilters();
  await page.click('.admin__data-grid-action-export > button');
  await page.locator('.admin__data-grid-action-export .admin__action-dropdown-menu').waitFor();
  await shot('03-export-and-edit-links', grid, rows.nth(5));
  await page.keyboard.press('Escape');

  // 7. The Arabic store view: its summary, and the grid for it.
  await open('chooza_arc/report/index/');
  await shot(
    '07a-arabic-summary',
    page.locator('.chooza-arc section').filter({ hasText: 'Synthetic AR' }),
  );
  await filter('store_id', 'Synthetic AR');
  await shot('07b-arabic-grid', grid, rows.nth(9));
  await clearFilters();

  // 4. The OpenAI feed.
  await open('chooza_arc/feed/index/');
  await shot('04-openai-feed');

  // 5a. llms.txt settings: off by default.
  const group = await llmsGroup();
  const enabled = await page.locator('#chooza_arc_llms_enabled').inputValue();
  if (enabled !== '0') throw new Error(`llms.txt is not off by default (value ${enabled})`);
  await shot('05a-llms-off-by-default', page.locator('#chooza_arc_llms-head'), group);

  // 6. Connect, not connected.
  await open('chooza_arc/connect/index/');
  if ((await page.locator('#chooza-arc-store').count()) === 0)
    throw new Error('the Connect page shows a connection');
  await shot('06-connect-not-connected');
} else {
  // 5b. Turning llms.txt on while another llms.txt module is on: refused, with the reason.
  await llmsGroup();
  const inherit = page.locator('#chooza_arc_llms_enabled_inherit');
  if ((await inherit.count()) && (await inherit.isChecked())) await inherit.uncheck();
  await page.selectOption('#chooza_arc_llms_enabled', '1');
  await page.click('#save');
  await settle();
  const message = page.locator('.message-error');
  if ((await message.count()) === 0) throw new Error('llms.txt turned on: no refusal shown');
  console.log(`refusal: ${(await message.first().innerText()).trim()}`);
  const group = page.locator('#chooza_arc_llms');
  if (!(await group.isVisible())) await page.click('#chooza_arc_llms-head');
  await shot('05b-llms-refused-another-module', page.locator('.page-wrapper'), group);
}

await browser.close();
