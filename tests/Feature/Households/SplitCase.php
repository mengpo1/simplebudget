<?php

namespace Tests\Feature\Households;

use App\Households\Sharing;
use App\Models\Account;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;

/**
 * What the tests of the split of the common expenses share (AD-024, D): the synthetic household of
 * HouseholdCase — Alice, Bob and Chloé, in the order of their identifiers, with two joint accounts —,
 * Carol of another household and an administrator who belongs to none, read on 15 June 2026.
 *
 * Shares are hundredths of a percent; every expected part is worked out by hand, in cents, apart
 * from the code under test: the exact part is amount × share / 10 000, each member gets its whole
 * cents, and the cents left go to the largest remainders — the smallest identifier first when two
 * are equal.
 */
abstract class SplitCase extends HouseholdCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));
    }

    /** An amount as the pages print it: "1 234,56 €". */
    protected function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /** A share as the pages print it: "33,34 %". */
    protected function percent(string $share): string
    {
        return $share."\u{00A0}%";
    }

    /**
     * The shares of Alice, Bob and Chloé, by identifier.
     *
     * @return array<int, int>
     */
    protected function shares(int $alice, int $bob, int $chloe): array
    {
        return [$this->alice->id => $alice, $this->bob->id => $bob, $this->chloe->id => $chloe];
    }

    /**
     * A member defines a key from a day on, confirming what it changes as it is told at that moment.
     *
     * @param  array<int, int>  $shares
     */
    protected function key(User $author, string $from, array $shares): SplitKey
    {
        $this->signIn($author);

        return SplitKey::define($this->day($from), $shares, Sharing::consequences($this->day($from), $shares)['token']);
    }

    /** A line of the joint account — or of another account —, written by Alice unless another person is given. */
    protected function spent(string $on, int $cents, string $label, ?Account $account = null, ?User $author = null): Transaction
    {
        return $this->line($author ?? $this->alice, $account ?? $this->joint, $on, $cents, $label);
    }

    /**
     * The parts of a line as a person reads them, by member: none when the line is unsplit, false
     * when it is no line that is split at all for that reader.
     *
     * @return array<int, int>|false|null
     */
    protected function parts(User $reader, Transaction $line): array|false|null
    {
        $this->signIn($reader);
        $splits = Sharing::splits(Sharing::eligible()->whereKey($line->id));

        return array_key_exists($line->id, $splits) ? $splits[$line->id]['parts'] : false;
    }

    /**
     * Parts by member, written as the test writes them: those of Alice, Bob and Chloé.
     *
     * @return array<int, int>
     */
    protected function abc(int $alice, int $bob, int $chloe): array
    {
        return $this->shares($alice, $bob, $chloe);
    }

    /** Everything the database holds of keys and of splits given by hand. */
    protected function stored(): string
    {
        return DB::table('split_keys')->orderBy('id')->get()->toJson().DB::table('split_key_shares')->orderBy('split_key_id')->orderBy('user_id')->get()->toJson()
            .DB::table('transaction_splits')->orderBy('id')->get()->toJson().DB::table('transaction_split_shares')->orderBy('transaction_split_id')->orderBy('user_id')->get()->toJson();
    }

    /**
     * The register as the database holds it, lines and versions: to see that nothing of a split
     * ever writes, changes or removes a line.
     */
    protected function register(): string
    {
        return DB::table('transactions')->orderBy('id')->get()->toJson().DB::table('transaction_versions')->orderBy('id')->get()->toJson();
    }

    /**
     * The keys of a household as the database holds them, in the order of their first days — for one
     * day, those replaced before the one that stands —: first day, reason, author, whether it was
     * replaced and by whom, and its shares by member.
     *
     * @return list<array{string, string, ?int, bool, ?int, array<int, int>}>
     */
    protected function keys(int $household): array
    {
        return DB::table('split_keys')->where('household_id', $household)->orderBy('starts_on')->orderByRaw('replaced_at is null')->orderBy('created_at')->get()
            ->map(fn (object $key) => [
                substr((string) $key->starts_on, 0, 10), $key->reason, $key->created_by, $key->replaced_at !== null, $key->replaced_by,
                DB::table('split_key_shares')->where('split_key_id', $key->id)->orderBy('user_id')->pluck('share', 'user_id')->all(),
            ])->all();
    }
}
