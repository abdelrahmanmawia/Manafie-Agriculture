<?php

namespace App\Exports\Charges;

use App\Services\ChargesFermeService;

/** One line per culture: its charges by group, per ha, per plant, its harvest, cost per kg, sales and margin. */
class CulturesSheet extends FeuilleCharges
{
    public function title(): string
    {
        return 'CULTURES';
    }

    protected function construire(): void
    {
        $groupes = ChargesFermeService::GROUPES;
        $g = count($groupes);
        $labels = array_merge(['Culture', 'Surface (ha)', 'Plants'], array_values($groupes), ['Total', 'Coût / ha', 'Coût / plant', 'Récolte (kg)', 'dont non vendu (kg)', 'Coût / kg', 'Ventes', 'Marge']);
        $n = count($labels);
        $this->bandeau('CHARGES PAR CULTURE', $n);
        $this->largeurs(collect(range(1, $n))->mapWithKeys(fn ($i) => [$this->col($i) => $i === 1 ? 18 : 15])->all());
        $this->entete(self::ENTETE, $labels);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['cultures'])->map(fn ($c) => array_merge(
            [$c['name'], $c['surface'] ?: null, $c['plants'] ?: null],
            array_values($c['groupes']),
            [$c['total'], $c['par_ha'], $c['par_plant'], $c['kg'] ?: null, $c['kg_non_vendu'] ?: null, $c['cout_kg'], $c['revenu'] ?: null, $c['marge']],
        ))->all();
        $formats = array_merge([null, '#,##0.00', '#,##0'], array_fill(0, $g + 1, self::MONEY), [self::MONEY, self::MONEY, '#,##0', '#,##0', self::MONEY, self::MONEY, self::MONEY]);
        $total = $this->lignes($first, $lignes, $formats);
        $this->total($total, 'TOTAL', array_merge(collect(range(2, $g + 4))->map(fn ($i) => $this->col($i))->all(), [$this->col($g + 7), $this->col($g + 8), $this->col($g + 10)]), $first, $n);
        $this->style("B{$total}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
        $this->style("C{$total}", ['numberFormat' => ['formatCode' => '#,##0']]);
        $this->style($this->col($g + 7).$total.':'.$this->col($g + 8).$total, ['numberFormat' => ['formatCode' => '#,##0']]);
        $this->ws->freezePane('B'.$first);
    }
}
