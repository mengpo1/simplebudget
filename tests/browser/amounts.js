// Every amount that sixteen screens show, compared between two versions of the application running on two copies
// of the same synthetic base (UX-08 §14): a version must not lose an amount another one shows. Shortened lists are
// unfolded (« Afficher… ») and folded blocks opened before reading.
// node amounts.js   (env SB_BASE_URL: the version checked ; SB_REFERENCE_URL: the version it is compared with)
const { chromium } = require('playwright');
const { BASE, signIn, write } = require('./lib');

const REFERENCE = (process.env.SB_REFERENCE_URL || '').replace(/\/$/, '');
if (!REFERENCE) {
  console.error('SB_REFERENCE_URL manque : l’adresse de la version de référence, sur une copie de la même base.');
  process.exit(2);
}
const PATHS = ['/', '/?periode=last-month', '/?periode=this-year', '/analyses?periode=last-year', '/comptes', '/transactions', 'IMPORT',
  '/virements', '/categories', '/analyses', '/charges', '/sante', '/credits', '/patrimoine', '/foyer', '/alertes'];
const AMOUNT = /[−-]?\d{1,3}(?:[\s  ]\d{3})*,\d{2}\s?€/g;
const tidy = s => s.replace(/[\s  ]/g, '').replace('−', '-');
const count = list => list.reduce((m, x) => ((m[x] = (m[x] || 0) + 1), m), {});

async function read(base, user) {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  let inflight = 0;
  page.on('request', () => inflight++);
  page.on('requestfinished', () => inflight--);
  page.on('requestfailed', () => inflight--);
  const settle = async () => { await page.waitForTimeout(400); while (inflight > 0) await page.waitForTimeout(100); };
  await signIn(page, user);
  await page.goto(base + '/imports');
  const importId = await page.evaluate(() => [...document.querySelectorAll('a[href*="/imports/"]')].map(a => a.pathname.split('/')[2]).find(id => /^[0-9a-f-]{36}$/.test(id)));
  const read = {};
  for (const path of PATHS) {
    if (path === 'IMPORT' && !importId) continue;
    await page.goto(base + (path === 'IMPORT' ? `/imports/${importId}` : path), { waitUntil: 'networkidle' });
    for (let i = 0; i < 20; i++) {
      const more = page.locator('main').locator('button, a').filter({ hasText: /^(Afficher|Voir) (les|toutes|tous|la suite|plus)/ });
      if (await more.count() === 0) break;
      await more.first().click();
      await settle();
    }
    await page.evaluate(() => document.querySelectorAll('details').forEach(d => { d.open = true; }));
    read[path] = ((await page.evaluate(() => document.querySelector('main').innerText)).match(AMOUNT) || []).map(tidy);
  }
  await browser.close();
  return read;
}

(async () => {
  const report = { checked: BASE, reference: REFERENCE, when: new Date().toISOString(), screens: [] };
  let lost = 0;
  for (const user of ['alice', 'bob', 'carol']) {
    const [reference, checked] = [await read(REFERENCE, user), await read(BASE, user)];
    for (const path of Object.keys(reference)) {
      const [r, c] = [count(reference[path]), count(checked[path] || [])];
      const missing = Object.keys(r).filter(k => (c[k] || 0) < r[k]).map(k => `${k}×${r[k] - (c[k] || 0)}`);
      const added = Object.keys(c).filter(k => (r[k] || 0) < c[k]).map(k => `${k}×${c[k] - (r[k] || 0)}`);
      lost += missing.length;
      report.screens.push({ user, path, reference: reference[path].length, checked: (checked[path] || []).length, missing, added });
      console.log(user, path, `référence ${reference[path].length}, vérifiée ${(checked[path] || []).length}`, missing.length ? `MANQUANTS : ${missing.slice(0, 10).join(' ')}` : 'aucun montant perdu');
    }
  }
  console.log('Résultats :', write('montants.json', report));
  process.exitCode = lost === 0 ? 0 : 1;
})();
