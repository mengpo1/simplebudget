<?php

namespace App\Exports;

use App\Enums\TransactionChange;
use App\Enums\TransactionNature;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionVersion;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an export says of one line of the register: what the register says of it to the same reader,
 * and no more (docs/EXPORTS.md).
 *
 * Nothing is read here but through the models the visibility filter guards. A resource a line
 * refers to — its account, its category — is named only once such a model loaded it; otherwise
 * there is nothing: no identifier, no count, no trace. No key of the database is ever copied as it
 * is. Like the register, this says how a line of a confirmed transfer counts for the reader, and
 * never which transfer it belongs to nor what its other line is (AD-008).
 */
final class Lines
{
    /** The one currency of the application (DF-014): no account holds another, so no line says one. */
    public const CURRENCY = 'EUR';

    /**
     * Adds to each line the label it was created with: the one of its first version (AD-011), read
     * through the visibility filter — none for the reader who does not see that version.
     *
     * @param  Builder<Transaction>  $lines
     * @return Builder<Transaction>
     */
    public static function withOriginalLabel(Builder $lines): Builder
    {
        return $lines->addSelect(['original_label' => TransactionVersion::query()
            ->select('transaction_versions.label')
            ->whereColumn('transaction_versions.transaction_id', 'transactions.id')
            ->where('transaction_versions.action', TransactionChange::Created)
            ->orderBy('transaction_versions.id')
            ->limit(1)]);
    }

    /**
     * One line, loaded with withNature(), withOriginalLabel(), its account and its category.
     *
     * @return array{id: string, booked_on: string, future_dated: bool, account: ?array{id: string, name: string}, label: string, original_label: ?string, amount_cents: int, currency: string, category: ?array{id: string, name: string, parent: ?array{id: string, name: string}}, nature: string, fixed_charge: bool, exceptional: bool, deleted: bool}
     */
    public static function describe(Transaction $line): array
    {
        $nature = $line->nature();
        $original = $line->getAttribute('original_label');

        return [
            'id' => $line->id,
            'booked_on' => $line->booked_on->toDateString(),
            // Dated after the day of the export: the line is kept and shown, and counts nowhere before its day (R-28).
            'future_dated' => $line->isFutureDated(),
            'account' => self::account($line->account),
            'label' => $line->label,
            'original_label' => is_string($original) ? $original : null,
            'amount_cents' => $line->amount_cents,
            'currency' => self::CURRENCY,
            // As in the register: an adjustment and the line of a confirmed transfer have no category that counts (R-17).
            'category' => in_array($nature, [TransactionNature::Income, TransactionNature::Expense, TransactionNature::Nil], true) ? self::category($line->category) : null,
            'nature' => $nature->value,
            // What the indicators count: a mark only holds while its line is an expense (R-20, R-25).
            'fixed_charge' => $line->isFixedCharge(),
            'exceptional' => $line->exceptional && $nature === TransactionNature::Expense,
            'deleted' => $line->trashed(),
        ];
    }

    /**
     * The nature of a line as the register words it: a positive line that counts as an expense is a refund.
     */
    public static function natureLabel(Transaction $line): string
    {
        return $line->nature() === TransactionNature::Expense && $line->amount_cents > 0 ? 'Remboursement' : $line->nature()->label();
    }

    /**
     * An account the visibility filter loaded, or nothing.
     *
     * @return array{id: string, name: string}|null
     */
    public static function account(?Account $account): ?array
    {
        return $account === null ? null : ['id' => $account->id, 'name' => $account->name];
    }

    /**
     * A category the visibility filter loaded, with the category above it when the filter loaded it too — or nothing.
     *
     * @return array{id: string, name: string, parent: ?array{id: string, name: string}}|null
     */
    public static function category(?Category $category): ?array
    {
        return $category === null ? null : ['id' => $category->id, 'name' => $category->name, 'parent' => self::above($category)];
    }

    /**
     * The category a sub-category is under, when the visibility filter loaded it.
     *
     * @return array{id: string, name: string}|null
     */
    public static function above(Category $category): ?array
    {
        $parent = $category->parent_id === null ? null : $category->parent;

        return $parent === null ? null : ['id' => $parent->id, 'name' => $parent->name];
    }
}
