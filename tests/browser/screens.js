// Final audit of the redesign (UX-08): the screen measures of the UX-00 audit (docs/design/mesures-de-depart.md §1,
// §3.1, §3.3), rewritten after its methods, on synthetic data only. Same script for the version before the redesign
// and for the branch, each on its own copy of the same base.
// node screens.js [label]   (env SB_BASE_URL, ONLY=02-accueil,04-transactions ; README.md)
const { chromium } = require('playwright');
const { BASE: base, AXE, signIn, write } = require('./lib');
const label = process.argv[2] || 'mesure';
let importId = null;   // the detail of an import of Alice: found on her import page
const sizes = { O: [1440, 900], T: [820, 1180], P: [390, 844] };
const widths = [320, 360, 390, 768, 820, 1024, 1280, 1440];
const screens = [
  ['01-connexion', '/login', null], ['02-accueil', '/', 'alice'], ['03-comptes', '/comptes', 'alice'], ['04-transactions', '/transactions', 'alice'],
  ['05-imports', '/imports', 'alice'], ['06-import-detail', () => `/imports/${importId}`, 'alice'], ['07-virements', '/virements', 'alice'],
  ['08-categories', '/categories', 'alice'], ['09-analyses', '/analyses', 'alice'], ['10-charges', '/charges', 'alice'], ['11-sante', '/sante', 'alice'],
  ['12-credits', '/credits', 'alice'], ['13-patrimoine', '/patrimoine', 'alice'], ['14-foyer', '/foyer', 'alice'], ['15-exports', '/exports', 'alice'],
  ['16-alertes', '/alertes', 'alice'], ['17-profil-securite', '/profil/securite', 'alice'], ['18-administration-utilisateurs', '/administration/utilisateurs', 'admin'],
  ['19-accueil-compte-neuf', '/', 'dora'], ['20-comptes-compte-neuf', '/comptes', 'dora'], ['21-transactions-compte-neuf', '/transactions', 'dora'],
  ['22-imports-compte-neuf', '/imports', 'dora'], ['23-analyses-compte-neuf', '/analyses', 'dora'], ['24-alertes-compte-neuf', '/alertes', 'dora'],
  ['25-accueil-carol', '/', 'carol'],
];
const only = process.env.ONLY ? process.env.ONLY.split(',') : null;

const cookies = {};
async function open(browser, user, viewport, touch) {
  const context = await browser.newContext({ viewport, deviceScaleFactor: 1, hasTouch: touch, isMobile: false });
  const page = await context.newPage();
  if (user) {
    if (!cookies[user]) {
      await signIn(page, user);
      cookies[user] = await context.cookies();
    } else {
      await context.addCookies(cookies[user]);
    }
  }
  return { context, page };
}

