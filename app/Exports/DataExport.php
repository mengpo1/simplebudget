<?php

namespace App\Exports;

use App\Models\Account;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Category;
use App\Models\HealthFollowup;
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
use Generator;

/**
 * Every financial record the reader may see, as one JSON file (REQ-24, DF-033, DF-016): accounts,
 * categories, lines with their history, transfers, health refunds, recurring expenses, alerts,
 * loans, assets and the keys of the household. Described in docs/EXPORTS.md.
 *
 * Each record is read through a model the visibility filter guards (INV-18), and nothing else: the
 * file holds what the pages show this reader, for an administrator as for anybody. A record another
 * one refers to is named only once such a model loaded it; no key of the database is copied as it
 * is. A person is named as the pages name them — by the name they show, never by what they sign in
 * with. No secret of any kind is read here.
 *
 * Imports — batches, raw rows, profiles — and the journal of administration are not exported: they
 * belong to the technical backup of the installation.
 */
final class DataExport
{
    private const CHUNK = 200;

    public function json(): void
    {
        Json::open('data');
        Json::collection('accounts', Account::query()->with('owner')->lazyById(self::CHUNK)->map(fn (Account $account) => [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->type->value,
            'joint' => $account->isJoint(),
            'holder' => $account->owner?->name,
            'available' => $account->available,
            'opening_balance_cents' => $account->opening_balance_cents,
            'opening_balance_on' => $account->opening_balance_on?->toDateString(),
            'archived' => $account->isArchived(),
        ]));
        Json::collection('categories', Category::query()->with('parent')->lazyById(self::CHUNK)->map(fn (Category $category) => [
            'id' => $category->id,
            'name' => $category->name,
            'kind' => $category->kind->value,
            'common' => $category->isCommon(),
            'archived' => $category->isArchived(),
            'parent' => Lines::above($category),
        ]));
        Json::collection('transactions', $this->lines());
        Json::collection('transfers', $this->transfers());
        // Seen by whoever sees both lines, and by nobody else (AD-022): each line is named once the filter loaded it.
        Json::collection('reimbursements', Reimbursement::query()->with(['expense', 'refund', 'author', 'undoer'])->lazyById(self::CHUNK)
            ->filter(fn (Reimbursement $relation) => $relation->expense !== null && $relation->refund !== null)
            ->map(fn (Reimbursement $relation) => [
                'id' => $relation->id,
                'expense_id' => $relation->expense?->id,
                'refund_id' => $relation->refund?->id,
                'amount_cents' => $relation->amount_cents,
                'created_at' => Json::instant($relation->created_at),
                'created_by' => $relation->author?->name,
                'undone_at' => Json::instant($relation->undone_at),
                'undone_by' => $relation->undoer?->name,
            ]));
        Json::collection('recurrences', Recurrence::query()->with('account')->lazyById(self::CHUNK)->map(fn (Recurrence $recurrence) => [
            'id' => $recurrence->id,
            'account' => Lines::account($recurrence->account),
            'name' => $recurrence->name,
            'label_key' => $recurrence->label_key,
            'amount_cents' => $recurrence->amount_cents,
            'frequency' => $recurrence->frequency->value,
            'state' => $recurrence->state->value,
            'fixed_charge' => $recurrence->fixed_charge || ($recurrence->subscription && in_array($recurrence->state->value, ['confirmed', 'stopped'], true)),
            'subscription' => $recurrence->subscription,
            'history' => Json::decisions($recurrence->history),
        ]));
        // Those that stand, as their page lists them: one about a line that is away comes back with it.
        Json::collection('alerts', Alert::query()->standing()->with(['account', 'recurrence', 'transaction', 'category.parent', 'decider'])->lazyById(self::CHUNK)->map(fn (Alert $alert) => [
            'id' => $alert->id,
            'account' => Lines::account($alert->account),
            'type' => $alert->type->value,
            'occurred_on' => $alert->occurred_on->toDateString(),
            'amount_cents' => $alert->amount_cents,
            'explanation' => $alert->explanation(),
            'state' => $alert->state->value,
            'decided_at' => Json::instant($alert->decided_at),
            'decided_by' => $alert->decider?->name,
            'transaction_id' => $alert->transaction?->id,
            'recurrence_id' => $alert->recurrence?->id,
            'category' => Lines::category($alert->category),
        ]));
        Json::collection('loans', Loan::query()->with(['account', 'schedule', 'observations.author'])->lazyById(self::CHUNK)->map($this->loan(...)));
        Json::collection('assets', Asset::query()->with('valuations')->lazyById(self::CHUNK)->map(fn (Asset $asset) => [
            'id' => $asset->id,
            'name' => $asset->name,
            'type' => $asset->type->value,
            'common' => $asset->isCommon(),
            'followed_from' => $asset->followed_from->toDateString(),
            'ended_on' => $asset->ended_on?->toDateString(),
            'valuations' => $asset->valuations->map(fn (AssetValuation $valued) => [
                'id' => $valued->id,
                'valued_on' => $valued->valued_on->toDateString(),
                'value_cents' => $valued->value_cents,
            ])->all(),
            'history' => Json::decisions($asset->history),
        ]));
        Json::collection('split_keys', SplitKey::query()->with(['shares.member', 'author', 'replacer'])->lazyById(self::CHUNK)->map(fn (SplitKey $key) => [
            'id' => $key->id,
            'starts_on' => $key->starts_on->toDateString(),
            'reason' => $key->reason->value,
            'shares' => $key->shares->map(fn (SplitKeyShare $share) => ['member' => $share->member?->name, 'share' => $share->share])->all(),
            'decided_at' => Json::instant($key->created_at),
            'decided_by' => $key->author?->name,
            'replaced_at' => Json::instant($key->replaced_at),
            'replaced_by' => $key->replacer?->name,
        ]));
        Json::close();
    }

