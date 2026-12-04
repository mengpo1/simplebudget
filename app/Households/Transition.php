<?php

namespace App\Households;

use App\Enums\AdminActionType;
use App\Enums\SplitKeyReason;
use App\Models\AdminAction;
use App\Models\Category;
use App\Models\Household;
use App\Models\SplitKey;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * A person joins or leaves a household (AD-024, A1 to A4): the only place where the household of a
 * person changes, and where what that change makes unreachable is settled — in one database
 * transaction, so that nothing is ever left half done.
 *
 * Access follows the household of the moment (R-09): who leaves loses the joint accounts at once,
 * who arrives reads their whole history. What tied a private account of the person to an account
 * they no longer see is then held by nobody: settle() unties it, without creating, removing or
 * changing any line of the register — no amount, no day, no label, no version, no date of change.
 *
 * It runs for an administrator, who is shown nothing of it and gains no right over anybody's
 * finances: the same answer, the same screen and the same journal whether or not the person had
 * anything to settle (DF-016, INV-18). So it must not be able to fail on private data either — a
 * failure would be a sign. It is therefore written with plain queries, outside the access filter
 * and the guards made for what a person does, on rows it holds under lock; none of them returns
 * anything to a screen. And it is told by the state it finds, not by the change that led to it: run
 * again, it finds nothing left to do, and it repairs what earlier changes of household left behind
 * (the migration of LOT-07).
 *
 * One thing is told by the change itself, on the day it is made: the key by which a household
 * splits its common expenses lists its members, so the key in force is closed in the household
 * left and in the one joined (AD-024, D4) — written like the rest, and shown to the administrator
 * no more than the rest. A person created straight into a household arrives in it as well (arrived()).
 *
 * And one thing is kept of the change: what is common to a household — its assets valued by hand,
 * its keys — stays with it when its last member leaves, so a household left by its last member
 * takes back that person alone (A3, DF-016). Whoever else is put or created there is refused, by
 * who belongs where and never by what the household holds.
 */
final class Transition
{
    /** Said to whoever would put somebody else in a household its last member left: the same words whatever it holds. */
    public const VACATED = 'Ce foyer n’a plus de membre : seule la dernière personne à l’avoir quitté peut y revenir. Créez un autre foyer.';

    /**
     * Moves a person into a household, or out of any household when $household is null.
     *
     * Refused while the person holds a joint account: such an account belongs to the household of
     * its holder, who hands it over to another member first (Account::handOverTo()). The refusal
     * tells the administrator nothing else. Refused as well when the household joined was left by its
     * last member and that member is somebody else (admit()). Called for an administrator, whose role
     * is checked by the caller; the journal names them as the author (AD-007).
     *
     * Made again, whole, when the database gives it up because of what somebody else writes at the
     * same moment: the person corrects lines of their own while their household changes, and the
     * administrator must not be answered an error that private data caused. Nothing here outlives a
     * pass that is given up: the person is read again at the head of each one, and everything else
     * is read in the database, under lock.
     */
    public static function move(User $user, ?Household $household): void
    {
        DB::transaction(function () use ($user, $household) {
            // The row of the person, then accounts: the order of a handover, which reads the household
            // of who receives under the same lock. A joint account never ends up held outside its household.
            self::hold($user->id);
            $user->refresh();
            if ($user->household_id === $household?->id) {
                return;
            }
            // Read row by row, to hold each of them: a handover in progress ends before this is answered.
            if (DB::table('accounts')->where('owner_id', $user->id)->whereNotNull('household_id')->orderBy('id')->lockForUpdate()->pluck('id')->all() !== []) {
                throw new DomainException("Le foyer de {$user->username} ne peut pas être modifié pour le moment.");
            }

            // The households left and joined, held in the order of their identifiers before any line is: a key or a
            // split written by a member at the same moment comes before this change, or after it (SplitKey::hold()).
            $left = $user->household_id;
            DB::table('households')->whereIn('id', array_filter([$left, $household?->id]))->orderBy('id')->lock('for no key update')->pluck('id');
            if ($household !== null) {
                self::admit($household->id, $user->id);
            }

            $name = fn (?Household $any) => $any === null ? 'aucun foyer' : "« {$any->name} »";
            $details = $name($user->household).' → '.$name($household);

            // A person without household keeps their own copy of the initial categories (User::saved).
            $user->forceFill(['household_id' => $household?->id])->save();
            $user->unsetRelation('household');
            // Its last member gone, the household left takes back nobody else (admit()).
            if ($left !== null && ! DB::table('users')->where('household_id', $left)->exists()) {
                DB::table('households')->where('id', $left)->update(['vacated_by' => $user->id]);
            }
            self::settle($user);
            self::closeKey($left, SplitKeyReason::MemberLeft);
            self::closeKey($household?->id, SplitKeyReason::MemberJoined);

            AdminAction::record(AdminActionType::HouseholdChanged, $user, $details);
            if ($household !== null) {
                AdminAction::recordNewHouseholdMember($household, $user);
            }
        }, 3);
    }

