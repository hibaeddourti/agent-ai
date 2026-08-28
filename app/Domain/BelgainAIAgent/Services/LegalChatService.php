<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\AgentMessage;
use Illuminate\Support\Collection;
use Throwable;

class LegalChatService
{
    public function __construct(
        private readonly LegalIntentDetector $intentDetector,
        private readonly LegalArticleSearch $articleSearch,
        private readonly GeminiGenerationService $gemini,
        private readonly JustelLegalTextCleaner $cleaner,
        private readonly OnDemandLegalImportCoordinator $onDemandImports,
        private readonly JurisprudenceChatService $jurisprudenceChat,
    ) {}

    public function respond(
        string $message,
        ?string $sessionId = null,
        ?string $requestedLanguage = null,
        bool $allowOnDemandImport = true,
    ): array {
        $history = $this->history($sessionId);
        $decision = $this->intentDetector->detect($message, $history);
        $intent = $this->validIntent($decision['intent'] ?? null);
        if ($this->requiresExistingContext($intent) && $history->isEmpty()) {
            $intent = 'unrelated';
        }

        if ($intent === 'legal_search' && $this->isExplicitJurisprudenceQuestion($message)) {
            return $this->jurisprudenceChat->respond(
                $message,
                $sessionId,
                $requestedLanguage,
                $allowOnDemandImport,
            );
        }

        $needsSearch = $intent === 'legal_search' || (bool) ($decision['needs_search'] ?? false);
        $needsSearch = $needsSearch && $intent !== 'unrelated' && $intent !== 'greeting';
        $searchQuery = trim((string) ($decision['search_query'] ?? '')) ?: $message;
        $language = $requestedLanguage ?: $this->validLanguage($decision['language'] ?? null);
        $articles = $needsSearch
            ? $this->articleSearch->search($searchQuery, 5)
            : new Collection;

        if ($needsSearch && $articles->isEmpty() && $allowOnDemandImport) {
            $provisionalContext = $this->articleSearch->bestAvailable($searchQuery);
            $import = $this->onDemandImports->queue(
                $message,
                $searchQuery,
                $language,
                $sessionId,
                $decision,
            );
            $provisionalAnswer = $import->provisional_answer ?: $this->provisionalAnswer(
                $message,
                $searchQuery,
                $language,
                $provisionalContext,
            );

            if ($import->provisional_answer === null) {
                $import->update(['provisional_answer' => $provisionalAnswer]);
            }

            return [
                'status' => 'collecting',
                'intent' => $intent,
                'searched_laws' => true,
                'answer_type' => 'provisional',
                'answer' => $provisionalAnswer,
                'final_answer_pending' => true,
                'sources' => [],
                'provisional_sources' => $provisionalContext->map(fn ($article) => [
                    'article_number' => $article->article_number,
                    'title' => $article->law->title,
                    'source_url' => $article->law->source_url.'#Art.'.$article->article_number,
                    'relevance' => (float) $article->relevance,
                ])->values()->all(),
                'import_request_id' => $import->id,
                'status_url' => url('/api/belgian-ai-agent/justel/import-requests/'.$import->id),
            ];
        }

        $answer = match (true) {
            $needsSearch && $articles->isEmpty() => $this->missingSourcesAnswer($language),
            $intent === 'unrelated' => $this->outOfScopeAnswer($language),
            $intent === 'greeting' => $this->greetingAnswer($language),
            default => $this->gemini->generate(
                $this->systemInstruction($language),
                $this->answerPrompt($message, $intent, $history, $articles),
            ),
        };

        AgentMessage::query()->create([
            'session_id' => $sessionId,
            'role' => 'user',
            'content' => $message,
        ]);
        AgentMessage::query()->create([
            'session_id' => $sessionId,
            'role' => 'assistant',
            'content' => $answer,
        ]);

        return [
            'status' => 'completed',
            'intent' => $intent,
            'searched_laws' => $needsSearch,
            'answer' => $answer,
            'sources' => $articles->map(fn ($article) => [
                'article_number' => $article->article_number,
                'title' => $article->law->title,
                'source_url' => $article->law->source_url.'#Art.'.$article->article_number,
                'relevance' => isset($article->relevance) ? (float) $article->relevance : null,
            ])->values()->all(),
        ];
    }

