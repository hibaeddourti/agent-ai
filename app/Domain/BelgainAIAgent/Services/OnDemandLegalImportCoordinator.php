<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Jobs\ImportMissingJustelLaw;
use App\Domain\BelgainAIAgent\Models\LegalImportRequest;

class OnDemandLegalImportCoordinator
{
    public function queue(
        string $message,
        string $searchQuery,
        string $language,
        ?string $sessionId,
        array $decision,
    ): LegalImportRequest {
        $existing = LegalImportRequest::query()
            ->where('session_id', $sessionId)
            ->where('message', $message)
            ->whereIn('status', ['queued', 'locating', 'importing', 'embedding', 'waiting_for_embedding'])
            ->latest('created_at')
            ->first();

        if ($existing) {
            return $existing;
        }

        $request = LegalImportRequest::query()->create([
            'session_id' => $sessionId,
            'message' => $message,
            'language' => $language,
            'search_query' => $searchQuery,
            'referenced_law_title' => $this->nullableString($decision['referenced_law_title'] ?? null),
            'referenced_law_date' => $this->validDate($decision['referenced_law_date'] ?? null),
            'referenced_eli_identifier' => $this->validIdentifier($decision['referenced_eli_identifier'] ?? null),
            'status' => 'queued',
        ]);

        ImportMissingJustelLaw::dispatch($request->id)->onQueue('legal-imports');

        return $request;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function validIdentifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{10}$/', $value) ? $value : null;
    }
}
