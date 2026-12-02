<?php

namespace App\Livewire\Concerns;

use App\Models\Account;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * The perimeter of a synthesis: the accounts ticked among those the reader sees, or all of them
 * when none is ticked (docs/FINANCE.md R-10). An identifier of an account the reader does not see
 * is one of nothing: it adds nothing, and tells nothing.
 */
trait ChoosesAccounts
{
    /** The accounts ticked, as identifiers separated by commas — the form the register reads too. */
    #[Url(as: 'comptes')]
    public string $accounts = '';

    /**
     * Choices come from the address: text that is not valid UTF-8 names nothing, and is dropped.
     */
    protected function dropInvalidText(string ...$properties): void
    {
        foreach ($properties as $property) {
            if (! mb_check_encoding($this->{$property}, 'UTF-8')) {
                $this->{$property} = '';
            }
        }
    }

    public function toggleAccount(string $id): void
    {
        $ticked = $this->ticked();
        $this->accounts = implode(',', in_array($id, $ticked, true) ? array_diff($ticked, [$id]) : [...$ticked, $id]);
    }

    /**
     * @return list<string>
     */
    protected function ticked(): array
    {
        return array_values(array_filter(explode(',', $this->accounts), fn (string $id) => Str::isUuid($id)));
    }

    /**
     * @param  Collection<int, Account>  $visible  every account the reader sees
     * @return Collection<int, Account>|null the ticked ones among them; null when none is, which means all
     */
    protected function perimeter(Collection $visible): ?Collection
    {
        $chosen = $visible->whereIn('id', $this->ticked())->values();

        return $chosen->isEmpty() ? null : $chosen;
    }
}