    /**
     * Unties what the person can no longer reach, and carries the categories of their private lines
     * over to where they now are. Told by the state: nothing here knows which household was left.
     *
     * Locks, in an order that fits both ways a register is written at the same moment: the person;
     * their private accounts, shared — an import holds its account before any line, and comes
     * before or after —; lines by identifier; and only then is the day the recurring expenses of
     * these accounts were worked out written — a person who corrects a line holds the line before
     * its account (Transaction::saved), and comes before or after as well —; then transfers. Neither
     * waits for the other for ever. No joint account is written — not even that day: nothing
     * changes for those who read it.
     */
    public static function settle(User $user): void
    {
        DB::transaction(function () use ($user) {
            $person = self::hold($user->id);
            if ($person === null) {
                return;
            }
            $household = $person->household_id === null ? null : (int) $person->household_id;
            // Shared: whoever writes a line of these accounts goes on, whoever holds one of them whole ends first.
            $private = DB::table('accounts')->where('owner_id', $user->id)->whereNull('household_id')->orderBy('id')->lock('for key share')->pluck('id')->all();

            // Every line written below, locked at once and in order: the lines of the transfers the person declared,
            // and their private lines in a category they no longer see.
            DB::table('transactions')
                ->where(fn (Builder $line) => $line
                    ->whereIn('transfer_id', DB::table('transfers')->where('created_by', $user->id)->select('id'))
                    ->orWhere(fn (Builder $carried) => $carried->whereIn('account_id', $private)->whereIn('category_id', self::categoriesLeft($household)->select('id'))))
                ->orderBy('id')->lockForUpdate()->pluck('id');
            // Recurring expenses and alerts of the private accounts are read again: the category of their lines is about to
            // change. Written only now: a person who writes a line holds it before writing that day on its account.
            Detector::due($private);

            self::untieTransfers($user->id, $household);
            self::undoRefunds($user->id, $household, $private);
            self::carryCategories($user, $household, $private);
        });
    }

    /**
     * The transfers the person declared with a line on an account they no longer see (R-05, R-09):
     * such a transfer could be undone by nobody.
     *
     * - A hypothesis is dropped: it never locked anything, and its lines were ordinary all along.
     * - A certain transfer wholly out of reach is kept as it is and given to the holder of the
     *   account money left from (failing that, of its only line): a member of the household, who
     *   has the rights on both accounts.
     * - A certain transfer between an account the person still sees and one they do not is split in
     *   two transfers of one line. The part out of reach keeps the record — its identifier, its
     *   dates — and goes to the holder of its account, exactly as a transfer that never had another
     *   line: nothing tells the household that a private line existed. The line the person still
     *   sees gets a record of its own, certain — and removed — like the first.
     *
     * A line of a certain transfer stays a line of a certain transfer: how each line counts for each
     * reader (App\Finance\Flows) does not change. Removed transfers and removed lines are settled
     * like the others: each part comes back by whoever now holds it.
     */
    private static function untieTransfers(int $userId, ?int $household): void
    {
        $transfers = DB::table('transfers')->where('created_by', $userId)
            ->whereIn('id', DB::table('transactions')->whereNotNull('transfer_id')->whereIn('account_id', self::accountsOutOfReach($userId, $household)->select('id'))->select('transfer_id'))
            ->orderBy('id')->lockForUpdate()->get(['id', 'confirmed_at', 'removed_at', 'created_at', 'updated_at']);
        [$certain, $supposed] = $transfers->partition(fn (stdClass $transfer) => $transfer->confirmed_at !== null);

        // The database unties the lines of a record that goes: no line is written, no date of change moves.
        DB::table('transfers')->whereIn('id', $supposed->pluck('id')->all())->delete();
        if ($certain->isEmpty()) {
            return;
        }

        $legs = DB::table('transactions')->whereIn('transfer_id', $certain->pluck('id')->all())->orderBy('id')->get(['id', 'transfer_id', 'account_id', 'amount_cents']);
        $holders = self::accountsOutOfReach($userId, $household)->whereIn('id', $legs->pluck('account_id')->unique()->values()->all())->pluck('owner_id', 'id');

        foreach ($certain as $transfer) {
            [$gone, $kept] = $legs->where('transfer_id', $transfer->id)->values()->partition(fn (stdClass $leg) => $holders->has($leg->account_id));
            $leading = $gone->first(fn (stdClass $leg) => $leg->amount_cents < 0) ?? $gone->first();
            if ($leading === null) {
                continue;
            }
            if ($kept->isNotEmpty()) {
                $own = (new Transfer)->newUniqueId();   // random (AD-009): it tells nothing of the record it comes from
                DB::table('transfers')->insert([
                    'id' => $own, 'created_by' => $userId, 'confirmed_at' => $transfer->confirmed_at, 'removed_at' => $transfer->removed_at,
                    'created_at' => $transfer->created_at, 'updated_at' => $transfer->updated_at,
                ]);
                DB::table('transactions')->whereIn('id', $kept->pluck('id')->all())->update(['transfer_id' => $own]);
            }
            DB::table('transfers')->where('id', $transfer->id)->update(['created_by' => $holders->get($leading->account_id)]);
        }
    }

