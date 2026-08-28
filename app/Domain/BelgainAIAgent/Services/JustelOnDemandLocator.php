<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\JustelSource;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class JustelOnDemandLocator
{
    public function __construct(
        private readonly JustelSourceDiscovery $discovery,
        private readonly StructuredJustelParser $parser,
    ) {}

    public function locate(array $request): ?JustelSource
    {
        $identifier = $request['referenced_eli_identifier'] ?? null;
        if (is_string($identifier) && preg_match('/^\d{10}$/', $identifier)) {
            return JustelSource::query()->where('eli_identifier', $identifier)->first();
        }

        $date = $request['referenced_law_date'] ?? null;
        $candidates = collect();

        if (is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)) {
            $path = "/{$parts[1]}/{$parts[2]}/{$parts[3]}/";
            $candidates = JustelSource::query()->where('source_url', 'like', "%{$path}%")->limit(25)->get();

            if ($candidates->isEmpty()) {
                $this->discovery->discoverYear((int) $parts[1]);
                $candidates = JustelSource::query()->where('source_url', 'like', "%{$path}%")->limit(25)->get();
            }
        }

        if ($candidates->isEmpty()) {
            if (preg_match('/\b(1[7-9]\d{2}|20\d{2})\b/', (string) ($request['referenced_law_title'] ?? $request['search_query'] ?? ''), $year)) {
                $this->discovery->discoverYear((int) $year[1]);
            }

            $keywords = $this->keywords((string) ($request['referenced_law_title'] ?? $request['search_query'] ?? ''));
            if ($keywords !== []) {
                $candidates = JustelSource::query()
                    ->whereNotNull('title')
                    ->where(function ($query) use ($keywords): void {
                        foreach (array_slice($keywords, 0, 5) as $keyword) {
                            $query->orWhereRaw('LOWER(title) LIKE ?', ['%'.$keyword.'%']);
                        }
                    })
                    ->limit(25)
                    ->get();
            }
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        $target = trim(($request['referenced_law_title'] ?? '').' '.($request['search_query'] ?? ''));

        return $candidates
            ->map(function (JustelSource $source) use ($target): array {
                $title = $source->title ?: $this->fetchTitle($source);

                return ['source' => $source, 'score' => $this->similarity($target, $title ?? '')];
            })
            ->sortByDesc('score')
            ->filter(fn (array $candidate) => $candidate['score'] >= 0.15)
            ->pluck('source')
            ->first();
    }

    private function fetchTitle(JustelSource $source): ?string
    {
        try {
            $html = Http::withUserAgent(config('belgain_ai_agent.justel.user_agent'))
                ->accept('text/html')
                ->connectTimeout(10)
                ->timeout(60)
                ->retry(2, 1000)
                ->get($source->source_url)
                ->throw()
                ->body();
            $title = $this->parser->parse($html)['title'];
            $source->update(['title' => $title]);

            return $title;
        } catch (Throwable) {
            return null;
        }
    }

    private function similarity(string $left, string $right): float
    {
        $leftWords = $this->keywords($left);
        $rightWords = $this->keywords($right);
        if ($leftWords === [] || $rightWords === []) {
            return 0.0;
        }

        return count(array_intersect($leftWords, $rightWords)) / min(count($leftWords), count($rightWords));
    }

    private function keywords(string $text): array
    {
        preg_match_all('/[a-z0-9]{3,}/', mb_strtolower(Str::ascii($text)), $matches);
        $stop = ['les', 'des', 'une', 'dans', 'pour', 'avec', 'selon', 'quel', 'quelle', 'quels', 'quelles', 'loi', 'belge', 'droit', 'article'];

        return array_values(array_unique(array_filter(
            $matches[0],
            fn (string $word) => ! in_array($word, $stop, true),
        )));
    }
}
