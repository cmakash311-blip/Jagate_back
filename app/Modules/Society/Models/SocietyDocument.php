<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SocietyDocument extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'owner_type',
        'owner_id',
        'document_type',
        'title',
        'file_path',
        'mime_type',
        'size_bytes',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'size_bytes' => 'integer',
        ];
    }
}