    /**
     * The health refunds that hold between a line of a private account of the person and a line they
     * no longer see (R-29): nobody sees both lines any more, so nobody could undo them, and the refund
     * would stay taken for ever. They are marked as undone — by nobody: the history says "when a
     * household changed" — and nothing is erased. The refund is free again for the person; nothing is
     * written on the other line nor on its follow-up, whose other readers never saw the relation.
     *
     * @param  list<string>  $private  the private accounts of the person
     */
    private static function undoRefunds(int $userId, ?int $household, array $private): void
    {
        $own = fn (): Builder => DB::table('transactions')->whereIn('account_id', $private)->select('id');
        $gone = fn (): Builder => DB::table('transactions')->whereIn('account_id', self::accountsOutOfReach($userId, $household)->select('id'))->select('id');
        $now = CarbonImmutable::now();

        DB::table('reimbursements')->whereNull('undone_at')
            ->where(fn (Builder $pair) => $pair
                ->where(fn (Builder $refunded) => $refunded->whereIn('refund_id', $own())->whereIn('expense_id', $gone()))
                ->orWhere(fn (Builder $paid) => $paid->whereIn('expense_id', $own())->whereIn('refund_id', $gone())))
            ->update(['undone_at' => $now, 'updated_at' => $now]);
    }

