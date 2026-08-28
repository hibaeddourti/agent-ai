<?php

namespace App\Domain\BelgainAIAgent\Services;

class JustelArticleClassifier
{
    public function __construct(private readonly JustelLegalTextCleaner $cleaner) {}

    public function classify(string $content, string $articleNumber): array
    {
        $active = ! $this->isFullyRepealed($content, $articleNumber);
        $cleaned = $this->cleaner->clean($content, $articleNumber);

        return [
            'is_active' => $active,
            'is_searchable' => $active && $this->hasSubstantiveText($cleaned),
        ];
    }

    private function isFullyRepealed(string $content, string $articleNumber): bool
    {
        $text = $this->contentAfterLabel($content, $articleNumber);

        return preg_match(
            '/^\s*(?:<\s*abrog[eé]\b|[\[(]\s*abrog[eé]\s*[\])]|abrog[eé]\b|\(\s*\.\.\.\s*\).{0,250}\babrog[eé]\b)/ui',
            mb_substr($text, 0, 350),
        ) === 1;
    }

    private function hasSubstantiveText(string $cleaned): bool
    {
        $text = (string) preg_replace('/[\[\](\){}<>._…,:;\-–—\s]+/u', '', $cleaned);
        if ($text === '') {
            return false;
        }

        return preg_match(
            '/^(?:abrog[eé]|disposition(?:modificative|abrogatoire|transitoire))$/ui',
            $text,
        ) !== 1;
    }

    private function contentAfterLabel(string $content, string $articleNumber): string
    {
        return ltrim((string) preg_replace(
            '/^(?:Article|Art\.)\s*'.preg_quote($articleNumber, '/').'\s*\.?\s*/ui',
            '',
            $content,
        ));
    }
}
