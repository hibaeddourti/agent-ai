<?php

namespace App\Domain\BelgainAIAgent\Jobs;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use App\Domain\BelgainAIAgent\Models\JurisprudenceImportRequest;
use App\Domain\BelgainAIAgent\Services\CourtDecisionEmbeddingService;
use App\Domain\BelgainAIAgent\Services\JuportalDecisionImporter;
use App\Domain\BelgainAIAgent\Services\JuportalDecisionRelevanceEvaluator;
use App\Domain\BelgainAIAgent\Services\JuportalLocator;
use App\Domain\BelgainAIAgent\Services\JurisprudenceChatService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportMissingJuportalDecision implements ShouldQueue
{
    use Queueable;

    public int $tries = 48;

    public int $timeout = 900;

    public function __construct(public readonly string $requestId) {}

    public function handle(
        JuportalLocator $locator,
        JuportalDecisionImporter $importer,
        CourtDecisionEmbeddingService $embedder,
        JurisprudenceChatService $chat,
        JuportalDecisionRelevanceEvaluator $relevance,
    ): void {
        $request = JurisprudenceImportRequest::query()->findOrFail($this->requestId);

        try {
            $decision = $this->findRelevantDecision($request, $locator, $importer, $relevance);
            if (! $decision) {
                $request->update([
                    'status' => 'not_found',
                    'error' => 'No sufficiently relevant Juportal decision was found.',
                ]);

                return;
            }

            $request->update(['status' => 'embedding']);
            $embedding = $embedder->embed(
                $decision,
                (int) config('belgain_ai_agent.on_demand.embedding_delay', 750),
            );
            if ($embedding['quota_reached']) {
                EmbedCourtDecision::dispatch($decision->id)
                    ->delay((int) config('belgain_ai_agent.on_demand.quota_retry_seconds', 3600))
                    ->onQueue('juportal-imports');
            }

            $result = $chat->respondFromDecision(
                $request->message,
                $decision,
                $request->language,
                embeddingPending: $embedding['quota_reached'],
            );
            $request->update(['status' => 'completed', 'result' => $result, 'error' => null]);
        } catch (Throwable $exception) {
            $request->update([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

            throw $exception;
        }
    }

    private function findRelevantDecision(
        JurisprudenceImportRequest $request,
        JuportalLocator $locator,
        JuportalDecisionImporter $importer,
        JuportalDecisionRelevanceEvaluator $relevance,
    ): ?CourtDecision {
        if ($request->ecli_was_explicit && $request->referenced_ecli) {
            return CourtDecision::query()->where('ecli', $request->referenced_ecli)->first()
                ?? $importer->import($request->referenced_ecli);
        }

        $request->update(['status' => 'locating', 'error' => null]);
        foreach ($locator->search($request->search_query, 5) as $ecli) {
            $request->update(['status' => 'importing', 'referenced_ecli' => $ecli]);
            $decision = CourtDecision::query()->where('ecli', $ecli)->first()
                ?? $importer->import($ecli);

            if ($relevance->isRelevant($decision, $request->message)) {
                return $decision;
            }
        }

        return null;
    }
}
