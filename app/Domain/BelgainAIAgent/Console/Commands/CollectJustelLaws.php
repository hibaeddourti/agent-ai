<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Exceptions\NoJustelArticlesFound;
use App\Domain\BelgainAIAgent\Models\JustelSource;
use App\Domain\BelgainAIAgent\Services\JustelLawImporter;
use App\Domain\BelgainAIAgent\Services\JustelSourceDiscovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

class CollectJustelLaws extends Command
{
    protected $signature = 'legal:collect
        {--discover : Discover official Justel law URLs before importing}
        {--discover-only : Only discover and save URLs}
        {--from-year=1791 : First promulgation year to discover}
        {--to-year= : Last promulgation year to discover}
        {--limit=20 : Maximum laws to import in this run}
        {--retry-failed : Retry sources that previously failed}
        {--delay=1000 : Milliseconds between Justel law downloads}
        {--index-delay=250 : Milliseconds between annual index downloads}
        {--embed : Explicitly enable embeddings (embeddings are enabled by default)}
        {--no-embed : Collect laws without creating embeddings}
        {--embedding-limit=100 : Maximum articles to embed in this run}
        {--embedding-delay=750 : Milliseconds between Gemini requests}';

    protected $description = 'Discover and collect Justel laws safely in resumable batches';

    public function handle(JustelSourceDiscovery $discovery, JustelLawImporter $importer): int
    {
        $lock = Cache::lock('legal:collect', 21600);
        if (! $lock->get()) {
            $this->error('Another legal:collect process is already running.');

            return self::FAILURE;
        }

        try {
            $inventoryIsEmpty = ! JustelSource::query()->exists();
            if ($this->option('discover') || $this->option('discover-only') || $inventoryIsEmpty) {
                $this->discover($discovery);
            }

            if ($this->option('discover-only')) {
                return self::SUCCESS;
            }

            $this->collect($importer);

            if (! $this->option('no-embed')) {
                $embeddingOptions = [
                    '--delay' => max(0, (int) $this->option('embedding-delay')),
                ];
                $embeddingLimit = (int) $this->option('embedding-limit');
                if ($embeddingLimit > 0) {
                    $embeddingOptions['--limit'] = $embeddingLimit;
                }
                $this->call('law:embed-articles', $embeddingOptions);
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function discover(JustelSourceDiscovery $discovery): void
    {
        $from = max(1000, (int) $this->option('from-year'));
        $to = (int) ($this->option('to-year') ?: now()->year);
        $delay = max(0, (int) $this->option('index-delay'));

        if ($from > $to) {
            throw new InvalidArgumentException('--from-year must be lower than or equal to --to-year.');
        }

        $this->info("Discovering Justel laws from {$from} to {$to}...");
        $uniqueBefore = JustelSource::query()->count();

        foreach (range($from, $to) as $year) {
            try {
                $found = $discovery->discoverYear($year);
                $this->line("{$year}: {$found} URLs found");
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("{$year}: index unavailable; it can be retried later");
            }

            if ($delay > 0) {
                usleep($delay * 1000);
            }
        }

        $new = JustelSource::query()->count() - $uniqueBefore;
        $this->info("Discovery complete: {$new} new URLs saved in PostgreSQL.");
    }

    private function collect(JustelLawImporter $importer): void
    {
        $statuses = $this->option('retry-failed') ? ['pending', 'failed'] : ['pending'];
        $limit = max(1, (int) $this->option('limit'));
        $delay = max(0, (int) $this->option('delay'));
        $sources = JustelSource::query()
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($sources->isEmpty()) {
            $this->info('No pending Justel laws. Use --discover to refresh the URL inventory.');

            return;
        }

        $this->info("Collecting {$sources->count()} Justel laws...");
        $imported = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($sources as $source) {
            try {
                $law = $importer->import($source->source_url);
                $source->update([
                    'status' => 'imported',
                    'attempts' => $source->attempts + 1,
                    'last_error' => null,
                ]);
                $imported++;
                $this->line("✓ {$law->eli_identifier}: {$law->articles->count()} articles");
            } catch (NoJustelArticlesFound $exception) {
                $source->update([
                    'status' => 'skipped',
                    'attempts' => $source->attempts + 1,
                    'last_error' => $exception->getMessage(),
                ]);
                $skipped++;
                $this->comment("− {$source->eli_identifier}: no numbered articles; skipped");
            } catch (Throwable $exception) {
                report($exception);
                $source->update([
                    'status' => 'failed',
                    'attempts' => $source->attempts + 1,
                    'last_error' => mb_substr($exception->getMessage(), 0, 2000),
                ]);
                $failed++;
                $this->warn("✗ {$source->eli_identifier}: import failed");
            }

            if ($delay > 0) {
                usleep($delay * 1000);
            }
        }

        $pending = JustelSource::query()->where('status', 'pending')->count();
        $this->info("Batch complete: {$imported} imported, {$skipped} skipped, {$failed} failed, {$pending} pending.");
    }
}
