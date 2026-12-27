<?php

namespace App\Exports;

use App\Exports\Charges\BlocsSheet;
use App\Exports\Charges\CulturesSheet;
use App\Exports\Charges\MoisSheet;
use App\Exports\Charges\ResumeSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The Charges de la ferme page as a workbook (ChargesFermeService::calculer(), with the page's
 * period, bloc, charges left out and common-charge key): the charges with their total as a
 * formula, the blocs (on the whole farm), the cultures, month by month.
 */
class ChargesFermeExport implements WithMultipleSheets
{
    public function __construct(private array $donnees, private array $contexte) {}

    public function sheets(): array
    {
        return array_values(array_filter([
            new ResumeSheet($this->donnees, $this->contexte),
            isset($this->donnees['blocs']) ? new BlocsSheet($this->donnees, $this->contexte) : null,
            ! empty($this->donnees['cultures']) ? new CulturesSheet($this->donnees, $this->contexte) : null,
            new MoisSheet($this->donnees, $this->contexte),
        ]));
    }
}
