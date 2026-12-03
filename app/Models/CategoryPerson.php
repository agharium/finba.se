<?php

namespace App\Models;

use App\Models\Concerns\TracksUpdatedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

class CategoryPerson extends Pivot
{
    use TracksUpdatedBy;

    protected $table = 'category_person';

    public $incrementing = false;
}
