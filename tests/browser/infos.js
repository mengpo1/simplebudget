// UX-08 reception, J3 (REC-004): every « ⓘ » of the pages that have one, opened and closed the ways a person does,
// at 1 440, 820 and 390 px, then at 390 px with the text alone enlarged to 200 %. For each button: not covered
// by anything; a click (a touch below 1 024 px) opens its text; the text wholly in the window and not cut; a
// click elsewhere closes it; a second click on the button closes it; by the keyboard, Enter opens it and Escape
// closes it and gives the focus back to the button. Chromium only.
// node infos.js [label]   (env SB_BASE_URL ; README.md)
const { chromium } = require('playwright');
const { BASE: base, signIn, write } = require('./lib');
const label = process.argv[2] || 'mesure';
const pages = [['02-accueil', '/', 'alice'], ['04b-a-categoriser', '/transactions/a-categoriser', 'alice'], ['16-alertes', '/alertes', 'alice'], ['08-categories', '/categories', 'alice'],
  ['10-charges', '/charges', 'alice'], ['07-virements', '/virements', 'alice'], ['foyer', '/foyer', 'alice'],
  ['credits', '/credits', 'carol'], ['patrimoine', '/patrimoine', 'carol'], ['09-analyses', '/analyses', 'alice'], ['11-sante', '/sante', 'alice']];
const cases = [['1440', 1440, 900, false], ['820', 820, 1180, false], ['390', 390, 844, false], ['390 texte 200 %', 390, 844, true]];

const OPEN = (id) => {
  // The bubble of this very button, open.
  const pop = document.getElementById(id);
  if (!pop || !pop.matches(':popover-open')) return { open: false };
  const r = pop.getBoundingClientRect();
  const vw = document.documentElement.clientWidth, vh = window.innerHeight;
  return {
    open: true, box: [r.left, r.top, r.width, r.height].map(Math.round),
    inside: r.left >= -0.5 && r.top >= -0.5 && r.right <= vw + 0.5 && r.bottom <= vh + 0.5,
    // Text cut: wider than its box (a taller text scrolls in it, which « scrolls » tells).
    cut: pop.scrollWidth > pop.clientWidth + 1,
    scrolls: pop.scrollHeight > pop.clientHeight + 1, words: pop.innerText.trim().split(/\s+/).length,
  };
};

(async () => {
  const browser = await chromium.launch();
  const out = { label, base, when: new Date().toISOString(), results: [] };
  const states = {};
  let faults = 0, unmeasured = 0;
  for (const [name, path, user] of pages) {
    for (const [what, w, h, text200] of cases) {
      const touch = w < 1024;
      const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: touch, storageState: states[user] });
      const page = await context.newPage();
      if (!states[user]) { await signIn(page, user); states[user] = await context.storageState(); }
      await page.goto(base + path); await page.waitForLoadState('networkidle');
      if (text200) await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
      const buttons = page.locator('main .info-btn');
      const n = await buttons.count();
      if (n === 0) { faults++; console.log([name, what, 'ÉCART', 'aucun ⓘ'].join('\t')); out.results.push({ name, what, infos: 0 }); await context.close(); continue; }
      let measured = 0;
      for (let i = 0; i < n; i++) {
        const button = buttons.nth(i);
        const named = await button.getAttribute('aria-label');
        // Hidden (in a closed fold): not measured, and said so in the summary.
        if (!(await button.isVisible())) { unmeasured++; out.results.push({ name, what, named, visible: false }); console.log([name, what, named, 'non mesuré : caché (repli fermé)'].join('\t')); continue; }
        measured++;
        const id = await button.getAttribute('popovertarget');
        await button.scrollIntoViewIfNeeded();
        const covered = await button.evaluate(b => { const r = b.getBoundingClientRect(); const e = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !(e && (e === b || b.contains(e))); });
        // A click, or a touch, opens it.
        if (touch) await button.tap(); else await button.click();
        await page.waitForTimeout(100);
        const opened = await page.evaluate(OPEN, id);
        // A click elsewhere (a point of the window out of the text and on no control) closes it.
        const spot = await page.evaluate(() => {
          const vw = document.documentElement.clientWidth, vh = window.innerHeight;
          for (const [x, y] of [[4, vh / 2], [4, vh - 120], [vw - 4, vh / 2], [4, 140]]) {
            const e = document.elementFromPoint(x, y);
            if (e && !e.closest('.info-pop, a, button, input, select, textarea, label, summary, [tabindex]:not(main)')) return [x, y];
          }
          return null;
        });
        if (spot && touch) await page.touchscreen.tap(...spot); else if (spot) await page.mouse.click(...spot);
        await page.waitForTimeout(100);
        const closedElsewhere = await page.evaluate(() => !document.querySelector('.info-pop:popover-open'));
        // Opened again, a second click on the button closes it.
        await page.keyboard.press('Escape'); await button.scrollIntoViewIfNeeded();
        await button.click(); await page.waitForTimeout(100);
        const reopened = (await page.evaluate(OPEN, id)).open;
        await button.click(); await page.waitForTimeout(100);
        const closedAgain = reopened && await page.evaluate(() => !document.querySelector('.info-pop:popover-open'));
        // By the keyboard.
        await page.keyboard.press('Escape'); await button.focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(100);
        const keyOpen = (await page.evaluate(OPEN, id)).open;
        await page.keyboard.press('Escape'); await page.waitForTimeout(100);
        const keyClosed = await page.evaluate(() => !document.querySelector('.info-pop:popover-open'));
        const focusBack = await button.evaluate(b => document.activeElement === b);
        const result = { name, what, named, covered, ...opened, spot, closedElsewhere, closedAgain, keyOpen, keyClosed, focusBack };
        const ok = !covered && opened.open && opened.inside && !opened.cut && spot !== null && closedElsewhere && closedAgain && keyOpen && keyClosed && focusBack;
        if (!ok) faults++;
        out.results.push(result);
        console.log([name, what, named, ok ? 'conforme' : 'ÉCART', `couvert ${covered}`, `ouvert ${opened.open}`, `dans la fenêtre ${opened.inside} ${JSON.stringify(opened.box)}`,
          `coupé ${opened.cut}`, `mots ${opened.words}`, `clic ailleurs ${closedElsewhere}`, `2e clic ${closedAgain}`, `Entrée ${keyOpen}`, `Échap ${keyClosed}`, `focus ${focusBack}`].join('\t'));
      }
      if (measured === 0) { faults++; console.log([name, what, 'ÉCART', 'aucun ⓘ mesuré'].join('\t')); }
      await context.close();
    }
  }
  out.faults = faults; out.unmeasured = unmeasured;
  await browser.close();
  console.log(`Écarts : ${faults}. Non mesurés (repli fermé) : ${unmeasured}. Résultats : ${write(`infos-${label}.json`, out)}`);
})().catch(e => { console.error(e); process.exit(1); });
