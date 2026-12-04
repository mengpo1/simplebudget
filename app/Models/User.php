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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 * @property string|null $auth_generation
 */
#[Fillable(['name', 'username', 'password'])]
#[Hidden(['password', 'remember_token', 'auth_generation', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, TwoFactorAuthenticatable;

    /** "Rester connecté" keeps a browser signed in for thirty days at most. */
    public const REMEMBER_DAYS = 30;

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

    /**
     * The token of "Rester connecté" is stored with the time of its issue: "<unix time>.<random>".
     */
    public function setRememberToken($value): void
    {
        parent::setRememberToken($value === null ? null : now()->getTimestamp().'.'.$value);
    }

    /**
     * The token that signs a browser in again, or none: the framework recalls no one without it.
     *  - Past thirty days it is refused here, on the server, whatever the browser did with its cookie. A token
     *    written before this rule bears no date: it is refused as well.
     *  - An account protected by a second factor has none: each of its sign-ins asks for the code.
     */
    public function getRememberToken(): ?string
    {
        $token = parent::getRememberToken();
        [$issued, $random] = array_pad(explode('.', (string) $token, 2), 2, '');

        // Thirty times twenty-four hours, as the cookie lasts: not thirty calendar days, which a change of hour
        // makes one hour longer or shorter.
        if ($random === '' || ! ctype_digit($issued) || $this->hasEnabledTwoFactorAuthentication()
            || (int) $issued < now()->getTimestamp() - self::REMEMBER_DAYS * 86_400) {
            return null;
        }

        return $token;
    }

    /**
     * No browser is signed in again by "Rester connecté" from now on. Written whatever this model holds in memory:
     * another request may have set a token since it was read. Nothing else of the account changes: a sign-out is
     * not a revocation, and leaves the generation of its accesses as it is.
     */
    public function forgetRememberToken(): void
    {
        static::query()->whereKey($this->getKey())->toBase()->update(['remember_token' => null]);
        $this->forceFill(['remember_token' => null])->syncOriginalAttribute('remember_token');
    }

    /**
     * What a sign-in that waits for its second factor keeps of the account it was granted for
     * (FortifyServiceProvider, EnsureAccountIsUsable): another value as soon as the accesses of the account are
     * revoked — their generation is renewed —, its password changes, or the second factor that is awaited is
     * removed or replaced. No clock is involved.
     */
    public function signInStamp(): string
    {
        return hash('sha256', $this->auth_generation.'|'.$this->password.'|'.$this->two_factor_secret);
    }

    /**
     * Ends every access granted so far: the token of "Rester connecté" and the sessions, but the one given
     * (the session of the person acting on their own account). Sessions are rows of the database:
     * SESSION_DRIVER=database is set by both Compose files.
     *
     * The accesses of the account start a new generation, a random identifier kept in its row: a sign-in that
     * still waits for its second factor belongs to no session of the account, and ends because it was granted in
     * the previous one (signInStamp()). Written whatever this model holds in memory, as the token is.
     */
    public function revokeAccess(?string $exceptSession = null): void
    {
        $this->forgetRememberToken();
        $generation = Str::random(40);
        static::query()->whereKey($this->getKey())->toBase()->update(['auth_generation' => $generation]);
        $this->forceFill(['auth_generation' => $generation])->syncOriginalAttribute('auth_generation');

        DB::table('sessions')->where('user_id', $this->id)
            ->when($exceptSession !== null, fn ($sessions) => $sessions->where('id', '!=', $exceptSession))
            ->delete();
    }
}
