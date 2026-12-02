<?php

namespace App\Categories;

/**
 * The initial categories, for personal finances in France: what every household starts with, and
 * may then rename, complete or archive (docs/FINANCE.md R-17, DF-028). Two levels, on purpose short.
 *
 * Each entry has a code, which never changes and never shows: the local dictionary (Dictionary)
 * names categories by it, whatever a household has since called them.
 */
final class Nomenclature
{
    /**
     * kind => [code, name, [sub-code => name]]. A sub-code is appended to the code of its category.
     *
     * @var array<string, list<array{0: string, 1: string, 2: array<string, string>}>>
     */
    public const TREE = [
        'expense' => [
            ['housing', 'Logement', [
                'rent' => 'Loyer et charges', 'loan' => 'Emprunt immobilier', 'energy' => 'Électricité et gaz', 'water' => 'Eau',
                'insurance' => 'Assurance habitation', 'works' => 'Travaux, entretien et équipement',
            ]],
            ['food', 'Alimentation', ['groceries' => 'Courses', 'restaurants' => 'Restaurants et cafés', 'canteen' => 'Repas au travail et cantine']],
            ['transport', 'Transports', [
                'fuel' => 'Carburant', 'public' => 'Transports en commun', 'travel' => 'Train, avion et longs trajets',
                'vehicle' => 'Entretien et assurance du véhicule', 'tolls' => 'Péages et stationnement',
            ]],
            ['health', 'Santé', ['care' => 'Médecins et soins', 'pharmacy' => 'Pharmacie', 'insurance' => 'Mutuelle']],
            ['subscriptions', 'Abonnements et télécoms', ['telecom' => 'Téléphone et internet', 'media' => 'Vidéo, musique et presse']],
            ['leisure', 'Loisirs et vacances', ['outings' => 'Sorties et culture', 'sport' => 'Sport', 'holidays' => 'Vacances et voyages']],
            ['shopping', 'Shopping', ['clothing' => 'Habillement', 'equipment' => 'High-tech et équipement', 'gifts' => 'Cadeaux', 'personal' => 'Coiffure et soins']],
            ['family', 'Enfants et famille', ['childcare' => 'Garde et crèche', 'school' => 'Scolarité et activités']],
            ['taxes', 'Impôts et taxes', ['income' => 'Impôt sur le revenu', 'local' => 'Taxes locales', 'fines' => 'Amendes']],
            ['finance', 'Banque et assurances', ['fees' => 'Frais bancaires', 'insurance' => 'Autres assurances']],
            ['misc', 'Divers', ['cash' => 'Retraits d\'espèces', 'donations' => 'Dons et cotisations', 'other' => 'Autres dépenses']],
        ],
        'income' => [
            ['work', 'Revenus d\'activité', ['salary' => 'Salaire', 'self' => 'Activité indépendante']],
            ['benefits', 'Allocations et aides', ['family' => 'Prestations familiales', 'unemployment' => 'Chômage']],
            ['pension', 'Pensions et retraites', []],
            ['assets', 'Revenus du patrimoine', ['rents' => 'Loyers perçus', 'interest' => 'Intérêts et dividendes']],
            ['other-income', 'Autres revenus', ['sales' => 'Ventes d\'occasion', 'gifts' => 'Dons reçus']],
        ],
    ];

    /**
     * Every entry in the order it is shown: [code, parent code or null, kind, name].
     *
     * @return list<array{0: string, 1: ?string, 2: string, 3: string}>
     */
    public static function entries(): array
    {
        $entries = [];
        foreach (self::TREE as $kind => $categories) {
            foreach ($categories as [$code, $name, $children]) {
                $entries[] = [$code, null, $kind, $name];
                foreach ($children as $sub => $subName) {
                    $entries[] = [$code.'.'.$sub, $code, $kind, $subName];
                }
            }
        }

        return $entries;
    }
}
