<?php

namespace App\Exports\Analyses;

use PhpOffice\PhpSpreadsheet\Style\Border;

/**
 * The first sheet: the key figures as tiles, what the farm pays part by part (its total the sum
 * of the parts), the comparison with the period before when one period is picked, and a word on
 * what each figure is.
 */
class ResumeSheet extends FeuilleAnalyses
{
    public function title(): string
    {
        return 'RÉSUMÉ';
    }

    protected function construire(): void
    {
        $this->bandeau(count($this->d['trend']) === 1 ? 'ANALYSES — '.mb_strtoupper(collect($this->d['trend'])->first()->label) : 'ANALYSES & STATISTIQUES', 6);
        $this->largeurs(['A' => 34, 'B' => 18, 'C' => 14, 'D' => 18, 'E' => 18, 'F' => 18]);

        $cout = $this->d['cout'];
        $base = $this->d['coutBaseNet'] ? 'Net' : 'Coût';
        $tuiles = array_values(array_filter([
            $cout ? ['Coût pour la ferme'.($cout['transport'] === null ? ' (hors transport)' : ''), $cout['total_ferme'], self::MONEY] : null,
            ['Net versé aux ouvriers', (float) $this->d['totalNet'], self::MONEY],
            ['Ouvriers payés', $this->d['employeeCount'], '0'],
            ['Net moyen par jour travaillé', round($this->d['netMoyenParJour'], 2), self::MONEY],
            [count($this->d['trend']) === 1 ? "{$base} / ha de la période" : "{$base} moyen / ha par quinzaine", round($this->d['avgCostPerHa'], 2), self::MONEY],
            $cout && $cout['externes'] ? ['Charges externes', $cout['externes'], self::MONEY] : null,
        ]));
        // Three tiles a row, two columns each: A:B, C:D, E:F.
        foreach ($tuiles as $i => [$label, $valeur, $format]) {
            $row = 4 + intdiv($i, 3) * 3;
            $col = 1 + ($i % 3) * 2;
            $this->text($this->cell($col, $row), mb_strtoupper($label));
            $this->ws->mergeCells($this->range($col, $row, $col + 1, $row));
            $this->ws->setCellValue($this->cell($col, $row + 1), $valeur);
            $this->ws->mergeCells($this->range($col, $row + 1, $col + 1, $row + 1));
            $tuile = $this->range($col, $row, $col + 1, $row + 1);
            $this->style($this->range($col, $row, $col + 1, $row), ['font' => ['name' => self::FONT, 'size' => 9, 'bold' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['horizontal' => 'center', 'vertical' => 'bottom']]);
            $this->style($this->range($col, $row + 1, $col + 1, $row + 1), $this->font(self::FONT, 18, true, $i === 0 ? self::VERT : '1F1F1F'), $this->center(), ['numberFormat' => ['formatCode' => $format]]);
            $this->style($tuile, $this->fill($i === 0 ? self::VERT_CLAIR : 'F7F7F7'), ['borders' => ['outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFBFBF']]]]);
            $this->ws->getRowDimension($row)->setRowHeight(20);
            $this->ws->getRowDimension($row + 1)->setRowHeight(34);
        }
        $row = 4 + (intdiv(count($tuiles) - 1, 3) + 1) * 3 + 1;

        if ($cout) {
            $row = $this->composition($row, $cout);
        }
        if ($this->d['precedente']) {
            $row = $this->comparaison($row);
        }

        $this->section($row, 'À SAVOIR', 6);
        $notes = [
            '« Net versé aux ouvriers » : ce que reçoivent les ouvriers.',
            '« Coût pour la ferme » : ce que paie la ferme — la facture TTC de l\'intérim, le net des divisions directes (+ 4 % pour la main-d\'œuvre non déclarée), le transport + 10 % et les charges externes.',
            "Le coût par hectare et les comparaisons ne comptent pas les charges externes (ce n'est pas de la main-d'œuvre).",
            'Une période en cours n\'est pas comparée : ses premiers jours se liraient comme une baisse.',
        ];
        foreach ($notes as $i => $note) {
            $r = $row + 1 + $i;
            $this->text("A{$r}", '• '.$note);
            $this->ws->mergeCells("A{$r}:F{$r}");
            $this->style("A{$r}:F{$r}", ['font' => ['name' => self::FONT, 'size' => 10, 'color' => ['rgb' => '404040']], 'alignment' => ['wrapText' => true, 'vertical' => 'top']]);
            $this->ws->getRowDimension($r)->setRowHeight(mb_strlen($note) > 110 ? 30 : 16);
        }
    }

    private function composition(int $row, array $cout): int
    {
        $this->section($row, 'COMPOSITION DU COÛT POUR LA FERME', 3);
        $this->entete($row + 1, ['Poste', 'Montant', 'Part']);
        $first = $row + 2;
        $postes = array_filter([
            ['TTC intérim (facture)', $cout['ttc']],
            ['Net des divisions directes', $cout['net_direct']],
            ['Marge 4 % (non déclaré)', $cout['marge']],
            ['Transport + 10 %', $cout['transport']],
            ['Charges externes', $cout['externes']],
        ], fn ($p) => $p[1] !== null);
        $total = $this->lignes($first, $postes, [null, self::MONEY]);
        $this->total($total, 'TOTAL — COÛT POUR LA FERME', ['B'], $first, 3);
        $this->parts('B', 'C', $first, $total);

        return $total + 2;
    }

    private function comparaison(int $row): int
    {
        $p = $this->d['precedente'];
        $this->section($row, 'PAR RAPPORT À LA PÉRIODE PRÉCÉDENTE', 4);
        $this->entete($row + 1, ['Indicateur', 'Cette période', 'Période du '.$p['start_date']->format('d/m/Y'), 'Écart']);
        $first = $row + 2;
        $lignes = array_values(array_filter([
            ['Net versé aux ouvriers', (float) $this->d['totalNet'], (float) $p['net'], self::MONEY],
            ['Coût pour la ferme (hors charges externes)', $this->d['cout']['total'] ?? null, $p['cout'], self::MONEY],
            [($this->d['coutBaseNet'] ? 'Net' : 'Coût').' / ha', collect($this->d['trend'])->first()?->cost_per_ha, $p['cost_per_ha'], self::MONEY],
            ['Net moyen par jour travaillé', round($this->d['netMoyenParJour'], 2), round($p['net_par_jour'], 2), self::MONEY],
            ['Ouvriers payés', $this->d['employeeCount'], $p['employes'], '0'],
        ], fn ($l) => $l[1] !== null && $l[2] !== null));
        $r = $first;
        foreach ($lignes as [$label, $maintenant, $avant, $format]) {
            $this->lignes($r, [[$label, $maintenant, $avant]], [null, $format, $format]);
            $this->formula("D{$r}", "=IF(C{$r}=0,\"\",(B{$r}-C{$r})/C{$r})");
            $this->style("D{$r}", ['numberFormat' => ['formatCode' => '+0.0%;-0.0%;0.0%'], 'alignment' => ['horizontal' => 'right'], 'font' => ['bold' => true]],
                ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::GRIS]]]]);
            $r++;
        }

        return $r + 1;
    }
}
