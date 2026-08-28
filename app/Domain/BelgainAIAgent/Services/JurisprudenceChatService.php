<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use Illuminate\Support\Collection;
use Throwable;

class JurisprudenceChatService
{
    public function __construct(
        private readonly JuportalQuestionAnalyzer $analyzer,
        private readonly JurisprudenceSearch $search,
        private readonly GeminiGenerationService $gemini,
        private readonly OnDemandJurisprudenceImportCoordinator $imports,
    ) {}

    public function respond(
        string $message,
        ?string $sessionId = null,
        ?string $requestedLanguage = null,
        bool $allowOnDemandImport = true,
    ): array {
        $analysis = $this->analyzer->analyze($message);
        $language = $requestedLanguage ?: $this->language($analysis['language'] ?? null);
        if (! (bool) ($analysis['is_case_law_question'] ?? false)) {
            return [
                'status' => 'completed',
                'answer' => $this->outOfScope($language),
                'sources' => [],
            ];
        }

        $query = trim((string) ($analysis['search_query'] ?? '')) ?: $message;
        $chunks = $this->search->search($query, 5);
        if ($chunks->isEmpty() && $allowOnDemandImport) {
            $provisionalContext = $this->search->bestAvailable($query);
            $request = $this->imports->queue(
                $message,
                $query,
                $language,
                $sessionId,
                $this->ecli($analysis['referenced_ecli'] ?? null),
            );
            $answer = $request->provisional_answer ?: $this->provisionalAnswer(
                $message,
                $query,
                $language,
                $provisionalContext,
            );
            if ($request->provisional_answer === null) {
                $request->update(['provisional_answer' => $answer]);
            }

            return [
                'status' => 'collecting',
                'answer_type' => 'provisional',
                'answer' => $answer,
                'final_answer_pending' => true,
                'sources' => [],
                'provisional_sources' => $provisionalContext->map(fn ($chunk) => [
                    'ecli' => $chunk->decision->ecli,
                    'court' => $chunk->decision->court,
                    'decision_date' => $chunk->decision->decision_date?->format('Y-m-d'),
                    'source_url' => $chunk->decision->source_url,
                    'pdf_url' => $chunk->decision->pdf_url,
                    'relevance' => (float) $chunk->relevance,
                ])->unique('ecli')->values()->all(),
                'import_request_id' => $request->id,
                'status_url' => url('/api/belgian-ai-agent/juportal/import-requests/'.$request->id),
            ];
        }

        $answer = $chunks->isEmpty()
            ? $this->missingSources($language)
            : $this->gemini->generate(
                $this->systemInstruction($language),
                $this->answerPrompt($message, $chunks),
            );

        return [
            'status' => 'completed',
            'answer' => $answer,
            'sources' => $chunks->map(fn ($chunk) => [
                'ecli' => $chunk->decision->ecli,
                'court' => $chunk->decision->court,
                'decision_date' => $chunk->decision->decision_date?->format('Y-m-d'),
                'source_url' => $chunk->decision->source_url,
                'pdf_url' => $chunk->decision->pdf_url,
                'relevance' => isset($chunk->relevance) ? (float) $chunk->relevance : null,
            ])->unique('ecli')->values()->all(),
        ];
    }

    public function respondFromDecision(
        string $message,
        CourtDecision $decision,
        string $language,
        bool $embeddingPending = false,
    ): array {
        $chunks = $this->bestChunks($decision, $message);
        $extracts = $chunks->map(fn ($chunk) => $chunk->content)->implode("\n\n---\n\n");
        $summary = mb_substr((string) $decision->summary, 0, 8000);
        $answer = $this->gemini->generate(
            $this->systemInstruction($language),
            "OFFICIAL JUPORTAL DECISION:\n[{$decision->ecli}]\nCourt: {$decision->court}\nDate: {$decision->decision_date?->format('Y-m-d')}\n\nSUMMARY:\n{$summary}\n\nRELEVANT PDF EXTRACTS:\n{$extracts}\n\nCLIENT MESSAGE:\n{$message}",
        );

        return [
            'status' => 'completed',
            'answer' => $answer,
            'embedding_pending' => $embeddingPending,
            'sources' => [[
                'ecli' => $decision->ecli,
                'court' => $decision->court,
                'decision_date' => $decision->decision_date?->format('Y-m-d'),
                'source_url' => $decision->source_url,
                'pdf_url' => $decision->pdf_url,
            ]],
        ];
    }

