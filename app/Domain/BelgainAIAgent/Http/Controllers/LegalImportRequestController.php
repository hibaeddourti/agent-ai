<?php

namespace App\Domain\BelgainAIAgent\Http\Controllers;

use App\Domain\BelgainAIAgent\Models\LegalImportRequest;
use Illuminate\Http\JsonResponse;

class LegalImportRequestController
{
    public function __invoke(LegalImportRequest $legalImportRequest): JsonResponse
    {
        $data = [
            'id' => $legalImportRequest->id,
            'status' => $legalImportRequest->status,
            'provisional_answer' => $legalImportRequest->provisional_answer,
            'result' => $legalImportRequest->status === 'completed' ? $legalImportRequest->result : null,
            'message' => $this->statusMessage($legalImportRequest),
        ];

        return response()->json(['data' => $data]);
    }

    private function statusMessage(LegalImportRequest $request): string
    {
        return match ($request->status) {
            'queued', 'locating', 'importing', 'embedding' => 'La source Justel nécessaire est en cours d’importation.',
            'waiting_for_embedding' => 'La loi est importée, mais les embeddings attendent le renouvellement du quota Gemini.',
            'completed' => 'La réponse est prête.',
            'not_found' => 'La loi n’a pas pu être identifiée automatiquement dans Justel. Précisez son titre, sa date, son numéro ELI ou son URL.',
            default => 'L’importation a échoué temporairement.',
        };
    }
}
