<?php

namespace App\Livewire;

use App\Enums\TransactionKind;
use App\Models\Transaction;
use App\Models\Transfer;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Transfers between existing lines (AD-012; docs/FINANCE.md R-05, R-06): the suspected transfers
 * of the reader, to confirm or to dismiss; tying one line to its other half, or declaring that
 * the other half is in an account that is not tracked; completing a transfer that has one line.
 *
 * Everything shown is the reader's own: transfers they declared, lines of accounts they see.
 * Every rule is in App\Models\Transfer.
 */
#[Layout('components.layout')]
class Transfers extends Component
{
    /** How far apart the two lines of one transfer may be dated, when the user looks for the other half. */
    private const DAYS = 31;

    /** The line the reader wants to tie to a transfer, coming from the register. */
    #[Url(as: 'ligne')]
    public string $line = '';

    public ?string $notice = null;

    /** A suspected transfer becomes certain: its lines stop counting as income and expense. */
    public function confirm(string $id): void
    {
        $this->attempt(fn () => Transfer::findOrNotFound($id)->confirm(), 'Virement confirmé : ses lignes ne comptent plus comme un revenu et une dépense.');
    }

    /** Not a transfer, or no longer one: the lines stay, as ordinary lines. */
    public function dissolve(string $id): void
    {
        $this->attempt(fn () => Transfer::findOrNotFound($id)->dissolve(), 'Lien retiré : ces lignes restent des opérations ordinaires.');
    }

    /** Ties the chosen line and another one as the two halves of a certain transfer. */
    public function link(string $otherId): void
    {
        $this->attempt(fn () => Transfer::link($this->chosen(), Transaction::findOrNotFound($otherId), confirmed: true), 'Virement enregistré entre ces deux lignes.');
        $this->line = '';
    }

    /** The other half is in an account that is not tracked here. */
    public function single(): void
    {
        $this->attempt(fn () => Transfer::ofSingleLeg($this->chosen(), confirmed: true), 'Virement enregistré : cette ligne ne compte plus comme un revenu ou une dépense.');
        $this->line = '';
    }

    /** The missing half of a one-line transfer has arrived. */
    public function complete(string $id, string $otherId): void
    {
        $this->attempt(fn () => Transfer::findOrNotFound($id)->complete(Transaction::findOrNotFound($otherId)), 'Virement complété : il a maintenant ses deux lignes.');
    }

    public function render(): View
    {
        $mine = Transfer::query()->whereNull('removed_at')->with('transactions.account')->orderBy('created_at')->get();
        $chosen = Str::isUuid($this->line)
            ? Transaction::query()->where('kind', TransactionKind::Ordinary)->whereNull('transfer_id')->where('amount_cents', '!=', 0)->with('account')->find($this->line)
            : null;
        $single = $mine->filter(fn (Transfer $transfer) => $transfer->isConfirmed() && $transfer->transactions->count() === 1)->values();

        return view('livewire.transfers', [
            'suspected' => $mine->reject->isConfirmed()->filter(fn (Transfer $transfer) => $transfer->transactions->isNotEmpty())->values(),
            'single' => $single,
            'halves' => $single->mapWithKeys(fn (Transfer $transfer) => [$transfer->id => $this->otherHalves($transfer->transactions[0])]),
            'chosen' => $chosen,
            'candidates' => $chosen === null ? new Collection : $this->otherHalves($chosen),
        ]);
    }

    /**
     * The free lines that could be the other half of this one: another account the reader sees,
     * the opposite amount, a nearby date. Nothing here tells that a hidden line exists.
     *
     * @return Collection<int, Transaction>
     */
    private function otherHalves(Transaction $line): Collection
    {
        return Transaction::query()->where('kind', TransactionKind::Ordinary)->whereNull('transfer_id')
            ->where('account_id', '!=', $line->account_id)->where('amount_cents', -$line->amount_cents)
            ->whereBetween('booked_on', [$line->booked_on->subDays(self::DAYS), $line->booked_on->addDays(self::DAYS)])
            ->with('account')->orderBy('booked_on')->orderBy('id')->limit(20)->get();
    }

    private function chosen(): Transaction
    {
        return Transaction::findOrNotFound($this->line);
    }

    private function attempt(callable $change, string $done): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        try {
            $change();
            $this->notice = $done;
        } catch (DomainException $refusal) {
            $this->addError('transfers', $refusal->getMessage());
        }
    }
}
