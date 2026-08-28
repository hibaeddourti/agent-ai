<?php

namespace App\Domain\BelgainAIAgent\Services;

use App\Domain\BelgainAIAgent\Models\Law;

class EmploymentLawImporter
{
    public const ELI_IDENTIFIER = '1978070303';

    public const SOURCE_URL = 'https://www.ejustice.just.fgov.be/eli/loi/1978/07/03/1978070303/justel';

    public function __construct(private readonly JustelLawImporter $importer) {}

    public function import(): Law
    {
        return $this->importer->import(self::SOURCE_URL);
    }
}
