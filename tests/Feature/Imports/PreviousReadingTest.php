<?php

namespace Tests\Feature\Imports;

use App\Imports\CsvProfile;
use App\Models\Account;
use App\Models\Household;
use App\Models\Import;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Which earlier reading a CSV statement starts from when several imports were confirmed within the
 * last second (UX06-C02): the time is kept to the second, so all of them are looked at. They are taken
 * only when they all say the same settings; the answer never depends on the order they came in.
 */
class PreviousReadingTest extends TestCase
{
    use RefreshDatabase;

    private const STATEMENT = "Date;Libellé;Montant\r\n03/11/2026;PRLV LOYER;-700,00\r\n";

    private User $alice;

    private User $bob;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 10:00:00');
        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create();
        $this->bob = User::factory()->inHousehold($this->household)->create();
        $this->actingAs($this->alice);
    }

    /** The settings of a bank; another thousands separator makes them other settings. */
    private static function profile(string $thousands = ' '): CsvProfile
    {
        return new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: $thousands,
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        );
    }

    private function account(?User $owner = null, bool $joint = false): Account
    {
        $account = Account::factory()->ownedBy($owner ?? $this->alice);

        return ($joint ? $account->joint() : $account)->opening(0, '2026-01-01')->create();
    }

    /** An import confirmed now, read with these settings, under that profile name. */
    private function confirmed(Account $account, string $name, CsvProfile $profile, ?string $profileName = null): Import
    {
        $import = Import::start($account, $name, self::STATEMENT);
        $import->read($profile, $profileName);
        $import->confirm();

        return $import;
    }

    private function previous(Account $account): ?Import
    {
        return Import::start($account, 'suivant.csv', self::STATEMENT)->previousReading();
    }

    public function test_a_single_earlier_import_is_the_one_to_start_from(): void
    {
        $account = $this->account();
        $this->assertNull($this->previous($account));
        $this->confirmed($account, 'novembre.csv', self::profile());
        $this->assertSame(['novembre.csv', self::profile()->toArray()], [$this->previous($account)->filename, $this->previous($account)->settings]);
    }

    public function test_imports_confirmed_in_the_same_second_are_taken_only_when_they_all_say_the_same(): void
    {
        $same = self::profile();
        $other = self::profile('.');
        // Each case, in every order its imports may have been confirmed in: the answer is the same in all of them.
        $cases = [
            'two alike' => [[$same, $same], true],
            'four alike' => [[$same, $same, $same, $same], true],
            'two alike and another' => [[$same, $same, $other], false],
            'two that differ' => [[$same, $other], false],
        ];
        foreach ($cases as $case => [$profiles, $taken]) {
            foreach (self::orders(count($profiles)) as $order) {
                $account = $this->account();
                foreach ($order as $index) {
                    $this->confirmed($account, 'releve-'.$index.'.csv', $profiles[$index]);
                }
                $previous = $this->previous($account);
                $this->assertSame($taken ? self::profile()->toArray() : null, $previous?->settings, $case.' in the order '.implode(',', $order));
                if ($taken) {
                    // Which of them is named does not depend on the order either: the first by file name.
                    $this->assertSame('releve-0.csv', $previous->filename, $case.' in the order '.implode(',', $order));
                }
            }
        }
    }

    public function test_a_profile_name_goes_with_them_only_when_they_all_carry_it(): void
    {
        $account = $this->account();
        $this->confirmed($account, 'a.csv', self::profile(), 'Banque Exemple');
        $this->confirmed($account, 'b.csv', self::profile(), 'Banque Exemple');
        $this->assertSame('Banque Exemple', $this->previous($account)->profile_name);

        $other = $this->account();
        $this->confirmed($other, 'b.csv', self::profile(), 'Autre nom');
        $this->confirmed($other, 'a.csv', self::profile(), 'Banque Exemple');
        $this->assertSame([self::profile()->toArray(), null], [$this->previous($other)->settings, $this->previous($other)->profile_name]);
    }

    public function test_only_the_imports_of_the_same_person_on_the_same_account_still_confirmed_are_looked_at(): void
    {
        $joint = $this->account(joint: true);
        $mine = $this->account();
        $this->confirmed($joint, 'alice.csv', self::profile());
        $this->confirmed($mine, 'ailleurs.csv', self::profile('.'));   // another account, same second
        $cancelled = $this->confirmed($joint, 'annule.csv', self::profile('.'));
        $cancelled->cancel();
        $this->actingAs($this->bob);
        $this->confirmed($joint, 'bob.csv', self::profile('.'));        // another person, same account, same second

        // For Bob, his own import alone.
        $this->assertSame(['bob.csv', self::profile('.')->toArray()], [$this->previous($joint)->filename, $this->previous($joint)->settings]);
        // For Alice, her own import alone: neither Bob's, nor that of her other account, nor the cancelled one disagree with it.
        $this->actingAs($this->alice);
        $this->assertSame(['alice.csv', self::profile()->toArray()], [$this->previous($joint)->filename, $this->previous($joint)->settings]);
    }

    /**
     * Every order of 0 … $count - 1.
     *
     * @return list<list<int>>
     */
    private static function orders(int $count): array
    {
        if ($count === 1) {
            return [[0]];
        }
        $orders = [];
        foreach (self::orders($count - 1) as $order) {
            for ($at = 0; $at < $count; $at++) {
                $orders[] = [...array_slice($order, 0, $at), $count - 1, ...array_slice($order, $at)];
            }
        }

        return $orders;
    }
}
