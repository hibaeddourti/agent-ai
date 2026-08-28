<?php

namespace App\Domain\BelgainAIAgent\Console\Commands;

use App\Domain\BelgainAIAgent\Services\EmploymentLawImporter;
use Illuminate\Console\Command;

class ImportEmploymentLaw extends Command
{
    protected $signature = 'law:import-employment';

    protected $description = 'Import and structure the Belgian employment contracts law from Justel';

    public function handle(EmploymentLawImporter $importer): int
    {
        $this->info('Downloading and structuring ELI 1978070303...');
        $law = $importer->import();
        $this->info("Imported law {$law->eli_identifier} with {$law->articles->count()} searchable articles.");

        return self::SUCCESS;
    }
}
