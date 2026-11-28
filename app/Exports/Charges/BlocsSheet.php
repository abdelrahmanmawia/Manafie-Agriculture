<?php

namespace App\Exports\Charges;

use App\Services\ChargesFermeService;

/** One line per bloc: its charges by group, its own and its share of the common ones, per ha, per tree, per kg. */
class BlocsSheet extends FeuilleCharges
{
    public function title(): string
    {
        return 'BLOCS';
    }

    protected function construire(): void
    {
        $groupes = ChargesFermeService::GROUPES;
        $g = count($groupes);
        $labels = array_merge(['Bloc', 'Surface (ha)', 'Arbres'], array_values($groupes), ['Propres', 'Communs', 'Total', 'Coût / ha', 'Coût / arbre', 'Récolte (kg)', 'Coût / kg', 'Marge']);
        $n = count($labels);
        $this->bandeau('CHARGES PAR BLOC', $n);
        $this->largeurs(collect(range(1, $n))->mapWithKeys(fn ($i) => [$this->col($i) => $i === 1 ? 16 : 15])->all());
        $this->entete(self::ENTETE, $labels);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['blocs'])->map(fn ($b) => array_merge(
            [$b['name'], $b['surface'], $b['arbres']],
            array_values($b['groupes']),
            [$b['propres'], $b['communs'], $b['total'], $b['par_ha'], $b['par_arbre'], $b['kg'] ?: null, $b['cout_kg'], $b['marge']],
        ))->all();
        if (($this->d['non_reparti'] ?? 0) > 0) {
            $lignes[] = array_merge(['Communes non réparties', null, null], array_fill(0, $g, null), [null, $this->d['non_reparti'], $this->d['non_reparti']]);
        }
        $formats = array_merge([null, '#,##0.00', '#,##0'], array_fill(0, $g + 3, self::MONEY), [self::MONEY, self::MONEY, '#,##0.00', self::MONEY, self::MONEY]);
        $total = $this->lignes($first, $lignes, $formats);
        $this->total($total, 'TOTAL', collect(range(2, $g + 6))->map(fn ($i) => $this->col($i))->all(), $first, $n);
        $this->style("B{$total}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
        $this->style("C{$total}", ['numberFormat' => ['formatCode' => '#,##0']]);
        $t = $this->col($g + 6);
        $this->formula($this->col($g + 7).$total, "=IF(B{$total}>0,{$t}{$total}/B{$total},\"\")");
        $this->formula($this->col($g + 8).$total, "=IF(C{$total}>0,{$t}{$total}/C{$total},\"\")");
        $this->style($this->col($g + 7).$total.':'.$this->col($g + 8).$total, ['numberFormat' => ['formatCode' => self::MONEY], 'alignment' => ['horizontal' => 'right']]);
        $this->ws->freezePane('B'.$first);
    }
}
