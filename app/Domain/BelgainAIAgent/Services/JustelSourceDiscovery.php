<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\JustelSource;
use App\Domain\BelgainAIAgent\Models\Law;
use Illuminate\Support\Facades\Http;

class JustelSourceDiscovery
{
    public function __construct(private readonly JustelIndexParser $parser) {}

    public function discoverYear(int $year): int
    {
        $html = Http::withUserAgent(config('belgain_ai_agent.justel.user_agent'))
            ->accept('text/html')
            ->connectTimeout(10)
            ->timeout(60)
            ->retry(3, 2000)
            ->get(config('belgain_ai_agent.justel.base_url').'/eli/loi/'.$year)
            ->throw()
            ->body();

        $sources = $this->parser->parse($html, $year);
        $knownLaws = Law::query()
            ->whereIn('eli_identifier', array_column($sources, 'eli_identifier'))
            ->pluck('eli_identifier')
            ->flip();
        $count = 0;

        foreach ($sources as $source) {
            $existing = JustelSource::query()->where('eli_identifier', $source['eli_identifier'])->first();
            $status = $knownLaws->has($source['eli_identifier']) ? 'imported' : 'pending';

            if ($existing) {
                $existing->update([
                    'source_url' => $source['source_url'],
                    'title' => $source['title'] ?: $existing->title,
                    'status' => $status === 'imported' ? 'imported' : $existing->status,
                ]);
            } else {
                JustelSource::query()->create([...$source, 'status' => $status]);
            }

            $count++;
        }

        return $count;
    }
}
