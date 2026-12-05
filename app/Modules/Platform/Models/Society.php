<?php

namespace App\Modules\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Society extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'logo_path',
        'address_line_1',
        'address_line_2',
        'city',
        'state',
        'pin_code',
        'contact_name',
        'contact_phone',
        'contact_email',
        'registration_number',
        'pan_number',
        'gst_number',
        'rules_and_regulations',
        'status',
        'is_active',
        'timezone',
        'currency',
        'date_format',
        'financial_year_start_month',
        'default_language',
        'primary_admin_user_id',
        'settings',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'settings' => 'array',
            'financial_year_start_month' => 'integer',
        ];
    }

    public function primaryAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'primary_admin_user_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function latestSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    public function userSocieties(): HasMany
    {
        return $this->hasMany(UserSociety::class);
    }

    public function moduleOverrides(): HasMany
    {
        return $this->hasMany(SocietyModule::class);
    }
}
