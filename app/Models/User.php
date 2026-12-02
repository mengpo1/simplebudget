<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * Users are created by an administrator only (DF-025). The administrator role manages users and
 * households; it gives no access to anybody's finances.
 *
 * @property int $id
 * @property string $name
 * @property string $username
 * @property int|null $household_id
 * @property bool $is_admin
 * @property bool $password_change_required
 * @property CarbonImmutable|null $disabled_at
 */
#[Fillable(['name', 'username', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, TwoFactorAuthenticatable;

    /** A person without household keeps their own copy of the initial categories (docs/FINANCE.md R-17). */
    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if ($user->household_id === null && ($user->wasRecentlyCreated || $user->wasChanged('household_id'))) {
                Category::seedFor($user);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'password_change_required' => 'boolean',
            'disabled_at' => 'immutable_datetime',
            'two_factor_confirmed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The administrative actions that concern this user, most recent first.
     *
     * @return HasMany<AdminAction, $this>
     */
    public function adminActions(): HasMany
    {
        return $this->hasMany(AdminAction::class, 'subject_id')->with('actor')->latest('id');
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }
}
