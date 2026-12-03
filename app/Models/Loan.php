<?php

namespace App\Models;

use App\Enums\Frequency;
use App\Finance\Money;
use App\Loans\Amortisation;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Recurring\Patterns;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A loan and its repayment schedule (REQ-20, AD-022).
 *
 * The whole instalment stays what the bank took: one line of the register, an expense counted once.
 * Nothing here changes how a line counts, and no total of App\Finance reads a loan. What a loan adds
 * is specialised information carried by its schedule — for each instalment, the part that repays
 * the principal, the interest, the insurance and the fees: no split of the line between categories
 * (DF-001). And a loan never makes a line: an instalment is not a transaction, it may be due on a
 * day to come, and it is paid only by a real payment — a line that is already in the register, set
 * against it by a person (match()).
 *
 * It belongs to the account its instalments are paid from: who sees the account sees it, and nobody
 * else (VisibleToCurrentUser). Every change — of its terms, of its schedule, of what pays an
 * instalment, of what its lender said was left to repay — keeps its author and its moment, readable
 * by the readers of the account.
 *
 * The schedule worked out here is an estimate (App\Loans\Amortisation), never the schedule of the
 * bank: the one of the lender is imported or entered by hand, and followed as it is.
 *
 * @phpstan-type Terms array{name: string, lender: ?string, principal_cents: int, started_on: string, rate_milli_percent: int, instalments: int, frequency: string, payment_cents: ?int, insurance_cents: int, fees_cents: int, first_due_on: string, followed_from: ?string}
 * @phpstan-type Part array{due_on: string, principal: int, interest: int, insurance: int, fees: int, balance: int}
 *
 * @property string $id
 * @property string $account_id
 * @property string $name
 * @property string|null $lender
 * @property int $principal_cents
 * @property CarbonImmutable $started_on
 * @property int $rate_milli_percent thousandths of a percent a year: 3,45 % = 3450
 * @property int $instalments how many instalments the loan was taken for
 * @property Frequency $frequency
 * @property int $payment_cents one instalment, principal and interest, without insurance
 * @property bool $payment_given true when the figure of the lender was typed in, false when it was worked out
 * @property int $insurance_cents for each instalment
 * @property int $fees_cents arrangement fees, paid once: no part of the schedule
 * @property CarbonImmutable $first_due_on
 * @property CarbonImmutable|null $followed_from instalments due before this day are deemed paid, before the follow-up
 * @property CarbonImmutable|null $ended_on
 * @property list<array{at: string, by: ?int, name: ?string, action: string}> $history
 */
