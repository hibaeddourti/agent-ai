<?php

namespace App\Domain\BelgainAIAgent\Jobs;

use App\Domain\BelgainAIAgent\Models\Law;
use App\Domain\BelgainAIAgent\Models\LegalImportRequest;
use App\Domain\BelgainAIAgent\Services\JustelLawImporter;
use App\Domain\BelgainAIAgent\Services\JustelOnDemandLocator;
use App\Domain\BelgainAIAgent\Services\LawEmbeddingService;
use App\Domain\BelgainAIAgent\Services\LegalChatService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportMissingJustelLaw implements ShouldQueue
{
    use Queueable;

    public int $tries = 48;

    public int $timeout = 600;

    public function __construct(public readonly string $requestId) {}

    public function handle(
        JustelOnDemandLocator $locator,
        JustelLawImporter $importer,
        LawEmbeddingService $embedder,
        LegalChatService $chat,
    ): void {
        $request = LegalImportRequest::query()->findOrFail($this->requestId);

        try {
            $law = $this->existingLaw($request);

            if (! $law) {
                $request->update(['status' => 'locating', 'error' => null]);
                $source = $locator->locate([
                    'search_query' => $request->search_query,
                    'referenced_law_title' => $request->referenced_law_title,
                    'referenced_law_date' => $request->referenced_law_date?->format('Y-m-d'),
                    'referenced_eli_identifier' => $request->referenced_eli_identifier,
                ]);

                if (! $source) {
                    $request->update([
                        'status' => 'not_found',
                        'error' => 'No official Justel law could be identified with sufficient confidence.',
                    ]);

                    return;
                }

                $request->update([
                    'status' => 'importing',
                    'referenced_eli_identifier' => $source->eli_identifier,
                ]);
                $law = $importer->import($source->source_url);
                $source->update(['status' => 'imported', 'title' => $law->title, 'last_error' => null]);
            }

            $request->update(['status' => 'embedding']);
            $embedding = $embedder->embed($law, (int) config('belgain_ai_agent.on_demand.embedding_delay', 750));

            if ($embedding['quota_reached']) {
                $request->update([
                    'status' => 'waiting_for_embedding',
                    'error' => 'Gemini embedding quota reached; the job will resume automatically.',
                ]);
                $this->release((int) config('belgain_ai_agent.on_demand.quota_retry_seconds', 3600));

                return;
            }

            $result = $chat->respond(
                $request->message,
                $request->session_id,
                $request->language,
                allowOnDemandImport: false,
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

    private function existingLaw(LegalImportRequest $request): ?Law
    {
        if (! $request->referenced_eli_identifier) {
            return null;
        }

        return Law::query()->where('eli_identifier', $request->referenced_eli_identifier)->first();
    }
}
