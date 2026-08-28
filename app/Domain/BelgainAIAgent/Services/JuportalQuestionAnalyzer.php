<?php

namespace App\Domain\BelgainAIAgent\Services;

class JuportalQuestionAnalyzer
{
    public function __construct(private readonly GeminiGenerationService $gemini) {}

    public function analyze(string $message): array
    {
        return $this->gemini->generateJson(
            <<<'PROMPT'
            Analyze a message for a Belgian case-law assistant backed only by Juportal.
            Understand spelling mistakes. Determine whether it asks about Belgian case law, a Belgian judgment, a court decision, or how Belgian courts interpret a legal issue.
            Produce a concise French search query suitable for the Juportal full-text search engine.
            Extract a complete ECLI only if explicitly present. Never invent one.
            Detect the desired response language.
            PROMPT,
            $message,
            [
                'type' => 'object',
                'properties' => [
                    'is_case_law_question' => ['type' => 'boolean'],
                    'search_query' => ['type' => 'string'],
                    'referenced_ecli' => ['type' => 'string'],
                    'language' => ['type' => 'string', 'enum' => ['fr', 'nl', 'en']],
                ],
                'required' => ['is_case_law_question', 'search_query', 'referenced_ecli', 'language'],
            ],
        );
    }
}
