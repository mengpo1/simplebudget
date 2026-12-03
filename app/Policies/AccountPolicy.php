<?php

namespace App\Policies;

use App\Models\Account;
use App\Models\User;

/**
 * Server-side authorisation on accounts. Being an administrator changes nothing here.
 */
class AccountPolicy
{
    /**
     * The owner, and for a joint account the members of its household.
     */
    public function view(User $user, Account $account): bool
    {
        return $account->owner_id === $user->id
            || ($account->household_id !== null && $account->household_id === $user->household_id);
    }

    /**
     * Recording or changing transactions: same people as viewing.
     */
    public function update(User $user, Account $account): bool
    {
        return $this->view($user, $account);
    }

    /**
     * Only the owner changes the account itself, archives it or brings it back (AD-010) — and, for a
     * joint account, hands it over to another member of the household, who then is the owner (AD-024).
     */
    public function manage(User $user, Account $account): bool
    {
        return $account->owner_id === $user->id;
    }
}
