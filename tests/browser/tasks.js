// Final audit of the redesign (UX-08): the twelve tasks of the UX-00 audit and the variants 2b and 11b
// (docs/design/mesures-de-depart.md §2), replayed on the branch, on synthetic data only.
// Gestures: a click or a key that validates = 1, a choice in a list = 2. Fields typed or files chosen are counted
// apart. Scroll: the height scrolled to bring each target to the centre of the window when it is not fully in view.
// node tasks.js   (env SB_BASE_URL, SB_DB, ONLY=t1,t2 SIZES=O,P ; README.md). Each journey restores the saved base first.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { BASE: base, OUT, FILES, SIZES: sizes, signIn, restore, write } = require('./lib');

const only = process.env.ONLY ? process.env.ONLY.split(',') : null;
const onlySizes = process.env.SIZES ? process.env.SIZES.split(',') : Object.keys(sizes);
const out = { base, when: new Date().toISOString(), runs: [] };

fs.mkdirSync(path.join(OUT, 'captures'), { recursive: true });

async function journey(browser, size, name, steps) {
  restore();
  const [w, h] = sizes[size];
  const context = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1, hasTouch: size === 'P' });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  await signIn(page, 'alice');
  await page.waitForLoadState('networkidle');
  const run = { size, name, clicks: 0, choices: 0, keys: 0, gestures: 0, fields: 0, loads: 0, roundTrips: 0, scrolled: 0, log: [], notes: [], errors };
  let counting = false;
  page.on('framenavigated', f => { if (f === page.mainFrame()) { inflight = 0; if (counting) run.loads++; } });
  page.on('request', r => { if (counting && r.url().includes('/livewire') && r.method() === 'POST') run.roundTrips++; });
  // Settled: the debounce of a field has passed and no request of the page is in flight.
  let inflight = 0;
  page.on('request', () => inflight++);
  page.on('requestfinished', () => inflight--);
  page.on('requestfailed', () => inflight--);
  const settle = async () => {
    await page.waitForLoadState('load').catch(() => {});
    await page.waitForTimeout(350);
    for (let quiet = 0, i = 0; quiet < 3 && i < 200; i++) { await page.waitForTimeout(50); quiet = inflight <= 0 ? quiet + 1 : 0; }
  };
  // Brings the target to the centre of the window when it is not fully seen (off the window, or under a fixed bar).
  const reach = async (locator) => {
    await locator.waitFor({ state: 'visible', timeout: 8000 });
    const seen = await locator.evaluate(e => {
      const r = e.getBoundingClientRect();
      if (r.top < 0 || r.bottom > innerHeight || r.left < 0 || r.right > innerWidth) return false;
      const at = document.elementFromPoint(r.left + r.width / 2, r.top + Math.min(r.height / 2, 10));
      const atBottom = document.elementFromPoint(r.left + r.width / 2, r.bottom - Math.min(r.height / 2, 10));
      const ok = x => x && (x === e || e.contains(x) || x.contains(e) || (e.labels && [...e.labels].some(l => l.contains(x))));
      return ok(at) && ok(atBottom);
    });
    if (seen) return 0;
    const before = await page.evaluate(() => scrollY);
    await locator.evaluate(e => e.scrollIntoView({ block: 'center', behavior: 'instant' }));
    const after = await page.evaluate(() => scrollY);
    run.scrolled += Math.abs(after - before);
    return Math.abs(after - before);
  };
  const where = async () => Math.round(await page.evaluate(() => scrollY));
  const a = {
    page, run, size,
    async click(locator, what) { const d = await reach(locator); await locator.click(); run.clicks++; run.log.push(`clic ${what} (défilé ${d})`); await settle(); },
    async key(locator, key, what) { await locator.press(key); run.keys++; run.log.push(`touche ${key} ${what}`); await settle(); },
    async choose(locator, value, what) { const d = await reach(locator); await locator.selectOption(value); run.choices++; run.log.push(`choix ${what} (défilé ${d})`); await settle(); },
    async fill(locator, text, what) { const d = await reach(locator); if ((await locator.getAttribute('type')) === 'date') await locator.fill(text); else { await locator.fill(''); await locator.pressSequentially(text, { delay: 20 }); } run.fields++; run.log.push(`saisie ${what} « ${text} » (défilé ${d})`); await settle(); },
    async file(locator, path) { const d = await reach(locator); await locator.setInputFiles(path); run.fields++; run.log.push(`fichier ${path.split('/').pop()} (défilé ${d})`); await settle(); },
    async read(locator, what) { const d = await reach(locator); const t = ((await locator.innerText()) || '').replace(/\s+/g, ' ').trim().slice(0, 220); run.log.push(`lecture ${what} (défilé ${d}) — « ${t} »`); return t; },
    async back(what) { await page.goBack(); run.clicks++; run.log.push(`retour ${what}`); await settle(); },
    note(text) { run.notes.push(text); },
    // Steps that set the scene, not counted.
    async quiet(fn) { const keep = JSON.stringify({ c: run.clicks, k: run.keys, ch: run.choices, f: run.fields, l: run.loads, r: run.roundTrips, s: run.scrolled, g: run.log.length }); counting = false; await fn(); const k = JSON.parse(keep); Object.assign(run, { clicks: k.c, keys: k.k, choices: k.ch, fields: k.f, loads: k.l, roundTrips: k.r, scrolled: k.s }); run.log.length = k.g; run.notes.push('(mise en place non comptée)'); counting = true; },
    where,
    main: () => page.locator('main'),
    // A screen of the menu: the bottom bar or the side menu, else through « Plus ».
    async nav(name) {
      const exact = page.locator('nav').getByRole('link', { name, exact: true }).filter({ visible: true });
      const loose = page.locator('nav').getByRole('link', { name: new RegExp('^' + name) }).filter({ visible: true });
      if (await exact.count()) return a.click(exact.first(), `menu « ${name} »`);
      if (await loose.count()) return a.click(loose.first(), `menu « ${name} »`);
      await a.click(page.getByRole('button', { name: 'Plus' }).filter({ visible: true }).first(), 'menu « Plus »');
      return a.click(page.getByRole('link', { name: new RegExp('^' + name) }).filter({ visible: true }).first(), `menu « ${name} »`);
    },
    async text() { return (await page.locator('main').innerText()).replace(/\s+/g, ' '); },
    status: async () => (await page.locator('main [role=status], main [role=alert], main .message').allInnerTexts()).map(t => t.replace(/\s+/g, ' ').trim()).filter(Boolean).join(' | ').slice(0, 400),
  };
  await page.goto(base + '/'); await settle();
  counting = true;
  try {
    await steps(a);
    run.done = true;
  } catch (e) {
    run.failure = String(e).split('\n').slice(0, 6).join(' ').slice(0, 700);
    await page.screenshot({ path: path.join(OUT, 'captures', `echec-${name}-${size}.png`), fullPage: false }).catch(() => {});
  }
  run.result = (await a.status().catch(() => '')) || '';
  // The message of the result: where it is, and whether it is seen without scrolling.
  run.message = await page.evaluate(() => {
    const m = [...document.querySelectorAll('[role=status], [role=alert], .message, .toast')].filter(e => (e.innerText || '').trim() && e.getBoundingClientRect().height > 0)
      .map(e => { const r = e.getBoundingClientRect(); return { text: e.innerText.replace(/\s+/g, ' ').trim().slice(0, 160), top: Math.round(r.top), inView: r.top >= 0 && r.bottom <= innerHeight }; });
    return m;
  }).catch(() => []);
  await page.screenshot({ path: path.join(OUT, 'captures', `fin-${name}-${size}.png`) }).catch(() => {});
  run.gestures = run.clicks + run.keys + 2 * run.choices;
  run.screens = Math.round(run.scrolled / h * 100) / 100;
  await context.close();
  out.runs.push(run);
  console.log([name, size, run.done ? 'faite' : 'ÉCHEC', `gestes ${run.gestures} (clics ${run.clicks}, touches ${run.keys}, choix ${run.choices})`, `saisies ${run.fields}`, `charg ${run.loads}`, `A-R ${run.roundTrips}`, `défilé ${run.screens}`, run.failure || ''].join('\t'));
}

