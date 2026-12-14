// The two measures of DESIGN.md §7.2 that UX-08 had not replayed (first made in UX-03, §10.3):
// (1) the queue « À catégoriser » : gestures to classify every line of a label, group after group (target: 3 at most
//     per label, whatever the number of lines) — a choice in a list counts 2, a click 1, a second validation 1;
// (2) the category search of a line: for each category Alice sees, its rank among the entries found after the
//     first three letters of its name, on a line of money spent and on a line of money received (target: 8 at most).
// node categorise.js   (env SB_BASE_URL, SB_DB ; QUEUE=10 groups ; SIZES=O,T,P ; README.md). Restores the base first.
const { chromium } = require('playwright');
const { BASE, SIZES, signIn, restore, write } = require('./lib');

const GROUPS = Number(process.env.QUEUE || 10);
const sizes = process.env.SIZES ? process.env.SIZES.split(',') : ['O', 'T', 'P'];

function tracker(page) {
  let inflight = 0;
  page.on('request', () => inflight++);
  page.on('requestfinished', () => inflight--);
  page.on('requestfailed', () => inflight--);
  return async () => {
    await page.waitForLoadState('load').catch(() => {});
    await page.waitForTimeout(350);
    for (let quiet = 0, i = 0; quiet < 3 && i < 200; i++) { await page.waitForTimeout(50); quiet = inflight <= 0 ? quiet + 1 : 0; }
  };
}

// Height scrolled to bring a target to the centre of the window, in screens, when it is not fully seen.
async function reach(page, locator, h) {
  await locator.waitFor({ state: 'visible', timeout: 8000 });
  const seen = await locator.evaluate(e => { const r = e.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight - 80; });
  if (seen) return 0;
  const before = await page.evaluate(() => scrollY);
  await locator.evaluate(e => e.scrollIntoView({ block: 'center', behavior: 'instant' }));
  return Math.abs((await page.evaluate(() => scrollY)) - before) / h;
}

async function queue(browser, size) {
  restore();
  const [w, h] = SIZES[size];
  const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: size === 'P' });
  const page = await context.newPage();
  const settle = tracker(page);
  await signIn(page, 'alice');
  const run = { size, groups: [], gestures: 0, scrolled: 0 };
  // Arriving: the register, then its tab « À catégoriser » (2 gestures from the home page).
  await page.goto(BASE + '/transactions');
  run.gestures += 1;
  const tab = page.locator('nav.tabs a', { hasText: 'À catégoriser' });
  run.scrolled += await reach(page, tab, h);
  await tab.click();
  await settle();
  run.gestures += 1;
  run.arrival = 2;
  for (let n = 0; n < GROUPS; n++) {
    const group = page.locator('main li').filter({ has: page.locator('select[id^="category-"]') }).first();
    if (await group.count() === 0) break;
    const label = (await group.locator('.what strong').innerText()).trim();
    const lines = await group.locator('.choice button').innerText();
    const select = group.locator('select');
    // The first category of the kind the money of the group calls for: the list puts that kind first.
    const value = await select.evaluate(s => [...s.querySelectorAll('optgroup')][0].querySelector('option').value);
    let gestures = 0;
    run.scrolled += await reach(page, select, h);
    await select.selectOption(value);
    gestures += 2;
    await settle();
    const button = page.locator('main li').filter({ hasText: label }).first().locator('.choice button');
    run.scrolled += await reach(page, button, h);
    await button.click();
    gestures += 1;
    await settle();
    // Said only at the validation (R-18): the server asks to validate again once it is said.
    if (await page.locator('main li').filter({ hasText: label }).filter({ has: page.locator('.choice button') }).count() > 0
      && await page.getByText('Validez de nouveau', { exact: false }).count() > 0) {
      await page.locator('main li').filter({ hasText: label }).first().locator('.choice button').click();
      gestures += 1;
      await settle();
    }
    const left = await page.locator('main li').filter({ hasText: label }).filter({ has: page.locator('select') }).count();
    run.groups.push({ label, lines: lines.replace(/\s+/g, ' ').trim(), gestures, classified: left === 0 });
    run.gestures += gestures;
  }
  run.scrolled = Math.round(run.scrolled * 100) / 100;
  run.worst = Math.max(...run.groups.map(g => g.gestures));
  await context.close();
  return run;
}

async function search(browser) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await context.newPage();
  const settle = tracker(page);
  await signIn(page, 'alice');
  await page.goto(BASE + '/transactions');
  const categories = await page.locator('#filter-category option').evaluateAll(o => o.map(x => x.textContent.trim()).filter(t => t.includes('›') || !/^(Toutes|Non cat|Sans)/i.test(t)).filter(Boolean));
  const ranks = [];
  for (const [sense, label] of [['sortie', 'CB RELAY 331245'], ['entrée', 'VIR SALAIRE EXEMPLE SARL']]) {
    await page.goto(BASE + '/transactions?q=' + encodeURIComponent(label));
    await settle();
    const input = page.locator('main input.cat-search').first();
    await page.locator('main label.cat').first().click();
    await settle();
    for (const path of categories) {
      const name = path.split('›').pop().trim();
      const typed = name.slice(0, 3);
      await input.fill('');
      await input.fill(typed);
      await settle();
      const found = await page.locator('.chooser .put button, .chooser ul.found button').evaluateAll(b => b.map(x => x.textContent.replace(/\s+/g, ' ').trim()));
      const rank = found.findIndex(t => t === path || t.includes(`« ${path} »`) || t.startsWith(path + ' (')) + 1;
      ranks.push({ sense, path, typed, rank: rank || null, found: found.length });
    }
  }
  await context.close();
  const worst = Math.max(...ranks.map(r => r.rank || 99));
  return { categories: categories.length, ranks, first: ranks.filter(r => r.rank === 1).length, topThree: ranks.filter(r => r.rank && r.rank <= 3).length, worst, missing: ranks.filter(r => !r.rank) };
}

(async () => {
  const browser = await chromium.launch();
  const out = { base: BASE, when: new Date().toISOString(), queue: [], search: null };
  for (const size of sizes) {
    const run = await queue(browser, size);
    out.queue.push(run);
    console.log(`File ${size} : ${run.groups.length} libellés, ${run.gestures} gestes dont ${run.arrival} pour arriver, au pire ${run.worst} par libellé, défilé ${run.scrolled} écran(s)`,
      run.groups.filter(g => !g.classified).length ? `; NON CLASSÉS : ${run.groups.filter(g => !g.classified).map(g => g.label).join(', ')}` : '');
  }
  restore();
  out.search = await search(browser);
  const s = out.search;
  console.log(`Recherche : ${s.categories} catégories × 2 sens ; ${s.first} au premier rang, ${s.topThree} dans les trois premiers, rang ${s.worst} au pire, ${s.missing.length} introuvable(s)`);
  console.log('Résultats :', write('categorisation.json', out));
  await browser.close();
})();
