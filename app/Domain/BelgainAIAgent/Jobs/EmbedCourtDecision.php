<?php

namespace App\Domain\BelgainAIAgent\Jobs;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use App\Domain\BelgainAIAgent\Services\CourtDecisionEmbeddingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EmbedCourtDecision implements ShouldQueue
{
    use Queueable;

    public int $tries = 48;

    public int $timeout = 900;

    public function __construct(public readonly int $decisionId) {}

    public function handle(CourtDecisionEmbeddingService $embedder): void
    {
        $decision = CourtDecision::query()->findOrFail($this->decisionId);
        $result = $embedder->embed(
            $decision,
            (int) config('belgain_ai_agent.on_demand.embedding_delay', 750),
        );

        if ($result['quota_reached']) {
            $this->release((int) config('belgain_ai_agent.on_demand.quota_retry_seconds', 3600));
        }
    }
}
