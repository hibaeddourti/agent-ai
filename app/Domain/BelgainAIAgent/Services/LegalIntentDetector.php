<?php

namespace App\Domain\BelgainAIAgent\Services;

use Illuminate\Support\Collection;

class LegalIntentDetector
{
    public function __construct(private readonly GeminiGenerationService $gemini) {}

    public function detect(string $message, Collection $history): array
    {
        $normalizedMessage = $this->normalizeLegalTypos($message);
        $historyText = $history->map(
            fn ($exchange) => ucfirst($exchange->role).": {$exchange->content}"
        )->implode("\n\n");

        $decision = $this->gemini->generateJson(
            <<<'PROMPT'
            Classify a message sent to a Belgian-law assistant backed by Justel legislation.
            Understand the meaning even when the user makes spelling, grammar, or typing mistakes.
            A short expression such as "contrat de travail" is a legal request even when it is not written as a complete question.
            Use legal_search when answering introduces a new legal question or needs new legal sources.
            Use follow_up, explain, summarize, or translate only when the existing conversation already contains what is needed.
            Use greeting only for a simple social greeting.
            Use unrelated for non-legal requests, questions about non-Belgian law, or context-dependent requests when no relevant legal conversation exists.
            search_query must be a self-contained French legal search query when needs_search is true, otherwise an empty string.
            Extract referenced_law_title, referenced_law_date (YYYY-MM-DD), and referenced_eli_identifier only when explicitly present or unambiguously stated by the user. Otherwise return empty strings. Never guess these identifiers.
            PROMPT,
            "Conversation:\n{$historyText}\n\nOriginal message:\n{$message}\n\nNormalized message for intent detection:\n{$normalizedMessage}",
            [
                'type' => 'object',
                'properties' => [
                    'intent' => [
                        'type' => 'string',
                        'enum' => ['legal_search', 'follow_up', 'explain', 'summarize', 'translate', 'greeting', 'unrelated'],
                    ],
                    'needs_search' => ['type' => 'boolean'],
                    'search_query' => ['type' => 'string'],
                    'language' => ['type' => 'string', 'enum' => ['fr', 'nl', 'en']],
                    'referenced_law_title' => ['type' => 'string'],
                    'referenced_law_date' => ['type' => 'string'],
                    'referenced_eli_identifier' => ['type' => 'string'],
                ],
                'required' => [
                    'intent',
                    'needs_search',
                    'search_query',
                    'language',
                    'referenced_law_title',
                    'referenced_law_date',
                    'referenced_eli_identifier',
                ],
            ],
        );

        if (($decision['intent'] ?? null) === 'unrelated' && $normalizedMessage !== $message) {
            $decision['intent'] = 'legal_search';
            $decision['needs_search'] = true;
            $decision['search_query'] = $normalizedMessage;
        }

        return $decision;
    }

    private function normalizeLegalTypos(string $message): string
    {
        $message = (string) preg_replace('/\bcontact(?=\s+de\s+travail\b)/ui', 'contrat', $message);

        $normalized = preg_replace_callback('/\p{L}+/u', function (array $match): string {
            $word = mb_strtolower($match[0]);
            $legalTerms = ['contrat', 'travail', 'licenciement', 'préavis', 'employeur', 'travailleur'];

            foreach ($legalTerms as $term) {
                if ($word !== $term && levenshtein($word, $term) <= 1) {
                    return $term;
                }
            }

            return $match[0];
        }, $message);

        return is_string($normalized) ? $normalized : $message;
    }
}
