<?php

namespace App\Domain\BelgainAIAgent\Services;

class JustelIndexParser
{
    public function parse(string $html, int $year): array
    {
        $titles = $this->extractTitles($html);
        preg_match_all(
            '~https?://(?:www\.)?ejustice\.just\.fgov\.be/eli/loi/(\d{4})/(\d{2})/(\d{2})/(\d{10})/justel~i',
            $html,
            $matches,
            PREG_SET_ORDER,
        );

        $sources = [];
        foreach ($matches as $match) {
            if ((int) $match[1] !== $year) {
                continue;
            }

            $identifier = $match[4];
            $sources[$identifier] = [
                'eli_identifier' => $identifier,
                'source_url' => "https://www.ejustice.just.fgov.be/eli/loi/{$match[1]}/{$match[2]}/{$match[3]}/{$identifier}/justel",
                'title' => $titles[$identifier] ?? null,
            ];
        }

        return array_values($sources);
    }

    private function extractTitles(string $html): array
    {
        $encoding = mb_detect_encoding($html, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true) ?: 'UTF-8';
        if ($encoding !== 'UTF-8') {
            $html = mb_convert_encoding($html, 'UTF-8', $encoding);
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        $titles = [];

        foreach ($xpath->query('//a[contains(translate(@href, "JUSTEL", "justel"), "/justel")]') as $anchor) {
            if (! preg_match('~/([0-9]{10})/justel~i', $anchor->getAttribute('href'), $match)) {
                continue;
            }

            $row = $xpath->query('ancestor::tr[1]', $anchor)->item(0);
            $cells = $row ? $xpath->query('./td', $row) : null;
            if (! $cells || $cells->length < 2) {
                continue;
            }

            $text = trim((string) preg_replace('/\s+/u', ' ', $cells->item(1)->textContent));
            $title = trim((string) preg_split('/(?:Publié le|Publication|Source)\s*:/ui', $text, 2)[0]);
            if ($title !== '') {
                $titles[$match[1]] = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $titles;
    }
}
