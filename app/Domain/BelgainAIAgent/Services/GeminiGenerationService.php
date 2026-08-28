<?php

namespace App\Domain\BelgainAIAgent\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiGenerationService
{
    public function generate(string $systemInstruction, string $prompt): string
    {
        return $this->request($systemInstruction, $prompt);
    }

    public function generateJson(string $systemInstruction, string $prompt, array $schema): array
    {
        $text = $this->request($systemInstruction, $prompt, [
            'responseMimeType' => 'application/json',
            'responseSchema' => $schema,
        ]);
        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Gemini returned invalid JSON.');
        }

        return $decoded;
    }

    private function request(string $systemInstruction, string $prompt, array $generationConfig = []): string
    {
        $model = (string) config('services.gemini.generation_model');
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $prompt]],
            ]],
            'generationConfig' => [
                'temperature' => 0.1,
                ...$generationConfig,
            ],
        ];

        $text = $this->client()
            ->post("/v1beta/models/{$model}:generateContent", $payload)
            ->throw()
            ->json('candidates.0.content.parts.0.text');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini returned an empty response.');
        }

        return trim($text);
    }

    private function client(): PendingRequest
    {
        $apiKey = (string) config('services.gemini.api_key');

        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY is missing from .env.');
        }

        return Http::baseUrl((string) config('services.gemini.base_url'))
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(60)
            ->retry(3, 1000, throw: false);
    }
}