// Everything measured on a loaded page, in the page itself.
const MEASURE = () => {
  const visible = e => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const interactive = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]:not([tabindex="-1"])')].filter(visible);
  const inMain = interactive.filter(e => e.closest('main'));
  // A link inside a sentence is told apart (WCAG 2.5.8 exempts it): an inline link whose paragraph says more than it.
  const inSentence = e => e.tagName === 'A' && getComputedStyle(e).display === 'inline' && (e.parentElement.innerText || '').trim().length > (e.innerText || '').trim().length + 15;
  // A field drawn as its label (a checkbox, or a search field folded behind the label that opens it) is pressed on the label.
  const box = e => {
    const own = e.getBoundingClientRect();
    if (e.tagName !== 'INPUT' || !(e.type === 'checkbox' || e.type === 'radio' || own.width < 4 || own.height < 4)) return own;
    const shown = [...(e.labels || [])].filter(visible).map(l => l.getBoundingClientRect()).sort((a, b) => b.width * b.height - a.width * a.height);
    return shown[0] || (e.closest('label') || e).getBoundingClientRect();
  };
  const targets = { total: 0, sentence: 0, u24: 0, u24NoSpacing: 0, u40: 0, u44: 0, primaryU44: 0, examples24: [], examplesNoSpacing: [] };
  // WCAG 2.5.8 spacing exception: a 24 px circle centred on an undersized target meets no other target, nor another such circle.
  const scrollFrame = e => e.hasAttribute('tabindex') && !e.matches('a[href], button, input, select, textarea, summary');
  const all = interactive.filter(e => !inSentence(e)).filter(e => !scrollFrame(e)).map(e => ({ e, r: box(e) })).filter(t => t.r.width > 0 && t.r.height > 0);
  const small = t => t.r.width < 24 || t.r.height < 24;
  const centre = r => [r.left + r.width / 2, r.top + r.height / 2];
  const circleMeetsRect = (c, r) => { const x = Math.max(r.left, Math.min(c[0], r.right)), y = Math.max(r.top, Math.min(c[1], r.bottom)); return (x - c[0]) ** 2 + (y - c[1]) ** 2 < 144; };
  const bigLinks = new Set(all.filter(t => !small(t) && t.e.tagName === 'A').map(t => t.e.href));
  for (const t of all) {
    if (!small(t)) continue;
    if (t.e.closest('svg') && bigLinks.has(t.e.href.baseVal || t.e.getAttribute('href'))) { targets.equivalent = (targets.equivalent || 0) + 1; continue; }
    const c = centre(t.r);
    const clash = all.some(o => o !== t && (circleMeetsRect(c, o.r) || (small(o) && Math.hypot(...centre(o.r).map((v, i) => v - c[i])) < 24)));
    if (clash) { targets.u24NoSpacing++; if (targets.examplesNoSpacing.length < 4) targets.examplesNoSpacing.push(`${t.e.tagName.toLowerCase()} ${Math.round(t.r.width)}×${Math.round(t.r.height)} ${(t.e.innerText || t.e.getAttribute('aria-label') || '').trim().slice(0, 30)}`); }
  }
  for (const e of interactive) {
    if (inSentence(e)) { targets.sentence++; continue; }
    targets.total++;
    const r = box(e);
    if (r.height < 24 || r.width < 24) { targets.u24++; if (targets.examples24.length < 4) targets.examples24.push(`${e.tagName.toLowerCase()} ${Math.round(r.width)}×${Math.round(r.height)} ${(e.innerText || e.getAttribute('aria-label') || '').trim().slice(0, 30)}`); }
    if (r.height < 40) targets.u40++;
    if (r.height < 44 || r.width < 44) targets.u44++;
    const primary = (e.tagName === 'BUTTON' && !e.matches('.secondary, .link, .icon, .ghost') && !e.closest('table, .tabs')) || e.closest('nav.bottom, .bottom-bar, [aria-label="Navigation principale"] ~ *') && false;
    if (primary && (r.height < 44 || r.width < 44)) targets.primaryU44++;
  }
  const header = document.querySelector('body > header, header');
  const headerHeight = header ? Math.round(header.getBoundingClientRect().height) : 0;
  const firstRow = [...document.querySelectorAll('main table tbody tr')].find(visible);
  const firstTile = [...document.querySelectorAll('main .tile .value, main .tile p.value')].find(visible);
  const rowsInView = [...document.querySelectorAll('main table tbody tr')].filter(r => { const b = r.getBoundingClientRect(); return visible(r) && b.top >= 0 && b.bottom <= innerHeight; }).length;
  // Words of text in the first window.
  const words = (() => { let n = 0; const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); while (walk.nextNode()) { const t = walk.currentNode; const p = t.parentElement; if (!p || !visible(p)) continue; const r = p.getBoundingClientRect(); if (r.top < innerHeight && r.bottom > 0) n += t.textContent.trim().split(/\s+/).filter(Boolean).length; } return n; })();
  // Smallest text shown.
  let smallest = 99, smallestWhat = '', under12 = 0, under14 = 0;
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  while (walk.nextNode()) {
    const t = walk.currentNode; const p = t.parentElement; const text = t.textContent.trim();
    if (!text || !p || !visible(p) || p.closest('.visually-hidden, .sr-only')) continue;
    const size = parseFloat(getComputedStyle(p).fontSize);
    if (size < smallest) { smallest = size; smallestWhat = `${p.tagName.toLowerCase()}${p.className ? '.' + String(p.className).split(' ')[0] : ''} « ${text.slice(0, 30)} »`; }
    if (size < 12) under12 += text.length;
    if (size < 14) under14 += text.length;
  }
  // Structure.
  const headings = [...document.querySelectorAll('h1, h2, h3, h4, h5, h6')].filter(visible).map(h => +h.tagName[1]);
  let skips = 0; for (let i = 1; i < headings.length; i++) if (headings[i] > headings[i - 1] + 1) skips++;
  const landmarks = ['header', 'nav', 'main', 'footer'].filter(t => document.querySelector(t)).map(t => t[0].toUpperCase()).join('');
  const skipLink = !!document.querySelector('a[href="#contenu"], a.skip');
  const name = e => (e.getAttribute('aria-label') || e.getAttribute('aria-labelledby') && document.getElementById(e.getAttribute('aria-labelledby'))?.innerText || (e.id && document.querySelector(`label[for="${e.id}"]`)?.innerText) || e.closest('label')?.innerText || e.getAttribute('title') || '').trim();
  const fields = [...document.querySelectorAll('input:not([type=hidden]):not([type=submit]), select, textarea')].filter(visible);
  const unnamedFields = fields.filter(f => !name(f)).length;
  const noText = interactive.filter(e => (e.tagName === 'A' || e.tagName === 'BUTTON') && !(e.innerText || '').trim() && !e.getAttribute('aria-label') && !e.querySelector('img[alt], svg[aria-label], title')).length;
  const tables = [...document.querySelectorAll('main table')];
  const tablesNoTh = tables.filter(t => !t.querySelector('th')).length;
  const tablesNoName = tables.filter(t => !t.querySelector('caption') && !t.getAttribute('aria-label') && !t.closest('[role=region][aria-label]')).length;
  const stackedUnlabelled = tables.filter(t => visible(t) && getComputedStyle(t.querySelector('tbody tr') || t).display !== 'table-row' && !t.classList.contains('labelled')).length;
  const svgs = [...document.querySelectorAll('main svg')].filter(s => !s.closest('button, a') || true);
  const svgNoAlt = svgs.filter(s => s.getAttribute('aria-hidden') !== 'true' && !s.getAttribute('aria-label') && !s.querySelector('title') && !s.getAttribute('role')).length;
  const tableCount = tables.filter(visible).length;
  const maxCols = Math.max(0, ...tables.filter(visible).map(t => Math.max(0, ...[...t.rows].map(r => r.cells.length))));
  const rowCount = tables.filter(visible).reduce((n, t) => n + t.querySelectorAll('tbody tr').length, 0);
  const openForms = [...document.querySelectorAll('main form')].filter(f => visible(f) && !f.closest('details:not([open])')).length;
  const visibleFields = fields.filter(f => f.closest('main')).length;
  return {
    height: document.documentElement.scrollHeight, overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    interactive: inMain.length, targets, headerHeight, firstRow: firstRow ? firstRow.getBoundingClientRect().top + scrollY : null,
    firstTile: firstTile ? firstTile.getBoundingClientRect().top + scrollY : null, rowsInView, words, smallest, smallestWhat, under12, under14,
    headings: [1, 2, 3].map(l => headings.filter(h => h === l).length).join(' / '), skips, landmarks, skipLink, unnamedFields, noText,
    tables: `${tableCount} / ${maxCols} / ${rowCount}`, tablesNoTh, tablesNoName, stackedUnlabelled, svg: `${svgNoAlt} / ${svgs.length}`, forms: `${openForms} / ${visibleFields}`,
    title: document.title,
  };
};

