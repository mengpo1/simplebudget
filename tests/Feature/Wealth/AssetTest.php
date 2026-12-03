<?php

namespace Tests\Feature\Wealth;

use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The assets that are no bank account and their valuations (DF-018, DF-030, AD-024): private to a
 * person or common to a household once and for all, valued by hand on given days, corrected,
 * archived and brought back — never removed —, every decision kept with its author.
 */
class AssetTest extends WealthCase
{
    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    /**
     * The valuations of an asset as the database holds them: day => cents, oldest first.
     *
     * @return array<string, int>
     */
    private function valuations(Asset $asset): array
    {
        return DB::table('asset_valuations')->where('asset_id', $asset->id)->orderBy('valued_on')->pluck('value_cents', 'valued_on')->all();
    }

    public function test_an_asset_is_private_to_a_person_or_common_to_a_household_once_and_for_all(): void
    {
        // Alice's own, the household's, Bob's own: one owner each, and who entered it.
        $rows = DB::table('assets')->orderBy('name')->get(['name', 'user_id', 'household_id', 'type', 'followed_from', 'ended_on', 'created_by'])->map(fn (object $row) => array_values((array) $row))->all();
        $this->assertSame([
            ['Assurance-vie de Bob', $this->bob->id, null, 'life_insurance', '2026-01-15', null, $this->bob->id],
            ['Maison exemple', null, $this->household->id, 'real_estate', '2026-01-01', null, $this->alice->id],
            ['PEA exemple', $this->alice->id, null, 'securities', '2026-01-01', null, $this->alice->id],
        ], $rows);
        $this->assertSame([false, true], [$this->pea->isCommon(), $this->maison->isCommon()]);
        // What was decided is kept, in order, with who decided and what was said.
        $this->assertSame([
            'actif créé : « PEA exemple », portefeuille de titres, suivi à partir du 01/01/2026, privé — Alice Martin',
            'valorisation ajoutée : '.$this->euros('10 000,00').' au 31/01/2026 — Alice Martin',
            'valorisation ajoutée : '.$this->euros('10 600,00').' au 30/04/2026 — Alice Martin',
        ], $this->history($this->pea));
        $this->assertSame('actif créé : « Maison exemple », immobilier, suivi à partir du 01/01/2026, commun au foyer — Alice Martin', $this->history($this->maison)[0]);

        // Neither its owner nor its being private or common ever changes; and an asset is never removed.
        $stored = $this->stored();
        $taken = Asset::query()->findOrFail($this->pea->id);
        $taken->user_id = $this->bob->id;
        $this->assertSame('Un actif reste privé à une personne ou commun à un foyer, comme à sa création.', $this->refusal(fn () => $taken->save()));
        $shared = Asset::query()->findOrFail($this->pea->id);
        $shared->forceFill(['user_id' => null, 'household_id' => $this->household->id]);
        $this->assertSame('Un actif reste privé à une personne ou commun à un foyer, comme à sa création.', $this->refusal(fn () => $shared->save()));
        $this->assertSame('Un actif ne se supprime pas : archivez-le.', $this->refusal(fn () => $this->pea->delete()));
        $this->assertSame($stored, $this->stored());

        // A person without household has nothing in common with anybody: private assets alone.
        $this->actingAs($this->admin);
        $this->assertSame('Un actif commun appartient à un foyer : vous n’appartenez à aucun foyer.', $this->refusal(fn () => Asset::open('Commun impossible', AssetType::Other, $this->day('2026-01-01'), true)));
        $own = Asset::open('  Collection de Dana  ', AssetType::Other, $this->day('2026-06-15'), false);
        $this->assertSame(['Collection de Dana', $this->admin->id, null], [$own->name, $own->user_id, $own->household_id]);
        // Entered in common, an asset is of the household of the person on that day.
        $this->actingAs($this->carol);
        $this->assertSame($this->carol->household_id, Asset::open('Terrain des Durand', AssetType::RealEstate, $this->day('2026-03-01'), true)->household_id);
        $this->assertSame(5, DB::table('assets')->count());
    }

