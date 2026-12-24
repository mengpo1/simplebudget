// UX-08 reception, REC-007 (counter-check of 2026-12-19): the « Autres actions » menus of the rows, opened at
// 320, 390, 820 and 1 440 px, then at 390 and 1 280 px with the text alone enlarged to 200 %, by the keyboard:
// Tab to the button, Enter opens it, Tab reaches its first entry, Escape closes it and gives the focus back to the
// button. Checked for each: the list wholly in the window, no entry wider than the list (a label cut), the page
// made no wider by the open list (a page already wider than the window is reported, not counted). Chromium only.
// node menus.js [label]   (env SB_BASE_URL ; README.md)
const { chromium } = require('playwright');
const { BASE: base, signIn, write } = require('./lib');
const label = process.argv[2] || 'mesure';
const pages = [['16-alertes', '/alertes', 'alice'], ['11-sante', '/sante', 'alice'], ['03-comptes', '/comptes', 'alice'], ['18-administration-utilisateurs', '/administration/utilisateurs', 'admin']];
const cases = [['320', 320, 800, false], ['390', 390, 844, false], ['820', 820, 1180, false], ['1440', 1440, 900, false], ['390 texte 200 %', 390, 844, true], ['1280 texte 200 %', 1280, 900, true]];

const CHECK = () => {
  const pop = document.querySelector('.actions-pop:popover-open');
  if (!pop) return { open: false };
  const r = pop.getBoundingClientRect();
  const vw = document.documentElement.clientWidth, vh = window.innerHeight;
  const entries = [...pop.querySelectorAll(':scope > button, :scope > a')];
  const cut = entries.filter(e => e.scrollWidth > e.clientWidth + 1 || e.getBoundingClientRect().right > r.right + 1).map(e => e.innerText.trim());
  return {
    open: true, entries: entries.map(e => e.innerText.trim()), heights: entries.map(e => Math.round(e.getBoundingClientRect().height)),
    inside: r.left >= -0.5 && r.top >= -0.5 && r.right <= vw + 0.5 && r.bottom <= vh + 0.5, box: [r.left, r.top, r.width, r.height].map(Math.round), cut,
    pageOverflow: document.documentElement.scrollWidth - vw,
  };
};

(async () => {
  const browser = await chromium.launch();
  const out = { label, base, when: new Date().toISOString(), results: [] };
  const states = {};
  let faults = 0;
  for (const [name, path, user] of pages) {
    for (const [what, w, h, text200] of cases) {
      const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 1024, storageState: states[user] });
      const page = await context.newPage();
      if (!states[user]) { await signIn(page, user); states[user] = await context.storageState(); }
      await page.goto(base + path); await page.waitForLoadState('networkidle');
      if (text200) await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
      const button = page.locator('main button.more-btn').first();
      if (await button.count() === 0) {
        // No menu on the page: nothing was measured, which is a fault, never a pass.
        faults++; out.results.push({ name, what, menus: 0 }); console.log([name, what, 'ÉCART', 'aucun menu'].join('\t'));
        await context.close(); continue;
      }
      const menus = await page.locator('main button.more-btn').count();
      const overflowBefore = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      // By the keyboard: the button is reached by Tab (focus() stands for the Tabs before it), opened by Enter.
      await button.scrollIntoViewIfNeeded();
      await button.focus();
      await page.keyboard.press('Enter');
      await page.waitForTimeout(150);
      const opened = await page.evaluate(CHECK);
      await page.keyboard.press('Tab');
      const firstFocused = await page.evaluate(() => document.activeElement?.closest('.actions-pop') !== null && document.activeElement === document.querySelector('.actions-pop:popover-open > :first-child'));
      await page.keyboard.press('Escape');
      await page.waitForTimeout(100);
      const closed = await page.evaluate(() => document.querySelector('.actions-pop:popover-open') === null);
      const focusBack = await page.evaluate(() => document.activeElement?.matches('button.more-btn') && document.activeElement.getAttribute('aria-expanded') !== 'true');
      const result = { name, what, menus, overflowBefore, ...opened, firstFocused, closed, focusBack };
      const ok = opened.open && opened.inside && opened.cut.length === 0 && opened.pageOverflow <= overflowBefore && firstFocused && closed && focusBack;
      if (!ok) faults++;
      out.results.push(result);
      console.log([name, what, ok ? 'conforme' : 'ÉCART', `ouvert ${opened.open}`, `dans la fenêtre ${opened.inside} ${JSON.stringify(opened.box)}`, `coupés ${(opened.cut || []).join(', ') || 0}`,
        `débord. page ${overflowBefore} → ${opened.pageOverflow}`, `Tab→1re entrée ${firstFocused}`, `Échap ferme ${closed}`, `focus rendu ${focusBack}`].join('\t'));
      await context.close();
    }
  }
  await browser.close();
  out.faults = faults;
  write(`menus-${label}.json`, out);
  console.log(`Écarts : ${faults}`);
})().catch(e => { console.error(e); process.exit(1); });
