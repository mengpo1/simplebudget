<?php

// Synthetic base of the browser trials (tests/browser/README.md), rebuilt after the composition the UX-00 audit
// describes (docs/design/mesures-de-depart.md): a household of two, a person alone, a new person without
// account, an administrator; 7 accounts, one archived; about 3 500 lines over 36 months, a few hundred
// uncategorised (counts depend on --today); 60 initial categories and four custom ones; 37 imports; two loans, five assets, health
// refunds; alerts left to the detection. Everything is invented. Deterministic: fixed draws; "today" given.
// With --demo, the situations of the manual reception are added (tests/browser/README.md).
//
// php tests/browser/seed.php --erase [--today=YYYY-MM-DD] [--demo] [--app=DIR] [--files=DIR]
//
// It ERASES the database it is given (migrate:fresh): it refuses any database whose name does not end with
// "_essai", and runs only with --erase.

use App\Enums\AccountType;
use App\Enums\AdminActionType;
use App\Enums\AssetType;
use App\Enums\CategoryKind;
use App\Households\Sharing;
use App\Imports\CsvProfile;
use App\Models\Account;
use App\Models\AdminAction;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\ImportProfile;
use App\Models\Loan;
use App\Models\Recurrence;
use App\Models\Reimbursement;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$options = getopt('', ['erase', 'demo', 'today:', 'app:', 'files:']);
$root = $options['app'] ?? dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// The name the connection really uses (DB_URL, when set, would override DB_DATABASE): refused unless a trial base.
$database = (string) DB::connection()->getDatabaseName();
if (! str_ends_with($database, '_essai') || ! isset($options['erase']) || (string) env('DB_URL') !== '') {
    fwrite(STDERR, "Refus : ce script efface la base. Il faut une base dont le nom finit par « _essai » (ici « {$database} »), l'option --erase, et DB_URL vide.\n");
    exit(1);
}
Artisan::call('migrate:fresh', ['--force' => true]);
mt_srand(20261214);
$today = isset($options['today']) ? CarbonImmutable::parse($options['today']) : CarbonImmutable::today();
$start = CarbonImmutable::parse('2024-01-01');
// The password of every synthetic person: invented, for a trial base only (tests/browser/lib.js says the same).
$password = 'essai-ux08-mot-de-passe'; // harness:allow-secret (synthetic trial password)
$files = $options['files'] ?? __DIR__.'/out/files';
if (! is_dir($files) && ! mkdir($files, 0777, true)) {
    fwrite(STDERR, "Dossier des relevés impossible à créer : {$files}\n");
    exit(1);
}

$household = Household::query()->create(['name' => 'Foyer Martin']);
$person = function (string $username, string $name, ?Household $in, bool $admin = false) use ($password) {
    $user = new User(['username' => $username, 'name' => $name, 'password' => $password]);
    $user->household_id = $in?->id;
    $user->is_admin = $admin;
    $user->save();

    return $user;
};
$alice = $person('alice', 'Alice Martin', $household);
$bob = $person('bob', 'Bob Martin', $household);
$carol = $person('carol', 'Carol Durand', null);
$dora = $person('dora', 'Dora Neuve', null);   // a new person: no account yet
$admin = $person('admin', 'Admin Essai', null, true);

$account = function (User $owner, string $name, AccountType $type, ?int $opening, bool $joint = false, bool $liquid = true) {
    $a = new Account(['name' => $name]);
    $a->owner_id = $owner->id;
    $a->type = $type;
    $a->household_id = $joint ? $owner->household_id : null;
    $a->opening_balance_cents = $opening;
    $a->opening_balance_on = $opening === null ? null : '2023-12-31';
    $a->save();

    return $a;
};
$courant = $account($alice, 'Compte courant Alice', AccountType::Checking, 185000);
$livret = $account($alice, 'Livret A Alice', AccountType::Savings, 600000);
$joint = $account($alice, 'Compte joint', AccountType::Checking, 90000, true);
$epargne = $account($alice, 'Épargne commune', AccountType::Savings, 900000, true);
$ancien = $account($alice, 'Ancien compte chèques', AccountType::Checking, 4200);
$bobCourant = $account($bob, 'Compte courant Bob', AccountType::Checking, null);   // balance never given: unknown
$carolCourant = $account($carol, 'Compte courant Carol', AccountType::Checking, 120000);

