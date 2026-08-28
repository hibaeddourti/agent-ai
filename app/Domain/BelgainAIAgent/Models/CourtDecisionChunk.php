<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourtDecisionChunk extends Model
{
    protected $table = 'belgian_case_chunks';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'embedding' => 'array',
            'is_active' => 'boolean',
            'is_searchable' => 'boolean',
        ];
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(CourtDecision::class, 'case_id');
    }
}
