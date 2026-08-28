<?php

namespace App\Domain\BelgainAIAgent\Http\Controllers;

use App\Domain\BelgainAIAgent\Http\Requests\JurisprudenceChatRequest;
use App\Domain\BelgainAIAgent\Services\JurisprudenceChatService;
use Illuminate\Http\JsonResponse;

class JurisprudenceChatController
{
    public function __invoke(JurisprudenceChatRequest $request, JurisprudenceChatService $chat): JsonResponse
    {
        $validated = $request->validated();
        $data = $chat->respond(
            $validated['message'],
            $validated['session_id'] ?? null,
            $validated['language'] ?? null,
            allowOnDemandImport: (bool) config('belgain_ai_agent.on_demand.enabled', false),
        );

        return response()->json(['data' => $data], $data['status'] === 'collecting' ? 202 : 200);
    }
}