$lines = [];   // account id => list of lines
$add = function (Account $a, CarbonImmutable|string $on, int $cents, string $label) use (&$lines, $today) {
    $on = $on instanceof CarbonImmutable ? $on : CarbonImmutable::parse($on);
    if ($on->lte($today)) {   // nothing after today
        $lines[$a->id][] = ['booked_on' => $on->toDateString(), 'amount_cents' => $cents, 'label' => $label];
    }
};
$pick = fn (array $list) => $list[mt_rand(0, count($list) - 1)];
$cents = fn (int $min, int $max) => mt_rand($min, $max);

// Card purchases, by kind: recognised by the dictionary, and a few no rule places (uncategorised).
$groceries = ['CB CARREFOUR MARKET 4521', 'CB LIDL 0937', 'CB MONOPRIX PARIS 11', 'CB BOULANGERIE DU MARCHE', 'CB PICARD SURGELES', 'CB BIOCOOP REPUBLIQUE', 'CB FRANPRIX 2210'];
$restaurants = ['CB RESTAURANT LE PETIT ZINC', 'CB PIZZERIA DA MARCO', 'CB BRASSERIE DE LA GARE', 'CB DELIVEROO PARIS', 'CB CREPERIE DU PORT'];
$leisure = ['CB CINEMA UGC BERCY', 'CB FNAC SPECTACLES', 'CB DECATHLON 0412', 'CB MUSEE DES ARTS'];
$shopping = ['CB ZARA 1120', 'CB KIABI 0331', 'CB DARTY 0451', 'CB COIFFEUR STYLE', 'CB SEPHORA 0090'];
$unknown = ['CB RELAY 331245', 'CB PAYPAL VINTED', 'CB AMAZON PAYMENTS', 'CB ACTION 0412', 'CB FLYING TIGER 044', 'CB CORDONNERIE MINUTE',
    'CB MERCERIE DES ARTS', 'CB FERME DES TROIS CHENES', 'CB FLEURS ET NATURE', 'CB LIBRAIRIE DU PORT', 'CB TABAC DE LA MAIRIE', 'CB KIOSQUE CENTRAL'];

