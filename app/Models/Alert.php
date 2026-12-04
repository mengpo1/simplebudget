<?php

namespace App\Models;

use App\Enums\AlertState;
use App\Enums\AlertType;
use App\Enums\Frequency;
use App\Finance\Analysis;
use App\Finance\Money;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Something the detection found on one account, for a person who sees that account to check
 * (docs/FINANCE.md R-26): a recurring expense, a subscription, a price that went up, a payment or a
 * month of a category out of the ordinary. It stays inside the application (DF-023): no mail, no
 * message, no outside service.
 *
 * It belongs to its account: who sees the account sees it, and nobody else; it is worked out from
 * the lines of that account alone. Its fingerprint names the fact it is about, so that the same
 * fact never makes two alerts, whatever is imported or worked out again.
 *
 * @property string $id
 * @property string $account_id
 * @property AlertType $type
 * @property string $fingerprint
 * @property string|null $recurrence_id
 * @property string|null $transaction_id
 * @property string|null $category_id
 * @property CarbonImmutable $occurred_on
 * @property int $amount_cents
 * @property array<string, mixed> $details
 * @property AlertState $state
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Alert extends Model
{
    use IdentifiedByUuid;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'state' => AlertState::class,
            'details' => 'array',
            'occurred_on' => 'immutable_date',
            'amount_cents' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Recurrence, $this>
     */
    public function recurrence(): BelongsTo
    {
        return $this->belongsTo(Recurrence::class);
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The alerts that still stand: one about a line that was removed, or moved to another account,
     * is not shown while the line is away — it comes back with the line.
     *
     * The line is looked up by its key, among the lines the reader sees: asked as "one of the lines
     * of the account", the database read every line of the account for each alert — on every page,
     * since the layout counts the alerts that wait (LOT-08, T7).
     *
     * @param  Builder<Alert>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->where(fn (Builder $alert) => $alert
            ->whereNull($this->qualifyColumn('transaction_id'))
            ->orWhereExists(Transaction::query()->select('transactions.id')
                ->whereColumn('transactions.id', $this->qualifyColumn('transaction_id'))
                ->whereColumn('transactions.account_id', $this->qualifyColumn('account_id'))));
    }

    /**
     * What was found, in a sentence, with the figures it was compared with: a question for a person
     * to answer, never a certainty — and never a word about fraud or error.
     */
    public function explanation(): string
    {
        $details = $this->details;
        $money = fn (string $key): string => Money::format((int) ($details[$key] ?? 0));
        $paid = Money::format(abs($this->amount_cents));
        $on = $this->occurred_on->format('d/m/Y');

        return match ($this->type) {
            AlertType::Recurrence, AlertType::Subscription => '« '.($details['name'] ?? '').' » revient à une fréquence '
                .(Frequency::tryFrom((string) ($details['frequency'] ?? ''))?->label() ?? 'régulière').' : '.(int) ($details['payments'] ?? 0)
                ." paiements de suite, le dernier de {$paid} le {$on}. Montants ".(($details['steady'] ?? false) ? 'à peu près constants' : 'variables').'. À confirmer ou à refuser.',
            AlertType::PriceIncrease => '« '.($details['name'] ?? '').' » : '.$money('to').' le '.$on.' au lieu de '.$money('from').', soit '
                .Money::format((int) ($details['to'] ?? 0) - (int) ($details['from'] ?? 0)).' de plus ('
                .Analysis::percent(Analysis::variation((int) ($details['from'] ?? 0), (int) ($details['to'] ?? 0))).') ; en équivalent, '
                .$money('monthly').' de plus par mois et '.$money('yearly').' par an. Une hausse de tarif possible, à vérifier : ce peut être un paiement groupé ou une régularisation.',
            AlertType::UnusualPayment => "{$paid} le {$on} : plus que chacun des ".(int) ($details['count'] ?? 0).' paiements précédents de ce libellé (au plus '
                .$money('highest').') et au moins le double de leur médiane ('.$money('median').'). Inhabituel ne veut pas dire anormal : à vérifier.',
            AlertType::CategoryIncrease => "{$paid} dépensés sur ce compte dans cette catégorie en "
                .CarbonImmutable::parse(($details['month'] ?? $this->occurred_on->format('Y-m')).'-01')->locale('fr')->translatedFormat('F Y')
                .' : la médiane des '.(int) ($details['months'] ?? 0).' mois précédents où elle a servi est de '.$money('median').'. Dépenses exceptionnelles non comptées.',
        };
    }

    /**
     * What a person made of it; the decision keeps its author and its moment.
     */
    public function decide(AlertState $state): void
    {
        $author = Auth::user();
        $this->state = $state;
        $this->decided_by = $state === AlertState::Open || ! $author instanceof User ? null : $author->id;
        $this->decided_at = $state === AlertState::Open ? null : CarbonImmutable::now();
        $this->save();
    }
}