    /**
     * The categories of the private data of the person (R-17): what names a common category of a
     * household they are not in — their private lines, removed ones too, the versions of these lines,
     * the alerts of their private accounts, and the category their own sub-categories are under —
     * names from now on its equivalent where the person is.
     *
     * The equivalent is certain or is not: the category of the same entry of the initial nomenclature
     * (its code) among the common categories of the household joined, or among the private categories
     * of a person without household. A category without such an equivalent — one a household made for
     * itself — is copied for the person alone: same name, same kind, in service or not as it was,
     * under the equivalent of its own category. Two categories are never taken for one another because
     * they bear the same name.
     *
     * Only what is named is copied. No category of the household left is written, and none is made
     * common where the person arrives. Carrying a category over is no choice of category: where it
     * came from, its history and its author stay as they are, no version is added, and what was
     * chosen by hand goes on teaching (R-18). Health expenses stay health expenses (R-29).
     *
     * @param  list<string>  $private  the private accounts of the person
     */
    private static function carryCategories(User $user, ?int $household, array $private): void
    {
        $left = fn (): Builder => self::categoriesLeft($household)->select('id');
        $ofAlerts = DB::table('alerts')->whereIn('account_id', $private)->whereIn('category_id', $left())->distinct()->pluck('category_id');
        $named = collect([
            DB::table('transactions')->whereIn('account_id', $private)->whereIn('category_id', $left())->distinct()->pluck('category_id'),
            DB::table('transaction_versions')->whereIn('account_id', $private)->whereIn('category_id', $left())->distinct()->pluck('category_id'),
            $ofAlerts,
            DB::table('categories')->where('user_id', $user->id)->whereIn('parent_id', $left())->distinct()->pluck('parent_id'),
        ])->flatten()->unique()->values();
        if ($named->isEmpty()) {
            return;
        }

        if ($household === null) {
            Category::seedFor($user);   // already there after a change of household; made sure of when repairing
        }
        $byCode = DB::table('categories')->where($household === null ? 'user_id' : 'household_id', $household ?? $user->id)->whereNotNull('code')->pluck('id', 'code');
        $from = self::categoriesLeft($household)->whereIn('id', $named->all())->get()->keyBy('id');
        // A sub-category that is copied goes under the equivalent of its category, whether or not anything names that one.
        $from = $from->union(self::categoriesLeft($household)->whereIn('id', $from->pluck('parent_id')->filter()->unique()->values()->all())->get()->keyBy('id'));

        $equivalents = [];
        $carried = [];   // the equivalent of each category named, by its identifier
        $pairs = [];
        foreach ($named as $id) {
            $category = $from->get($id);
            if ($category === null) {
                continue;
            }
            $carried[$id] = self::equivalent($category, $from, $byCode, $user->id, $equivalents);
            $pairs[] = '('.DB::escape($id).'::uuid, '.DB::escape($carried[$id]).'::uuid)';
        }
        if ($carried === []) {
            return;
        }

        // One statement for each table, however many categories are named: how long a change of household takes must
        // tell as little as can be of what it carries over (AD-025, A2). The category alone: neither where it came
        // from, nor the day the line last changed, nor any version.
        $carry = fn (string $table, string $column): Builder => DB::table($table)
            ->join(DB::raw('(values '.implode(', ', $pairs).') as carried (id, equivalent)'), 'carried.id', '=', "{$table}.{$column}");
        $carry('transactions', 'category_id')->whereIn('transactions.account_id', $private)->updateFrom(['category_id' => DB::raw('carried.equivalent')]);
        $carry('transaction_versions', 'category_id')->whereIn('transaction_versions.account_id', $private)->updateFrom(['category_id' => DB::raw('carried.equivalent')]);
        $carry('categories', 'parent_id')->where('categories.user_id', $user->id)->updateFrom(['parent_id' => DB::raw('carried.equivalent')]);

        // Alerts one category at a time, in the same order, and only for the categories that alerts name. No alert is
        // written on these accounts meanwhile: whoever works them out holds the account whole (Detector::refresh()),
        // and waits for the shared lock this change holds on it (settle()).
        foreach ($carried as $id => $to) {
            if (! $ofAlerts->containsStrict($id)) {
                continue;
            }
            // An alert names its category in what tells it from any other: an alert a person answered is not raised
            // again under another name. Should one already stand there for the same month, this one keeps its own.
            DB::table('alerts')->whereIn('account_id', $private)->where('category_id', $id)
                ->whereNotExists(fn (Builder $taken) => $taken->from('alerts as other')->whereRaw('other.fingerprint = replace(alerts.fingerprint, ?, ?)', [$id, $to]))
                ->update(['category_id' => $to, 'fingerprint' => DB::raw('replace(fingerprint, '.DB::escape($id).', '.DB::escape($to).')')]);
            DB::table('alerts')->whereIn('account_id', $private)->where('category_id', $id)->update(['category_id' => $to]);
        }
    }

