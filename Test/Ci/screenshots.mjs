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
// password, the form key and the feed addresses: the capture fails if any is there. The form
// keys and feed-address tokens are also written to $SCREENSHOT_SECRETS (a file in the runner's
// temp folder, never uploaded), for the OCR check of the images (screenshots-check.sh).
/* global document, window -- page.evaluate() and waitForFunction() callbacks run in the browser. */
import { appendFileSync, mkdirSync } from 'node:fs';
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
const secretsFile = process.env.SCREENSHOT_SECRETS ?? '';
const recorded = new Set();

/** Adds a secret to the list the OCR check looks for. */
function record(value) {
  if (secretsFile === '' || value === '' || recorded.has(value)) return;
  recorded.add(value);
  appendFileSync(
    secretsFile,
    `${value}
`,
  );
}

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
  record(formKey);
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
  await page.fill('input[name="login[username]"]', user);
  await page.fill('input[name="login[password]"]', password);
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
  const select = page.locator(`.admin__data-grid-filters select[name="${name}"]:visible`).first();
  // The options are rendered by the grid's script, after the panel opens.
  await select
    .locator('option[value]:not([value=""])')
    .first()
    .waitFor({ state: 'attached', timeout: 30_000 })
    .catch(() => {});
  const options = await select
    .locator('option')
    .evaluateAll((os) => os.map((o) => ({ value: o.value, label: o.textContent.trim() })));
  const option = options.find((o) => o.value !== '' && o.label === label);
  if (!option) {
    // What the grid itself was given for this filter's column, to tell a page problem from a
    // module one.
    const configured = await page.evaluate(
      (column) =>
        new Promise((resolve) =>
          window.require(['uiRegistry'], (registry) => {
            const c = registry.get(
              `chooza_arc_report_listing.chooza_arc_report_listing.chooza_arc_report_columns.${column}`,
            );
            resolve(c ? JSON.stringify(c.options ?? null) : 'no such column');
          }),
        ),
      name,
    );
    throw new Error(
      `no "${label}" in the ${name} filter (${options.length} options: ${options.map((o) => o.label).join(' | ')}); the column's options: ${configured}`,
    );
  }
  const count = page.locator('.admin__control-support-text').first();
  const before = await count.innerText();
  await select.selectOption(option.value);
  await page.click('button[data-action="grid-filter-apply"]:visible');
  // The grid reloads after Apply: wait for its record count to change.
  await page
    .waitForFunction(
      (old) => document.querySelector('.admin__control-support-text')?.innerText !== old,
      before,
      { timeout: 60_000 },
    )
    .catch(() => {});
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

/**
 * Runs one capture. A failure doesn't stop the others: it is logged, the page as it was is
 * saved as fail-<name>.png (only if the secrets check passes), and the run exits 1 at the end.
 */
let failures = 0;
async function step(name, run) {
  try {
    await run();
  } catch (error) {
    failures++;
    console.error(`FAIL ${name}: ${error.message}`);
    try {
      await guard();
      await page.screenshot({ path: join(outDir, `fail-${name}.png`), fullPage: true });
    } catch (e) {
      console.error(`  (no failure screenshot: ${e.message})`);
    }
  }
}

await step('login', login);
if (failures > 0) process.exit(1);

