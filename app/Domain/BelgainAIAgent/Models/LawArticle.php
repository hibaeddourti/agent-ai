<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LawArticle extends Model
{
    protected $table = 'belgian_law_articles';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_searchable' => 'boolean',
            'embedding' => 'array',
        ];
    }

    public function law(): BelongsTo
    {
        return $this->belongsTo(Law::class);
    }
}
