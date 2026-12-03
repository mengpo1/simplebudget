<?php

use App\Households\Transition;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LOT-07: what earlier changes of household left out of reach is settled (AD-024, A1 and A4).
 *
 * Incremental (AD-014): no table and no column is added, and no line of the register is created,
 * removed or changed. Until now a person who changed household kept, unreachable for everybody,
 * the transfers and the health refunds that tied one of their private accounts to a joint account
 * they no longer saw, and their private lines read as uncategorised when they named a common
 * category of the household left. The rule that from now on runs with every change of household
 * (App\Households\Transition) is applied here once to each person: told by the state it finds, it
 * changes nothing where nothing is out of reach, and nothing when run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A health refund undone by a change of household is undone by nobody: only the reverse still holds —
        // nobody is named for undoing a relation that holds. (Dropped under both names: undoing this migration
        // leaves the new rule in place, see down().)
        DB::statement('alter table reimbursements drop constraint if exists reimbursements_undoing_has_an_author');
        DB::statement('alter table reimbursements drop constraint if exists reimbursements_author_of_undoing_undid');
        DB::statement('alter table reimbursements add constraint reimbursements_author_of_undoing_undid check (undone_by is null or undone_at is not null)');

        User::query()->orderBy('id')->get()->each(fn (User $user) => Transition::settle($user));
    }

    /**
     * Nothing: what was settled stays settled — a transfer split in two, a refund set free and a
     * category carried over are not tied back to what nobody could reach —, and the earlier rule on
     * who undid a relation would refuse the relations undone since by a change of household.
     */
    public function down(): void {}
};
