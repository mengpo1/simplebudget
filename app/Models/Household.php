<?php

namespace App\Models;

use Database\Factories\HouseholdFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
class Household extends Model
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory;

    /**
     * Validation rule: the journal of administrative actions quotes household names between « »
     * and separates them with →, so a name must not contain these marks.
     */
    public const NAME_WITHOUT_JOURNAL_MARKS = 'not_regex:/[«»→]/u';

    /** A household starts with the initial categories, common to its members (docs/FINANCE.md R-17). */
    protected static function booted(): void
    {
        static::created(fn (Household $household) => Category::seedFor($household));
    }

    /**
     * @return HasMany<User, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