// Keyboard: forty presses on Tab, from the top of the page.
async function keyboard(page) {
  await page.evaluate(() => { document.activeElement?.blur(); window.scrollTo(0, 0); });
  const stops = [];
  for (let i = 0; i < 40; i++) {
    await page.keyboard.press('Tab');
    stops.push(await page.evaluate(() => {
      const e = document.activeElement; if (!e || e === document.body) return null;
      const s = getComputedStyle(e); const r = e.getBoundingClientRect();
      // The link of a chart column draws its ring on the band it covers (.hit), not as an outline.
      const hit = e.closest('svg') ? e.querySelector('.hit') : null;
      const ring = (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || (s.boxShadow && s.boxShadow !== 'none') || (hit !== null && parseFloat(getComputedStyle(hit).strokeWidth) >= 2);
      return { inMain: !!e.closest('main'), inHeader: !!e.closest('header, nav'), ring, out: r.bottom < 0 || r.top > innerHeight || r.right < 0 || r.left > innerWidth,
        what: (e.getAttribute('aria-label') || e.innerText || e.name || e.tagName).trim().replace(/\s+/g, ' ').slice(0, 28), style: `${s.outlineStyle} ${s.outlineWidth} ${s.outlineColor}`, y: r.top + scrollY, id: e.id || e.name || '' };
    }));
  }
  const first = stops.findIndex(s => s && s.inMain);
  let back = 0; for (let i = 1; i < stops.length; i++) if (stops[i] && stops[i - 1] && stops[i].y < stops[i - 1].y - 5 && stops[i].inMain && stops[i - 1].inMain) back++;
  return {
    firstInContent: first + 1, beforeContent: first, noRing: stops.filter(s => s && !s.ring).length, outOfView: stops.filter(s => s && s.out).length, back,
    styles: [...new Set(stops.filter(Boolean).map(s => s.style))].slice(0, 3), order: stops.slice(0, 22).map((s, i) => `${i + 1}. ${s ? s.what : '—'}`).join(' → '),
  };
}

(async () => {
  const browser = await chromium.launch();
  const out = { label, base, when: new Date().toISOString(), screens: [] };
  {
    const { context, page } = await open(browser, 'alice', { width: 1440, height: 900 }, false);
    await page.goto(base + '/imports');
    importId = await page.evaluate(() => [...document.querySelectorAll('a[href*="/imports/"]')].map(a => a.pathname.split('/')[2]).find(id => /^[0-9a-f-]{36}$/.test(id)) || null);
    await context.close();
  }
  for (const [name, at, user] of screens) {
    if (only && !only.includes(name)) continue;
    const path = typeof at === 'function' ? at() : at;
    const result = { name, path, user, sizes: {}, widths: {} };
    for (const [size, [w, h]] of Object.entries(sizes)) {
      const { context, page } = await open(browser, user, { width: w, height: h }, size === 'P');
      const errors = [];
      page.on('pageerror', e => errors.push(String(e)));
      page.on('console', m => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });
      const started = Date.now();
      await page.goto(base + path);
      await page.waitForLoadState('networkidle');
      const loaded = Date.now() - started;
      const m = await page.evaluate(MEASURE);
      m.screens = Math.round(m.height / h * 100) / 100; m.loaded = loaded; m.errors = errors; m.url = page.url();
      await page.evaluate(AXE); // evaluated by the browser tools, outside the page's content security policy
      m.axe = await page.evaluate(async () => {
        const r = await axe.run(document, { resultTypes: ['violations', 'incomplete'] });
        return { violations: r.violations.map(v => ({ id: v.id, impact: v.impact, tags: v.tags.filter(t => t.startsWith('wcag')).join(','), nodes: v.nodes.length, example: v.nodes[0]?.html.slice(0, 120) })),
          incomplete: r.incomplete.map(v => ({ id: v.id, nodes: v.nodes.length })) };
      });
      if (size === 'O') m.keyboard = await keyboard(page);
      result.sizes[size] = m;
      await context.close();
    }
    const { context, page } = await open(browser, user, { width: 1440, height: 900 }, false);
    for (const w of widths) {
      await page.setViewportSize({ width: w, height: 900 });
      await page.goto(base + path);
      await page.waitForLoadState('networkidle');
      result.widths[w] = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    }
    // Text enlarged to 200 % (WCAG 1.4.4, text-only zoom), at 1280 px; and the spacing of WCAG 1.4.12.
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(base + path);
    await page.waitForLoadState('networkidle');
    result.text200 = await page.evaluate(() => {
      document.documentElement.style.fontSize = '200%';
      const clipped = [...document.querySelectorAll('body *')].filter(e => { const s = getComputedStyle(e); return /hidden|clip/.test(s.overflowX + s.overflowY) && (e.scrollWidth > e.clientWidth + 1 || e.scrollHeight > e.clientHeight + 1) && e.clientWidth > 1; }).length;
      return { overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, clipped };
    });
    await page.goto(base + path);
    await page.waitForLoadState('networkidle');
    result.spacing = await page.evaluate(() => {
      const style = document.createElement('style');
      style.textContent = '* { line-height: 1.5 !important; letter-spacing: 0.12em !important; word-spacing: 0.16em !important; } p { margin-bottom: 2em !important; }';
      document.head.appendChild(style);
      const clipped = [...document.querySelectorAll('body *')].filter(e => { const s = getComputedStyle(e); return /hidden|clip/.test(s.overflowX + s.overflowY) && (e.scrollWidth > e.clientWidth + 1 || e.scrollHeight > e.clientHeight + 1) && e.clientWidth > 1; }).length;
      return { overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, clipped };
    });
    await context.close();
    out.screens.push(result);
    const s = result.sizes;
    console.log([name, `écrans ${s.O.screens}/${s.T.screens}/${s.P.screens}`, `déb ${Object.entries(result.widths).filter(([, v]) => v > 0).map(([k, v]) => k + ':' + v).join(',') || '0'}`,
      `<24 P ${s.P.targets.u24} (esp. ${s.P.targets.u24NoSpacing}, O ${s.O.targets.u24NoSpacing})`, `<40 P ${s.P.targets.u40}`, `<44 P ${s.P.targets.u44}/${s.P.targets.total}`, `pile s.lib ${s.P.stackedUnlabelled}`,
      `axe ${[...new Set(Object.values(s).flatMap(x => x.axe.violations.map(v => v.id + '×' + v.nodes)))].join(' ') || '0'}`,
      `tab ${s.O.keyboard.beforeContent}`, `err ${s.O.errors.length + s.P.errors.length}`].join('\t'));
  }
  await browser.close();
  console.log('Résultats :', write(`screens-${label}.json`, out));
})();
