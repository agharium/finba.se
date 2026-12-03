<?php

namespace App\Models;

use App\Models\Concerns\TracksUpdatedBy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'commitment_id',
    'channel',
    'status',
    'error',
])]
class CommitmentLog extends Model
{
    use HasUuids;
    use TracksUpdatedBy;

    public function commitment(): BelongsTo
    {
        return $this->belongsTo(Commitment::class);
    }
}
