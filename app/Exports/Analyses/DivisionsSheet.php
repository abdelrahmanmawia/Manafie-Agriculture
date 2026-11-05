<?php

namespace App\Exports\Analyses;

/**
 * Division by division: its fiche, who was paid, the days present, the net, and what the farm pays
 * for it (the interim's TTC, or the net + 4 % when not declared) — transport and external charges
 * being farm-wide, they're on the RÉSUMÉ, not here.
 */
class DivisionsSheet extends FeuilleAnalyses
{
    public function title(): string
    {
        return 'DIVISIONS';
    }

    protected function construire(): void
    {
        $avecCout = collect($this->d['parDivision'])->contains(fn ($d) => $d['cout'] !== null);
        $labels = $avecCout
            ? ['Division', 'Fiche', 'Ouvriers payés', 'Jours présents', 'Net versé', 'Coût pour la ferme', 'Part du coût']
            : ['Division', 'Fiche', 'Ouvriers payés', 'Jours présents', 'Net versé', 'Part du net'];
        $n = count($labels);
        $this->bandeau('PAR DIVISION', $n);
        $this->largeurs(['A' => 30, 'B' => 24, 'C' => 16, 'D' => 16, 'E' => 20, 'F' => 20, 'G' => 14]);
        $this->entete(self::ENTETE, $labels);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['parDivision'])->map(fn ($d) => $avecCout
            ? [$d['division'], $d['fiche'], $d['ouvriers'], $d['jours'], $d['net'], $d['cout']]
            : [$d['division'], $d['fiche'], $d['ouvriers'], $d['jours'], $d['net']])->all();
        $total = $this->lignes($first, $lignes, $avecCout ? [null, null, '0', '0', self::MONEY, self::MONEY] : [null, null, '0', '0', self::MONEY]);
        $this->total($total, 'TOTAL', $avecCout ? ['C', 'D', 'E', 'F'] : ['C', 'D', 'E'], $first, $n);
        $this->style("C{$total}:D{$total}", ['numberFormat' => ['formatCode' => '0']]);
        $this->parts($avecCout ? 'F' : 'E', $avecCout ? 'G' : 'F', $first, $total);

        $this->text('A'.($total + 2), "Un ouvrier passé d'une division à une autre pendant la période compte dans chacune : le total des ouvriers peut dépasser celui du RÉSUMÉ."
            .($avecCout ? ' Le transport et les charges externes, communs à la ferme, sont dans le RÉSUMÉ.' : ''));
        $this->ws->mergeCells('A'.($total + 2).':'.$this->col($n).($total + 2));
        $this->style('A'.($total + 2), ['font' => ['name' => self::FONT, 'size' => 9, 'italic' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['wrapText' => true]]);
        $this->ws->getRowDimension($total + 2)->setRowHeight(28);
    }
}
