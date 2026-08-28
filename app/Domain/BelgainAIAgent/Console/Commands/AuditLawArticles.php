<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Models\LawArticle;
use App\Domain\BelgainAIAgent\Services\JustelArticleClassifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditLawArticles extends Command
{
    protected $signature = 'law:audit-articles
        {--dry-run : Report changes without updating PostgreSQL}';

    protected $description = 'Reclassify legal articles and remove embeddings from non-searchable content';

    public function handle(JustelArticleClassifier $classifier): int
    {
        $total = LawArticle::query()->count();
        $updated = 0;
        $embeddingsCleared = 0;

        $this->info("Auditing {$total} legal articles...");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        LawArticle::query()
            ->select(['id', 'article_number', 'content', 'is_active', 'is_searchable'])
            ->selectRaw('CASE WHEN embedding IS NULL THEN 0 ELSE 1 END AS has_embedding')
            ->orderBy('id')
            ->chunkById(500, function ($articles) use ($classifier, &$updated, &$embeddingsCleared, $bar): void {
                foreach ($articles as $article) {
                    $classification = $classifier->classify($article->content, $article->article_number);
                    $clearEmbedding = ! $classification['is_searchable'] && (bool) $article->has_embedding;
                    $changed = $article->is_active !== $classification['is_active']
                        || $article->is_searchable !== $classification['is_searchable']
                        || $clearEmbedding;

                    if ($changed) {
                        $updated++;
                        $embeddingsCleared += (int) $clearEmbedding;

                        if (! $this->option('dry-run')) {
                            $values = $classification;
                            if ($clearEmbedding) {
                                $values['embedding'] = null;
                            }

                            DB::table('belgian_law_articles')->where('id', $article->id)->update($values);
                        }
                    }

                    $bar->advance();
                }
            });

        $bar->finish();
        $this->newLine(2);
        $mode = $this->option('dry-run') ? 'would be updated' : 'updated';
        $this->info("{$updated} articles {$mode}; {$embeddingsCleared} unusable embeddings identified.");

        return self::SUCCESS;
    }
}
