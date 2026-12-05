<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Resident extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'user_id',
        'flat_id',
        'resident_type',
        'name',
        'mobile',
        'email',
        'photo_path',
        'emergency_contact_name',
        'emergency_contact_phone',
        'relationship_with_flat',
        'move_in_date',
        'move_out_date',
        'verification_status',
        'verified_at',
        'verified_by',
        'account_status',
        'is_primary_contact',
    ];

    protected function casts(): array
    {
        return [
            'move_in_date' => 'date',
            'move_out_date' => 'date',
            'verified_at' => 'datetime',
            'is_primary_contact' => 'boolean',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function familyMembers(): HasMany
    {
        return $this->hasMany(FamilyMember::class, 'primary_resident_id');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }
}
