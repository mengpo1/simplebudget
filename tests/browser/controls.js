// UX-08 reception, REC-006: the height of every field, list and button of the screens, with every fold opened,
// at the three sizes; and, on each line of a form, whether its controls share one height and one bottom edge.
// Chromium only: Safari and Firefox draw some controls their own way (see the reception sheet).
// node controls.js [label]   (env SB_BASE_URL, ONLY=08-categories ; README.md)
const { chromium } = require('playwright');
const { BASE: base, SIZES: sizes, signIn, write } = require('./lib');
const label = process.argv[2] || 'mesure';
const pages = [
  ['02-accueil', '/', 'alice'], ['03-comptes', '/comptes', 'alice'], ['04-transactions', '/transactions', 'alice'],
  ['04b-a-categoriser', '/transactions/a-categoriser', 'alice'], ['05-imports', '/imports', 'alice'], ['07-virements', '/virements', 'alice'],
  ['08-categories', '/categories', 'alice'], ['09-analyses', '/analyses', 'alice'], ['10-charges', '/charges', 'alice'], ['11-sante', '/sante', 'alice'],
  ['12-credits', '/credits', 'alice'], ['13-patrimoine', '/patrimoine', 'alice'], ['14-foyer', '/foyer', 'alice'], ['15-exports', '/exports', 'alice'],
  ['16-alertes', '/alertes', 'alice'], ['17-profil-securite', '/profil/securite', 'alice'], ['18-administration-utilisateurs', '/administration/utilisateurs', 'admin'],
];
const only = process.env.ONLY ? process.env.ONLY.split(',') : null;

const MEASURE = (target) => {
  const shown = e => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 1 && r.height > 1 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const kind = e => {
    if (e.matches('select')) return 'liste';
    if (e.matches('input')) return 'champ ' + (e.type || 'text');
    if (e.matches('button.link, button.chip, .info-btn, .icon-btn, .cat-search, .tick, button.cat')) return null;   // not a field nor a button of a form
    if (e.matches('button, a.btn')) return e.matches('.secondary') ? 'bouton secondaire' : e.matches('.danger') ? 'bouton danger' : 'bouton';
    return null;
  };
  const controls = [...document.querySelectorAll('main input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]), main select, main button, main a.btn')]
    .filter(e => shown(e) && kind(e) && !e.closest('[popover], .tabs, .seg, .tabbar, nav'));
  const heights = {};
  const off = [];
  for (const e of controls) {
    const h = Math.round(e.getBoundingClientRect().height * 10) / 10;
    const k = kind(e);
    (heights[k] = heights[k] || {})[h] = (heights[k][h] || 0) + 1;
    if (Math.abs(h - target) > 0.5) off.push(`${k} ${h} px « ${(e.getAttribute('aria-label') || e.innerText || e.id || e.name || '').trim().replace(/\s+/g, ' ').slice(0, 40)} »`);
  }
  // A line of a form: controls side by side (their boxes overlap vertically) in the same form or row.
  const lines = [];
  const seen = new Set();
  for (const e of controls) {
    if (seen.has(e)) continue;
    const box = e.closest('form, .row, .toolbar, .tools, .selection, .page-head, .foot') || e.parentElement;
    const r = e.getBoundingClientRect();
    const mates = controls.filter(o => !seen.has(o) && (o.closest('form, .row, .toolbar, .tools, .selection, .page-head, .foot') || o.parentElement) === box)
      .filter(o => { const q = o.getBoundingClientRect(); return q.top < r.bottom && q.bottom > r.top; });
    mates.forEach(o => seen.add(o));
    if (mates.length < 2) continue;
    const rs = mates.map(o => o.getBoundingClientRect());
    const hs = rs.map(q => q.height), bs = rs.map(q => q.bottom), ts = rs.map(q => q.top);
    const spread = (a) => Math.round((Math.max(...a) - Math.min(...a)) * 10) / 10;
    if (spread(hs) > 0.5 || spread(bs) > 0.5 || spread(ts) > 0.5) lines.push(`${mates.map(kind).join(' + ')} : hauteurs ${spread(hs)}, bas ${spread(bs)}, hauts ${spread(ts)} px`);
  }
  return { count: controls.length, heights, off, lines };
};

(async () => {
  const browser = await chromium.launch();
  const out = { label, base, when: new Date().toISOString(), pages: [] };
  const states = {};
  for (const [name, path, user] of pages) {
    if (only && !only.includes(name)) continue;
    const entry = { name, path, sizes: {} };
    for (const [size, [w, h]] of Object.entries(sizes)) {
      const context = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: size === 'P', storageState: states[user] });
      const page = await context.newPage();
      if (!states[user]) { await signIn(page, user); states[user] = await context.storageState(); }
      await page.goto(base + path); await page.waitForLoadState('networkidle');
      await page.evaluate(() => document.querySelectorAll('main details').forEach(d => { d.open = true; }));
      await page.waitForTimeout(150);
      const target = w >= 1024 ? 40 : 44;
      entry.sizes[size] = { target, ...await page.evaluate(MEASURE, target) };
      await context.close();
    }
    out.pages.push(entry);
    const s = entry.sizes;
    console.log([name, ...Object.keys(s).map(k => `${k} ${s[k].count} contrôles, ${s[k].off.length} hors ${s[k].target} px, ${s[k].lines.length} lignes inégales`)].join('\t'));
  }
  await browser.close();
  write(`controles-${label}.json`, out);
})().catch(e => { console.error(e); process.exit(1); });
