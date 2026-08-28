<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Services\CourtDecisionEmbeddingService;
use App\Domain\BelgainAIAgent\Services\JuportalDecisionImporter;
use Illuminate\Console\Command;

class ImportJuportalDecision extends Command
{
    protected $signature = 'juportal:import
        {ecli : Complete Belgian ECLI identifier}
        {--embed : Embed the extracted PDF chunks with Gemini}';

    protected $description = 'Import one Juportal decision and extract its official PDF into PostgreSQL';

    public function handle(
        JuportalDecisionImporter $importer,
        CourtDecisionEmbeddingService $embedder,
    ): int {
        $ecli = strtoupper(trim((string) $this->argument('ecli')));
        if (! preg_match('/^ECLI:BE:[A-Z0-9]+:\d{4}:[A-Z0-9._-]+$/', $ecli)) {
            $this->error('The ECLI format is invalid.');

            return self::FAILURE;
        }

        $this->info("Importing {$ecli} from Juportal...");
        $decision = $importer->import($ecli);
        $this->info("Stored {$decision->chunks()->count()} PDF text chunks in PostgreSQL.");

        if ($this->option('embed')) {
            $result = $embedder->embed(
                $decision,
                (int) config('belgain_ai_agent.on_demand.embedding_delay', 750),
            );
            $this->info("Embedded {$result['embedded']}/{$result['total']} chunks.");
            if ($result['quota_reached']) {
                $this->warn('Gemini quota reached. Remaining chunks keep embedding=NULL.');
            }
        }

        return self::SUCCESS;
    }
}
