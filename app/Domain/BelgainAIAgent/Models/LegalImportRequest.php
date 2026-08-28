<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LegalImportRequest extends Model
{
    use HasUuids;

    protected $table = 'belgian_legal_import_requests';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'referenced_law_date' => 'date',
            'result' => 'array',
        ];
    }
}
