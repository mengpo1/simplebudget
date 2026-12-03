<?php

namespace App\Models;

use App\Enums\AdminActionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * One line of the journal of sensitive administrative actions: who did what to whom, and when.
 * It also keeps the one action of a member that changes who answers for an account: a joint account
 * handed over to another member of the household (AD-024), told to the person who receives it.
 *
 * The journal never holds a secret (password, two-factor secret or code) nor any amount. It is
 * append-only: the database refuses every deletion and every change of a line (see the migration),
 * and the application offers none. Only the person concerned reads a line.
 *
 * @property int $id
 * @property int|null $actor_id null when the action was run from the server command line
 * @property int $subject_id
 * @property AdminActionType $action
 * @property string|null $details
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $first_shown_at when the person concerned was first shown the line
 */
class AdminAction extends Model
{
    public const UPDATED_AT = null;

    /** A line stays announced on the home page of the person concerned for this many days after its first display. */
    public const ALERT_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AdminActionType::class,
            'created_at' => 'immutable_datetime',
            'first_shown_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * A person is always followed by their identifier and the capacity they acted in, so that no
     * displayed name can pass for the command line. Every line is the action of an administrator
     * but one: a joint account is handed over by the member who held it (AD-024), whatever their role.
     */
    public function authorName(): string
    {
        if ($this->actor === null) {
            return 'ligne de commande du serveur';
        }
        $capacity = $this->action === AdminActionType::JointAccountReceived ? 'précédent titulaire' : 'administrateur';

        return "{$this->actor->name} ({$this->actor->username}), {$capacity}";
    }

    /**
     * Adds a line for an action of the current user (or of the command line) on $subject.
     * Call it in the same database transaction as the action itself.
     */
    public static function record(AdminActionType $action, User $subject, ?string $details = null): void
    {
        $actor = Auth::user();

        $entry = new self;
        $entry->actor_id = $actor instanceof User ? $actor->id : null;
        $entry->subject_id = $subject->id;
        $entry->action = $action;
        $entry->details = $details;
        $entry->save();
    }

    /**
     * $newcomer joins $household: its joint accounts become visible to one more person, so every
     * member already there is told.
     */
    public static function recordNewHouseholdMember(Household $household, User $newcomer): void
    {
        $household->members()->whereKeyNot($newcomer->id)->orderBy('id')->get()->each(fn (User $member) => self::record(
            AdminActionType::HouseholdMemberAdded,
            $member,
            "{$newcomer->username} a rejoint le foyer « {$household->name} »",
        ));
    }

    /**
     * The lines to announce to $user on their home page, which is showing them now.
     *
     * The delay runs from the first display, noted here, not from the action: an alert cannot
     * expire before the person has had the chance to see it, and nothing dismisses it earlier.
     *
     * @return Collection<int, self>
     */
    public static function alertsFor(User $user): Collection
    {
        $now = CarbonImmutable::now();
        $alerts = $user->adminActions()
            ->where(fn (Builder $line) => $line
                ->whereNull('first_shown_at')
                ->orWhere('first_shown_at', '>', $now->subDays(self::ALERT_DAYS)))
            ->get();

        $shownForTheFirstTime = $alerts->whereNull('first_shown_at');
        if ($shownForTheFirstTime->isNotEmpty()) {
            self::query()->whereKey($shownForTheFirstTime->modelKeys())->whereNull('first_shown_at')->update(['first_shown_at' => $now]);
        }

        return $alerts;
    }
}
