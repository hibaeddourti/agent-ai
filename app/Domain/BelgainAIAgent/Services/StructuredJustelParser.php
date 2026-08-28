<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Exceptions\NoJustelArticlesFound;
use RuntimeException;

class StructuredJustelParser
{
    public function __construct(private readonly JustelArticleClassifier $classifier) {}

    public function parse(string $html): array
    {
        $document = $this->load($html);
        $xpath = new \DOMXPath($document);
        $title = $this->clean($xpath->evaluate(
            'string((//p[contains(concat(" ", normalize-space(@class), " "), " list-item--title ")])[1])'
        ));
        $textNode = $xpath->query('//*[@id="list-title-3"]')->item(0);

        if ($title === '' || ! $textNode) {
            throw new RuntimeException('The Justel page does not contain the expected title or legal text.');
        }

        foreach ($xpath->query('.//br', $textNode) as $break) {
            $break->parentNode?->insertBefore($document->createTextNode("\n"), $break);
            $break->parentNode?->removeChild($break);
        }

        foreach ($xpath->query('.//*[@name and starts-with(@name, "Art.")]', $textNode) as $anchor) {
            $marker = "\n[[ARTICLE:".$anchor->getAttribute('name')."]]\n";
            $anchor->parentNode?->insertBefore($document->createTextNode($marker), $anchor);
        }

        $fullText = $this->cleanMultiline($textNode->textContent);
        preg_match_all('/\[\[ARTICLE:Art\.([^\]]+)\]\]\s*(.*?)(?=\[\[ARTICLE:|\z)/su', $fullText, $matches, PREG_SET_ORDER);

        $articles = [];
        foreach ($matches as $match) {
            $content = $this->cleanMultiline($match[2]);
            if ($content === '') {
                continue;
            }

            $content = $this->removeTrailingHeadings($content);
            $articleNumber = trim($match[1]);
            $classification = $this->classifier->classify($content, $articleNumber);

            $articles[] = [
                'article_number' => $articleNumber,
                'content' => $content,
                ...$classification,
            ];
        }

        if ($articles === []) {
            throw new NoJustelArticlesFound('No numbered articles were found on the Justel page.');
        }

        return [
            'title' => trim((string) preg_replace('/\s*\(NOTE\s*:.*$/ui', '', $title)),
            'articles' => $articles,
        ];
    }

    private function removeTrailingHeadings(string $content): string
    {
        $pattern = '/(?<headings>(?:\n\s*(?:TITRE|CHAPITRE|SECTION)\b[^\n]*(?:\n\s*)*)+)$/ui';
        if (! preg_match($pattern, $content, $match, PREG_OFFSET_CAPTURE)) {
            return $content;
        }

        return rtrim(substr($content, 0, $match['headings'][1]));
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function cleanMultiline(string $text): string
    {
        $text = preg_replace('/[\t ]+/u', ' ', $text);
        $text = preg_replace('/ *\R */u', "\n", (string) $text);

        return trim((string) preg_replace('/\R{3,}/u', "\n\n", (string) $text));
    }

    private function load(string $html): \DOMDocument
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

        return $document;
    }
}
