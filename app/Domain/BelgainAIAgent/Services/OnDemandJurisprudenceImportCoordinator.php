<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Jobs\ImportMissingJuportalDecision;
use App\Domain\BelgainAIAgent\Models\JurisprudenceImportRequest;

class OnDemandJurisprudenceImportCoordinator
{
    public function queue(
        string $message,
        string $searchQuery,
        string $language,
        ?string $sessionId,
        ?string $referencedEcli,
    ): JurisprudenceImportRequest {
        $existing = JurisprudenceImportRequest::query()
            ->where('session_id', $sessionId)
            ->where('message', $message)
            ->whereIn('status', ['queued', 'locating', 'importing', 'embedding', 'waiting_for_embedding'])
            ->latest()
            ->first();
        if ($existing) {
            return $existing;
        }

        $request = JurisprudenceImportRequest::query()->create([
            'session_id' => $sessionId,
            'message' => $message,
            'language' => $language,
            'search_query' => $searchQuery,
            'referenced_ecli' => $referencedEcli ?: null,
            'ecli_was_explicit' => $referencedEcli !== null,
            'status' => 'queued',
        ]);

        ImportMissingJuportalDecision::dispatch($request->id)->onQueue('juportal-imports');

        return $request;
    }
}
