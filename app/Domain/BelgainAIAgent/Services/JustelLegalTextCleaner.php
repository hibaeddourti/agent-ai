<?php

namespace App\Domain\BelgainAIAgent\Services;

class JustelLegalTextCleaner
{
    public function clean(string $content, ?string $articleNumber = null): string
    {
        $text = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);

        if ($articleNumber !== null) {
            $text = (string) preg_replace(
                '/^(?:Article|Art\.)\s*'.preg_quote($articleNumber, '/').'\s*\.?\s*/ui',
                '',
                $text,
            );
        }

        $text = $this->unwrapFootnotePassages($text);
        $text = (string) preg_replace('/<[^<>]*>/u', '', $text);
        $text = (string) preg_replace('/^\s*-{5,}\s*$/mu', '', $text);
        $text = (string) preg_replace('/^\s*\(\d+\)\s*$/mu', '', $text);
        $text = (string) preg_replace('/[\t ]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\R */u', "\n", $text);

        return trim((string) preg_replace('/\R{3,}/u', "\n\n", $text));
    }

    private function unwrapFootnotePassages(string $text): string
    {
        do {
            $previous = $text;
            $text = (string) preg_replace('/\[(\d+)\s+(.*?)\]\1/su', '$2', $text);
        } while ($text !== $previous);

        return $text;
    }
}
