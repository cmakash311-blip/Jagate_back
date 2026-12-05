<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Visitor extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'name',
        'phone',
        'visitor_type',
        'company_name',
        'vehicle_number',
        'photo_path',
        'id_proof_type',
        'id_proof_last4',
        'is_blacklisted',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_blacklisted' => 'boolean',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(VisitorEntry::class);
    }
}