for ($month = $start; $month->lte($today); $month = $month->addMonth()) {
    $m = $month->diffInMonths($start, true) + 1;   // 1 … 36
    $day = fn (int $d) => $month->setDay(min($d, $month->daysInMonth));
    // Alice, her current account
    $add($courant, $day(28), 265000 + 500 * intdiv($m, 12), 'VIR SALAIRE EXEMPLE SARL');
    $add($courant, $day(1), -60000, 'VIR VERS COMPTE JOINT');
    $add($courant, $day(5), -20000, 'VIR VERS LIVRET A');
    $add($courant, $day(2), -1150, 'COTISATION CARTE VISA PREMIER');
    $add($courant, $day(10), -$cents(4800, 9800), 'PRLV EDF CLIENTS PARTICULIERS');
    $add($courant, $day(12), -1999, 'PRLV FREE MOBILE');
    $add($courant, $day(19), $month->lt(CarbonImmutable::parse('2026-10-01')) ? -1199 : -1299, 'PRLV SPOTIFY');
    if ($m <= 29) {
        $add($courant, $day(5), -2999, 'PRLV BASIC FIT');
    }   // stopped in May 2026
    if ($m % 3 === 1) {
        $add($courant, $day(20), -14250, 'PRLV ASSURANCE HABITATION');
    }
    $add($courant, $day(3), -8640, 'PRLV NAVIGO MENSUEL');
    foreach (range(1, 12) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(250, 9500), $pick($groceries));
    }
    foreach (range(1, 4) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(110, 890), 'CB BOULANGERIE DU MARCHE');
    }
    foreach (range(1, 4) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(1400, 6200), $pick($restaurants));
    }
    foreach (range(1, 3) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(320, 680), 'CB COFFEE CORNER');
    }   // "Pauses café", a custom category
    foreach (range(1, 2) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(900, 4800), $pick($leisure));
    }
    if ($m % 2) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(1900, 12000), $pick($shopping));
    }
    foreach (range(1, 3) as $i) {
        $add($courant, $day(mt_rand(1, 28)), -$cents(300, 6900), $pick($unknown));
    }
    $add($courant, $day(mt_rand(1, 28)), -$cents(4000, 7800), 'CB STATION SERVICE TOTAL ACCESS');
    $add($courant, $day(8), -$cents(600, 3200), 'CB PHARMACIE CENTRALE');
    $doctor = $day(14);
    $add($courant, $doctor, -2600, 'CB DR MARTINEAU GENERALISTE');
    $add($courant, $doctor->addDays(12), 1820, 'VIR SEPA CPAM PARIS');
    $add($courant, $doctor->addDays(15), 780, 'VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS');
    if ($m % 6 === 0) {
        $add($courant, $day(9), -$cents(5000, 25000), 'RETRAIT DAB 0034');
    }
    if ($m % 12 === 4) {
        $add($courant, $day(15), -$cents(30000, 52000), 'PRLV IMPOT SUR LE REVENU');
    }
    // Joint account: the contributions, the house, the food of the household
    $add($joint, $day(1), 60000, 'VIR DEPUIS COMPTE ALICE');
    $add($joint, $day(1), 40000, 'VIR DEPUIS COMPTE BOB');
    $add($joint, $day(6), -15000, 'VIR VERS EPARGNE COMMUNE');
    $add($joint, $day(16), -$cents(4200, 7600), 'PRLV SEPA VEOLIA EAU');
    $add($joint, $day(11), -$cents(5500, 13800), 'PRLV ENGIE GAZ');
    $add($joint, $day(13), -3999, 'PRLV FREEBOX');
    foreach (range(1, 11) as $i) {
        $add($joint, $day(mt_rand(1, 28)), -$cents(1800, 16500), $pick(['CB CARREFOUR MARKET 4521', 'CB LECLERC 0201', 'CB LIDL 0937', 'CB GRAND FRAIS 33']));
    }
    foreach (range(1, 2) as $i) {
        $add($joint, $day(mt_rand(1, 28)), -$cents(1500, 9000), $pick(['CB IKEA PARIS NORD', 'CB LEROY MERLIN 088', 'CB CASTORAMA 12']));
    }
    $add($joint, $day(mt_rand(1, 28)), -$cents(2500, 9000), 'CB STATION SERVICE ESSO');
    if ($m % 2) {
        $add($joint, $day(23), -3000, 'CB DR LEFEBVRE PEDIATRE');
    }
    if ($m % 4 === 2) {
        $add($joint, $day(22), -$cents(4000, 12000), 'CB DENTISTE DU CENTRE');
    }
    $add($joint, $day(mt_rand(1, 28)), -$cents(500, 4200), $pick($unknown));
    // Bob
    $add($bobCourant, $day(27), 224000, 'VIR SALAIRE AUTRE EXEMPLE SA');
    $add($bobCourant, $day(1), -40000, 'VIR VERS COMPTE JOINT');
    $add($bobCourant, $day(4), -3490, 'PRLV SALLE DE SPORT ZEN');
    $add($bobCourant, $day(21), -1099, 'PRLV DEEZER');
    foreach (range(1, 8) as $i) {
        $add($bobCourant, $day(mt_rand(1, 28)), -$cents(300, 5200), $pick(array_merge($groceries, $restaurants)));
    }
    foreach (range(1, 2) as $i) {
        $add($bobCourant, $day(mt_rand(1, 28)), -$cents(3500, 7500), 'CB STATION SERVICE AVIA');
    }
    foreach (range(1, 2) as $i) {
        $add($bobCourant, $day(mt_rand(1, 28)), -$cents(400, 5600), $pick($unknown));
    }
    $add($bobCourant, $day(9), -$cents(800, 2600), 'CB PHARMACIE DE LA GARE');
    // Carol, alone
    $add($carolCourant, $day(26), 198000, 'VIR SALAIRE ATELIER EXEMPLE');
    $add($carolCourant, $day(3), -72000, 'PRLV LOYER RESIDENCE DES LILAS');
    $add($carolCourant, $day(12), -1599, 'PRLV SOSH MOBILE');
    $add($carolCourant, $day(18), -1349, 'PRLV NETFLIX');
    foreach (range(1, 8) as $i) {
        $add($carolCourant, $day(mt_rand(1, 28)), -$cents(400, 7800), $pick(array_merge($groceries, $restaurants, $leisure)));
    }
    if ($m % 3 === 0) {
        $add($carolCourant, $day(mt_rand(1, 28)), -$cents(700, 3900), $pick($unknown));
    }
    // Savings
    $add($livret, $day(5), 20000, 'VIR DEPUIS COMPTE COURANT');
    $add($epargne, $day(6), 15000, 'VIR DEPUIS COMPTE JOINT');
    if ($month->month === 12 && $month->year < $today->year) {
        $add($livret, $month->endOfMonth(), $cents(9000, 16000), 'INTERETS CREDITEURS');
        $add($epargne, $month->endOfMonth(), $cents(18000, 26000), 'INTERETS CREDITEURS');
    }
}
// The archived account: a few lines in 2024, then emptied and closed.
$add($ancien, '2024-01-15', -2200, 'CB LIBRAIRIE DU PORT');
$add($ancien, '2024-02-03', -2000, 'VIR CLOTURE COMPTE');

