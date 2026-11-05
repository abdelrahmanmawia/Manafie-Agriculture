<?php

namespace App\Exports;

use App\Exports\Analyses\BlocsSheet;
use App\Exports\Analyses\ChargesExternesSheet;
use App\Exports\Analyses\OperationsSheet;
use App\Exports\Analyses\PeriodesSheet;
use App\Exports\Analyses\ProductionSheet;
use App\Exports\Analyses\ResumeSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithPreCalculateFormulas;

/**
 * The Analyses page as a workbook, for the same filters (AnalyticsService), one subject a sheet:
 * RÉSUMÉ (the key figures, what the farm pays part by part, the period before), PÉRIODES,
 * OPÉRATIONS and BLOCS (each with its chart), CHARGES EXTERNES and PRODUCTION when there are any.
 * Totals and shares are the sheets' own formulas.
 */
class AnalyticsExport implements WithMultipleSheets, WithPreCalculateFormulas
{
    public function __construct(private array $d, private array $contexte) {}

    public function sheets(): array
    {
        return array_values(array_filter([
            new ResumeSheet($this->d, $this->contexte),
            new PeriodesSheet($this->d, $this->contexte),
            new OperationsSheet($this->d, $this->contexte),
            collect($this->d['blocCosts'])->isNotEmpty() ? new BlocsSheet($this->d, $this->contexte) : null,
            ! empty($this->d['cout']['externes_detail']) ? new ChargesExternesSheet($this->d, $this->contexte) : null,
            $this->d['totalHarvestKg'] > 0 ? new ProductionSheet($this->d, $this->contexte) : null,
        ]));
    }
}