    private function systemInstruction(string $language): string
    {
        return "You answer in {$language} about Belgian case law. Use only the supplied official Juportal extracts. Never invent a judgment, rule, or conclusion. Cite decisions with [ECLI:...]. Clearly distinguish a court decision from legislation and state when the extracts are insufficient.";
    }

    private function answerPrompt(string $message, Collection $chunks): string
    {
        $sources = $chunks->map(fn ($chunk) => "[{$chunk->decision->ecli}]\nCourt: {$chunk->decision->court}\nDate: {$chunk->decision->decision_date?->format('Y-m-d')}\n{$chunk->content}")->implode("\n\n---\n\n");

        return "OFFICIAL JUPORTAL EXTRACTS:\n{$sources}\n\nCLIENT MESSAGE:\n{$message}";
    }

    private function bestChunks(CourtDecision $decision, string $question): Collection
    {
        preg_match_all('/[\p{L}\d]+/u', mb_strtolower($question), $matches);
        $terms = collect($matches[0] ?? [])
            ->filter(fn (string $term) => mb_strlen($term) >= 5)
            ->unique()
            ->values();

        return $decision->chunks()
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->get()
            ->map(function ($chunk) use ($terms) {
                $content = mb_strtolower($chunk->content);
                $chunk->temporary_score = $terms->sum(
                    fn (string $term): int => substr_count($content, $term),
                );

                return $chunk;
            })
            ->sortByDesc('temporary_score')
            ->take(6)
            ->values();
    }

    private function provisionalAnswer(
        string $message,
        string $query,
        string $language,
        Collection $context,
    ): string {
        try {
            $localContext = $context->map(
                fn ($chunk) => "[{$chunk->decision->ecli}]\nCourt: {$chunk->decision->court}\n{$chunk->content}"
            )->implode("\n\n---\n\n");

            return $this->gemini->generate(
                "Answer in {$language}. Begin by saying this is a provisional orientation while an official Juportal decision and PDF are being imported. Use only CURRENT POSTGRESQL CONTEXT for legal information. The context may be only generally related: provide useful general context but explicitly say it does not yet answer the exact question. If it is empty or insufficient, only explain how you understand the question and that collection is in progress. Do not invent a holding, court, date, ECLI, rule, or conclusion.",
                "CURRENT POSTGRESQL CONTEXT:\n{$localContext}\n\nSEARCH:\n{$query}\n\nQUESTION:\n{$message}",
            );
        } catch (Throwable) {
            return match ($language) {
                'nl' => 'Voorlopige, niet-geverifieerde reactie: uw vraag over Belgische rechtspraak is begrepen. De officiële Juportal-beslissing en pdf worden geïmporteerd.',
                'en' => 'Provisional, unverified response: your Belgian case-law question is understood. The official Juportal decision and PDF are being imported.',
                default => 'Réponse provisoire non vérifiée : votre question de jurisprudence belge est comprise. La décision officielle Juportal et son PDF sont en cours d’importation.',
            };
        }
    }

    private function ecli(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^ECLI:BE:/i', trim($value)) ? strtoupper(trim($value)) : null;
    }

    private function language(mixed $value): string
    {
        return is_string($value) && in_array($value, ['fr', 'nl', 'en'], true) ? $value : 'fr';
    }

    private function outOfScope(string $language): string
    {
        return match ($language) {
            'nl' => 'Deze assistent beantwoordt alleen vragen over Belgische rechtspraak die in Juportal beschikbaar is.',
            'en' => 'This assistant only answers questions about Belgian case law available in Juportal.',
            default => 'Cet assistant répond uniquement aux questions concernant la jurisprudence belge disponible dans Juportal.',
        };
    }

    private function missingSources(string $language): string
    {
        return match ($language) {
            'nl' => 'Deze vraag betreft Belgische rechtspraak, maar er is geen voldoende relevante Juportal-bron gevonden.',
            'en' => 'This concerns Belgian case law, but no sufficiently relevant Juportal source was found.',
            default => 'Cette question concerne la jurisprudence belge, mais aucune source Juportal suffisamment pertinente n’a été trouvée.',
        };
    }
}