    private function provisionalAnswer(
        string $message,
        string $searchQuery,
        string $language,
        Collection $context,
    ): string {
        try {
            $localContext = $context->map(
                fn ($article) => "[Article {$article->article_number} - {$article->law->title}]\n".$this->cleaner->clean(
                    $article->content,
                    $article->article_number,
                )
            )->implode("\n\n---\n\n");

            return $this->gemini->generate(
                <<<PROMPT
                You prepare an immediate provisional response while official Belgian Justel sources are being imported.
                Answer in {$language}.
                Clearly begin by saying that this is a provisional, unverified orientation and that a sourced final answer is being prepared.
                Use only CURRENT POSTGRESQL CONTEXT below for legal information.
                It may be only generally related: explain useful general context but clearly say it does not yet answer the exact question.
                If CURRENT POSTGRESQL CONTEXT is empty or insufficient, only explain how you understand the question and that collection is in progress.
                Do not state a precise legal rule, deadline, amount, condition, exception, article number, or legal conclusion.
                Do not cite or invent sources. Do not use outside knowledge as if it were verified Belgian law.
                Keep the response concise and useful.
                PROMPT,
                "CURRENT POSTGRESQL CONTEXT:\n{$localContext}\n\nINTERPRETED LEGAL SEARCH:\n{$searchQuery}\n\nCLIENT MESSAGE:\n{$message}",
            );
        } catch (Throwable) {
            return match ($language) {
                'nl' => 'Voorlopige, niet-geverifieerde reactie: ik heb uw juridische vraag begrepen. De officiële Justel-bron wordt momenteel geïmporteerd; daarna volgt een definitief antwoord met bronnen.',
                'en' => 'Provisional, unverified response: I understood your legal question. The official Justel source is being imported, after which a final sourced answer will be available.',
                default => 'Réponse provisoire non vérifiée : j’ai compris votre question juridique. La source officielle Justel est en cours d’importation ; une réponse finale accompagnée de ses sources sera ensuite disponible.',
            };
        }
    }

    private function history(?string $sessionId): Collection
    {
        if ($sessionId === null) {
            return new Collection;
        }

        return AgentMessage::query()
            ->where('session_id', $sessionId)
            ->latest('id')
            ->limit(12)
            ->get()
            ->reverse()
            ->values();
    }

    private function systemInstruction(string $language): string
    {
        return <<<PROMPT
        You are an AI assistant for Belgian legislation.
        Answer in {$language}.
        For legal claims, use only the official Justel articles included in OFFICIAL LEGAL SOURCES below.
        Never invent an article, rule, deadline, or legal conclusion.
        Cite supporting provisions as [Article X].
        If the sources are insufficient, say so clearly instead of using outside legal knowledge.
        You may translate, summarize, or explain the supplied conversation without performing a new legal search.
        Give clear practical information, distinguish general information from legal advice, and recommend professional advice when facts materially affect the outcome.
        PROMPT;
    }

    private function answerPrompt(string $message, string $intent, Collection $history, Collection $articles): string
    {
        $conversation = $history->map(
            fn ($exchange) => ucfirst($exchange->role).": {$exchange->content}"
        )->implode("\n\n");
        $sources = $articles->map(
            fn ($article) => "[Article {$article->article_number}]\n".$this->cleaner->clean(
                $article->content,
                $article->article_number,
            )
        )->implode("\n\n---\n\n");

        return <<<PROMPT
        INTENT: {$intent}

        PREVIOUS CONVERSATION:
        {$conversation}

        OFFICIAL LEGAL SOURCES:
        {$sources}

        CLIENT MESSAGE:
        {$message}
        PROMPT;
    }

    private function validIntent(mixed $intent): string
    {
        $allowed = ['legal_search', 'follow_up', 'explain', 'summarize', 'translate', 'greeting', 'unrelated'];

        return is_string($intent) && in_array($intent, $allowed, true) ? $intent : 'legal_search';
    }

    private function validLanguage(mixed $language): string
    {
        return is_string($language) && in_array($language, ['fr', 'nl', 'en'], true) ? $language : 'fr';
    }

    private function requiresExistingContext(string $intent): bool
    {
        return in_array($intent, ['follow_up', 'explain', 'summarize', 'translate'], true);
    }

    private function isExplicitJurisprudenceQuestion(string $message): bool
    {
        return (bool) preg_match(
            '/(?:\bjurisprudence\b|\bjuportal\b|\barr[eê]t\b|\bjugement\b|\bdécision\s+judiciaire\b|ECLI:BE:)/ui',
            $message,
        );
    }

    private function outOfScopeAnswer(string $language): string
    {
        return match ($language) {
            'nl' => 'Ik kan alleen vragen beantwoorden over de Belgische wetgeving die beschikbaar is in onze Justel-databank.',
            'en' => 'I can only answer questions about Belgian legislation available in our Justel database.',
            default => 'Je peux uniquement répondre aux questions concernant la législation belge disponible dans notre base Justel.',
        };
    }

    private function greetingAnswer(string $language): string
    {
        return match ($language) {
            'nl' => 'Hallo! Stel me een vraag over de Belgische wetgeving in onze Justel-databank.',
            'en' => 'Hello! Ask me a question about Belgian legislation in our Justel database.',
            default => 'Bonjour ! Posez-moi une question sur la législation belge présente dans notre base Justel.',
        };
    }

    private function missingSourcesAnswer(string $language): string
    {
        return match ($language) {
            'nl' => 'Deze vraag heeft wel betrekking op het Belgische recht, maar ik beschik momenteel niet over voldoende relevante Justel-bronnen in de databank om betrouwbaar te antwoorden. Raadpleeg de officiële tekst of een juridisch professional.',
            'en' => 'This question concerns Belgian law, but I currently do not have sufficiently relevant Justel sources in the database to answer reliably. Please consult the official text or a legal professional.',
            default => 'Cette question concerne bien le droit belge, mais je ne dispose pas actuellement de sources Justel suffisamment pertinentes dans la base pour répondre de manière fiable. Je vous conseille de consulter le texte officiel ou un professionnel du droit.',
        };
    }
}
