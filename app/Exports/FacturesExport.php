<?php

namespace App\Exports;

use App\Exports\Factures\FacturesSheet;
use App\Exports\Factures\RecapSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The Factures page as a workbook (FactureService::suivi(), with the page's filters): the year by
 * type and month, then every bill line by line, the totals as formulas.
 */
class FacturesExport implements WithMultipleSheets
{
    public function __construct(private array $suivi, private array $contexte) {}

    public function sheets(): array
    {
        return [new RecapSheet($this->suivi, $this->contexte), new FacturesSheet($this->suivi, $this->contexte)];
    }
}
