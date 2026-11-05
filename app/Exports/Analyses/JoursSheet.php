<?php

namespace App\Exports\Analyses;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\WithCharts;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;

/**
 * One period picked: its days — who came, the days still "à préciser", what each day paid and the
 * running total — with the headcount charted.
 */
class JoursSheet extends FeuilleAnalyses implements WithCharts
{
    private const JOURS = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];

    public function title(): string
    {
        return 'JOURS';
    }

    protected function construire(): void
    {
        $this->bandeau('JOUR PAR JOUR', 6);
        $this->largeurs(['A' => 14, 'B' => 10, 'C' => 18, 'D' => 16, 'E' => 20, 'F' => 20]);
        $this->entete(self::ENTETE, ['Date', 'Jour', 'Ouvriers présents', 'dont à préciser', 'Net du jour', 'Cumul']);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['parJour'])->map(function ($j) {
            $date = Carbon::parse($j['date']);

            return [$date->format('d/m/Y'), self::JOURS[$date->dayOfWeek], $j['presents'], $j['a_preciser'] ?: null, $j['net']];
        })->all();
        $total = $this->lignes($first, $lignes, [null, null, '0', '0', self::MONEY]);
        for ($r = $first; $r < $total; $r++) {
            $this->formula("F{$r}", "=SUM(\$E\${$first}:E{$r})");
            $this->style("F{$r}", ['numberFormat' => ['formatCode' => self::MONEY], 'alignment' => ['horizontal' => 'right'], 'font' => ['color' => ['rgb' => '595959']]]);
            $this->style("A{$r}:B{$r}", ['alignment' => ['horizontal' => 'center']]);
        }
        $this->total($total, 'TOTAL', ['D', 'E'], $first, 6);
        $this->style("D{$total}", ['numberFormat' => ['formatCode' => '0']]);
        // Days present over the period: the headcounts added up.
        $this->formula("C{$total}", $total > $first ? "=SUM(C{$first}:C".($total - 1).')' : '=0');
        $this->style("C{$total}", ['numberFormat' => ['formatCode' => '#,##0" j."'], 'alignment' => ['horizontal' => 'right']]);

        $this->text('A'.($total + 2), 'Le net du jour compte les jours pointés (J.F non travaillés compris) ; les salaires fixes, payés au mois, sont dans le total du RÉSUMÉ, pas dans un jour.');
        $this->ws->mergeCells('A'.($total + 2).':F'.($total + 2));
        $this->style('A'.($total + 2), ['font' => ['name' => self::FONT, 'size' => 9, 'italic' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['wrapText' => true]]);
        $this->ws->getRowDimension($total + 2)->setRowHeight(28);

        $this->ws->freezePane('A'.$first);
    }

    public function charts()
    {
        $n = count($this->d['parJour']);
        if ($n === 0) {
            return [];
        }
        $first = self::ENTETE + 1;
        $last = self::ENTETE + $n;
        $data = new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0],
            [new DataSeriesValues('String', $this->ref('C', self::ENTETE, self::ENTETE), null, 1)],
            [new DataSeriesValues('String', $this->ref('A', $first, $last), null, $n)],
            [new DataSeriesValues('Number', $this->ref('C', $first, $last), null, $n)]);
        $data->setPlotDirection(DataSeries::DIRECTION_COL);

        return [$this->graphique('jours', 'Ouvriers présents par jour', $data, 'H'.self::ENTETE, 'Q'.(self::ENTETE + 20))];
    }
}
