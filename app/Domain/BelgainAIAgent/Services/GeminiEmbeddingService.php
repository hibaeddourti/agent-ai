<?php

namespace App\Domain\BelgainAIAgent\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiEmbeddingService
{
    public function embedDocument(string $text, ?string $title = null): array
    {
        return $this->embed($text, 'RETRIEVAL_DOCUMENT', $title);
    }

    public function embedQuery(string $text): array
    {
        return $this->embed($text, 'RETRIEVAL_QUERY');
    }

    private function embed(string $text, string $taskType, ?string $title = null): array
    {
        $model = (string) config('services.gemini.embedding_model');
        $dimensions = (int) config('services.gemini.embedding_dimensions');
        $payload = [
            'model' => 'models/'.$model,
            'taskType' => $taskType,
            'content' => ['parts' => [['text' => $text]]],
            'outputDimensionality' => $dimensions,
        ];

        if ($title !== null) {
            $payload['title'] = $title;
        }

        $values = $this->client()
            ->post("/v1beta/models/{$model}:embedContent", $payload)
            ->throw()
            ->json('embedding.values');

        if (! is_array($values) || count($values) !== $dimensions) {
            throw new RuntimeException("Gemini returned an invalid embedding; expected {$dimensions} values.");
        }

        return $this->normalize(array_map('floatval', $values));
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
            ->timeout(30)
            ->retry(3, 1000, throw: false);
    }

    private function normalize(array $values): array
    {
        $norm = sqrt(array_sum(array_map(
            fn (float $value): float => $value * $value,
            $values,
        )));

        if ($norm === 0.0) {
            throw new RuntimeException('Gemini returned a zero-length embedding.');
        }

        return array_map(fn (float $value): float => $value / $norm, $values);
    }
}
