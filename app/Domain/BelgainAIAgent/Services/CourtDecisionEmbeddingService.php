<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

class CourtDecisionEmbeddingService
{
    public function __construct(private readonly GeminiEmbeddingService $gemini) {}

    public function embed(CourtDecision $decision, int $delay = 750): array
    {
        $query = $decision->chunks()
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->whereNull('embedding');
        $total = $query->count();
        $embedded = 0;

        foreach ($query->cursor() as $chunk) {
            try {
                $text = "{$decision->title}\n{$decision->ecli}\n\n{$chunk->content}";
                $embedding = $this->gemini->embedDocument($text, $decision->ecli);
                if (DB::getDriverName() === 'pgsql') {
                    DB::update(
                        'UPDATE belgian_case_chunks SET embedding = ?::vector WHERE id = ?',
                        ['['.implode(',', $embedding).']', $chunk->id],
                    );
                } else {
                    $chunk->update(['embedding' => $embedding]);
                }
            } catch (RequestException $exception) {
                if ($exception->response->status() !== 429) {
                    throw $exception;
                }

                return ['total' => $total, 'embedded' => $embedded, 'quota_reached' => true];
            }

            $embedded++;
            if ($delay > 0) {
                usleep($delay * 1000);
            }
        }

        return ['total' => $total, 'embedded' => $embedded, 'quota_reached' => false];
    }
}
