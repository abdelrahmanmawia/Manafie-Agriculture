<?php

namespace App\Exports\Analyses;

use App\Exports\Concerns\WritesSheetCells;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One sheet of the Analyses workbook (AnalyticsExport): the same title band, table look and
 * totals on every sheet. A table's header is on row self::ENTETE, its first line just under, so
 * a sheet's chart knows where its data is before the sheet is written.
 */
abstract class FeuilleAnalyses implements WithEvents, WithTitle
{
    // The trait's helpers are private: open them to the sheets built on this one.
    use WritesSheetCells {
        text as protected;
        formula as protected;
        col as protected;
        cell as protected;
        range as protected;
        style as protected;
        font as protected;
        fill as protected;
        center as protected;
        borders as protected;
        outline as protected;
    }

    protected const FONT = 'Calibri';

    protected const VERT = '3B7D23';

    protected const VERT_CLAIR = 'E2EFDA';

    protected const ZEBRE = 'F4F8F1';

    protected const GRIS = 'D9D9D9';

    protected const MONEY = '#,##0.00 "DH"';

    protected const NOMBRE = '#,##0.00';

    protected const PART = '0.0%';

    protected const ENTETE = 4;

    protected Worksheet $ws;

    public function __construct(protected array $d, protected array $contexte) {}

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $this->ws = $event->sheet->getDelegate();
            $this->ws->setShowGridlines(false);
            $this->construire();
            $this->ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        }];
    }

    abstract protected function construire(): void;

    /** The sheet's title and what it covers, across $colonnes columns. */
    protected function bandeau(string $titre, int $colonnes): void
    {
        $this->text('A1', $titre);
        $this->ws->mergeCells($this->range(1, 1, $colonnes, 1));
        $this->style($this->range(1, 1, $colonnes, 1), $this->font(self::FONT, 16, true, 'FFFFFF'), $this->fill(self::VERT), ['alignment' => ['horizontal' => 'left', 'vertical' => 'center', 'indent' => 1]]);
        $this->ws->getRowDimension(1)->setRowHeight(32);

        $this->text('A2', $this->sousTitre());
        $this->ws->mergeCells($this->range(1, 2, $colonnes, 2));
        $this->style($this->range(1, 2, $colonnes, 2), ['font' => ['name' => self::FONT, 'size' => 10, 'italic' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['horizontal' => 'left', 'indent' => 1]]);
    }

    protected function sousTitre(): string
    {
        $trend = collect($this->d['trend']);
        $periodes = $trend->isEmpty() ? '—' : ($trend->count() === 1 ? $trend->first()->label : $trend->first()->label.' → '.$trend->last()->label);

        return collect($this->contexte)->map(fn ($v, $k) => "{$k} : {$v}")->push("Périodes : {$periodes}")->push('Exporté le '.now()->format('d/m/Y à H:i'))->implode('   ·   ');
    }

    /** A section's heading, $row. */
    protected function section(int $row, string $titre, int $colonnes): void
    {
        $this->text($this->cell(1, $row), $titre);
        $this->ws->mergeCells($this->range(1, $row, $colonnes, $row));
        $this->style($this->range(1, $row, $colonnes, $row), $this->font(self::FONT, 12, true, self::VERT),
            ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::VERT]]]]);
        $this->ws->getRowDimension($row)->setRowHeight(22);
    }

    protected function entete(int $row, array $labels): void
    {
        foreach ($labels as $i => $label) {
            $this->text($this->cell($i + 1, $row), $label);
        }
        $this->style($this->range(1, $row, count($labels), $row), $this->font(self::FONT, 10, true, 'FFFFFF'), $this->fill(self::VERT), $this->center(),
            ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]]]);
        $this->ws->getRowDimension($row)->setRowHeight(30);
    }

    /**
     * Table lines from $row, one per entry of $lignes (values by column), alternately shaded;
     * $formats gives each column's number format. Returns the row after the last line.
     */
    protected function lignes(int $row, array $lignes, array $formats, bool $italique = false): int
    {
        $n = count($formats);
        foreach ($lignes as $valeurs) {
            foreach (array_values($valeurs) as $i => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                is_string($v) && ! str_starts_with($v, '=')
                    ? $this->text($this->cell($i + 1, $row), $v)
                    : $this->ws->setCellValue($this->cell($i + 1, $row), $v);
            }
            $range = $this->range(1, $row, $n, $row);
            $this->style($range, ['font' => ['name' => self::FONT, 'size' => 11, 'italic' => $italique]],
                ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::GRIS]]]]);
            if ($row % 2 === 0) {
                $this->style($range, $this->fill(self::ZEBRE));
            }
            foreach ($formats as $i => $format) {
                if ($format) {
                    $this->style($this->cell($i + 1, $row), ['numberFormat' => ['formatCode' => $format], 'alignment' => ['horizontal' => 'right']]);
                }
            }
            $row++;
        }

        return $row;
    }

    /** A total line on $row: the label, then a SUM of $first..$row-1 in each column of $sommes. */
    protected function total(int $row, string $label, array $sommes, int $first, int $colonnes, string $format = self::MONEY): void
    {
        $this->text($this->cell(1, $row), $label);
        foreach ($sommes as $col) {
            $this->formula("{$col}{$row}", $row > $first ? "=SUM({$col}{$first}:{$col}".($row - 1).')' : '=0');
            $this->style("{$col}{$row}", ['numberFormat' => ['formatCode' => $format], 'alignment' => ['horizontal' => 'right']]);
        }
        $this->style($this->range(1, $row, $colonnes, $row), $this->font(self::FONT, 11, true), $this->fill(self::VERT_CLAIR),
            ['borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::VERT]], 'bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::VERT]]]]);
        $this->ws->getRowDimension($row)->setRowHeight(22);
    }

    /** Each line's share of the total on $totalRow, in $into. */
    protected function parts(string $col, string $into, int $first, int $totalRow): void
    {
        for ($r = $first; $r < $totalRow; $r++) {
            $this->formula("{$into}{$r}", "=IF(\${$col}\${$totalRow}=0,\"\",{$col}{$r}/\${$col}\${$totalRow})");
            // Excel flagged each one (green corner) as unlike its neighbours: it is meant to be.
            $this->ws->getCell("{$into}{$r}")->getIgnoredErrors()->setFormula(true);
        }
        $this->formula("{$into}{$totalRow}", "=IF({$col}{$totalRow}=0,\"\",1)");
        $this->style("{$into}{$first}:{$into}{$totalRow}", ['numberFormat' => ['formatCode' => self::PART], 'alignment' => ['horizontal' => 'right']]);
    }

    protected function largeurs(array $largeurs): void
    {
        foreach ($largeurs as $col => $width) {
            $this->ws->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * A chart of $data at $from:$to: its values axis in whole numbers, and for a horizontal bar
     * chart ($haut_en_bas) the categories top-down, in the table's order.
     */
    protected function graphique(string $nom, string $titre, \PhpOffice\PhpSpreadsheet\Chart\DataSeries $data, string $from, string $to, bool $legende = false, bool $hautEnBas = false): \PhpOffice\PhpSpreadsheet\Chart\Chart
    {
        $valeurs = new \PhpOffice\PhpSpreadsheet\Chart\Axis;
        $valeurs->setAxisNumberProperties('#,##0', true);
        $categories = new \PhpOffice\PhpSpreadsheet\Chart\Axis;
        if ($hautEnBas) {
            // Only the order: crossing at 'max' drew the bars from the far end, the biggest the shortest.
            $categories->setAxisOptionsProperties('nextTo', null, 'autoZero', 'maxMin');
        }
        $chart = new \PhpOffice\PhpSpreadsheet\Chart\Chart($nom, new \PhpOffice\PhpSpreadsheet\Chart\Title($titre),
            $legende ? new \PhpOffice\PhpSpreadsheet\Chart\Legend(\PhpOffice\PhpSpreadsheet\Chart\Legend::POSITION_BOTTOM, null, false) : null,
            new \PhpOffice\PhpSpreadsheet\Chart\PlotArea(null, [$data]), true, \PhpOffice\PhpSpreadsheet\Chart\DataSeries::EMPTY_AS_GAP, null, null, $categories, $valeurs);
        $chart->setTopLeftPosition($from);
        $chart->setBottomRightPosition($to);

        return $chart;
    }

    /** "'SHEET'!$A$5:$A$9", for a chart. */
    protected function ref(string $col, int $from, int $to): string
    {
        return "'".str_replace("'", "''", $this->title())."'!\${$col}\${$from}:\${$col}\${$to}";
    }
}
