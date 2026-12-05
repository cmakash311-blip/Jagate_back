<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class FamilyMember extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'flat_id',
        'primary_resident_id',
        'user_id',
        'name',
        'relationship',
        'mobile',
        'email',
        'can_invite_visitors',
        'can_approve_visitors',
        'can_manage_vehicles',
        'can_view_maintenance',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'can_invite_visitors' => 'boolean',
            'can_approve_visitors' => 'boolean',
            'can_manage_vehicles' => 'boolean',
            'can_view_maintenance' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function primaryResident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'primary_resident_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
