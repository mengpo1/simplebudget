<?php

namespace App\Models\Scopes;

use App\Models\Account;
use App\Models\Transaction;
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
 * Transactions and transfers follow the visibility of their account.
 */
class VisibleToCurrentUser implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        match (true) {
            $model instanceof Account => $this->visibleAccounts($builder, $model),
            $model instanceof Transaction => $builder->whereIn($model->qualifyColumn('account_id'), Account::query()->select('id')),
            $model instanceof Transfer => $builder->whereHas('transactions'),
            default => $builder->whereRaw('1 = 0'), // any other model: nothing is visible
        };
    }

    /**
     * @param  Builder<covariant Model>  $builder
     */
    private function visibleAccounts(Builder $builder, Account $model): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where(function (Builder $query) use ($user, $model) {
            $query->where($model->qualifyColumn('owner_id'), $user->id);

            if ($user->household_id !== null) {
                $query->orWhere($model->qualifyColumn('household_id'), $user->household_id);
            }
        });
    }
}
