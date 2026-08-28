<?php

namespace App\Domain\BelgainAIAgent\Services;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class JuportalLocator
{
    public function locate(string $query, ?string $referencedEcli = null): ?string
    {
        if ($referencedEcli && $this->validEcli($referencedEcli)) {
            return strtoupper(trim($referencedEcli));
        }

        return $this->search($query, 1)[0] ?? null;
    }

    public function search(string $query, int $limit = 20): array
    {
        $cookies = new CookieJar;
        $client = $this->client($cookies);
        $form = $client->get('/moteur/formulaire')->throw()->body();
        $token = $this->token($form);
        if ($token === null) {
            return [];
        }

        $response = $client->asForm()->post('/moteur/formulaire', [
            'TOKEN' => $token,
            'action' => $token,
            'TEXPRESSION' => mb_substr($query, 0, 120),
            'TRECHTEXTE' => 'on',
            'TRECHMOCLELIB' => 'on',
            'TRECHRESUME' => 'on',
            'TRECHNOTE' => 'on',
            'TRECHLANGNL' => 'on',
            'TRECHLANGFR' => 'on',
            'TRECHLANGDE' => 'on',
            'TRECHMODE' => 'NATURAL',
            'TRECHOPER' => 'AND',
            'TRECHSCORE' => '0',
            'TRECHLIMIT' => '1000',
            'TRECHNPPAGE' => '20',
            'TRECHSHOWRESUME' => 'on',
            'TRECHSHOWTHECAS' => 'on',
            'TRECHSHOWTHEUTU' => 'on',
            'TRECHSHOWMOTLIB' => 'on',
            'TRECHSHOWFICHES' => 'ALL',
            'TRECHORDER' => 'SCORE',
            'TRECHDESCASC' => 'DESC',
        ])->throw();

        return $this->eclis($response->body(), $limit);
    }

    private function client(CookieJar $cookies): PendingRequest
    {
        return Http::baseUrl((string) config('belgain_ai_agent.juportal.base_url'))
            ->withUserAgent((string) config('belgain_ai_agent.juportal.user_agent'))
            ->withOptions(['cookies' => $cookies])
            ->connectTimeout(15)
            ->timeout(90)
            ->retry(2, 1500, throw: false);
    }

    private function token(string $html): ?string
    {
        $xpath = $this->xpath($html);
        $value = $xpath->evaluate('string(//input[@name="TOKEN"]/@value)');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function eclis(string $html, int $limit): array
    {
        $xpath = $this->xpath($html);
        $eclis = [];
        foreach ($xpath->query('//a[contains(@href, "/content/")]/@href') ?: [] as $href) {
            $decoded = rawurldecode($href->nodeValue);
            if (preg_match('/ECLI:BE:[A-Z0-9]+:\d{4}:[A-Z0-9._-]+/i', $decoded, $match)) {
                $eclis[] = strtoupper($match[0]);
            }
        }

        if ($eclis === []) {
            preg_match_all('/ECLI:BE:[A-Z0-9]+:\d{4}:[A-Z0-9._-]+/i', $html, $matches);
            $eclis = array_map('strtoupper', $matches[0] ?? []);
        }

        return array_slice(array_values(array_unique($eclis)), 0, max(1, $limit));
    }

    private function validEcli(string $ecli): bool
    {
        return (bool) preg_match('/^ECLI:BE:[A-Z0-9]+:\d{4}:[A-Z0-9._-]+$/i', trim($ecli));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
