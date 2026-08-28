<?php

namespace App\Domain\BelgainAIAgent\Http\Controllers;

use App\Domain\BelgainAIAgent\Services\JustelLegalTextCleaner;
use App\Domain\BelgainAIAgent\Services\LegalArticleSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LegalSearchController
{
    public function __invoke(
        Request $request,
        LegalArticleSearch $search,
        JustelLegalTextCleaner $cleaner,
    ): JsonResponse {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:2000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);
        $articles = $search->search($validated['question'], $validated['limit'] ?? 5);

        return response()->json([
            'data' => [
                'question' => $validated['question'],
                'articles' => $articles->map(fn ($article) => [
                    'article_number' => $article->article_number,
                    'content' => $cleaner->clean($article->content, $article->article_number),
                    'is_active' => $article->is_active,
                    'relevance' => isset($article->relevance) ? (float) $article->relevance : null,
                    'law' => $article->law->title,
                    'eli_identifier' => $article->law->eli_identifier,
                    'source_url' => $article->law->source_url.'#Art.'.$article->article_number,
                ])->values(),
            ],
        ]);
    }
}
