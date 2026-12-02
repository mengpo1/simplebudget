<?php

namespace App\Categories;

/**
 * A local dictionary: words of a label key that name one entry of the initial nomenclature
 * (docs/FINANCE.md R-18). Written for this project; no data leaves the installation.
 *
 * A word that could mean two things is left out on purpose (a marketplace, a bank, a first name):
 * a line it cannot place stays uncategorised.
 */
final class Dictionary
{
    /** @var array<string, list<string>> code of the nomenclature => words or groups of words, as in a label key */
    private const WORDS = [
        'food.groceries' => [
            'CARREFOUR', 'LECLERC', 'AUCHAN', 'INTERMARCHE', 'LIDL', 'ALDI', 'MONOPRIX', 'FRANPRIX', 'CASINO', 'SUPER U', 'HYPER U', 'U EXPRESS',
            'PICARD', 'BIOCOOP', 'NATURALIA', 'GRAND FRAIS', 'SUPERMARCHE', 'BOULANGERIE', 'BOUCHERIE', 'PRIMEUR', 'EPICERIE',
        ],
        'food.restaurants' => [
            'RESTAURANT', 'BRASSERIE', 'BISTROT', 'PIZZERIA', 'CREPERIE', 'MCDONALD', 'MCDONALDS', 'BURGER KING', 'KFC', 'UBER EATS', 'DELIVEROO', 'JUST EAT',
        ],
        'transport.fuel' => ['STATION SERVICE', 'CARBURANT', 'TOTAL ACCESS', 'ESSO', 'AVIA'],
        'transport.public' => ['RATP', 'NAVIGO', 'TRANSILIEN', 'TCL', 'TISSEO', 'KEOLIS', 'TRANSDEV'],
        'transport.travel' => ['SNCF', 'OUIGO', 'TRAINLINE', 'AIR FRANCE', 'EASYJET', 'RYANAIR', 'TRANSAVIA', 'BLABLACAR', 'FLIXBUS'],
        'transport.vehicle' => ['NORAUTO', 'FEU VERT', 'MIDAS', 'SPEEDY', 'CONTROLE TECHNIQUE', 'ASSURANCE AUTO'],
        'transport.tolls' => ['PEAGE', 'VINCI AUTOROUTES', 'APRR', 'SANEF', 'PARKING', 'STATIONNEMENT', 'INDIGO'],
        'housing.rent' => ['LOYER'],
        'housing.energy' => ['EDF', 'ENGIE', 'ELECTRICITE', 'GAZ'],
        'housing.water' => ['VEOLIA', 'SAUR', 'EAU DE PARIS', 'SERVICE DES EAUX'],
        'housing.insurance' => ['ASSURANCE HABITATION'],
        'housing.works' => ['LEROY MERLIN', 'CASTORAMA', 'BRICO DEPOT', 'BRICOMARCHE', 'IKEA', 'CONFORAMA', 'BUT'],
        'health.care' => ['DOCTEUR', 'DR', 'MEDECIN', 'DENTISTE', 'KINESITHERAPEUTE', 'LABORATOIRE', 'HOPITAL', 'CLINIQUE', 'OPTICIEN', 'DOCTOLIB', 'CPAM'],
        'health.pharmacy' => ['PHARMACIE', 'PARAPHARMACIE'],
        'health.insurance' => ['MUTUELLE'],
        'subscriptions.telecom' => ['FREE MOBILE', 'FREE TELECOM', 'FREEBOX', 'SFR', 'BOUYGUES TELECOM', 'SOSH', 'ORANGE SA', 'ORANGE FRANCE'],
        'subscriptions.media' => ['NETFLIX', 'SPOTIFY', 'DEEZER', 'DISNEY PLUS', 'CANAL PLUS', 'YOUTUBE', 'AMAZON PRIME', 'LE MONDE', 'MEDIAPART'],
        'leisure.outings' => ['CINEMA', 'UGC', 'PATHE', 'GAUMONT', 'THEATRE', 'MUSEE', 'CONCERT', 'FNAC SPECTACLES'],
        'leisure.sport' => ['DECATHLON', 'BASIC FIT', 'PISCINE', 'SALLE DE SPORT'],
        'leisure.holidays' => ['HOTEL', 'BOOKING', 'AIRBNB', 'CAMPING', 'GITES DE FRANCE'],
        'shopping.clothing' => ['ZARA', 'KIABI', 'CELIO', 'UNIQLO', 'PRIMARK'],
        'shopping.equipment' => ['FNAC', 'DARTY', 'BOULANGER', 'APPLE STORE'],
        'shopping.personal' => ['COIFFEUR', 'COIFFURE', 'SEPHORA', 'YVES ROCHER'],
        'family.childcare' => ['CRECHE', 'ASSISTANTE MATERNELLE', 'PAJEMPLOI'],
        'family.school' => ['CANTINE SCOLAIRE', 'PERISCOLAIRE', 'CENTRE DE LOISIRS'],
        'taxes.income' => ['IMPOT SUR LE REVENU', 'PRELEVEMENT A LA SOURCE'],
        'taxes.local' => ['TAXE FONCIERE', 'TAXE D HABITATION'],
        'taxes.fines' => ['AMENDE', 'ANTAI'],
        'taxes' => ['DGFIP', 'IMPOTS', 'TRESOR PUBLIC'],
        'finance.fees' => ['FRAIS BANCAIRES', 'COTISATION CARTE', 'COMMISSION D INTERVENTION', 'AGIOS', 'INTERETS DEBITEURS'],
        'finance.insurance' => ['MAIF', 'MACIF', 'MAAF', 'MATMUT', 'GROUPAMA', 'GMF', 'ALLIANZ'],
        'misc.cash' => ['RETRAIT DAB', 'RETRAIT'],
        'misc.donations' => ['DON', 'CROIX ROUGE', 'RESTOS DU COEUR', 'UNICEF'],
        'work.salary' => ['SALAIRE', 'PAIE'],
        'benefits.family' => ['CAF', 'ALLOCATIONS FAMILIALES'],
        'benefits.unemployment' => ['FRANCE TRAVAIL', 'POLE EMPLOI'],
        'pension' => ['RETRAITE', 'CARSAT', 'AGIRC ARRCO'],
        'assets.rents' => ['LOYER PERCU'],
        'assets.interest' => ['INTERETS CREDITEURS', 'DIVIDENDES', 'COUPON'],
    ];

    /**
     * The entry of the nomenclature this key names, when it names exactly one. A group of words
     * found inside a longer group that is found too does not count ("UBER" in "UBER EATS").
     */
    public static function codeFor(string $key): ?string
    {
        $padded = ' '.$key.' ';
        $found = [];
        foreach (self::WORDS as $code => $words) {
            foreach ($words as $word) {
                if (str_contains($padded, ' '.$word.' ')) {
                    $found[$word] = $code;
                }
            }
        }
        foreach (array_keys($found) as $word) {
            foreach (array_keys($found) as $longer) {
                if ($longer !== $word && str_contains(' '.$longer.' ', ' '.$word.' ')) {
                    unset($found[$word]);
                }
            }
        }
        $codes = array_values(array_unique(array_values($found)));

        return count($codes) === 1 ? $codes[0] : null;
    }

    /**
     * @return list<string> every code the dictionary may answer: each must exist in the nomenclature
     */
    public static function codes(): array
    {
        return array_keys(self::WORDS);
    }
}