// The statements a person imports during the audit (tasks 3 and 4): the last month of the joint account is kept
// out of the base. The first file repeats the last line already there; the second repeats three of the first.
$cut = $today->subDays(31)->toDateString();
$keptOut = [];
usort($lines[$joint->id], fn ($x, $y) => [$x['booked_on'], $x['label'], $x['amount_cents']] <=> [$y['booked_on'], $y['label'], $y['amount_cents']]);
foreach ($lines[$joint->id] as $k => $line) {
    if ($line['booked_on'] > $cut) {
        $keptOut[] = $line;
        unset($lines[$joint->id][$k]);
    }
}
$lines[$joint->id] = array_values($lines[$joint->id]);
$lastKept = end($lines[$joint->id]);
$split = $today->subDays(12)->toDateString();
$first = array_values(array_filter($keptOut, fn ($l) => $l['booked_on'] <= $split));
$second = array_values(array_filter($keptOut, fn ($l) => $l['booked_on'] > $split));
$header = 'Date opération;Libellé;Débit;Crédit';
$money = fn (int $c) => number_format(abs($c) / 100, 2, ',', ' ');
$csv = fn (array $rows) => implode("\r\n", array_merge([$header], array_map(fn ($l) => implode(';', [
    CarbonImmutable::parse($l['booked_on'])->format('d/m/Y'), $l['label'], $l['amount_cents'] < 0 ? $money($l['amount_cents']) : '', $l['amount_cents'] > 0 ? $money($l['amount_cents']) : '',
]), $rows)))."\r\n";
file_put_contents("$files/releve-joint-1.csv", $csv(array_merge([$lastKept], $first)));
file_put_contents("$files/releve-joint-2.csv", $csv(array_merge(array_slice($first, -3), $second)));

// Alice's current account comes by monthly CSV statements (35 imports), Bob's last two months too (37 in all).
$profile = new CsvProfile(delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
    dateColumn: 'Date opération', labelColumns: ['Libellé'], amountColumn: null, debitColumn: 'Débit', creditColumn: 'Crédit', referenceColumn: null, debitSign: 'positive', referenceIsUnique: false);
$saved = new ImportProfile;
$saved->user_id = $alice->id;
$saved->name = 'Banque Exemple — export détaillé';
$saved->settings = $profile->toArray();
$saved->save();
$byMonth = function (array $rows): array {
    $months = [];
    foreach ($rows as $row) {
        $months[substr($row['booked_on'], 0, 7)][] = $row;
    }
    ksort($months);

    return $months;
};
$importMonths = function (User $who, Account $a, array $rows, int $last) use ($byMonth, $csv, $profile, $saved) {
    Auth::login($who);
    $months = $byMonth($rows);
    $imported = array_slice($months, -$last, null, true);
    foreach ($imported as $ym => $rows) {
        usort($rows, fn ($x, $y) => [$x['booked_on'], $x['label']] <=> [$y['booked_on'], $y['label']]);
        $import = Import::start($a, "releve-$ym.csv", $csv($rows));
        $import->read($profile, $saved->name);
        $import->confirm($import->state());
    }

    return array_merge(...array_values(array_diff_key($months, $imported)));
};
// Before the first statement: nothing left on Alice's account; Bob's earlier lines are typed in.
$rest = $importMonths($alice, $courant, $lines[$courant->id], 35);
$lines[$courant->id] = $rest;
$bobRest = $importMonths($bob, $bobCourant, $lines[$bobCourant->id], 2);
$lines[$bobCourant->id] = $bobRest;

