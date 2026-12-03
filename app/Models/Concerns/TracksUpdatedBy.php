<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait TracksUpdatedBy
{
    protected static function bootTracksUpdatedBy(): void
    {
        static::saving(function ($record): void {
            if ($record->isDirty('updated_by')) {
                $record->setAttribute('updated_by', $record->getRawOriginal('updated_by'));
            }
            if ($record->exists && ! array_diff(array_keys($record->getDirty()), ['updated_at'])) {
                if ($record->isDirty('updated_at')) {
                    $record->setAttribute('updated_at', $record->getRawOriginal('updated_at'));
                }
            }
        });
        $refreshAudit = static function ($record): void {
            if ($record->getKey() === null) {
                return;
            }

            $audit = $record->newModelQuery()->whereKey($record->getKey())->toBase()->first(['updated_by', 'updated_at']);
            if ($audit !== null) {
                $record->setAttribute('updated_by', $audit->updated_by);
                $record->setAttribute('updated_at', $audit->updated_at);
                $record->unsetRelation('updatedBy');
            }
        };

        static::created($refreshAudit);
        static::updated($refreshAudit);
        static::registerModelEvent('trashed', $refreshAudit);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->select(['id', 'name']);
    }
}
