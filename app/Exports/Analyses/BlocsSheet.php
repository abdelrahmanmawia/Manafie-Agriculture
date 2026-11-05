<?php

namespace App\Exports\Analyses;

use Maatwebsite\Excel\Concerns\WithCharts;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;

/** The net by bloc with its area, net per ha and share; the net per ha charted. */
class BlocsSheet extends FeuilleAnalyses implements WithCharts
{
    public function title(): string
    {
        return 'BLOCS';
    }

    protected function construire(): void
    {
        $this->bandeau('NET PAR BLOC', 5);
        $this->largeurs(['A' => 24, 'B' => 14, 'C' => 20, 'D' => 18, 'E' => 12]);
        $this->entete(self::ENTETE, ['Bloc', 'Surface (ha)', 'Net versé', 'Net / ha', 'Part']);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['blocCosts'])->map(fn ($b) => [$b->name, $b->area_ha !== null ? (float) $b->area_ha : null, (float) $b->total_net, $b->charge_per_ha])->all();
        $total = $this->lignes($first, $lignes, [null, self::NOMBRE, self::MONEY, self::MONEY]);
        $this->total($total, 'TOTAL DES BLOCS', ['B', 'C'], $first, 5);
        $this->style("B{$total}", ['numberFormat' => ['formatCode' => self::NOMBRE]]);
        $this->formula("D{$total}", "=IF(B{$total}>0,C{$total}/B{$total},\"\")");
        $this->style("D{$total}", ['numberFormat' => ['formatCode' => self::MONEY], 'alignment' => ['horizontal' => 'right']]);
        $this->parts('C', 'E', $first, $total);

        $this->text('A'.($total + 2), 'Seuls les jours avec une opération et un bloc sont ici : les J.F non travaillés, les salaires fixes et les jours « à préciser » n\'ont pas de bloc.');
        $this->ws->mergeCells('A'.($total + 2).':E'.($total + 2));
        $this->style('A'.($total + 2), ['font' => ['name' => self::FONT, 'size' => 9, 'italic' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['wrapText' => true]]);
        $this->ws->getRowDimension($total + 2)->setRowHeight(28);

        $this->ws->freezePane('A'.$first);
    }

    public function charts()
    {
        $n = count($this->d['blocCosts']);
        if ($n === 0) {
            return [];
        }
        $first = self::ENTETE + 1;
        $last = self::ENTETE + $n;
        $data = new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0],
            [new DataSeriesValues('String', $this->ref('D', self::ENTETE, self::ENTETE), null, 1)],
            [new DataSeriesValues('String', $this->ref('A', $first, $last), null, $n)],
            [new DataSeriesValues('Number', $this->ref('D', $first, $last), null, $n)]);
        $data->setPlotDirection(DataSeries::DIRECTION_COL);

        $chart = new Chart('blocs', new Title('Net versé par hectare, par bloc (DH / ha)'), null, new PlotArea(null, [$data]));
        $chart->setTopLeftPosition('G'.self::ENTETE);
        $chart->setBottomRightPosition('O'.(self::ENTETE + 20));

        return [$chart];
    }
}