foreach ([[$courant, $alice], [$livret, $alice], [$joint, $alice], [$epargne, $alice], [$ancien, $alice], [$bobCourant, $bob], [$carolCourant, $carol]] as [$a, $who]) {
    if (empty($lines[$a->id])) {
        continue;
    }
    Auth::login($who);
    usort($lines[$a->id], fn ($x, $y) => [$x['booked_on'], $x['label'], $x['amount_cents']] <=> [$y['booked_on'], $y['label'], $y['amount_cents']]);
    foreach (array_chunk($lines[$a->id], 400) as $chunk) {
        Transaction::recordMany($a, $chunk);
    }
}
Auth::login($alice);
DB::table('accounts')->where('id', $ancien->id)->update(['archived_at' => '2024-03-01 10:00:00']);

// Four custom categories; the coffee breaks chosen once by hand, so that the rule follows.
$cat = fn (string $code) => Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $household->id)->where('code', $code)->sole();
$custom = function (string $name, ?string $parentCode, CategoryKind $kind, bool $common = true) use ($cat, $household, $alice) {
    $c = new Category(['name' => $name]);
    $c->kind = $kind;
    $c->parent_id = $parentCode === null ? null : $cat($parentCode)->id;
    $c->household_id = $common ? $household->id : null;
    $c->user_id = $common ? null : $alice->id;
    $c->save();

    return $c;
};
$coffee = $custom('Pauses café', 'food', CategoryKind::Expense);
$custom('Animaux', null, CategoryKind::Expense);
$custom('Vétérinaire', 'health', CategoryKind::Expense);
$custom('Remboursements entre amis', 'other-income', CategoryKind::Income, false);
Transaction::query()->where('account_id', $courant->id)->where('label', 'CB COFFEE CORNER')->orderBy('booked_on')->firstOrFail()->categorise($coffee);

// Transfers, confirmed: the contributions and the savings.
$find = fn (Account $a, string $on, string $label) => Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $a->id)->where('booked_on', $on)->where('label', $label)->first();
foreach ([[$courant, 'VIR VERS COMPTE JOINT', $joint, 'VIR DEPUIS COMPTE ALICE', $alice], [$courant, 'VIR VERS LIVRET A', $livret, 'VIR DEPUIS COMPTE COURANT', $alice],
    [$joint, 'VIR VERS EPARGNE COMMUNE', $epargne, 'VIR DEPUIS COMPTE JOINT', $alice], [$bobCourant, 'VIR VERS COMPTE JOINT', $joint, 'VIR DEPUIS COMPTE BOB', $bob]] as [$from, $outLabel, $to, $inLabel, $who]) {
    Auth::login($who);
    foreach (Transaction::query()->where('account_id', $from->id)->where('label', $outLabel)->orderBy('booked_on')->get() as $out) {
        $in = $find($to, $out->booked_on->toDateString(), $inLabel);
        if ($in && $in->transfer_id === null) {
            Transfer::link($out, $in, confirmed: true);
        }
    }
}
Auth::login($alice);

// Split keys: half and half, then 55/45 from July 2026.
$consequences = Sharing::consequences(CarbonImmutable::parse('2024-01-01'), [$alice->id => 5000, $bob->id => 5000]);
SplitKey::define(CarbonImmutable::parse('2024-01-01'), [$alice->id => 5000, $bob->id => 5000], $consequences['token']);
$consequences = Sharing::consequences(CarbonImmutable::parse('2026-07-01'), [$alice->id => 5500, $bob->id => 4500]);
SplitKey::define(CarbonImmutable::parse('2026-07-01'), [$alice->id => 5500, $bob->id => 4500], $consequences['token']);

