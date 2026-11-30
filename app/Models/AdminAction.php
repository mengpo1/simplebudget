<?php

namespace App\Models;

use App\Enums\AdminActionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * One line of the journal of sensitive administrative actions: who did what to whom, and when.
 *
 * The journal never holds a secret (password, two-factor secret or code) nor any amount. It is
 * append-only: the database refuses every update and deletion (see the migration), and the
 * application offers none. The person concerned reads their own lines; administrators read all.
 *
 * @property int $id
 * @property int|null $actor_id null when the action was run from the server command line
 * @property int $subject_id
 * @property AdminActionType $action
 * @property string|null $details
 * @property CarbonImmutable $created_at
 */
class AdminAction extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AdminActionType::class,
            'created_at' => 'immutable_datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    public function authorName(): string
    {
        return $this->actor === null ? 'ligne de commande du serveur' : "{$this->actor->name} ({$this->actor->username})";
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
}
