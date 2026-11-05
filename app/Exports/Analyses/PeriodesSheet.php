<?php

namespace App\Exports\Analyses;

use Maatwebsite\Excel\Concerns\WithCharts;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;

/** Period by period: the net paid, what the farm paid (its external part apart), the cost per ha — and the chart of both. */
class PeriodesSheet extends FeuilleAnalyses implements WithCharts
{
    public function title(): string
    {
        return 'PÉRIODES';
    }

    private function ferme(): bool
    {
        return ! $this->d['coutBaseNet'];
    }

    protected function construire(): void
    {
        $base = $this->d['coutBaseNet'] ? 'Net' : 'Coût';
        $labels = $this->ferme()
            ? ['Période', 'Statut', 'Net versé aux ouvriers', 'Coût pour la ferme', 'dont charges externes', "{$base} / ha"]
            : ['Période', 'Statut', 'Net versé aux ouvriers', "{$base} / ha"];
        $n = count($labels);
        $this->bandeau('PAR PÉRIODE', $n);
        $this->largeurs(['A' => 30, 'B' => 14, 'C' => 22, 'D' => 22, 'E' => 22, 'F' => 16]);
        $this->entete(self::ENTETE, $labels);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['trend'])->map(fn ($t) => $this->ferme()
            ? [$t->label, $t->en_cours ? 'En cours' : 'Terminée', (float) $t->total_net, $t->cout_ferme, $t->externes, $t->cost_per_ha]
            : [$t->label, $t->en_cours ? 'En cours' : 'Terminée', (float) $t->total_net, $t->cost_per_ha])->all();
        $total = $this->lignes($first, $lignes, $this->ferme() ? [null, null, self::MONEY, self::MONEY, self::MONEY, self::MONEY] : [null, null, self::MONEY, self::MONEY]);
        $this->total($total, 'TOTAL', $this->ferme() ? ['C', 'D', 'E'] : ['C'], $first, $n);

        $this->ws->freezePane('A'.$first);
        if ($lignes !== []) {
            $this->ws->setAutoFilter($this->range(1, self::ENTETE, $n, $total - 1));
        }
    }

    public function charts()
    {
        $n = count($this->d['trend']);
        if ($n === 0) {
            return [];
        }
        $first = self::ENTETE + 1;
        $last = self::ENTETE + $n;
        $series = [new DataSeriesValues('String', $this->ref('C', self::ENTETE, self::ENTETE), null, 1)];
        $valeurs = [new DataSeriesValues('Number', $this->ref('C', $first, $last), null, $n)];
        if ($this->ferme()) {
            $series[] = new DataSeriesValues('String', $this->ref('D', self::ENTETE, self::ENTETE), null, 1);
            $valeurs[] = new DataSeriesValues('Number', $this->ref('D', $first, $last), null, $n);
        }
        $categories = [new DataSeriesValues('String', $this->ref('A', $first, $last), null, $n)];
        $data = new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, range(0, count($valeurs) - 1), $series, $categories, $valeurs);
        $data->setPlotDirection(DataSeries::DIRECTION_COL);

        $chart = new Chart('periodes', new Title('Net versé et coût pour la ferme par période (DH)'), new Legend(Legend::POSITION_BOTTOM, null, false), new PlotArea(null, [$data]));
        $chart->setTopLeftPosition('A'.($last + 3));
        $chart->setBottomRightPosition('F'.($last + 22));

        return [$chart];
    }
}
