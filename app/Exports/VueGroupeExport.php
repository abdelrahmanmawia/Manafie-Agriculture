<?php

namespace App\Exports;

use App\Exports\Groupe\FermesSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Vue groupe as a workbook (VueGroupeService::tableau(), with the page's period): the farms side by side. */
class VueGroupeExport implements WithMultipleSheets
{
    public function __construct(private array $tableau, private array $contexte, private array $domaines) {}

    public function sheets(): array
    {
        return [new FermesSheet($this->tableau + ['domaines' => $this->domaines], $this->contexte)];
    }
}
