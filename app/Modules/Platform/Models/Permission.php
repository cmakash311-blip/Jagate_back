<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $fillable = [
        'scope',
        'module',
        'action',
        'slug',
        'description',
    ];
}