#[Fillable(['name', 'lender', 'principal_cents', 'started_on', 'rate_milli_percent', 'instalments', 'frequency', 'insurance_cents', 'fees_cents', 'first_due_on', 'followed_from'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Loan extends Model
{
    use IdentifiedByUuid;

    /** No amount of a loan goes beyond 100 000 000 000,00: every sum over a schedule stays a whole number. */
    public const MAX_CENTS = 10_000_000_000_000;

    /** 100 % a year, in thousandths of a percent. */
    public const MAX_RATE = 100000;

    public const MAX_INSTALMENTS = 600;

    /** A payment set against an instalment follows it to the instalment of a new schedule due this many days away at most. */
    public const KEPT_WITHIN_DAYS = 15;

    public const FREQUENCIES = [Frequency::Monthly, Frequency::Quarterly, Frequency::HalfYearly, Frequency::Yearly];

    /** The same answer whether a loan, an instalment, an observation or a line is unknown or out of reach of the person acting. */
    public const NOT_FOUND = 'Ce crédit, cette échéance, ce constat ou cette opération n’existe pas, ou ne vous est pas accessible.';

    private const MATCHED_AFTER = 'Une échéance suivante est déjà rapprochée d’un paiement : détachez-la d’abord, l’échéancier ne se refait pas sous un paiement.';

    private const CHANGES = [
        'name' => 'nom', 'lender' => 'prêteur', 'principal_cents' => 'capital emprunté', 'started_on' => 'date du prêt', 'rate_milli_percent' => 'taux',
        'instalments' => 'durée', 'frequency' => 'périodicité', 'payment_cents' => 'échéance', 'payment_given' => 'échéance', 'insurance_cents' => 'assurance', 'fees_cents' => 'frais de dossier',
        'first_due_on' => 'première échéance', 'followed_from' => 'début du suivi',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['history' => '[]'];

    protected static function booted(): void
    {
        static::saving(function (Loan $loan) {
            if ($loan->exists && $loan->isDirty('account_id')) {
                throw new DomainException('Un crédit garde son compte de prélèvement.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'principal_cents' => 'integer',
            'started_on' => 'immutable_date',
            'rate_milli_percent' => 'integer',
            'instalments' => 'integer',
            'frequency' => Frequency::class,
            'payment_cents' => 'integer',
            'payment_given' => 'boolean',
            'insurance_cents' => 'integer',
            'fees_cents' => 'integer',
            'first_due_on' => 'immutable_date',
            'followed_from' => 'immutable_date',
            'ended_on' => 'immutable_date',
            'history' => 'array',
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
     * Its instalments, in the order they are due.
     *
     * @return HasMany<LoanInstalment, $this>
     */
    public function schedule(): HasMany
    {
        return $this->hasMany(LoanInstalment::class)->orderBy('loan_instalments.number');
    }

    /**
     * What its lender said was left to repay, at the end of the days a person entered: oldest first.
     *
     * @return HasMany<LoanObservation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(LoanObservation::class)->orderBy('loan_observations.observed_on');
    }

    /**
     * The lines of the register that may pay an instalment of this loan, as the current user sees
     * them: lines of its account, ordinary — neither an adjustment nor a line of a confirmed
     * transfer —, of money going out, that count (dated today or before: a line dated after today
     * pays nothing before its day, AD-022). The one rule of what a payment is: match() refuses any
     * other line, and a line that stops answering it — removed, moved to another account, changed
     * into something else — pays nothing while that lasts, without anything being written.
     *
     * @return Builder<Transaction>
     */
    public function payable(): Builder
    {
        return Transaction::query()->effective()->ordinary()
            ->where('transactions.account_id', $this->account_id)
            ->where('transactions.amount_cents', '<', 0);
    }

    /**
     * A person enters a loan on an account they may write on. Its schedule is worked out at once,
     * from its terms: an estimate, until the schedule of the lender is imported or entered.
     *
     * @param  Terms  $terms
     */
    public static function open(Account $account, array $terms): self
    {
        return DB::transaction(function () use ($account, $terms) {
            // Through the visibility filter: an account the current user does not see does not exist for them.
            $account = Account::query()->find($account->id);
            if ($account === null) {
                throw new DomainException(self::NOT_FOUND);
            }
            Gate::authorize('update', $account);
            // Said to whoever sees the account only: an archived account takes no new loan, as it takes no new line.
            if ($account->isArchived()) {
                throw new DomainException('Un compte archivé ne reçoit pas de nouveau crédit : remettez-le en service, ou choisissez un compte en service.');
            }

            $loan = new self;
            $loan->account_id = $account->id;
            $loan->take($terms);
            $loan->remember('crédit créé');
            $loan->save();
            $count = $loan->extend(null);
            $loan->remember("échéancier calculé : {$count} échéance(s)");
            $loan->save();

            return $loan;
        });
    }

    /**
     * Its terms, corrected by a person. Nothing of its schedule is worked out again without being
     * asked for (recalculate()): a schedule imported or corrected by hand is never replaced in silence.
     *
     * @param  Terms  $terms
     */
    public function amend(array $terms): void
    {
        $this->changing(function () use ($terms) {
            $this->take($terms);
            // What was observed of the loan stays within it: the day it was taken never comes after an observation.
            $first = $this->isDirty('started_on') ? $this->observations()->first() : null;
            if ($first !== null && $first->observed_on->lt($this->started_on)) {
                throw new DomainException('La date du prêt ne suit pas un constat déjà saisi ('.$first->observed_on->format('d/m/Y').') : corrigez ou retirez d’abord ce constat.');
            }
            if ($this->isDirty()) {
                $this->remember('crédit modifié : '.implode(', ', array_unique(array_intersect_key(self::CHANGES, $this->getDirty()))));
                $this->save();
            }
        });
    }

    /**
     * The one way a schedule is worked out again: every instalment after the one given — or all of
     * them, when none is given — is replaced by what the terms of the loan give from what is left to
     * repay at that point: its rate, its instalment, the due dates of its calendar, until nothing is
     * left or the term of the loan, whose instalment repays the rest. Refused while a payment is set
     * against an instalment that would be replaced.
     *
     * @return int how many instalments were worked out
     */
    public function recalculate(?LoanInstalment $after = null): int
    {
        return $this->changing(function () use ($after) {
            $kept = $after === null ? null : $this->own($after);
            $count = $this->extend($kept);
            $this->remember($kept === null ? "échéancier recalculé en entier : {$count} échéance(s)" : "suite recalculée après l’échéance n° {$kept->number} : {$count} échéance(s)");
            $this->save();

            return $count;
        });
    }

    /**
     * A person corrects one instalment — its day and its four parts — so that it tells what the
     * lender charged. What is left to repay after it and after each following one is worked out
     * again by plain subtraction; nothing else of the following instalments changes (recalculate()
     * does that, on request). No line of the register is touched.
     */
    public function correct(LoanInstalment $instalment, CarbonImmutable $dueOn, int $principal, int $interest, int $insurance, int $fees): void
    {
        $this->changing(function () use ($instalment, $dueOn, $principal, $interest, $insurance, $fees) {
            $own = $this->own($instalment);
            $schedule = $this->schedule()->get();
            $earlier = $schedule->last(fn (LoanInstalment $other) => $other->number < $own->number);
            $later = $schedule->first(fn (LoanInstalment $other) => $other->number > $own->number);
            $before = $earlier === null ? $this->principal_cents : $earlier->balance_after_cents;

            foreach ([$principal, $interest, $insurance, $fees] as $part) {
                if ($part < 0 || $part > self::MAX_CENTS) {
                    throw new DomainException('Chaque part d’une échéance est positive ou nulle, et de '.Money::format(self::MAX_CENTS).' au plus.');
                }
            }
            if ($principal > $before) {
                throw new DomainException('Le capital remboursé par une échéance ne dépasse pas le capital restant dû avant elle ('.Money::format($before).').');
            }
            if (($earlier !== null && $dueOn->lt($earlier->due_on)) || ($later !== null && $dueOn->gt($later->due_on))) {
                throw new DomainException('La date d’une échéance reste entre celle de l’échéance précédente et celle de la suivante.');
            }

            $own->forceFill([
                'due_on' => $dueOn->toDateString(), 'principal_cents' => $principal, 'interest_cents' => $interest,
                'insurance_cents' => $insurance, 'fees_cents' => $fees, 'source' => 'manual',
            ]);
            // By plain subtraction from here on; never below zero: a schedule that repays more than was borrowed is said (Overview).
            foreach ($schedule->filter(fn (LoanInstalment $other) => $other->number >= $own->number) as $other) {
                $following = $other->is($own) ? $own : $other;
                $before = max(0, $before - $following->principal_cents);
                $following->balance_after_cents = $before;
                if ($following->isDirty()) {
                    $following->save();
                }
            }

            $this->remember("échéance n° {$own->number} corrigée");
            $this->save();
        });
    }

    /**
     * An early repayment, in its simplest form: one instalment entered by hand — a day, a part of
     * principal, fees if any —, placed among the others by its day, then the rest of the schedule
     * worked out again from what is left, at the same instalment: the loan ends sooner. Nothing is
     * repaid before the day the loan was taken.
     *
     * @return int how many instalments follow it
     */
    public function repayEarly(CarbonImmutable $on, int $principal, int $fees): int
    {
        return $this->changing(function () use ($on, $principal, $fees) {
            if ($on->lt($this->started_on)) {
                throw new DomainException('Un remboursement anticipé ne précède pas la date du prêt ('.$this->started_on->format('d/m/Y').').');
            }
            $last = $this->schedule()->where('loan_instalments.due_on', '<=', $on->toDateString())->reorder('loan_instalments.number', 'desc')->first();
            $left = $last === null ? $this->principal_cents : $last->balance_after_cents;
            if ($principal <= 0 || $principal > $left) {
                throw new DomainException('Un remboursement anticipé est strictement positif et ne dépasse pas le capital restant dû à sa date ('.Money::format($left).').');
            }
            if ($fees < 0 || $fees > self::MAX_CENTS) {
                throw new DomainException('Les frais d’un remboursement anticipé sont positifs ou nuls, et de '.Money::format(self::MAX_CENTS).' au plus.');
            }
            $this->clear($last);

            $early = new LoanInstalment;
            $early->forceFill([
                'loan_id' => $this->id, 'number' => ($last === null ? 0 : $last->number) + 1, 'due_on' => $on->toDateString(),
                'principal_cents' => $principal, 'interest_cents' => 0, 'insurance_cents' => 0, 'fees_cents' => $fees,
                'balance_after_cents' => $left - $principal, 'source' => 'manual',
            ])->save();
            $count = $this->extend($early);

            $this->remember('remboursement anticipé de '.Money::format($principal).' le '.$on->format('d/m/Y')." ; suite recalculée : {$count} échéance(s)");
            $this->save();

            return $count;
        });
    }

    /**
     * The schedule of the lender takes the place of the whole schedule. A payment that was set
     * against an instalment stays with the new instalment due nearest to that one, 15 days away at
     * most, each new instalment taking one payment; the others are detached, and named to the caller.
     * No instalment ever becomes a line of the register.
     *
     * @param  list<Part>  $parts  in the order they are due
     * @return array{kept: int, detached: list<array{number: int, due_on: string}>} how many payments stayed, and the instalments whose payment did not
     */
    public function replaceSchedule(array $parts): array
    {
        return $this->changing(function () use ($parts) {
            $paid = $this->schedule()->whereNotNull('loan_instalments.transaction_id')->get();
            $this->schedule()->delete();

            $now = CarbonImmutable::now();
            $rows = [];
            foreach ($parts as $at => $part) {
                $rows[] = [
                    'id' => (new LoanInstalment)->newUniqueId(), 'loan_id' => $this->id, 'number' => $at + 1, 'due_on' => $part['due_on'],
                    'principal_cents' => $part['principal'], 'interest_cents' => $part['interest'], 'insurance_cents' => $part['insurance'], 'fees_cents' => $part['fees'],
                    'balance_after_cents' => $part['balance'], 'source' => 'imported', 'transaction_id' => null, 'matched_by' => null, 'matched_at' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            $detached = [];
            foreach ($paid as $old) {
                $nearest = null;
                foreach ($rows as $at => $row) {
                    $away = Patterns::gap($old->due_on->toDateString(), $row['due_on']);
                    if ($row['transaction_id'] === null && $away <= self::KEPT_WITHIN_DAYS && ($nearest === null || $away < $nearest[1])) {
                        $nearest = [$at, $away];
                    }
                }
                if ($nearest === null) {
                    $detached[] = ['number' => $old->number, 'due_on' => $old->due_on->toDateString()];
                } else {
                    $rows[$nearest[0]] = ['transaction_id' => $old->transaction_id, 'matched_by' => $old->matched_by, 'matched_at' => $old->matched_at] + $rows[$nearest[0]];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                LoanInstalment::query()->insert($chunk);
            }

            $kept = $paid->count() - count($detached);
            $this->remember('échéancier importé : '.count($rows)." échéance(s) ; {$kept} paiement(s) conservé(s), ".count($detached).' détaché(s)');
            $this->save();

            return ['kept' => $kept, 'detached' => $detached];
        });
    }

    /**
     * A person says which line of the register paid an instalment: a line of the account of the
     * loan that may pay one (payable()), found through the visibility filter, that pays no other
     * instalment. Nothing is written in the register, and no second line is ever made.
     *
     * A line of the account of a loan is seen by everybody who sees the loan, and it only moves to
     * an account the same people see (Transaction): whoever acts on it sees every instalment it
     * could already pay, so the check that it pays one instalment at most reads nothing hidden.
     */
    public function match(LoanInstalment $instalment, Transaction $line): void
    {
        $this->changing(function () use ($instalment, $line) {
            $own = $this->own($instalment);
            $line = Transaction::query()->whereKey($line->id)->lockForUpdate()->first();
            if ($line === null) {
                throw new DomainException(self::NOT_FOUND);
            }
            if ($own->transaction_id !== null) {
                throw new DomainException('Un paiement est déjà lié à cette échéance : détachez-le d’abord.');
            }
            if ($line->account_id !== $this->account_id) {
                throw new DomainException('Le paiement d’une échéance est une opération du compte de prélèvement du crédit.');
            }
            if ($line->isFutureDated()) {
                throw new DomainException('Une opération datée après aujourd’hui ne paie rien avant son jour.');
            }
            if (! $this->payable()->whereKey($line->id)->exists()) {
                throw new DomainException('Le paiement d’une échéance est une sortie d’argent ordinaire : ni une entrée, ni un ajustement, ni une ligne de virement confirmé.');
            }
            if (LoanInstalment::query()->where('loan_instalments.transaction_id', $line->id)->exists()) {
                throw new DomainException('Cette opération paie déjà une échéance : une ligne bancaire ne paie qu’une échéance. Détachez-la d’abord de l’autre.');
            }

            $own->forceFill(['transaction_id' => $line->id, 'matched_by' => self::actor()->id, 'matched_at' => CarbonImmutable::now()])->save();
            $this->remember("échéance n° {$own->number} rapprochée d’un paiement du ".$line->booked_on->format('d/m/Y'));
            $this->save();
        });
    }

    /**
     * A person takes back the payment set against an instalment. The line stays what it is.
     */
    public function unmatch(LoanInstalment $instalment): void
    {
        $this->changing(function () use ($instalment) {
            $own = $this->own($instalment);
            if ($own->transaction_id === null) {
                throw new DomainException('Aucun paiement n’est lié à cette échéance.');
            }
            $own->forceFill(['transaction_id' => null, 'matched_by' => null, 'matched_at' => null])->save();
            $this->remember("échéance n° {$own->number} détachée de son paiement");
            $this->save();
        });
    }

    /**
     * A person enters what a document of the lender says was left to repay at the end of a day
     * (AD-024): from that day on, what is kept as left to repay starts from this amount, less the
     * principal of the payments the bank dated after it (App\Loans\Overview::outstandingOn()). One
     * observation for a day, today at the latest and never before the loan was taken; zero is an
     * amount — the loan is repaid. No line of the register is written, and no total reads it.
     */
    public function addObservation(CarbonImmutable $on, int $principal): LoanObservation
    {
        return $this->changing(function () use ($on, $principal) {
            $this->observable($on, $principal, null);
            $observation = new LoanObservation;
            $observation->forceFill(['loan_id' => $this->id, 'observed_on' => $on->toDateString(), 'principal_cents' => $principal, 'created_by' => self::actor()->id])->save();
            $this->remember('constat saisi : '.Money::format($principal).' au '.$on->format('d/m/Y'));
            $this->save();

            return $observation;
        });
    }

    /**
     * A person corrects an observation — its day, its amount. What it said before stays in the history.
     */
    public function correctObservation(LoanObservation $observation, CarbonImmutable $on, int $principal): void
    {
        $this->changing(function () use ($observation, $on, $principal) {
            $own = $this->ownObservation($observation);
            $this->observable($on, $principal, $own);
            $before = Money::format($own->principal_cents).' au '.$own->observed_on->format('d/m/Y');
            $own->forceFill(['observed_on' => $on->toDateString(), 'principal_cents' => $principal]);
            if ($own->isDirty()) {
                $own->save();
                $this->remember("constat corrigé : {$before} devient ".Money::format($principal).' au '.$on->format('d/m/Y'));
                $this->save();
            }
        });
    }

    /**
     * A person takes an observation back: what is left to repay is read again without it. What it
     * said stays in the history.
     */
    public function removeObservation(LoanObservation $observation): void
    {
        $this->changing(function () use ($observation) {
            $own = $this->ownObservation($observation);
            $own->delete();
            $this->remember('constat retiré : '.Money::format($own->principal_cents).' au '.$own->observed_on->format('d/m/Y'));
            $this->save();
        });
    }

    /**
     * A person says that the loan is over — repaid, bought back, renegotiated elsewhere. Its schedule
     * and its history stay; it is no longer counted in what is left to repay.
     */
    public function end(CarbonImmutable $on): void
    {
        $this->changing(function () use ($on) {
            $this->ended_on = $on;
            $this->remember('crédit terminé');
            $this->save();
        });
    }

    public function reopen(): void
    {
        $this->changing(function () {
            $this->ended_on = null;
            $this->remember('crédit rouvert');
            $this->save();
        });
    }

    public function isEnded(): bool
    {
        return $this->ended_on !== null;
    }

    /**
     * The terms a person entered, checked before anything is worked out from them; the instalment is
     * worked out when the figure of the lender is not given.
     *
     * @param  Terms  $terms
     */
    private function take(array $terms): void
    {
        if (! in_array(Frequency::tryFrom($terms['frequency']), self::FREQUENCIES, true)) {
            throw new DomainException('Les échéances d’un crédit sont mensuelles, trimestrielles, semestrielles ou annuelles.');
        }
        $this->fill(Arr::except($terms, ['payment_cents']));
        $this->name = trim($this->name);
        $this->lender = $this->lender === null || trim($this->lender) === '' ? null : trim($this->lender);

        $problem = match (true) {
            $this->name === '' => 'Un crédit a un nom.',
            $this->principal_cents <= 0 || $this->principal_cents > self::MAX_CENTS => 'Le capital emprunté est strictement positif, et de '.Money::format(self::MAX_CENTS).' au plus.',
            $this->rate_milli_percent < 0 || $this->rate_milli_percent > self::MAX_RATE => 'Le taux annuel est compris entre 0 et 100 %.',
            $this->instalments < 1 || $this->instalments > self::MAX_INSTALMENTS => 'Un crédit compte de 1 à '.self::MAX_INSTALMENTS.' échéances.',
            $this->insurance_cents < 0 || $this->insurance_cents > self::MAX_CENTS => 'L’assurance par échéance est positive ou nulle, et de '.Money::format(self::MAX_CENTS).' au plus.',
            $this->fees_cents < 0 || $this->fees_cents > self::MAX_CENTS => 'Les frais de dossier sont positifs ou nuls, et de '.Money::format(self::MAX_CENTS).' au plus.',
            $this->first_due_on->lt($this->started_on) => 'La première échéance ne précède pas la date du prêt.',
            default => null,
        };
        if ($problem !== null) {
            throw new DomainException($problem);
        }

        $perYear = $this->frequency->perYear();
        $given = $terms['payment_cents'];
        // The most an instalment can be: what repays everything at once, the principal and a year of interest at 100 %.
        if ($given !== null && ($given <= 0 || $given > 2 * self::MAX_CENTS)) {
            throw new DomainException('L’échéance est strictement positive, et de '.Money::format(2 * self::MAX_CENTS).' au plus.');
        }
        if ($given !== null && $given <= Amortisation::interest($this->principal_cents, $this->rate_milli_percent, $perYear)) {
            throw new DomainException(Amortisation::INSUFFICIENT);
        }
        $this->payment_given = $given !== null;
        $this->payment_cents = $given ?? Amortisation::payment($this->principal_cents, $this->rate_milli_percent, $perYear, $this->instalments);
    }

    /**
     * Works out the instalments that follow the one given — all of them when none is — and puts them
     * in the place of those that were there (see recalculate()). The due dates are those of the
     * calendar of the loan that come after the instalment kept; the term of the loan is the last of them.
     *
     * @return int how many instalments were worked out
     */
    private function extend(?LoanInstalment $kept): int
    {
        $this->clear($kept);
        $left = $kept === null ? $this->principal_cents : $kept->balance_after_cents;
        if ($left === 0) {
            return 0;
        }
        $perYear = $this->frequency->perYear();
        $rank = 0;
        while ($kept !== null && $rank < $this->instalments && Amortisation::dueOn($this->first_due_on, $perYear, $rank)->lte($kept->due_on)) {
            $rank++;
        }
        if ($rank >= $this->instalments) {
            throw new DomainException('La dernière échéance prévue par la durée du crédit est déjà passée à ce point de l’échéancier : allongez la durée du crédit avant de recalculer une suite.');
        }

        $now = CarbonImmutable::now();
        $rows = [];
        foreach (Amortisation::schedule($left, $this->rate_milli_percent, $perYear, $this->payment_cents, $this->instalments - $rank) as $at => $part) {
            $rows[] = [
                'id' => (new LoanInstalment)->newUniqueId(), 'loan_id' => $this->id, 'number' => ($kept === null ? 0 : $kept->number) + $at + 1,
                'due_on' => Amortisation::dueOn($this->first_due_on, $perYear, $rank + $at)->toDateString(),
                'principal_cents' => $part['principal'], 'interest_cents' => $part['interest'], 'insurance_cents' => $this->insurance_cents, 'fees_cents' => 0,
                'balance_after_cents' => $part['balance'], 'source' => 'computed', 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            LoanInstalment::query()->insert($chunk);
        }

        return count($rows);
    }

    /**
     * Removes the instalments that follow the one given — all of them when none is —, unless a
     * payment is set against one of them: a schedule is never redone under a payment.
     */
    private function clear(?LoanInstalment $kept): void
    {
        $following = fn () => $this->schedule()->where('loan_instalments.number', '>', $kept === null ? 0 : $kept->number);
        if ($following()->whereNotNull('loan_instalments.transaction_id')->exists()) {
            throw new DomainException(self::MATCHED_AFTER);
        }
        $following()->delete();
    }

    /**
     * The instalment given, read again within this loan and locked: one of another loan is none.
     */
    private function own(LoanInstalment $instalment): LoanInstalment
    {
        $own = $this->schedule()->whereKey($instalment->id)->lockForUpdate()->first();
        if ($own === null) {
            throw new DomainException(self::NOT_FOUND);
        }

        return $own;
    }

    /**
     * What an observation must be to be kept — entered, or corrected ($own is then the one corrected).
     * The loan is locked by whoever writes one: two observations of the same day never both pass.
     */
    private function observable(CarbonImmutable $on, int $principal, ?LoanObservation $own): void
    {
        $day = $on->toDateString();
        $others = $this->observations()->where('loan_observations.observed_on', $day);
        if ($own !== null) {
            $others->whereKeyNot($own->id);
        }
        $problem = match (true) {
            $principal < 0 || $principal > self::MAX_CENTS => 'Un capital restant dû constaté est positif ou nul, et de '.Money::format(self::MAX_CENTS).' au plus.',
            $day > CarbonImmutable::today()->toDateString() => 'Un constat porte sur aujourd’hui au plus tard : ce qui sera dû un jour à venir ne se constate pas.',
            $day < $this->started_on->toDateString() => 'Un constat ne précède pas la date du prêt ('.$this->started_on->format('d/m/Y').').',
            $others->exists() => 'Un constat existe déjà au '.$on->format('d/m/Y').' : corrigez-le, ou retirez-le d’abord.',
            default => null,
        };
        if ($problem !== null) {
            throw new DomainException($problem);
        }
    }

    /**
     * The observation given, read again within this loan and locked: one of another loan is none.
     */
    private function ownObservation(LoanObservation $observation): LoanObservation
    {
        $own = $this->observations()->whereKey($observation->id)->lockForUpdate()->first();
        if ($own === null) {
            throw new DomainException(self::NOT_FOUND);
        }

        return $own;
    }

    /**
     * Every change of a loan, of its schedule or of what pays an instalment: in one database
     * transaction, on the loan read again through the visibility filter and locked — two people who
     * decide at once write one after the other, and neither loses what the other wrote in the
     * history —, by somebody who may write on its account.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function changing(Closure $change): mixed
    {
        return DB::transaction(function () use ($change) {
            $current = self::query()->whereKey($this->id)->lockForUpdate()->first();
            $account = $current === null ? null : Account::query()->find($current->account_id);
            if ($current === null || $account === null) {
                throw new DomainException(self::NOT_FOUND);
            }
            Gate::authorize('update', $account);
            $this->setRawAttributes($current->getAttributes(), true);

            return $change();
        });
    }

    /**
     * Each decision keeps its author and its moment: on a joint account, everybody reads who decided what.
     */
    private function remember(string $action): void
    {
        $author = Auth::user();
        $this->history = [...$this->history, [
            'at' => CarbonImmutable::now()->toIso8601String(),
            'by' => $author instanceof User ? $author->id : null,
            'name' => $author instanceof User ? $author->name : null,
            'action' => $action,
        ]];
    }

    private static function actor(): User
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        return $author;
    }
}
