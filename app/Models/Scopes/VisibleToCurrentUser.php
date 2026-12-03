<?php

namespace App\Models\Scopes;

use App\Models\Account;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Category;
use App\Models\HealthFollowup;
use App\Models\Import;
use App\Models\ImportProfile;
use App\Models\ImportRow;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\LoanObservation;
use App\Models\Recurrence;
use App\Models\Reimbursement;
use App\Models\SplitKey;
use App\Models\SplitKeyShare;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\TransactionSplitShare;
use App\Models\TransactionVersion;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * The single place where financial data is filtered by access rights (INV-18).
 *
 * A user sees the accounts they own and the joint accounts of their household, and nothing else:
 * no other private account, whatever their role. Without an authenticated user, nothing is visible.
 * Transactions follow the visibility of their account. A transfer record is visible to the person
 * who declared it, and to nobody else: what others may know about a line they see is only how it
 * counts (App\Finance\Flows), never which transfer it belongs to nor what its other line is.
 * A category is visible to its owner when private, to the members of its household when common.
 * A recurring expense and an alert follow the account they belong to.
 * A health refund set against an expense is visible to whoever sees both lines, and to nobody else;
 * what is said of the health follow-up of a line follows that line.
 * A loan belongs to the account its instalments are paid from; its instalments, and what its lender
 * said was left to repay, follow it.
 * An asset valued by hand is visible to its holder when private, to the members of its household when
 * common; its valuations follow it.
 * The keys by which a household splits its common expenses are visible to its members of the moment;
 * the split a person gave one line follows that line. Their shares follow them.
 */
class VisibleToCurrentUser implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            $builder->whereRaw('1 = 0');

            return;
        }

        match (true) {
            $model instanceof Account => $this->visibleAccounts($builder, $model, $user),
            // A line, and each earlier state of a line, follows the account it is (or was) on.
            $model instanceof Transaction, $model instanceof TransactionVersion => $builder->whereIn($model->qualifyColumn('account_id'), Account::query()->select('id')),
            $model instanceof Transfer => $builder->where($model->qualifyColumn('created_by'), $user->id),
            // A confirmed or cancelled import is part of the history of its account. A draft holds a
            // file and choices in progress: it is its author's alone.
            $model instanceof Import => $builder->whereIn($model->qualifyColumn('account_id'), Account::query()->select('id'))
                ->where(fn (Builder $import) => $import
                    ->where($model->qualifyColumn('status'), '!=', 'draft')
                    ->orWhere($model->qualifyColumn('user_id'), $user->id)),
            $model instanceof ImportRow => $builder->whereIn($model->qualifyColumn('import_id'), Import::query()->select('id')),
            $model instanceof ImportProfile => $builder->where($model->qualifyColumn('user_id'), $user->id),
            // A recurring expense and an alert belong to an account, and are worked out from its lines alone (R-22, R-26).
            $model instanceof Recurrence, $model instanceof Alert => $builder->whereIn($model->qualifyColumn('account_id'), Account::query()->select('id')),
            // A health refund set against an expense: seen by whoever sees both lines — both accounts — and by
            // nobody else (AD-022). A removed line is still a line of its account: the relation is kept, and shown.
            $model instanceof Reimbursement => $builder
                ->whereIn($model->qualifyColumn('expense_id'), Transaction::withTrashed()->select('transactions.id'))
                ->whereIn($model->qualifyColumn('refund_id'), Transaction::withTrashed()->select('transactions.id')),
            // What a person said of the health follow-up of a line follows that line.
            $model instanceof HealthFollowup => $builder->whereIn($model->qualifyColumn('transaction_id'), Transaction::withTrashed()->select('transactions.id')),
            // A loan belongs to the account its instalments are paid from: who sees the account sees the loan, its
            // schedule, what pays it and what was observed of it, and nobody else — whatever their role (AD-022, AD-024).
            $model instanceof Loan => $builder->whereIn($model->qualifyColumn('account_id'), Account::query()->select('id')),
            $model instanceof LoanInstalment, $model instanceof LoanObservation => $builder->whereIn($model->qualifyColumn('loan_id'), Loan::query()->select('id')),
            // One's own private categories, and the common ones of one's household (R-17).
            $model instanceof Category => $builder->where(fn (Builder $category) => $category
                ->where($model->qualifyColumn('user_id'), $user->id)
                ->when($user->household_id !== null, fn (Builder $common) => $common->orWhere($model->qualifyColumn('household_id'), $user->household_id))),
            // An asset valued by hand: its holder alone when it is private, the members of its household of the
            // moment when it is common — a former member no longer, a new one from the first day (AD-024).
            $model instanceof Asset => $builder->where(fn (Builder $asset) => $asset
                ->where($model->qualifyColumn('user_id'), $user->id)
                ->when($user->household_id !== null, fn (Builder $common) => $common->orWhere($model->qualifyColumn('household_id'), $user->household_id))),
            $model instanceof AssetValuation => $builder->whereIn($model->qualifyColumn('asset_id'), Asset::query()->select('id')),
            // The keys by which a household splits its common expenses: its members of the moment — a former member
            // no longer, a new one from the first day, past keys included — and nobody without a household (AD-024, A3 and D).
            $model instanceof SplitKey => $user->household_id === null
                ? $builder->whereRaw('1 = 0')
                : $builder->where($model->qualifyColumn('household_id'), $user->household_id),
            $model instanceof SplitKeyShare => $builder->whereIn($model->qualifyColumn('split_key_id'), SplitKey::query()->select('id')),
            // The split a person gave one line follows that line, removed or not: seen by whoever sees its account.
            $model instanceof TransactionSplit => $builder->whereIn($model->qualifyColumn('transaction_id'), Transaction::withTrashed()->select('transactions.id')),
            $model instanceof TransactionSplitShare => $builder->whereIn($model->qualifyColumn('transaction_split_id'), TransactionSplit::query()->select('id')),
            default => $builder->whereRaw('1 = 0'), // any other model: nothing is visible
        };
    }

    /**
     * @param  Builder<covariant Model>  $builder
     */
    private function visibleAccounts(Builder $builder, Account $model, User $user): void
    {
        $builder->where(function (Builder $query) use ($user, $model) {
            $query->where($model->qualifyColumn('owner_id'), $user->id);

            if ($user->household_id !== null) {
                $query->orWhere($model->qualifyColumn('household_id'), $user->household_id);
            }
        });
    }
}
