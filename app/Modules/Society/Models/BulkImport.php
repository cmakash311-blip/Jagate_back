<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkImport extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'uploaded_by',
        'import_type',
        'original_filename',
        'status',
        'total_rows',
        'success_rows',
        'failed_rows',
        'error_report',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'success_rows' => 'integer',
            'failed_rows' => 'integer',
            'error_report' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
