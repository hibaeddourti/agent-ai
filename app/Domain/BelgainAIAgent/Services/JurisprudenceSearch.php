<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\CourtDecisionChunk;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class JurisprudenceSearch
{
    private ?Collection $lastSemanticCandidates = null;

    private ?string $lastSemanticQuestion = null;

    public function __construct(private readonly GeminiEmbeddingService $gemini) {}

    public function bestAvailable(string $question, int $limit = 3): Collection
    {
        if ($this->lastSemanticQuestion !== $question || $this->lastSemanticCandidates === null) {
            return new Collection;
        }

        $minimum = (float) config('belgain_ai_agent.search.provisional_minimum_relevance', 0.50);

        return $this->lastSemanticCandidates
            ->filter(fn ($chunk) => (float) $chunk->relevance >= $minimum)
            ->take($limit)
            ->values();
    }

    public function search(string $question, int $limit = 5): Collection
    {
        if (! CourtDecisionChunk::query()
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->whereNotNull('embedding')
            ->exists()) {
            return $this->fullTextSearch($question, $limit);
        }

        $query = CourtDecisionChunk::query()
            ->with('decision:id,ecli,court,decision_date,title,source_url,pdf_url')
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->whereNotNull('embedding');
        $questionEmbedding = $this->gemini->embedQuery($question);
        $minimum = (float) config('belgain_ai_agent.juportal.minimum_relevance', 0.62);

        if (DB::getDriverName() === 'pgsql') {
            $vector = '['.implode(',', $questionEmbedding).']';

            $candidates = $query
                ->select('belgian_case_chunks.*')
                ->selectRaw('1 - (embedding <=> ?::vector) AS relevance', [$vector])
                ->orderByRaw('embedding <=> ?::vector', [$vector])
                ->limit($limit)
                ->get();
            $this->lastSemanticQuestion = $question;
            $this->lastSemanticCandidates = $candidates;

            return $candidates->filter(fn ($chunk) => (float) $chunk->relevance >= $minimum)->values();
        }

        $candidates = $query->get()
            ->map(function ($chunk) use ($questionEmbedding) {
                $chunk->relevance = array_sum(array_map(
                    fn (float $a, float $b): float => $a * $b,
                    $chunk->embedding,
                    $questionEmbedding,
                ));

                return $chunk;
            })
            ->sortByDesc('relevance')
            ->take($limit)
            ->values();
        $this->lastSemanticQuestion = $question;
        $this->lastSemanticCandidates = $candidates;

        return $candidates->filter(fn ($chunk) => (float) $chunk->relevance >= $minimum)->values();
    }

    private function fullTextSearch(string $question, int $limit): Collection
    {
        $words = collect(preg_split('/[^\p{L}\d]+/u', mb_strtolower($question)) ?: [])
            ->filter(fn ($word) => mb_strlen($word) >= 4)
            ->unique()
            ->take(8)
            ->values();
        if ($words->isEmpty()) {
            return new Collection;
        }

        $query = CourtDecisionChunk::query()
            ->with('decision:id,ecli,court,decision_date,title,source_url,pdf_url')
            ->where('is_active', true)
            ->where('is_searchable', true);
        $query->where(function ($builder) use ($words): void {
            foreach ($words as $word) {
                $builder->orWhereRaw('LOWER(content) LIKE ?', ['%'.$word.'%']);
            }
        });

        return $query->limit($limit)->get();
    }
}
