<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourtDecision extends Model
{
    protected $table = 'belgian_court_cases';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['decision_date' => 'date'];
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(CourtDecisionChunk::class, 'case_id')->orderBy('id');
    }
}
