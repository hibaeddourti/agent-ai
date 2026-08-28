<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Models\LawArticle;
use App\Domain\BelgainAIAgent\Services\GeminiEmbeddingService;
use App\Domain\BelgainAIAgent\Services\JustelLegalTextCleaner;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

class EmbedLawArticles extends Command
{
    protected $signature = 'law:embed-articles
        {--force : Recreate embeddings that already exist}
        {--law=* : Only embed these ELI identifiers}
        {--limit= : Maximum articles to embed in this run}
        {--delay=750 : Milliseconds between Gemini requests to respect the free tier}';

    protected $description = 'Embed active Justel law articles with the Gemini API';

    public function handle(
        GeminiEmbeddingService $gemini,
        JustelLegalTextCleaner $cleaner,
    ): int {
        $delay = max(0, (int) $this->option('delay'));
        $query = LawArticle::query()
            ->with('law:id,eli_identifier,title')
            ->where('is_active', true)
            ->where('is_searchable', true);

        $identifiers = array_values(array_filter((array) $this->option('law')));
        if ($identifiers !== []) {
            $query->whereHas('law', fn ($law) => $law->whereIn('eli_identifier', $identifiers));
        }

        if (! $this->option('force')) {
            $query->whereNull('embedding');
        }

        if ($this->option('limit') !== null) {
            $ids = (clone $query)
                ->reorder('belgian_law_articles.id')
                ->limit(max(1, (int) $this->option('limit')))
                ->pluck('belgian_law_articles.id');
            $query->whereIn('belgian_law_articles.id', $ids);
        }

        $total = $query->count();
        if ($total === 0) {
            $this->info('All active articles are already embedded.');

            return self::SUCCESS;
        }

        $this->info("Embedding {$total} active articles with Gemini...");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $embedded = 0;
        $quotaReached = false;

        foreach ($query->orderBy('id')->cursor() as $article) {
            try {
                $content = $cleaner->clean($article->content, $article->article_number);
                $text = "{$article->law->title}\nArticle {$article->article_number}\n\n{$content}";
                $embedding = $gemini->embedDocument($text, "Article {$article->article_number}");

                if (DB::getDriverName() === 'pgsql') {
                    DB::update(
                        'UPDATE belgian_law_articles SET embedding = ?::vector WHERE id = ?',
                        [$this->vectorLiteral($embedding), $article->id],
                    );
                } else {
                    $article->update(['embedding' => $embedding]);
                }

                $embedded++;
                $bar->advance();
            } catch (RequestException $exception) {
                if ($exception->response->status() !== 429) {
                    throw $exception;
                }

                $quotaReached = true;
                break;
            }

            if ($delay > 0) {
                usleep($delay * 1000);
            }
        }

        if ($quotaReached) {
            $bar->clear();
            $this->line("Embedding stopped at {$embedded}/{$total}.");
        } else {
            $bar->finish();
            $this->newLine(2);
        }

        $this->info("{$embedded} article embeddings were stored in PostgreSQL.");

        if ($quotaReached) {
            $this->warn('Gemini quota reached. Remaining articles keep embedding=NULL and will resume on the next run.');
        }

        return self::SUCCESS;
    }

    private function vectorLiteral(array $embedding): string
    {
        return '['.implode(',', $embedding).']';
    }
}
