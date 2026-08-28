<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\Law;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class JustelLawImporter
{
    public function __construct(private readonly StructuredJustelParser $parser) {}

    public function import(string $sourceUrl): Law
    {
        $identifier = $this->identifierFromUrl($sourceUrl);
        $html = Http::withUserAgent(config('belgain_ai_agent.justel.user_agent'))
            ->accept('text/html')
            ->connectTimeout(10)
            ->timeout(60)
            ->retry(3, 2000)
            ->get($sourceUrl)
            ->throw()
            ->body();
        $parsed = $this->parser->parse($html);

        return DB::transaction(function () use ($identifier, $sourceUrl, $parsed): Law {
            $law = Law::query()->updateOrCreate(
                ['eli_identifier' => $identifier],
                ['title' => $parsed['title'], 'source_url' => $sourceUrl],
            );

            $law->articles()->delete();
            $law->articles()->createMany($parsed['articles']);

            return $law->fresh('articles');
        });
    }

    private function identifierFromUrl(string $sourceUrl): string
    {
        $host = mb_strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
        if (! in_array($host, ['ejustice.just.fgov.be', 'www.ejustice.just.fgov.be'], true)) {
            throw new InvalidArgumentException('Only official ejustice.just.fgov.be URLs can be imported.');
        }

        if (! preg_match('~/eli/loi/\d{4}/\d{2}/\d{2}/(\d{10})/justel/?$~', $sourceUrl, $match)) {
            throw new InvalidArgumentException('The URL is not a valid Justel law URL.');
        }

        return $match[1];
    }
}