if (part === 'main') {
  // The feed addresses first, so every capture is checked for them.
  await step('feed-addresses', async () => {
    await open('chooza_arc/feed/index/');
    feedUrls = (await page.locator(BLUR).allInnerTexts()).map((u) => u.trim()).filter(Boolean);
    // The secret part of an address: the random folder after chooza_arc/.
    for (const url of feedUrls) record(url.split('/chooza_arc/')[1]?.split('/')[0] ?? url);
    if (feedUrls.length === 0)
      throw new Error('no feed address on the feed page (is the feed address on?)');
  });

  let issue = '';
  await step('01-report-summary', async () => {
    await open('chooza_arc/report/index/');
    await clearFilters();
    await shot('01-report-summary', page.locator('.page-wrapper'), page.locator('.chooza-arc'));
    // The first "fix first" issue of the first store view (its name, without the label under
    // it), for the next capture.
    const cell = await page.locator('.chooza-arc section tbody tr td').first().innerText();
    issue = cell.split('\n')[0].trim();
    const ready = await page.locator('.chooza-arc-feed-ready').allInnerTexts();
    console.log(`feed-ready: ${ready.join(' | ')}`);
    if (ready.length === 0) throw new Error('no "Feed-ready" count next to the scores');
  });

  await step('02-grid-filtered-by-issue', async () => {
    await open('chooza_arc/report/index/');
    await clearFilters();
    const all = await page.locator('.admin__control-support-text').first().innerText();
    await filter('issue_rules', issue);
    // Every row shown has that issue (its row text names it), and fewer rows than in all.
    const cells = await page
      .locator('.admin__data-grid-wrap tbody tr.data-row')
      .evaluateAll((trs) => trs.map((tr) => tr.innerText));
    if (cells.length === 0) throw new Error(`the "${issue}" filter shows no rows`);
    const without = cells.filter((c) => !c.includes(issue));
    if (without.length > 0)
      throw new Error(`${without.length} rows shown without "${issue}": ${without[0]}`);
    const filtered = await page.locator('.admin__control-support-text').first().innerText();
    console.log(`all: ${all}; filtered by "${issue}": ${filtered}`);
    if (filtered === all) throw new Error('the Issue filter changed nothing');
    await shot('02-grid-filtered-by-issue', grid, rows.nth(Math.min(cells.length, 10) - 1));
    await clearFilters();
  });

  await step('03-export-and-edit-links', async () => {
    await open('chooza_arc/report/index/');
    await clearFilters();
    await page.locator('.admin__data-grid-action-export > button:visible').first().click();
    await page
      .locator('.admin__data-grid-action-export .admin__action-dropdown-menu:visible')
      .first()
      .waitFor();
    await shot('03-export-and-edit-links', grid, rows.nth(5));
  });

  await step('04-openai-feed', async () => {
    await open('chooza_arc/feed/index/');
    await shot('04-openai-feed');
  });

  await step('05a-llms-off-by-default', async () => {
    const group = await llmsGroup();
    const enabled = await page.locator('#chooza_arc_llms_enabled').inputValue();
    if (enabled !== '0') throw new Error(`llms.txt is not off by default (value ${enabled})`);
    // The page picker offers no system page (404, "enable cookies", the home page again).
    const pages = await page
      .locator('#chooza_arc_llms_pages option')
      .evaluateAll((os) => os.map((o) => o.value.split('|')[0]));
    console.log(`llms.txt page picker: ${pages.join(', ')}`);
    const system = pages.filter((p) => ['no-route', 'enable-cookies', 'home'].includes(p));
    if (system.length > 0) throw new Error(`system pages offered: ${system.join(', ')}`);
    if (pages.length === 0) throw new Error('the page picker is empty');
    await shot('05a-llms-off-by-default', page.locator('#chooza_arc_llms-head'), group);
  });

  await step('06-connect-not-connected', async () => {
    await open('chooza_arc/connect/index/');
    if ((await page.locator('#chooza-arc-store').count()) === 0)
      throw new Error('the Connect page shows a connection');
    await shot('06-connect-not-connected');
  });

  await step('07a-arabic-summary', async () => {
    await open('chooza_arc/report/index/');
    await shot(
      '07a-arabic-summary',
      page.locator('.chooza-arc section').filter({ hasText: 'Synthetic AR' }),
    );
  });

  await step('07b-arabic-grid', async () => {
    await open('chooza_arc/report/index/');
    await clearFilters();
    await filter('store_id', 'Synthetic AR');
    await shot('07b-arabic-grid', grid, rows.nth(9));
    await clearFilters();
  });
} else {
  await step('05b-llms-refused-another-module', async () => {
    // Turning llms.txt on while another llms.txt module is on: refused, with the reason.
    await llmsGroup();
    const inherit = page.locator('#chooza_arc_llms_enabled_inherit');
    if ((await inherit.count()) && (await inherit.isChecked())) await inherit.uncheck();
    await page.selectOption('#chooza_arc_llms_enabled', '1');
    await page.click('#save');
    await settle();
    const message = page.locator('.message-error');
    if ((await message.count()) === 0) throw new Error('llms.txt turned on: no refusal shown');
    const refusal = (await message.first().innerText()).trim();
    console.log(`refusal: ${refusal}`);
    // One sentence naming the store views, not the reason again for each one.
    const said = refusal.split('already serves llms.txt').length - 1;
    if (said !== 1) throw new Error(`the reason is given ${said} times, not once`);
    const group = page.locator('#chooza_arc_llms');
    if (!(await group.isVisible())) await page.click('#chooza_arc_llms-head');
    await shot('05b-llms-refused-another-module', page.locator('.page-wrapper'), group);
  });
}

await browser.close();
console.log(`${failures} failed`);
process.exit(failures > 0 ? 1 : 0);
