// What every browser trial shares: where the application answers, the synthetic password, where results go, the
// axe-core source and the way back to the saved synthetic base. Settings come from the environment (README.md);
// nothing here depends on the machine the trials run on.
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const here = __dirname;
const BASE = (process.env.SB_BASE_URL || 'http://127.0.0.1:8090').replace(/\/$/, '');
// The password of the synthetic people of seed.php: invented, valid on a trial base only.
const PASSWORD = process.env.SB_PASSWORD || 'essai-ux08-mot-de-passe';
const OUT = path.resolve(process.env.SB_OUT || path.join(here, 'out'));
const FILES = path.join(OUT, 'files');
const SIZES = { O: [1440, 900], T: [820, 1180], P: [390, 844] };

fs.mkdirSync(OUT, { recursive: true });

const AXE = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

/** Signs a person in on a page; the sign-in is throttled (5 a minute), so contexts reuse their cookies. */
async function signIn(page, user) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=username]', user);
  await page.fill('input[name=password]', PASSWORD);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  if (new URL(page.url()).pathname === '/login') {
    throw new Error(`Connexion refusée pour ${user} : mot de passe, ou limite de 5 essais par minute (attendre une minute).`);
  }
}

/** Puts the saved synthetic base back (base.sh restore): each journey starts from the same data. */
function restore() {
  execFileSync('sh', [path.join(here, 'base.sh'), 'restore'], { stdio: 'pipe' });
}

function write(name, data) {
  const file = path.join(OUT, name);
  fs.writeFileSync(file, JSON.stringify(data, null, 1));
  return file;
}

module.exports = { BASE, PASSWORD, OUT, FILES, SIZES, AXE, AXE_TAGS, signIn, restore, write };
