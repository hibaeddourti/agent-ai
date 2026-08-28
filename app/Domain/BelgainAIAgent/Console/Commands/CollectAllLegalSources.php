<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Models\CourtDecision;
use App\Domain\BelgainAIAgent\Models\CourtDecisionChunk;
use App\Domain\BelgainAIAgent\Models\LawArticle;
use App\Domain\BelgainAIAgent\Services\CourtDecisionEmbeddingService;
use App\Domain\BelgainAIAgent\Services\JuportalDecisionImporter;
use App\Domain\BelgainAIAgent\Services\JuportalLocator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CollectAllLegalSources extends Command
{
    protected $signature = 'legal:collect-all
        {--juportal-query=contrat de travail : Search words for Juportal}
        {--justel-limit=20 : Maximum Justel laws to import}
        {--juportal-limit=5 : Maximum Juportal decisions/PDFs to import}
        {--embedding-limit=0 : Maximum Justel articles to embed; 0 embeds all pending articles}
        {--delay=1000 : Milliseconds between official-site downloads}
        {--embedding-delay=750 : Milliseconds between Gemini requests}
        {--discover : Refresh the Justel URL inventory first}
        {--retry-failed : Retry failed Justel sources}
        {--no-embed : Collect and extract without Gemini embeddings}';

    protected $description = 'Collect Justel laws and Juportal decisions/PDFs in one safe batch';

    public function handle(
        JuportalLocator $locator,
        JuportalDecisionImporter $importer,
        CourtDecisionEmbeddingService $embedder,
    ): int {
        $query = trim((string) $this->option('juportal-query'));
        if (mb_strlen($query) < 5) {
            $this->error('--juportal-query must contain at least 5 characters.');

            return self::FAILURE;
        }

        $lock = Cache::lock('legal:collect-all', 21600);
        if (! $lock->get()) {
            $this->error('Another legal:collect-all process is already running.');

            return self::FAILURE;
        }

        try {
            $this->components->twoColumnDetail('Source', 'Justel');
            $justelOptions = [
                '--limit' => max(1, (int) $this->option('justel-limit')),
                '--embedding-limit' => max(0, (int) $this->option('embedding-limit')),
                '--delay' => max(0, (int) $this->option('delay')),
                '--embedding-delay' => max(0, (int) $this->option('embedding-delay')),
                '--discover' => (bool) $this->option('discover'),
                '--retry-failed' => (bool) $this->option('retry-failed'),
                '--no-embed' => (bool) $this->option('no-embed'),
            ];
            $this->call('legal:collect', $justelOptions);

            $this->newLine();
            $this->components->twoColumnDetail('Source', 'Juportal PDFs');
            $limit = max(1, min(20, (int) $this->option('juportal-limit')));
            $eclis = $locator->search($query, $limit);
            if ($eclis === []) {
                $this->warn('No Juportal decisions were found for this search.');
            }

            $imported = 0;
            $skipped = 0;
            $failed = 0;
            $quotaReached = false;
            foreach ($eclis as $ecli) {
                try {
                    $decision = CourtDecision::query()->where('ecli', $ecli)->first();
                    if (! $decision) {
                        $decision = $importer->import($ecli);
                        $imported++;
                        $this->line("✓ {$ecli}: {$decision->chunks()->count()} PDF chunks");
                    } else {
                        $skipped++;
                        $this->comment("− {$ecli}: already stored");
                    }

                    if (! $this->option('no-embed')) {
                        $result = $embedder->embed(
                            $decision,
                            max(0, (int) $this->option('embedding-delay')),
                        );
                        if ($result['quota_reached']) {
                            $this->warn('Gemini quota reached. Remaining Juportal chunks keep embedding=NULL.');
                            $quotaReached = true;
                            break;
                        }
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                    $this->warn("✗ {$ecli}: Juportal PDF import failed");
                }

                $delay = max(0, (int) $this->option('delay'));
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
            }

            $this->info("Juportal batch complete: {$imported} imported, {$skipped} already stored, {$failed} failed.");

            if ($this->option('no-embed')) {
                $this->warn('Collection finished without embeddings. This batch is not ready for semantic chatbot search.');

                return self::SUCCESS;
            }

            $missingLawEmbeddings = LawArticle::query()
                ->where('is_active', true)
                ->where('is_searchable', true)
                ->whereNull('embedding')
                ->count();
            $missingDecisionEmbeddings = CourtDecisionChunk::query()
                ->where('is_active', true)
                ->where('is_searchable', true)
                ->whereNull('embedding')
                ->count();

            if ($quotaReached || $missingLawEmbeddings > 0 || $missingDecisionEmbeddings > 0) {
                $this->error("RAG preparation incomplete: {$missingLawEmbeddings} Justel articles and {$missingDecisionEmbeddings} Juportal PDF chunks still have embedding=NULL.");
                $this->warn('Run the same command again after the Gemini quota renews. Existing data will not be duplicated.');

                return self::FAILURE;
            }

            $this->info('RAG ready: all searchable Justel articles and Juportal PDF chunks are embedded in PostgreSQL.');

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
