<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Scope residents matching a user by explicit link, mobile, or email.
     */
    public function scopeWhereMatchesUser(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user): void {
            $q->where('user_id', $user->id);
            if (! empty($user->phone)) {
                $q->orWhere('mobile', $user->phone);
            }
            if (! empty($user->email)) {
                $q->orWhere('email', strtolower($user->email));
            }
        });
    }

    /**
     * Resolve all active flat IDs linked to a user via Resident or FamilyMember profiles.
     *
     * @return array<int, int>
     */
    public static function resolveActiveFlatIdsForUser(User $user): array
    {
        $residentFlats = self::query()
            ->whereMatchesUser($user)
            ->where('account_status', 'active')
            ->pluck('flat_id')
            ->all();

        $familyFlats = FamilyMember::query()
            ->where(function (Builder $q) use ($user): void {
                $q->where('user_id', $user->id);
                if (! empty($user->phone)) {
                    $q->orWhere('mobile', $user->phone);
                }
                if (! empty($user->email)) {
                    $q->orWhere('email', strtolower($user->email));
                }
            })
            ->where('is_active', true)
            ->pluck('flat_id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($residentFlats, $familyFlats))));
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
