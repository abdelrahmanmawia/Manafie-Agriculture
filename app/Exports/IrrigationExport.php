<?php

namespace App\Exports;

use App\Exports\Irrigation\JournalSheet;
use App\Exports\Irrigation\MoisSheet;
use App\Exports\Irrigation\SecteursSheet;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The irrigation report as a workbook (IrrigationService::rapport() + the period's sheets): water
 * per secteur and bloc, month by month with the weather, then every day's sheet line by line.
 */
class IrrigationExport implements WithMultipleSheets
{
    public function __construct(private array $rapport, private Collection $journaux, private Carbon $from, private Carbon $to, private ?string $ferme, private ?string $bloc) {}

    public function sheets(): array
    {
        $d = $this->rapport + ['journaux' => $this->journaux];
        $contexte = array_filter(['Ferme' => $this->ferme, 'Bloc' => $this->bloc, 'Période' => $this->from->format('d/m/Y').' → '.$this->to->format('d/m/Y')]);

        return [new SecteursSheet($d, $contexte), new MoisSheet($d, $contexte), new JournalSheet($d, $contexte)];
    }
}
