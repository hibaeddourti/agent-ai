<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\Law;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

class LawEmbeddingService
{
    public function __construct(
        private readonly GeminiEmbeddingService $gemini,
        private readonly JustelLegalTextCleaner $cleaner,
    ) {}

    public function embed(Law $law, int $delay = 750, ?callable $progress = null): array
    {
        $query = $law->articles()
            ->with('law:id,eli_identifier,title')
            ->where('is_active', true)
            ->where('is_searchable', true)
            ->whereNull('embedding');
        $total = $query->count();
        $embedded = 0;

        foreach ($query->orderBy('belgian_law_articles.id')->cursor() as $article) {
            try {
                $content = $this->cleaner->clean($article->content, $article->article_number);
                $text = "{$law->title}\nArticle {$article->article_number}\n\n{$content}";
                $embedding = $this->gemini->embedDocument($text, "Article {$article->article_number}");

                if (DB::getDriverName() === 'pgsql') {
                    DB::update(
                        'UPDATE belgian_law_articles SET embedding = ?::vector WHERE id = ?',
                        ['['.implode(',', $embedding).']', $article->id],
                    );
                } else {
                    $article->update(['embedding' => $embedding]);
                }
            } catch (RequestException $exception) {
                if ($exception->response->status() !== 429) {
                    throw $exception;
                }

                return ['total' => $total, 'embedded' => $embedded, 'quota_reached' => true];
            }

            $embedded++;
            if ($progress !== null) {
                $progress($article, $embedded, $total);
            }

            if ($delay > 0) {
                usleep($delay * 1000);
            }
        }

        return ['total' => $total, 'embedded' => $embedded, 'quota_reached' => false];
    }
}
