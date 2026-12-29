<?php

namespace App\Exports;

use App\Exports\Engrais\SuiviEngraisSheet;
use App\Exports\Engrais\UnitesFertilisantesSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithPreCalculateFormulas;

/**
 * The "Suivi des engrais" workbook (SuiviEngraisService): the farm's sheet (SuiviEngraisSheet),
 * then the fertilising units each bloc got (UnitesFertilisantesSheet).
 */
class SuiviEngraisExport implements WithMultipleSheets, WithPreCalculateFormulas
{
    public function __construct(private array $suivi, private string $period, private string $farm) {}

    public function sheets(): array
    {
        return [
            new SuiviEngraisSheet($this->suivi, $this->period, $this->farm),
            new UnitesFertilisantesSheet($this->suivi, $this->period, $this->farm),
        ];
    }
}