// Health: the doctor's refunds attached, but for the last two months; the paediatrician of the joint account refunded on
// Alice's account, a few attached in part; one exact refund of the last pharmacy expense, waiting (the reference task).
$refunds = Transaction::query()->where('account_id', $courant->id)->whereIn('label', ['VIR SEPA CPAM PARIS', 'VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS'])->orderBy('booked_on')->get();
foreach ($refunds as $refund) {
    if ($refund->booked_on->gte($today->subMonths(2))) {
        continue;
    }
    $expense = Transaction::query()->where('account_id', $courant->id)->where('label', 'CB DR MARTINEAU GENERALISTE')
        ->where('booked_on', '<=', $refund->booked_on)->where('booked_on', '>=', $refund->booked_on->subDays(20))->first();
    if ($expense) {
        Reimbursement::attach($expense, $refund, $refund->amount_cents);
    }
}
foreach (Transaction::query()->where('account_id', $joint->id)->where('label', 'CB DR LEFEBVRE PEDIATRE')->orderByDesc('booked_on')->limit(6)->get() as $k => $visit) {
    $back = Transaction::query()->find(Transaction::recordMany($courant, [['booked_on' => $visit->booked_on->addDays(10)->min($today)->toDateString(), 'amount_cents' => 2100, 'label' => 'VIR SEPA CPAM PARIS']])[0]);
    if ($k >= 2) {
        Reimbursement::attach($visit, $back, 2100);
    }
}
$pharmacy = Transaction::query()->where('account_id', $courant->id)->where('label', 'CB PHARMACIE CENTRALE')->orderByDesc('booked_on')->first();
Transaction::recordMany($courant, [['booked_on' => $pharmacy->booked_on->addDays(3)->min($today)->toDateString(), 'amount_cents' => -$pharmacy->amount_cents, 'label' => 'VIR SEPA MUTUELLE HARMONIE EXEMPLE REMB SOINS']]);

// Loans: a mortgage paid from the joint account, matched but for the last two instalments; a car loan on Alice's account.
$mortgage = Loan::open($joint, ['name' => 'Prêt immobilier', 'lender' => 'Banque Exemple', 'principal_cents' => 18000000, 'started_on' => '2022-06-05', 'rate_milli_percent' => 1500,
    'instalments' => 240, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 2500, 'fees_cents' => 0, 'first_due_on' => '2022-07-05', 'followed_from' => '2024-01-01']);
$car = Loan::open($courant, ['name' => 'Prêt auto', 'lender' => 'Organisme Exemple', 'principal_cents' => 1500000, 'started_on' => '2024-03-01', 'rate_milli_percent' => 3900,
    'instalments' => 60, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 15000, 'first_due_on' => '2024-04-05', 'followed_from' => null]);
foreach ([[$mortgage, $joint, 'PRLV ECHEANCE PRET IMMO'], [$car, $courant, 'PRLV CREDIT AUTO EXEMPLE']] as [$loan, $a, $label]) {
    $due = $loan->schedule()->where('due_on', '>=', '2024-01-01')->where('due_on', '<=', $today->toDateString())->orderBy('due_on')->get();
    $last = $due->count();
    foreach ($due as $i => $instalment) {
        if ($a->is($joint) && $instalment->due_on->toDateString() > $cut) {
            continue;
        }   // in the statements still to import
        $total = $instalment->principal_cents + $instalment->interest_cents + $instalment->insurance_cents + $instalment->fees_cents;
        $line = Transaction::query()->find(Transaction::recordMany($a, [['booked_on' => $instalment->due_on->toDateString(), 'amount_cents' => -$total, 'label' => $label]])[0]);
        if ($i < $last - 2) {
            $loan->match($instalment, $line);
        }
    }
}

foreach (['PRLV ECHEANCE PRET IMMO', 'PRLV CREDIT AUTO EXEMPLE'] as $label) {
    Transaction::query()->where('label', $label)->orderBy('booked_on')->firstOrFail()->categorise($cat($label === 'PRLV ECHEANCE PRET IMMO' ? 'housing.loan' : 'misc.other'));
}

