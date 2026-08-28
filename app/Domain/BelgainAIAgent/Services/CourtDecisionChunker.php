<?php

namespace App\Domain\BelgainAIAgent\Services;

class CourtDecisionChunker
{
    public function chunk(string $text, int $maximumCharacters = 3500): array
    {
        $paragraphs = preg_split('/\n{2,}/u', trim($text)) ?: [];
        $chunks = [];
        $current = '';

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            if ($current !== '' && mb_strlen($current."\n\n".$paragraph) > $maximumCharacters) {
                $chunks[] = $current;
                $current = '';
            }

            if (mb_strlen($paragraph) <= $maximumCharacters) {
                $current = $current === '' ? $paragraph : $current."\n\n".$paragraph;

                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }

            for ($offset = 0; $offset < mb_strlen($paragraph); $offset += $maximumCharacters) {
                $chunks[] = mb_substr($paragraph, $offset, $maximumCharacters);
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return array_values($chunks);
    }
}
