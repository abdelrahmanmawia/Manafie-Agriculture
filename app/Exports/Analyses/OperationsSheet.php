<?php

namespace App\Exports\Analyses;

use Maatwebsite\Excel\Concerns\WithCharts;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;

/**
 * The net by operation, every one of them biggest first with its share, then what's paid on none
 * (unworked J.F., fixed salaries, days "à préciser"), so it adds up to the net; the top 10 charted.
 */
class OperationsSheet extends FeuilleAnalyses implements WithCharts
{
    private const TOP = 10;

    public function title(): string
    {
        return 'OPÉRATIONS';
    }

    protected function construire(): void
    {
        $this->bandeau('NET PAR OPÉRATION', 4);
        $this->largeurs(['A' => 40, 'B' => 20, 'C' => 12, 'D' => 14]);
        $this->entete(self::ENTETE, ['Opération', 'Net versé', 'Part', 'Part cumulée']);

        $first = self::ENTETE + 1;
        $row = $this->lignes($first, collect($this->d['operations'])->map(fn ($op) => [$op->name, (float) $op->total_net])->all(), [null, self::MONEY]);
        $finOperations = $row;
        $hors = [];
        foreach ([['jf', 'J.F non travaillés (sans opération)'], ['salaires', 'Salaires fixes (sans opération)'], ['a_preciser', 'Jours « à préciser »']] as [$key, $label]) {
            if (($this->d['horsBlocs'][$key] ?? 0) > 0) {
                $hors[] = [$label, $this->d['horsBlocs'][$key]];
            }
        }
        $total = $this->lignes($row, $hors, [null, self::MONEY], true);
        $this->total($total, 'TOTAL — NET VERSÉ', ['B'], $first, 4);
        $this->parts('B', 'C', $first, $total);
        // Share of the operations so far, biggest first (the lines on no operation aren't in it).
        for ($r = $first; $r < $finOperations; $r++) {
            $this->formula("D{$r}", "=IF(\$B\${$total}=0,\"\",SUM(\$B\${$first}:B{$r})/\$B\${$total})");
        }
        $this->style("D{$first}:D{$total}", ['numberFormat' => ['formatCode' => self::PART], 'alignment' => ['horizontal' => 'right'], 'font' => ['color' => ['rgb' => '595959']]]);

        $this->ws->freezePane('A'.$first);
    }

    public function charts()
    {
        $n = min(self::TOP, count($this->d['operations']));
        if ($n === 0) {
            return [];
        }
        $first = self::ENTETE + 1;
        $last = self::ENTETE + $n;
        $data = new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0],
            [new DataSeriesValues('String', $this->ref('B', self::ENTETE, self::ENTETE), null, 1)],
            [new DataSeriesValues('String', $this->ref('A', $first, $last), null, $n)],
            [new DataSeriesValues('Number', $this->ref('B', $first, $last), null, $n)]);
        $data->setPlotDirection(DataSeries::DIRECTION_BAR);

        $chart = new Chart('operations', new Title("Les {$n} opérations qui coûtent le plus (net versé, DH)"), null, new PlotArea(null, [$data]));
        $chart->setTopLeftPosition('F'.self::ENTETE);
        $chart->setBottomRightPosition('N'.(self::ENTETE + 22));

        return [$chart];
    }
}
