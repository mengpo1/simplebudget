// Rare states (UX-08 §6): a person without any account, refusals, unknown addresses, empty searches, future
// periods, unreadable filters — at 1440 × 900 and 390 × 844. node rare.js   (env SB_BASE_URL ; README.md)
const { chromium } = require('playwright');
const { BASE: base, AXE, AXE_TAGS, signIn, write } = require('./lib');
const pages = ['/', '/comptes', '/transactions', '/imports', '/virements', '/categories', '/analyses', '/charges', '/sante', '/credits', '/patrimoine', '/foyer', '/exports', '/alertes', '/profil/securite'];
const cases = [
  ...pages.map(p => ['dora', p, 'vide']),
  ['dora', '/imports/IMPORT', 'import d’autrui'],
  ['alice', '/administration/utilisateurs', 'sans droit'],
  ['alice', '/imports/00000000-0000-4000-8000-000000000000', 'introuvable'],
  ['alice', '/page-inexistante', '404'],
  ['alice', '/transactions?q=zzzzzzqq', 'aucun résultat'],
  ['alice', '/transactions?du=2031-01-01&au=2031-01-31', 'période future'],
  ['alice', '/transactions?futur=1', 'à venir'],
  ['alice', '/transactions?modifiees=supprimees', 'supprimées'],
  ['alice', '/?du=2031-01-01&au=2031-01-31', 'accueil futur'],
  ['alice', '/patrimoine?date=2031-01-01', 'patrimoine futur'],
  ['alice', '/patrimoine?date=1990-01-01', 'patrimoine passé lointain'],
  ['alice', '/foyer?periode=zzz', 'foyer futur'],
  ['alice', '/transactions?min=abc&max=-', 'filtre invalide'],
  ['alice', '/transactions?du=2026-13-45', 'date invalide'],
];
(async () => {
  const browser = await chromium.launch();
  // An import of Alice's, which Dora must not open.
  const look = await (await browser.newContext()).newPage();
  await signIn(look, 'alice');
  await look.goto(base + '/imports');
  const importId = await look.evaluate(() => [...document.querySelectorAll('a[href*="/imports/"]')].map(a => a.pathname.split('/')[2]).find(id => /^[0-9a-f-]{36}$/.test(id)));
  await look.context().close();
  cases.forEach(c => { c[1] = c[1].replace('IMPORT', importId); });
  const out = [];
  const ctx = {};
  for (const [user, path, what] of cases) {
    for (const [size, vp] of [['O', [1440, 900]], ['P', [390, 844]]]) {
      const key = user + size;
      if (!ctx[key]) {
        const c = await browser.newContext({ viewport: { width: vp[0], height: vp[1] }, hasTouch: size === 'P' });
        const p = await c.newPage();
        await signIn(p, user);
        ctx[key] = p;
      }
      const page = ctx[key];
      const errors = [];
      page.removeAllListeners('pageerror');
      page.on('pageerror', e => errors.push(e.message));
      const response = await page.goto(base + path, { waitUntil: 'networkidle' });
      await page.evaluate(AXE); // evaluated by the browser tools, outside the page's content security policy
      const r = await page.evaluate(async (tags) => {
        const axe = await window.axe.run(document, { runOnly: tags });
        const main = document.querySelector('main');
        return {
          title: document.title, h1: document.querySelector('h1')?.innerText.trim(),
          overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          axe: axe.violations.map(v => `${v.id}(${v.nodes.length})`),
          text: (main?.innerText || document.body.innerText).replace(/\s+/g, ' ').trim().slice(0, 260),
          leak: /Exception|Stack trace|SQLSTATE|Undefined|Whoops/.test(document.body.innerText),
        };
      }, AXE_TAGS);
      out.push({ user, path, what, size, status: response.status(), errors, ...r });
      console.log(size, response.status(), what, path, r.overflow, r.axe.join(' '), r.leak ? 'LEAK' : '', '|', r.h1, '|', r.text.slice(0, 140));
    }
  }
  console.log('Résultats :', write('etats-rares.json', out));
  await browser.close();
})();
