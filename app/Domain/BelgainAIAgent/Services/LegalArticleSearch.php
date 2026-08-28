<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\LawArticle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class LegalArticleSearch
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
            ->filter(fn (LawArticle $article) => (float) $article->relevance >= $minimum)
            ->take($limit)
            ->values();
    }

    public function search(string $question, int $limit = 5): Collection
    {
        if ($this->hasSemanticIndex()) {
            return $this->semanticSearch($question, $limit);
        }

        $keywords = $this->keywords($question);
        if ($keywords === []) {
            return new Collection;
        }

        $query = LawArticle::query()
            ->with('law:id,eli_identifier,title,source_url')
            ->where('belgian_law_articles.is_active', true)
            ->where('belgian_law_articles.is_searchable', true);

        if (DB::getDriverName() === 'pgsql') {
            $searchExpression = $this->webSearchExpression($keywords);
            $results = (clone $query)
                ->select('belgian_law_articles.*')
                ->selectRaw("ts_rank_cd(to_tsvector('french', content), websearch_to_tsquery('french', ?)) AS relevance", [$searchExpression])
                ->whereRaw("to_tsvector('french', content) @@ websearch_to_tsquery('french', ?)", [$searchExpression])
                ->orderByDesc('relevance')
                ->limit($limit)
                ->get();

            if ($results->isNotEmpty()) {
                return $results;
            }
        }

        return $query
            ->where(function ($articles) use ($keywords): void {
                foreach ($keywords as $keyword) {
                    $articles->orWhereRaw('LOWER(content) LIKE ?', ['%'.mb_strtolower($keyword).'%']);
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    private function semanticSearch(string $question, int $limit): Collection
    {
        $minimumRelevance = (float) config('belgain_ai_agent.search.minimum_relevance', 0.65);
        $query = LawArticle::query()
            ->with('law:id,eli_identifier,title,source_url')
            ->where('belgian_law_articles.is_active', true)
            ->where('belgian_law_articles.is_searchable', true)
            ->whereNotNull('belgian_law_articles.embedding');

        $questionEmbedding = $this->gemini->embedQuery($question);

        if (DB::getDriverName() === 'pgsql') {
            $vector = $this->vectorLiteral($questionEmbedding);

            $candidates = $query
                ->select('belgian_law_articles.*')
                ->selectRaw('1 - (embedding <=> ?::vector) AS relevance', [$vector])
                ->orderByRaw('embedding <=> ?::vector', [$vector])
                ->limit($limit)
                ->get();
            $this->lastSemanticQuestion = $question;
            $this->lastSemanticCandidates = $candidates;

            return $candidates
                ->filter(fn (LawArticle $article) => (float) $article->relevance >= $minimumRelevance)
                ->values();
        }

        $candidates = $query->get()
            ->map(function (LawArticle $article) use ($questionEmbedding): LawArticle {
                $article->relevance = $this->cosineSimilarity($article->embedding, $questionEmbedding);

                return $article;
            })
            ->sortByDesc('relevance')
            ->take($limit)
            ->values();
        $this->lastSemanticQuestion = $question;
        $this->lastSemanticCandidates = $candidates;

        return $candidates
            ->filter(fn (LawArticle $article) => (float) $article->relevance >= $minimumRelevance)
            ->values();
    }

    private function hasSemanticIndex(): bool
    {
        return LawArticle::query()
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->whereNotNull('embedding')
            ->exists();
    }

    private function cosineSimilarity(array $left, array $right): float
    {
        return array_sum(array_map(
            fn (float $a, float $b): float => $a * $b,
            $left,
            $right,
        ));
    }

    private function vectorLiteral(array $embedding): string
    {
        return '['.implode(',', $embedding).']';
    }

    private function webSearchExpression(array $keywords): string
    {
        $phrases = [];
        for ($index = 0; $index < count($keywords) - 1; $index++) {
            $phrases[] = '"'.$keywords[$index].' '.$keywords[$index + 1].'"';
        }

        return implode(' OR ', [...$phrases, ...$keywords]);
    }

    private function keywords(string $question): array
    {
        $stopWords = ['avec', 'dans', 'pour', 'quel', 'quelle', 'quels', 'quelles', 'comment', 'est', 'sont', 'une', 'des', 'les', 'mon', 'mes', 'sur', 'contrat', 'travail'];
        preg_match_all('/[\p{L}\d\/]+/u', mb_strtolower($question), $matches);

        return collect($matches[0])
            ->filter(fn (string $word) => mb_strlen($word) >= 3 && ! in_array($word, $stopWords, true))
            ->unique()
            ->values()
            ->all();
    }
}