// From the check of an import to its report: read the summary, answer the doubtful lines, confirm.
async function importEnd(a) {
  await a.page.waitForURL(/\/imports\/[0-9a-f-]{36}/).catch(() => {});
  { const t = await a.text(); a.note('vérification : ' + t.slice(t.indexOf('Étape 3'), t.indexOf('Étape 3') + 600)); }
  await a.read(a.main().locator('.import-tiles, table.summary, .card').first(), 'résumé de la vérification');
  const confirm = a.main().getByRole('button', { name: /^Confirmer l.import/ });
  await a.click(confirm, '« Confirmer l’import »');
  { const t = await a.text(); a.note('rapport : ' + t.slice(t.indexOf('Étape 4'), t.indexOf('Étape 4') + 400)); }
}

// Clicks the category of a line, types in its search and validates the first found by « Entrée ».
async function categoriseLine(a, row, typed) {
  const input = row.locator('input.cat-search');
  const id = await input.getAttribute('id');
  const focused = await a.page.evaluate(i => document.activeElement && document.activeElement.id === i, id);
  if (!focused) {
    // The word of the category, under 720 px an inline label cut by an ellipsis: pressed where it is drawn, in its cell.
    const label = a.size === 'P' ? row.locator('td.category') : row.locator(`label[for="${id}"]`).filter({ visible: true }).first();
    await a.click(label, 'catégorie de la ligne');
  }
  await a.fill(input, typed, 'recherche de catégorie');
  await a.key(input, 'Enter', 'valide la première trouvée');
  // R-18: when other lines of the label follow, the number is told and a second validation records it.
  const told = await a.status();
  if (/Validez de nouveau/.test(told)) {
    a.note('R-18 : ' + told.split('|')[0].trim());
    await a.key(a.page.locator(`#${id}`), 'Enter', 'valide de nouveau (R-18)');
  }
  const said = await a.status();
  if (!/classée|rendue aux règles/.test(said)) throw new Error('catégorie non enregistrée : ' + said.slice(0, 200));
}

