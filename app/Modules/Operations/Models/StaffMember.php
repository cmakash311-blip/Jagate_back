<?php

namespace App\Modules\Operations\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StaffMember extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'user_id',
        'employee_code',
        'name',
        'phone',
        'role_type',
        'shift_type',
        'daily_start_time',
        'daily_end_time',
        'monthly_salary_paise',
        'joining_date',
        'status',
    ];

    protected $appends = [
        'monthly_salary_inr',
    ];

    protected function casts(): array
    {
        return [
            'monthly_salary_paise' => 'integer',
            'joining_date' => 'date:Y-m-d',
        ];
    }

    public function getMonthlySalaryInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->monthly_salary_paise);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(StaffAttendance::class)->orderByDesc('attendance_date')->orderByDesc('id');
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(StaffLeave::class)->orderByDesc('id');
    }
}
