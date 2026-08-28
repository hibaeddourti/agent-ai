<?php

namespace App\Domain\BelgainAIAgent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Law extends Model
{
    protected $table = 'belgian_laws';

    public $timestamps = false;

    protected $guarded = [];

    public function articles(): HasMany
    {
        return $this->hasMany(LawArticle::class, 'law_id')->orderBy('id');
    }
}