// Assets: the flat (common), a life insurance, securities never valued (incomplete), a car; Bob's own savings plan.
$flat = Asset::open('Appartement', AssetType::RealEstate, CarbonImmutable::parse('2024-01-01'), true);
foreach (['2024-01-01' => 32000000, '2025-01-01' => 33000000, '2026-01-01' => 33500000, '2026-07-01' => 33800000] as $on => $v) {
    $flat->addValuation(CarbonImmutable::parse($on), $v);
}
$life = Asset::open('Assurance vie Alice', AssetType::LifeInsurance, CarbonImmutable::parse('2024-01-01'), false);
foreach (['2024-01-01' => 1400000, '2024-12-31' => 1480000, '2025-12-31' => 1620000] as $on => $v) {
    $life->addValuation(CarbonImmutable::parse($on), $v);
}
Asset::open('Compte titres Alice', AssetType::Securities, CarbonImmutable::parse('2026-03-01'), false);
$carAsset = Asset::open('Voiture', AssetType::Other, CarbonImmutable::parse('2024-03-01'), false);
$carAsset->addValuation(CarbonImmutable::parse('2024-03-01'), 1800000);
$carAsset->addValuation(CarbonImmutable::parse('2026-03-01'), 1350000);
Auth::login($bob);
$pea = Asset::open('PEA Bob', AssetType::Securities, CarbonImmutable::parse('2025-01-01'), false);
$pea->addValuation(CarbonImmutable::parse('2025-01-01'), 520000);
$pea->addValuation(CarbonImmutable::parse('2026-06-30'), 611000);

// Recurring expenses and alerts: worked out for each reader as the pages do; a few decided.
foreach ([$alice, $bob, $carol] as $who) {
    Auth::login($who);
    Detector::refreshVisible(true, $today);
}
Auth::login($alice);
$recurrence = fn (string $like) => Recurrence::query()->where('label_key', 'like', "%{$like}%")->first();
foreach (['FREE MOBILE' => [true, true], 'SPOTIFY' => [false, true], 'EDF' => [true, false], 'ASSURANCE HABITATION' => [true, false], 'VEOLIA' => [true, false], 'COTISATION CARTE' => [true, false]] as $like => [$fixed, $subscription]) {
    $recurrence($like)?->confirm($fixed, $subscription);
}
$recurrence('BASIC FIT')?->confirm(false, true);
$recurrence('BASIC FIT')?->stop($today);
Detector::refreshVisible(true, $today);

// The situations of the manual reception (--demo): what a fresh base does not show by itself.
if (isset($options['demo'])) {
    // « Actions récentes vous concernant » (DF-023): two actions of the administrator about Alice.
    Auth::login($admin);
    AdminAction::record(AdminActionType::PasswordReset, $alice);
    AdminAction::record(AdminActionType::TwoFactorRemoved, $alice);
    // Santé, refund not counted (« non pris en compte »): the most recent refund attached to a doctor's visit is removed; its imputation counts
    // nowhere, and the row of the expense says so.
    Auth::login($alice);
    $attached = Reimbursement::query()->active()->join('transactions', 'transactions.id', '=', 'reimbursements.refund_id')
        ->where('transactions.account_id', $courant->id)->orderByDesc('transactions.booked_on')->value('reimbursements.refund_id');
    Transaction::query()->findOrFail($attached)->delete();
}

echo json_encode([
    'lines' => DB::table('transactions')->whereNull('deleted_at')->count(),
    'uncategorised' => DB::table('transactions')->whereNull('deleted_at')->whereNull('category_id')->whereNull('transfer_id')->count(),
    'imports' => DB::table('imports')->count(),
    'categories' => DB::table('categories')->where('household_id', $household->id)->count(),
    'alerts_open' => DB::table('alerts')->where('state', 'open')->count(),
    'reimbursements' => DB::table('reimbursements')->whereNull('undone_at')->count(),
    'first_file' => count($first) + 1, 'second_file' => count(array_slice($first, -3)) + count($second),
    'today' => $today->toDateString(), 'demo' => isset($options['demo']), 'files' => $files,
])."\n";
