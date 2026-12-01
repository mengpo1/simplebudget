<?php

namespace App\Models;

use App\Imports\CsvProfile;
use App\Models\Scopes\VisibleToCurrentUser;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * The way one user reads the CSV export of one bank, kept under a name to be used again.
 * A profile belongs to its author and is visible to nobody else.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<string, mixed> $settings
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class ImportProfile extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function csv(): CsvProfile
    {
        return CsvProfile::fromArray($this->settings);
    }
}