    /**
     * The transfers the reader declared — seen by nobody else (AD-008) —, each with the lines of it
     * that the reader sees, removed ones included. One of which the reader sees no line says nothing.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function transfers(): Generator
    {
        foreach (Transfer::query()->lazyById(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $legs = Transaction::withTrashed()->whereIn('transactions.transfer_id', $chunk->map(fn (Transfer $transfer) => $transfer->id)->values()->all())
                ->orderBy('transactions.id')->get()->groupBy('transfer_id');

            foreach ($chunk as $transfer) {
                $lines = $legs->get($transfer->id);
                if ($lines !== null) {
                    yield [
                        'id' => $transfer->id,
                        'confirmed' => $transfer->isConfirmed(),
                        'removed' => $transfer->removed_at !== null,
                        'transaction_ids' => $lines->map(fn (Transaction $leg) => $leg->id)->values()->all(),
                    ];
                }
            }
        }
    }

    /**
     * Every line the reader sees, removed ones included, each with what follows it: its history, what
     * was said of its health follow-up, and the splits it was given by hand. All of it is written
     * under the line the visibility filter loaded: nothing refers to a line by a key alone.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function lines(): Generator
    {
        $lines = Lines::withOriginalLabel(Transaction::withTrashed()->withNature()->with(['account', 'category.parent', 'versions.account', 'versions.category.parent']));
        foreach ($lines->lazyById(self::CHUNK, 'transactions.id', 'id')->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->map(fn (Transaction $line) => $line->id)->values()->all();
            $followups = HealthFollowup::query()->whereKey($ids)->get()->keyBy('transaction_id');
            $splits = TransactionSplit::query()->with(['shares.member', 'author', 'remover'])->whereIn('transaction_splits.transaction_id', $ids)
                ->orderBy('transaction_splits.created_at')->orderBy('transaction_splits.id')->get()->groupBy('transaction_id');

            foreach ($chunk as $line) {
                $followup = $followups->get($line->id);
                yield Lines::describe($line) + [
                    'history' => $line->versions->map($this->version(...))->all(),
                    // A note a person typed in, never a claim: who paid a sum back, what is still expected, whether the follow-up is over.
                    'health' => $followup === null ? null : [
                        'payer' => $followup->payer?->value,
                        'expected_cents' => $followup->expected_cents,
                        'closed' => $followup->isClosed(),
                    ],
                    'splits' => collect($splits->get($line->id))->map(fn (TransactionSplit $split) => [
                        'id' => $split->id,
                        'shares' => $split->shares->map(fn (TransactionSplitShare $share) => ['member' => $share->member?->name, 'share' => $share->share])->all(),
                        'created_at' => Json::instant($split->created_at),
                        'created_by' => $split->author?->name,
                        'removed_at' => Json::instant($split->removed_at),
                        'removed_by' => $split->remover?->name,
                    ])->values()->all(),
                ];
            }
        }
    }

    /**
     * What a line was after one creation, change, removal or restoration, as its history shows it.
     *
     * @return array<string, mixed>
     */
    private function version(TransactionVersion $version): array
    {
        $category = Lines::category($version->category);

        return [
            'at' => Json::instant($version->created_at),
            'action' => $version->action->value,
            'by' => $version->user?->name,
            'booked_on' => $version->booked_on->toDateString(),
            'account' => Lines::account($version->account),
            'label' => $version->label,
            'amount_cents' => $version->amount_cents,
            'category' => $category,
            // Where a category came from is said of a category the reader sees, or not at all.
            'category_source' => $category === null ? null : $version->category_source?->value,
            'fixed_charge' => $version->fixed_charge,
            'exceptional' => $version->exceptional,
        ];
    }