    public function test_an_asset_is_corrected_and_what_it_was_stays_in_its_history(): void
    {
        $this->pea->amend('PEA de test', AssetType::Investment, $this->day('2026-01-15'));
        $this->assertSame(['PEA de test', AssetType::Investment, '2026-01-15'], [$this->pea->name, $this->pea->type, $this->pea->followed_from->toDateString()]);
        $this->assertSame(
            'actif modifié : nom : « PEA exemple » devient « PEA de test » ; nature : portefeuille de titres devient placement financier ; début du suivi : 01/01/2026 devient 15/01/2026 — Alice Martin',
            $this->history($this->pea)[3],
        );
        // Only what changed is told, and saying the same again tells nothing.
        $this->pea->amend('PEA de test', AssetType::Investment, $this->day('2026-01-10'));
        $this->pea->amend('PEA de test', AssetType::Investment, $this->day('2026-01-10'));
        $this->assertSame([5, 'actif modifié : début du suivi : 15/01/2026 devient 10/01/2026 — Alice Martin'], [count($this->history($this->pea)), $this->history($this->pea)[4]]);

        // What is refused, and why: nothing is written.
        $stored = $this->stored();
        foreach ([
            'Un actif a un nom.' => fn () => $this->pea->amend('   ', AssetType::Investment, $this->day('2026-01-10')),
            'Le suivi d’un actif commence aujourd’hui au plus tard : rien n’est suivi pour un jour à venir.' => fn () => Asset::open('À venir', AssetType::Other, $this->day('2026-06-16'), false),
            // Its first valuation is of 31 January: it is not followed from a later day.
            'Le début du suivi ne suit pas une valorisation déjà saisie (31/01/2026) : corrigez ou retirez d’abord cette valorisation.' => fn () => $this->pea->amend('PEA de test', AssetType::Investment, $this->day('2026-02-01')),
        ] as $message => $write) {
            $this->assertSame($message, $this->refusal($write));
        }
        $this->assertSame($stored, $this->stored());
        // The day of its first valuation is the latest day it may be followed from; today is the latest day of all.
        $this->pea->amend('PEA de test', AssetType::Investment, $this->day('2026-01-31'));
        $this->assertSame('2026-06-15', Asset::open('Suivi dès aujourd’hui', AssetType::Other, $this->day('2026-06-15'), false)->followed_from->toDateString());
    }

