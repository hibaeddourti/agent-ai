<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\CourtDecision;

class JuportalDecisionRelevanceEvaluator
{
    public function __construct(private readonly GeminiGenerationService $gemini) {}

    public function isRelevant(CourtDecision $decision, string $question): bool
    {
        $sample = mb_substr(trim(($decision->summary ?? '')."\n\n".$decision->content), 0, 14000);
        $result = $this->gemini->generateJson(
            <<<'PROMPT'
            Decide whether this Belgian court decision can directly help answer the legal question.
            Be strict: sharing generic legal words such as responsibility, obligation, suspension, court, or law is not enough.
            The decision must address the same legal mechanism or a materially equivalent issue.
            Understand French, Dutch, German, and English.
            Return relevant=false when the subject is different or the extract is insufficient.
            PROMPT,
            "QUESTION:\n{$question}\n\nDECISION ECLI:\n{$decision->ecli}\n\nDECISION EXTRACT:\n{$sample}",
            [
                'type' => 'object',
                'properties' => [
                    'relevant' => ['type' => 'boolean'],
                    'reason' => ['type' => 'string'],
                ],
                'required' => ['relevant', 'reason'],
            ],
        );

        return (bool) ($result['relevant'] ?? false);
    }
}
