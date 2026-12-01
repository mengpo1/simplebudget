<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Support\Str;

/**
 * Random UUID as identifier (AD-009). The identifier is not a secret and grants nothing: every
 * lookup still goes through the visibility filter of the model.
 */
trait IdentifiedByUuid
{
    use HasVersion4Uuids;

    /**
     * A random version 4 identifier (AD-009): the one of the framework starts with the time of
     * creation, which would tell the order and the moment of every account and operation.
     */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * The model with this identifier among those the current user may see. Otherwise a "not
     * found" answer, the same whether the identifier is malformed, unknown or out of reach.
     */
    public static function findOrNotFound(mixed $id): static
    {
        $model = is_string($id) && Str::isUuid($id) ? static::query()->find($id) : null;
        abort_if($model === null, 404);

        return $model;
    }
}
