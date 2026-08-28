<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Smalot\PdfParser\Parser;

class JuportalDecisionImporter
{
    public function __construct(
        private readonly Parser $pdfParser,
        private readonly CourtDecisionChunker $chunker,
    ) {}

    public function import(string $ecli): CourtDecision
    {
        $ecli = strtoupper(trim($ecli));
        $sourceUrl = rtrim((string) config('belgain_ai_agent.juportal.base_url'), '/').'/content/'.$ecli;
        $html = $this->client()->get('/content/'.$ecli)->throw()->body();
        $xpath = $this->xpath($html);
        $metadata = $this->metadata($xpath);
        $pdfUrl = $this->pdfUrl($xpath);
        $content = $pdfUrl ? $this->pdfText($pdfUrl) : '';

        if (mb_strlen($content) < 100) {
            $content = $this->htmlDecisionText($xpath);
        }
        if (mb_strlen($content) < 100) {
            throw new RuntimeException("Juportal decision {$ecli} contains no extractable text.");
        }

        return DB::transaction(function () use ($ecli, $sourceUrl, $metadata, $pdfUrl, $content): CourtDecision {
            $decision = CourtDecision::query()->updateOrCreate(
                ['ecli' => $ecli],
                [
                    'court' => $metadata['court'],
                    'decision_date' => $metadata['decision_date'],
                    'role_number' => $metadata['role_number'],
                    'language' => $metadata['language'],
                    'title' => $metadata['title'],
                    'summary' => $metadata['summary'],
                    'source_url' => $sourceUrl,
                    'pdf_url' => $pdfUrl,
                    'content' => $content,
                ],
            );

            $decision->chunks()->delete();
            foreach ($this->chunker->chunk($content) as $chunk) {
                $decision->chunks()->create([
                    'content' => $chunk,
                    'is_active' => true,
                    'is_searchable' => true,
                ]);
            }

            return $decision->fresh();
        });
    }

    private function pdfText(string $url): string
    {
        $binary = $this->client()->get($url)->throw()->body();

        try {
            return $this->cleanText($this->pdfParser->parseContent($binary)->getText());
        } catch (\Throwable) {
            return '';
        }
    }

    private function metadata(DOMXPath $xpath): array
    {
        $values = [];
        foreach ($xpath->query('//fieldset[1]//tr') ?: [] as $row) {
            $cells = $xpath->query('./td', $row);
            if ($cells && $cells->length >= 2) {
                $values[$this->oneLine($cells->item(0)->textContent)] = $this->oneLine($cells->item(1)->textContent);
            }
        }

        $title = $this->oneLine((string) $xpath->evaluate('string(//fieldset[1]/legend)'));
        $court = $this->oneLine((string) $xpath->evaluate('string(//fieldset[1]/preceding-sibling::div[1])'));
        $date = null;
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $title, $match)) {
            $date = $match[1];
        } elseif (preg_match('/(\d{1,2})\s+([[:alpha:]]+)\s+(\d{4})/u', $title, $match)) {
            $date = $this->localizedDate($match[1], $match[2], $match[3]);
        }

        return [
            'court' => $court ?: null,
            'decision_date' => $date,
            'role_number' => $this->labelValue($values, ['Numéro de rôle:', 'Rolnummer:', 'Aktenzeichen:']),
            'language' => $this->language($xpath),
            'title' => $title !== '' ? $title : 'Décision '.$this->labelValue($values, ['ECLI nr:', 'N° ECLI:', 'ECLI Nr.:']),
            'summary' => $this->summary($xpath),
        ];
    }

    private function summary(DOMXPath $xpath): ?string
    {
        $parts = [];
        foreach ($xpath->query('//fieldset[starts-with(normalize-space(legend), "Fiche") or starts-with(normalize-space(legend), "Kaart")]') ?: [] as $fieldset) {
            $parts[] = $this->cleanText($fieldset->textContent);
        }
        $summary = trim(implode("\n\n", $parts));

        return $summary !== '' ? mb_substr($summary, 0, 10000) : null;
    }

    private function htmlDecisionText(DOMXPath $xpath): string
    {
        $query = '//fieldset[contains(translate(normalize-space(legend), "ABCDEFGHIJKLMNOPQRSTUVWXYZÉÈÊËÀÂÄÎÏÔÖÙÛÜ", "abcdefghijklmnopqrstuvwxyzéèêëàâäîïôöùûü"), "texte de la décision") or contains(translate(normalize-space(legend), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "tekst van de beslissing") or contains(translate(normalize-space(legend), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "entscheidungstext")]';
        $field = $xpath->query($query)?->item(0);

        return $field instanceof DOMElement ? $this->cleanText($field->textContent) : '';
    }

    private function pdfUrl(DOMXPath $xpath): ?string
    {
        $href = $xpath->evaluate('string(//a[contains(@href, ".pdf")]/@href)');
        if (! is_string($href) || $href === '') {
            return null;
        }

        return str_starts_with($href, 'http')
            ? $href
            : rtrim((string) config('belgain_ai_agent.juportal.base_url'), '/').'/'.ltrim($href, '/');
    }

    private function language(DOMXPath $xpath): ?string
    {
        $htmlLanguage = strtolower((string) $xpath->evaluate('string(/html/@lang)'));

        return match (substr($htmlLanguage, 0, 2)) {
            'fr', 'nl', 'de' => substr($htmlLanguage, 0, 2),
            default => null,
        };
    }

    private function labelValue(array $values, array $labels): ?string
    {
        foreach ($labels as $label) {
            if (isset($values[$label]) && $values[$label] !== '') {
                return $values[$label];
            }
        }

        return null;
    }

    private function localizedDate(string $day, string $month, string $year): ?string
    {
        $months = [
            'janvier' => 1, 'januari' => 1, 'januar' => 1,
            'février' => 2, 'februari' => 2, 'februar' => 2,
            'mars' => 3, 'maart' => 3, 'märz' => 3,
            'avril' => 4, 'april' => 4,
            'mai' => 5, 'mei' => 5,
            'juin' => 6, 'juni' => 6,
            'juillet' => 7, 'juli' => 7,
            'août' => 8, 'augustus' => 8, 'august' => 8,
            'septembre' => 9, 'september' => 9,
            'octobre' => 10, 'oktober' => 10,
            'novembre' => 11, 'november' => 11,
            'décembre' => 12, 'december' => 12, 'dezember' => 12,
        ];
        $number = $months[mb_strtolower($month)] ?? null;

        return $number ? sprintf('%04d-%02d-%02d', $year, $number, $day) : null;
    }

    private function cleanText(string $text): string
    {
        $text = str_replace(["\u{00AD}", "\u{00A0}", "\r"], ['', ' ', ''], $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\n */u', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }

    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->cleanText($text)));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('belgain_ai_agent.juportal.base_url'))
            ->withUserAgent((string) config('belgain_ai_agent.juportal.user_agent'))
            ->connectTimeout(15)
            ->timeout(90)
            ->retry(2, 1500, throw: false);
    }
}