    public function test_valuations_are_added_corrected_and_removed_and_each_decision_is_kept(): void
    {
        $register = $this->register();
        $this->assertSame(['2026-01-31' => 1000000, '2026-04-30' => 1060000], $this->valuations($this->pea));

        // Added today, corrected — its day and its amount —, then removed.
        $added = $this->pea->addValuation($this->day('2026-06-15'), 1111100);
        $this->assertSame([$this->pea->id, '2026-06-15', 1111100, $this->alice->id], [$added->asset_id, $added->valued_on->toDateString(), $added->value_cents, $added->created_by]);
        $this->pea->correctValuation($added, $this->day('2026-06-01'), 1099900);
        $this->assertSame(['2026-01-31' => 1000000, '2026-04-30' => 1060000, '2026-06-01' => 1099900], $this->valuations($this->pea));
        // Said again as it is, a correction changes nothing and tells nothing.
        $this->pea->correctValuation($added, $this->day('2026-06-01'), 1099900);
        $this->pea->removeValuation($added);
        $this->assertSame(['2026-01-31' => 1000000, '2026-04-30' => 1060000], $this->valuations($this->pea));
        $this->assertSame([
            'valorisation ajoutée : '.$this->euros('11 111,00').' au 15/06/2026 — Alice Martin',
            'valorisation corrigée : '.$this->euros('11 111,00').' au 15/06/2026 devient '.$this->euros('10 999,00').' au 01/06/2026 — Alice Martin',
            'valorisation retirée : '.$this->euros('10 999,00').' au 01/06/2026 — Alice Martin',
        ], array_slice($this->history($this->pea), 3));

        // What is refused, and why: nothing is written.
        $stored = $this->stored();
        $first = AssetValuation::query()->where('asset_id', $this->pea->id)->where('valued_on', '2026-01-31')->sole();
        $ofTheHouse = AssetValuation::query()->where('asset_id', $this->maison->id)->where('valued_on', '2026-05-31')->sole();
        $limit = 'Une valorisation est positive ou nulle, et de '.$this->euros('100 000 000 000,00').' au plus.';
        foreach ([
            [$limit, fn () => $this->pea->addValuation($this->day('2026-06-10'), -1)],
            [$limit, fn () => $this->pea->addValuation($this->day('2026-06-10'), Asset::MAX_CENTS + 1)],
            ['Une valorisation porte sur aujourd’hui au plus tard : une valeur à venir ne se constate pas.', fn () => $this->pea->addValuation($this->day('2026-06-16'), 1)],
            ['Une valorisation ne précède pas le début du suivi de l’actif (01/01/2026).', fn () => $this->pea->addValuation($this->day('2025-12-31'), 1)],
            // One valuation for a day: a second one is a correction of the first, whether it is added or moved there.
            ['Une valorisation existe déjà au 30/04/2026 : corrigez-la, ou retirez-la d’abord.', fn () => $this->pea->addValuation($this->day('2026-04-30'), 1)],
            ['Une valorisation existe déjà au 30/04/2026 : corrigez-la, ou retirez-la d’abord.', fn () => $this->pea->correctValuation($first, $this->day('2026-04-30'), 1000000)],
            ['Une valorisation porte sur aujourd’hui au plus tard : une valeur à venir ne se constate pas.', fn () => $this->pea->correctValuation($first, $this->day('2026-07-01'), 1000000)],
            // A valuation of another asset is none of this one.
            [Asset::NOT_FOUND, fn () => $this->pea->correctValuation($ofTheHouse, $this->day('2026-05-31'), 1)],
            [Asset::NOT_FOUND, fn () => $this->pea->removeValuation($ofTheHouse)],
        ] as [$message, $write]) {
            $this->assertSame($message, $this->refusal($write));
        }
        $this->assertSame($stored, $this->stored());
        // The bounds themselves are values: nothing, the most there is, the first day followed, today.
        $this->pea->addValuation($this->day('2026-01-01'), 0);
        $this->pea->addValuation($this->day('2026-06-15'), Asset::MAX_CENTS);
        $this->assertSame(['2026-01-01' => 0, '2026-01-31' => 1000000, '2026-04-30' => 1060000, '2026-06-15' => Asset::MAX_CENTS], $this->valuations($this->pea));

        // Not one line was written, changed or removed in the register by any of this.
        $this->assertSame($register, $this->register());
    }