    /**
     * The category that stands for $category where the person is: the one of the same code there,
     * or else a private copy, made once, under the equivalent of the category it is under.
     *
     * @param  Collection<array-key, stdClass>  $from  the categories left that the data of the person names, and those they are under, by identifier
     * @param  Collection<array-key, mixed>  $byCode  where the person is: the identifier of the category of each code
     * @param  array<array-key, string>  $known  what was already answered, by identifier of the category left
     */
    private static function equivalent(stdClass $category, Collection $from, Collection $byCode, int $userId, array &$known): string
    {
        if (isset($known[$category->id])) {
            return $known[$category->id];
        }
        if ($category->code !== null && $byCode->has($category->code)) {
            return $known[$category->id] = (string) $byCode->get($category->code);
        }

        $parent = $category->parent_id === null ? null : $from->get($category->parent_id);
        $now = CarbonImmutable::now();
        $copy = (new Category)->newUniqueId();
        DB::table('categories')->insert([
            'id' => $copy, 'household_id' => null, 'user_id' => $userId,
            'parent_id' => $parent === null ? $category->parent_id : self::equivalent($parent, $from, $byCode, $userId, $known),
            'kind' => $category->kind, 'name' => $category->name, 'code' => $category->code, 'archived_at' => $category->archived_at,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $known[$category->id] = $copy;
    }

    /**
     * A person is created straight into a household: an arrival like any other — for its key (AD-024,
     * D4), and for a household its last member left, which refuses them (admit()). Called in the
     * database transaction that creates the person, which a refusal undoes whole; the household is
     * held as a change of household holds it, so that a key written by a member at the same moment
     * comes before — and is closed — or after, and then lists the newcomer. Nothing is returned or said.
     */
    public static function arrived(Household $household, User $user): void
    {
        DB::table('households')->where('id', $household->id)->lock('for no key update')->value('id');
        self::admit($household->id, $user->id);
        self::closeKey($household->id, SplitKeyReason::MemberJoined);
    }

    /**
     * A household its last member left takes back that person alone (AD-024, A3; DF-016). What is
     * common to it stayed with it — assets valued by hand, keys, the names of who shared what —
     * and would be read by the first person an administrator put there, with nobody left to be told.
     *
     * The refusal is told by who belongs where, which the administrator knows already, and never by
     * what the household holds: the same answer, word for word, whether it has assets, keys,
     * categories of its own or nothing at all. A household nobody ever left empty — a new one, or
     * one emptied before this rule — takes anybody.
     *
     * Called with the household held. A refusal leaves nothing written: a change of household has
     * written nothing yet, and the creation of a person is undone whole by its transaction. Whoever
     * does arrive finds a household that is no longer left by anybody.
     */
    private static function admit(int $household, int $userId): void
    {
        $vacatedBy = DB::table('households')->where('id', $household)->value('vacated_by');
        if ($vacatedBy === null) {
            return;
        }
        if ((int) $vacatedBy !== $userId && ! DB::table('users')->where('household_id', $household)->where('id', '!=', $userId)->exists()) {
            throw new DomainException(self::VACATED);
        }
        DB::table('households')->where('id', $household)->update(['vacated_by' => null]);
    }

    /**
     * The key by which a household splits its common expenses lists its members: when one arrives or
     * leaves, the key in force that day is closed from that day on (AD-024, D4). An entry without
     * any share is added to the keys of the household, dated today, by nobody: the lines booked from
     * today on are unsplit until a member defines a key again. A key defined for today itself is
     * replaced by it, and stays readable as every replaced key does.
     *
     * Nothing else is written: the keys of the past keep their members and their shares — those of
     * the person who leaves as well —, and no part of any line is shared out again. A household
     * without a key in force — none yet, or one already closed — is left as it is.
     */
    private static function closeKey(?int $household, SplitKeyReason $reason): void
    {
        if ($household === null) {
            return;
        }
        $today = CarbonImmutable::today()->toDateString();
        $now = CarbonImmutable::now();
        $inForce = DB::table('split_keys')->where('household_id', $household)->whereNull('replaced_at')->where('starts_on', '<=', $today)
            ->orderByDesc('starts_on')->first(['id', 'starts_on', 'reason']);
        if ($inForce === null || $inForce->reason !== SplitKeyReason::Defined->value) {
            return;
        }

        // One entry stands for a day: the key of today, if there is one, makes way.
        DB::table('split_keys')->where('id', $inForce->id)->where('starts_on', $today)->update(['replaced_at' => $now]);
        DB::table('split_keys')->insert([
            'id' => (new SplitKey)->newUniqueId(), 'household_id' => $household, 'starts_on' => $today, 'reason' => $reason->value, 'created_at' => $now,
        ]);
    }

    /**
     * Takes the row of the person for the length of the database transaction: a change of household
     * and a handover of a joint account to that person follow each other. A lock that lets the
     * references to the row be checked, so that what the person writes meanwhile does not wait.
     */
    private static function hold(int $userId): ?stdClass
    {
        return DB::table('users')->where('id', $userId)->lock('for no key update')->first(['id', 'household_id']);
    }

    /**
     * The accounts the person does not see (R-09): neither theirs, nor joint accounts of their household.
     */
    private static function accountsOutOfReach(int $userId, ?int $household): Builder
    {
        return DB::table('accounts')->where('owner_id', '!=', $userId)
            ->when($household !== null, fn (Builder $accounts) => $accounts
                ->where(fn (Builder $other) => $other->whereNull('household_id')->orWhere('household_id', '!=', $household)));
    }

    /**
     * The common categories of the households the person is not in: what their private data may
     * still name after a change of household. A private category of somebody else is never one of them.
     */
    private static function categoriesLeft(?int $household): Builder
    {
        return DB::table('categories')->whereNotNull('household_id')
            ->when($household !== null, fn (Builder $categories) => $categories->where('household_id', '!=', $household));
    }
}
