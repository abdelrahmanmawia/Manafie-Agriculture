<?php

namespace App\Exports\Charges;

use App\Services\ChargesFermeService;

/** Month by month, by group of charges. */
class MoisSheet extends FeuilleCharges
{
    public function title(): string
    {
        return 'MOIS';
    }

    protected function construire(): void
    {
        $groupes = ChargesFermeService::GROUPES;
        $n = count($groupes) + 2;
        $this->bandeau('CHARGES MOIS PAR MOIS', $n);
        $this->largeurs(collect(range(1, $n))->mapWithKeys(fn ($i) => [$this->col($i) => $i === 1 ? 16 : 18])->all());
        $this->entete(self::ENTETE, array_merge(['Mois'], array_values($groupes), ['Total']));

        $first = self::ENTETE + 1;
        $derniere = $this->col($n - 1);
        $lignes = collect($this->d['mois'])->values()->map(fn ($m, $i) => array_merge([$m['label']], array_values($m['groupes']),
            ['=SUM(B'.($first + $i).":{$derniere}".($first + $i).')']))->all();
        $total = $this->lignes($first, $lignes, array_merge([null], array_fill(0, $n - 1, self::MONEY)));
        $this->total($total, 'TOTAL', collect(range(2, $n))->map(fn ($i) => $this->col($i))->all(), $first, $n);
        $this->ws->freezePane('B'.$first);
    }
}
