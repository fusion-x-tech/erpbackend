<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphTo;

trait HasCreatorActor
{
    protected static function bootHasCreatorActor(): void
    {
        static::creating(function ($model) {
            $actor = auth()->user();

            // Console / seeders / queue: keep the values as they are.
            if (!$actor) {
                return;
            }

            $model->created_by_type = $actor->getMorphClass();
            $model->created_by_id = $actor->getKey();

            // created_by has a foreign key to users.id,
            // so it is filled only when the actor is a User.
            $model->created_by = $actor instanceof User ? $actor->getKey() : null;
        });
    }

    public function createdByActor(): MorphTo
    {
        return $this->morphTo('createdByActor', 'created_by_type', 'created_by_id');
    }
}