const tasks = {
  // 1. Find a line by a word of its label and change its category.
  async t1(a) {
    const header = a.page.locator('header search input, header [role=search] input').filter({ visible: true });
    if (await header.count()) {
      await a.fill(header.first(), 'ikea', 'recherche de l\'en-tête');
      await a.key(header.first(), 'Enter', 'lance la recherche');
    } else {
      await a.nav('Opérations');
      await a.fill(a.page.getByRole('searchbox', { name: /Rechercher une opération/ }), 'ikea', 'recherche du registre');
    }
    const row = a.main().locator('tbody tr').filter({ hasText: 'IKEA' }).first();
    await a.read(row, 'la ligne trouvée');
    await categoriseLine(a, row, 'cade');
    a.note(await a.status());
  },
  // 2. Ten lines of ten different labels, one by one.
  async t2(a) {
    await a.nav('Opérations');
    await a.click(a.main().getByRole('link', { name: /^À catégoriser/ }), 'vue « À catégoriser »');
    await a.click(a.main().getByRole('link', { name: 'Voir ces opérations une à une' }), '« Voir ces opérations une à une »');
    const plan = [['AMAZON', 'high'], ['CORDONNERIE', 'habil'], ['FLEURS', 'travaux'], ['FERME DES', 'cours'], ['RELAY', 'sorties'], ['FLYING', 'cade'], ['ACTION', 'travaux'], ['TABAC', 'autres d'], ['KIOSQUE', 'sorties'], ['LIBRAIRIE', 'sorties']];
    const before = await a.main().getByRole('link', { name: /^À catégoriser/ }).innerText().catch(() => '?');
    for (const [word, typed] of plan) {
      const row = a.main().locator('tbody tr').filter({ hasText: word }).filter({ has: a.page.locator('input.cat-search') }).first();
      await categoriseLine(a, row, typed.split('|')[0]);
    }
    a.note(`compteur avant ${before.replace(/\s+/g, ' ')} ; après ${(await a.main().getByRole('link', { name: /^À catégoriser/ }).innerText().catch(() => '?')).replace(/\s+/g, ' ')}`);
  },
  // 2b. Ten lines ticked, one category for them all.
  async t2b(a) {
    await a.nav('Opérations');
    await a.click(a.main().getByRole('link', { name: /^À catégoriser/ }), 'vue « À catégoriser »');
    await a.click(a.main().getByRole('link', { name: 'Voir ces opérations une à une' }), '« Voir ces opérations une à une »');
    if (a.size === 'P') await a.click(a.main().getByRole('button', { name: 'Sélectionner des opérations' }), '« Sélectionner des opérations »');
    const boxes = a.main().locator('tbody tr input[type=checkbox]');
    for (let i = 0; i < 10; i++) {
      const box = boxes.nth(i);
      const id = await box.getAttribute('id');
      const target = id && await a.page.locator(`label[for="${id}"]`).filter({ visible: true }).count() ? a.page.locator(`label[for="${id}"]`).filter({ visible: true }).first() : box;
      await a.click(target, `case de la ligne ${i + 1}`);
    }
    await a.choose(a.page.locator('#bulk-category'), { label: 'Divers › Autres dépenses' }, 'catégorie des sélectionnées');
    await a.click(a.page.locator('section.selection').getByRole('button', { name: 'Catégoriser', exact: true }), '« Catégoriser »');
    let said = await a.status();
    if (/Validez de nouveau|Catégoriser de nouveau|confirm/i.test(said)) { a.note('annonce : ' + said); await a.click(a.page.locator('section.selection').getByRole('button', { name: 'Catégoriser', exact: true }), '« Catégoriser » de nouveau'); said = await a.status(); }
    a.note(said);
    if (!/classée/.test(said)) throw new Error('lot non enregistré : ' + said.slice(0, 200));
  },
  // 3. First statement of an account, its settings not known yet: the joint account, no import before.
  async t3(a) {
    await a.nav('Importer');
    await a.choose(a.main().getByRole('combobox', { name: 'Compte' }), { label: 'Compte joint' }, 'compte « Compte joint »');
    await a.file(a.main().locator('input[type=file]'), path.join(FILES, 'releve-joint-1.csv'));
    await a.click(a.main().getByRole('button', { name: 'Continuer' }), '« Continuer »');
    a.note('réglages proposés : ' + JSON.stringify(await a.page.evaluate(() => [...document.querySelectorAll('main select')].filter(e => e.offsetParent).map(e => `${e.id}=${e.selectedOptions[0]?.text}`))));
    await a.choose(a.page.locator('#debit-sign'), { index: 1 }, 'sens des débits');
    a.note('sens choisi : ' + await a.page.locator('#debit-sign').evaluate(e => e.selectedOptions[0].text));
    await a.click(a.main().getByRole('button', { name: 'Prévisualiser' }), '« Prévisualiser »');
    await importEnd(a);
  },
  // 4. The next statement of the same account, its settings remembered.
  async t4(a) {
    await a.quiet(async () => { await tasks.t3(a); await a.page.goto(base + '/'); });
    await a.nav('Importer');
    await a.choose(a.main().getByRole('combobox', { name: 'Compte' }), { label: 'Compte joint' }, 'compte « Compte joint »');
    await a.file(a.main().locator('input[type=file]'), path.join(FILES, 'releve-joint-2.csv'));
    await a.click(a.main().getByRole('button', { name: 'Continuer' }), '« Continuer »');
    await importEnd(a);
  },
  // 5. An expense entered by hand, category included.
  async t5(a) {
    // Below 1 024 px the « + » of the bottom bar is the only way in (REC-008).
    if (a.size !== 'O') await a.click(a.page.getByRole('link', { name: 'Saisir une opération' }), '« + » de la barre du bas');
    else { await a.nav('Opérations'); await a.click(a.main().getByRole('button', { name: 'Saisir' }), '« Saisir »'); }
    a.note('à l\'arrivée : ' + JSON.stringify(await a.page.evaluate(() => [...document.querySelectorAll('main form select, main form input')].filter(e => e.offsetParent && e.id.startsWith('entry')).map(e => `${e.id}=${e.tagName === 'SELECT' ? e.selectedOptions[0]?.text : e.value}`))));
    await a.choose(a.page.locator('#entry-account'), { label: 'Compte joint' }, 'compte');
    await a.fill(a.page.locator('#entry-amount'), '18,60', 'montant');
    await a.fill(a.page.locator('#entry-label'), 'Fleuriste du marché', 'libellé');
    await a.choose(a.page.locator('#entry-category'), { label: 'Shopping › Cadeaux' }, 'catégorie');
    await a.click(a.main().getByRole('button', { name: 'Ajouter' }), '« Ajouter »');
    let said = await a.status();
    if (/Validez de nouveau/.test(said)) { a.note('annonce : ' + said); await a.click(a.main().getByRole('button', { name: 'Ajouter' }), '« Ajouter » de nouveau'); said = await a.status(); }
    a.note(said);
    await a.read(a.main().locator('tbody tr').filter({ hasText: 'Fleuriste du marché' }).first(), 'la ligne créée');
  },
  // 6. Filter the register (account, period, category), then change one criterion.
  async t6(a) {
    await a.nav('Opérations');
    await a.click(a.main().getByRole('button', { name: 'Filtres' }), '« Filtres »');
    await a.choose(a.page.locator('#filter-account'), { label: 'Compte joint' }, 'compte');
    await a.fill(a.page.locator('#filter-from'), '2026-11-01', 'du');
    await a.fill(a.page.locator('#filter-to'), '2026-11-30', 'au');
    await a.choose(a.page.locator('#filter-category'), { label: 'Alimentation › Courses' }, 'catégorie');
    await a.click(a.page.getByRole('button', { name: /^Voir : / }), '« Voir : … »');
    const nov = await a.read(a.main().locator('tbody tr').first(), 'première ligne (novembre)');
    a.note('novembre : ' + (await a.main().locator('p').filter({ hasText: /opérations?$/ }).first().innerText().catch(() => '?')) + ' — ' + nov);
    await a.click(a.main().getByRole('button', { name: 'Filtres' }), '« Filtres »');
    await a.fill(a.page.locator('#filter-from'), '2026-10-01', 'du');
    await a.fill(a.page.locator('#filter-to'), '2026-10-31', 'au');
    await a.click(a.page.getByRole('button', { name: /^Voir : / }), '« Voir : … »');
    const oct = await a.read(a.main().locator('tbody tr').first(), 'première ligne (octobre)');
    a.note('octobre : ' + (await a.main().locator('p').filter({ hasText: /opérations?$/ }).first().innerText().catch(() => '?')) + ' — ' + oct + ' — ' + a.page.url());
  },
  // 7. Compare the expenses of the month, find the category that rose most, open its lines.
  async t7(a) {
    await a.nav('Analyses');
    await a.read(a.main().locator('h2').nth(1), 'comparaison par défaut');
    await a.click(a.main().getByRole('link', { name: /^À date égale/ }), '« À date égale »');
    await a.click(a.main().getByRole('link', { name: /^Décembre 2025$/ }), 'même mois un an avant');
    await a.click(a.main().getByRole('link', { name: /^Année$/ }), '« Année »');
    // The table is sorted by signed gap (R-21): the first row that is a category is the one that rose most.
    const table = a.main().getByRole('table', { name: 'Dépenses par catégorie' });
    const first = table.locator('tbody tr:not(.sub)').filter({ hasNot: a.page.getByText(/^Non catégoris/) }).first();
    a.note('première ligne : ' + await a.read(first, 'la catégorie en plus forte hausse'));
    await a.click(first.locator('td').nth(3).getByRole('link'), 'montant de la seconde période');
    await a.read(a.main().locator('tbody tr').first(), 'première opération');
    a.note('registre : ' + a.page.url());
  },
  // 8. What is left to live on this month, and what it is made of.
  async t8(a) {
    const tile = a.main().locator('.tile').filter({ hasText: /Reste à vivre/ }).first();
    a.note('tuile : ' + await a.read(tile, 'tuile du reste à vivre'));
    const box = await tile.boundingBox();
    a.note(`position : ${Math.round(box.y)} px, bas ${Math.round(box.y + box.height)} px`);
    const link = tile.getByRole('link').filter({ hasText: /charge/ }).first();
    if (await link.count()) { await a.click(link, 'composition'); await a.read(a.main().locator('tbody tr').first(), 'première charge comptée'); }
  },
  // 9. Handle an alert: understand it, answer it.
  async t9(a) {
    const bell = a.page.getByRole('link', { name: /^Alertes/ }).filter({ visible: true }).first();
    await a.click(bell, 'cloche des alertes');
    const alert = a.main().locator('li, article, tr').filter({ hasText: /Spotify/i }).filter({ has: a.page.getByRole('button', { name: "C'est une hausse" }) }).last();
    a.note('alerte : ' + await a.read(alert, 'l’alerte de hausse de tarif'));
    await a.click(alert.getByRole('link', { name: 'Voir les opérations concernées' }), '« Voir les opérations concernées »');
    await a.read(a.main().locator('tbody tr').first(), 'les opérations concernées');
    await a.back('aux alertes');
    const again = a.main().locator('li, article, tr').filter({ hasText: /Spotify/i }).filter({ has: a.page.getByRole('button', { name: "C'est une hausse" }) }).last();
    await a.click(again.getByRole('button', { name: "C'est une hausse" }), '« C’est une hausse »');
    a.note(await a.status());
  },
  // 10. Create a category, rename it, move the lines of a category to another.
  async t10(a) {
    await a.nav('Catégories');
    await a.click(a.main().locator('summary').filter({ hasText: 'Nouvelle catégorie' }), '« Nouvelle catégorie »');
    await a.fill(a.page.locator('#category-name'), 'Boulangerie', 'nom');
    await a.choose(a.page.locator('#category-parent'), { label: 'Alimentation' }, 'sous-catégorie de');
    await a.click(a.main().getByRole('button', { name: 'Créer' }), '« Créer »');
    a.note('création : ' + await a.status());
    await a.click(a.main().getByRole('button', { name: 'Renommer « Boulangerie »' }), '« Renommer »');
    await a.fill(a.main().getByRole('textbox', { name: 'Nouveau nom de « Boulangerie »' }), 'Boulangerie et pâtisserie', 'nouveau nom');
    await a.click(a.main().locator('form').filter({ has: a.page.getByRole('textbox', { name: /Nouveau nom/ }) }).getByRole('button', { name: 'Renommer' }), '« Renommer » (valider)');
    a.note('renommage : ' + await a.status());
    await a.nav('Opérations');
    await a.click(a.main().getByRole('button', { name: 'Filtres' }), '« Filtres »');
    await a.choose(a.page.locator('#filter-category'), { label: 'Alimentation › Pauses café' }, 'catégorie de départ');
    await a.click(a.page.getByRole('button', { name: /^Voir : / }), '« Voir : … »');
    a.note('à reclasser : ' + await a.main().locator('p').filter({ hasText: /opérations?$/ }).first().innerText().catch(() => '?'));
    for (let pass = 1; pass <= 5; pass++) {
      if (!(await a.main().locator('tbody tr input[type=checkbox]').count())) break;
      if (a.size === 'P' && !(await a.main().getByRole('button', { name: 'Tout cocher' }).filter({ visible: true }).count())) await a.click(a.main().getByRole('button', { name: 'Sélectionner des opérations' }), '« Sélectionner »');
      const all = a.size === 'P' ? a.main().getByRole('button', { name: 'Tout cocher', exact: true }) : a.main().getByRole('button', { name: 'Tout cocher ou décocher sur cette page' });
      await a.click(all, `tout cocher (passe ${pass})`);
      const select = a.page.locator('#bulk-category');
      if ((await select.evaluate(e => e.selectedOptions[0].text)) !== 'Alimentation › Restaurants et cafés') await a.choose(select, { label: 'Alimentation › Restaurants et cafés' }, 'catégorie du lot');
      await a.click(a.page.locator('section.selection').getByRole('button', { name: 'Catégoriser', exact: true }), `« Catégoriser » (passe ${pass})`);
      a.note(`passe ${pass} : ` + await a.status());
    }
  },
  // 11. Attach a health refund to its expense, as the application proposes.
  async t11(a) {
    await a.nav('Santé');
    const button = a.main().getByRole('button', { name: /^Associer .* à cette dépense$/ }).first();
    await a.read(button.locator('xpath=ancestor::*[self::li or self::tr or self::article][1]'), 'le remboursement et sa proposition');
    await a.click(button, '« Associer … à cette dépense »');
    a.note(await a.status());
  },
  // 11b. From the line of the expense, with no proposal.
  async t11b(a) {
    await a.nav('Santé');
    // « Remboursements » before the reception (REC-005), named after what it opens since.
    const opens = /^(Remboursements|Associer un remboursement|Associer ou dissocier)$/;
    const row = a.main().locator('tr').filter({ hasText: /non remboursée/ }).filter({ has: a.page.getByRole('button', { name: opens }) }).first();
    if (!(await row.count())) await a.click(a.main().getByRole('button', { name: /^Afficher les \d+ dépenses plus anciennes/ }), '« Afficher les dépenses plus anciennes »');
    a.note('dépense : ' + await a.read(row, 'la dépense non remboursée'));
    await a.click(row.getByRole('button', { name: opens }), '« Associer un remboursement »');
    const form = a.main().locator('form').filter({ has: a.page.locator('#health-refund') });
    a.note('choix offerts : ' + (await form.locator('#health-refund option').allInnerTexts()).map(t => t.replace(/\s+/g, ' ').trim()).join(' / ').slice(0, 300));
    await a.choose(form.locator('#health-refund'), { index: 1 }, 'remboursement');
    await a.click(form.getByRole('button', { name: 'Associer à la dépense' }), '« Associer à la dépense »');
    a.note(await a.status());
  },
  // 11c. Dissociate the refund just attached, as T11 attached it (UX-08 reception, REC-005): only the dissociation is counted.
  async t11c(a) {
    let expense = '';
    await a.quiet(async () => {
      await a.nav('Santé');
      const button = a.main().getByRole('button', { name: /^Associer .* à cette dépense$/ }).first();
      expense = (await button.locator('xpath=ancestor::td[1]').innerText()).match(/« (.+?) » du (\d\d\/\d\d\/\d{4})/).slice(1).join(' du ');
      await a.click(button, '« Associer … à cette dépense »');
    });
    a.note('associée : ' + expense + ' — ' + await a.status());
    const direct = a.main().locator('[role=status] a').filter({ hasText: /dissocier/ });
    if (await direct.count()) {
      await a.click(direct, '« Voir la dépense, et dissocier si besoin »');
    } else {
      // Before the reception: find the expense in the list, then open it.
      const [label, day] = expense.split(' du ');
      const row = () => a.main().locator('tr').filter({ hasText: label }).filter({ hasText: day }).filter({ has: a.page.getByRole('button', { name: /^(Remboursements|Associer ou dissocier)$/ }) }).first();
      if (!(await row().count())) await a.click(a.main().getByRole('button', { name: /^Afficher les \d+ dépenses plus anciennes/ }), '« Afficher les dépenses plus anciennes »');
      await a.click(row().getByRole('button', { name: /^(Remboursements|Associer ou dissocier)$/ }), '« Remboursements » de la dépense');
    }
    a.page.once('dialog', d => { a.note('confirmation : ' + d.message()); d.accept(); });
    await a.click(a.main().locator('tr.open').getByRole('button', { name: 'Dissocier le remboursement' }).first(), '« Dissocier le remboursement » (et confirmer)');
    a.note(await a.status());
  },
  // 12. Go from one account to another and read the balance of each.
  async t12(a) {
    await a.nav('Gestion des comptes');
    const rows = a.main().locator('tbody tr, li.account').filter({ hasText: /€/ });
    const n = await rows.count();
    for (let i = 0; i < n; i++) a.note(await a.read(rows.nth(i), `compte ${i + 1}`));
  },
};

(async () => {
  const browser = await chromium.launch();
  for (const [name, steps] of Object.entries(tasks)) {
    if (only && !only.includes(name)) continue;
    for (const size of onlySizes) await journey(browser, size, name, steps);
  }
  await browser.close();
  console.log('Résultats :', write(`parcours${process.env.ONLY ? '-' + process.env.ONLY.replace(/,/g, '-') : ''}.json`, out));
})();
