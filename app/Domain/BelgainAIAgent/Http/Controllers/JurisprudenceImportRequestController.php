<?php

namespace App\Domain\BelgainAIAgent\Http\Controllers;

use App\Domain\BelgainAIAgent\Models\JurisprudenceImportRequest;
use Illuminate\Http\JsonResponse;

class JurisprudenceImportRequestController
{
    public function __invoke(JurisprudenceImportRequest $jurisprudenceImportRequest): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $jurisprudenceImportRequest->id,
            'status' => $jurisprudenceImportRequest->status,
            'provisional_answer' => $jurisprudenceImportRequest->provisional_answer,
            'result' => $jurisprudenceImportRequest->status === 'completed'
                ? $jurisprudenceImportRequest->result
                : null,
            'message' => $this->message($jurisprudenceImportRequest->status),
        ]]);
    }

    private function message(string $status): string
    {
        return match ($status) {
            'queued', 'locating' => 'Une décision pertinente est recherchée dans Juportal.',
            'importing' => 'La décision et son PDF officiel sont en cours d’importation.',
            'embedding' => 'Le texte du PDF est extrait et ses passages sont en cours d’embedding.',
            'waiting_for_embedding' => 'Le PDF est importé, mais les embeddings attendent le renouvellement du quota Gemini.',
            'completed' => 'La réponse finale sourcée est prête.',
            'not_found' => 'Aucune décision Juportal suffisamment pertinente n’a été identifiée. Précisez si possible le numéro ECLI.',
            default => 'L’importation Juportal a échoué temporairement.',
        };
    }
}