    /**
     * A loan with its schedule, what its lender said was left to repay, and its decisions. An
     * instalment names the line that pays it only while that line pays (Loan::payable()), as its page does.
     *
     * @return array<string, mixed>
     */
    private function loan(Loan $loan): array
    {
        $linked = $loan->schedule->map(fn (LoanInstalment $instalment) => $instalment->transaction_id)->filter()->values()->all();
        $paying = $linked === [] ? [] : $loan->payable()->whereKey($linked)->pluck('transactions.id')->all();

        return [
            'id' => $loan->id,
            'account' => Lines::account($loan->account),
            'name' => $loan->name,
            'lender' => $loan->lender,
            'principal_cents' => $loan->principal_cents,
            'started_on' => $loan->started_on->toDateString(),
            'rate_milli_percent' => $loan->rate_milli_percent,
            'instalments' => $loan->instalments,
            'frequency' => $loan->frequency->value,
            'payment_cents' => $loan->payment_cents,
            'payment_given' => $loan->payment_given,
            'insurance_cents' => $loan->insurance_cents,
            'fees_cents' => $loan->fees_cents,
            'first_due_on' => $loan->first_due_on->toDateString(),
            'followed_from' => $loan->followed_from?->toDateString(),
            'ended_on' => $loan->ended_on?->toDateString(),
            'schedule' => $loan->schedule->map(fn (LoanInstalment $instalment) => [
                'id' => $instalment->id,
                'number' => $instalment->number,
                'due_on' => $instalment->due_on->toDateString(),
                'principal_cents' => $instalment->principal_cents,
                'interest_cents' => $instalment->interest_cents,
                'insurance_cents' => $instalment->insurance_cents,
                'fees_cents' => $instalment->fees_cents,
                'balance_after_cents' => $instalment->balance_after_cents,
                'source' => $instalment->source,
                'payment_transaction_id' => in_array($instalment->transaction_id, $paying, true) ? $instalment->transaction_id : null,
            ])->all(),
            'observations' => $loan->observations->map(fn (LoanObservation $observed) => [
                'id' => $observed->id,
                'observed_on' => $observed->observed_on->toDateString(),
                'principal_cents' => $observed->principal_cents,
                'by' => $observed->author?->name,
            ])->all(),
            'history' => Json::decisions($loan->history),
        ];
    }
}