    public function test_an_asset_is_archived_from_a_day_and_brought_back_never_removed(): void
    {
        $stored = $this->stored();
        foreach ([
            'Un actif s’archive à partir d’aujourd’hui au plus tard.' => fn () => $this->pea->archive($this->day('2026-06-16')),
            'Un actif ne s’archive pas avant le début de son suivi (01/01/2026).' => fn () => $this->pea->archive($this->day('2025-12-31')),
            'Cet actif n’est pas archivé.' => fn () => $this->pea->reactivate(),
        ] as $message => $write) {
            $this->assertSame($message, $this->refusal($write));
        }
        $this->assertSame($stored, $this->stored());

        $this->pea->archive($this->day('2026-05-01'));
        $this->assertSame([true, '2026-05-01', true, false], [$this->pea->isArchived(), $this->pea->ended_on->toDateString(), $this->pea->isHeldOn('2026-04-30'), $this->pea->isHeldOn('2026-05-01')]);
        // Archived, it keeps its valuations and its history, and is archived once.
        $this->assertSame(['2026-01-31' => 1000000, '2026-04-30' => 1060000], $this->valuations($this->pea));
        $this->assertSame('Cet actif est déjà archivé depuis le 01/05/2026 : réactivez-le d’abord pour changer ce jour.', $this->refusal(fn () => $this->pea->archive($this->day('2026-06-01'))));
        // It is not followed from a day after the one it is archived from.
        $this->pea->removeValuation(AssetValuation::query()->where('asset_id', $this->pea->id)->where('valued_on', '2026-01-31')->sole());
        $this->pea->removeValuation(AssetValuation::query()->where('asset_id', $this->pea->id)->where('valued_on', '2026-04-30')->sole());
        $this->assertSame('Le début du suivi ne suit pas le jour à partir duquel l’actif est archivé (01/05/2026).', $this->refusal(fn () => $this->pea->amend('PEA exemple', AssetType::Securities, $this->day('2026-05-02'))));

        $this->pea->reactivate();
        $this->assertSame([false, null, true], [$this->pea->isArchived(), $this->pea->ended_on, $this->pea->isHeldOn('2026-06-15')]);
        $this->assertSame(['actif archivé à partir du 01/05/2026 — Alice Martin', 'actif réactivé : il était archivé à partir du 01/05/2026 — Alice Martin'], [$this->history($this->pea)[3], $this->history($this->pea)[6]]);
        // Archived the day it is followed from, it was never part of the wealth; and it is still there.
        $this->pea->archive($this->day('2026-01-01'));
        $this->assertFalse($this->pea->isHeldOn('2026-01-01'));
        $this->assertSame(1, Asset::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($this->pea->id)->count());
    }

    public function test_two_people_who_decide_about_a_common_asset_each_write_in_their_name(): void
    {
        // Bob, a member of the household, values the house and corrects its name; Alice reads what he decided, and archives it.
        $this->actingAs($this->bob);
        $house = Asset::query()->findOrFail($this->maison->id);
        $valued = $house->addValuation($this->day('2026-06-10'), 25600000);
        $house->amend('Maison de famille', AssetType::RealEstate, $this->day('2026-01-01'));
        $this->actingAs($this->alice);
        // Her instance is older than what Bob wrote: what she decides is added to it, not written over it.
        $this->maison->correctValuation($valued, $this->day('2026-06-10'), 25700000);
        $this->maison->archive($this->day('2026-06-15'));
        $this->assertSame([
            'actif créé : « Maison exemple », immobilier, suivi à partir du 01/01/2026, commun au foyer — Alice Martin',
            'valorisation ajoutée : '.$this->euros('250 000,00').' au 01/01/2026 — Alice Martin',
            'valorisation ajoutée : '.$this->euros('255 000,00').' au 31/05/2026 — Alice Martin',
            'valorisation ajoutée : '.$this->euros('256 000,00').' au 10/06/2026 — Bob Martin',
            'actif modifié : nom : « Maison exemple » devient « Maison de famille » — Bob Martin',
            'valorisation corrigée : '.$this->euros('256 000,00').' au 10/06/2026 devient '.$this->euros('257 000,00').' au 10/06/2026 — Alice Martin',
            'actif archivé à partir du 15/06/2026 — Alice Martin',
        ], $this->history($this->maison));
        $this->assertSame(['Maison de famille', $this->bob->id], [$this->maison->name, $valued->refresh()->created_by]);
        // Somebody who does not see it decides nothing about it: for them it does not exist.
        $this->actingAs($this->carol);
        $this->assertSame(Asset::NOT_FOUND, $this->refusal(fn () => $this->maison->reactivate()));
        $this->expectException(DomainException::class);
        $this->maison->addValuation($this->day('2026-06-12'), 1);
    }
}
