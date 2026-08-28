<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class JurisprudenceImportRequest extends Model
{
    use HasUuids;

    protected $table = 'belgian_jurisprudence_import_requests';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ecli_was_explicit' => 'boolean',
            'result' => 'array',
        ];
    }
}
