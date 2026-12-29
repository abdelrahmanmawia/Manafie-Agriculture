<?php

namespace App\Exports\Engrais;

use App\Exports\Concerns\WritesSheetCells;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The UNITÉS sheet of the Suivi des engrais workbook (SuiviEngraisService::unites()): kg of each
 * element on each bloc (values) and TOTAL; the units per hectare (formulas over that table and
 * the blocs' surfaces); where each element came from (kg, share as a formula); month by month;
 * and the engrais not counted (no composition or density).
 */
class UnitesFertilisantesSheet implements WithEvents, WithTitle
{
    use WritesSheetCells;

    private const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    private const FONT = 'Calibri';

    private Worksheet $ws;

    public function __construct(private array $suivi, private string $period, private string $farm) {}

    public function title(): string
    {
        return 'UNITÉS';
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $event) => $this->build($event->sheet->getDelegate())];
    }

    private function table(string $range): void
    {
        $this->style($range, ['borders' => [
            'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFBFBF']],
            'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '375623']],
        ]]);
    }

    private function section(int $row, string $title, string $last): void
    {
        $this->text("A{$row}", $title);
        $this->ws->mergeCells("A{$row}:{$last}{$row}");
        $this->style("A{$row}:{$last}{$row}", $this->font(self::FONT, 12, true, '375623'), $this->fill('E2EFDA'), $this->center(),
            ['borders' => ['outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '375623']]]]);
        $this->ws->getRowDimension($row)->setRowHeight(24);
    }

    private function header(int $row, string $last): void
    {
        $this->style("A{$row}:{$last}{$row}", $this->font(self::FONT, 11, true, 'FFFFFF'), $this->fill('548235'), $this->center());
        $this->ws->getRowDimension($row)->setRowHeight(30);
    }

    private function build(Worksheet $ws): void
    {
        $this->ws = $ws;
        $unites = $this->suivi['unites'] ?? ['elements' => [], 'par_mois' => [], 'manquants' => []];
        $blocs = $this->suivi['blocs'];
        $first = 3;                         // A month (or the element, merged A:B), B element
        $totalCol = $first + count($blocs); // TOTAL
        $last = $this->col(max($totalCol, 4));
        $blocRange = fn (int $row) => $this->range($first, $row, $totalCol - 1, $row);
        $qty = ['numberFormat' => ['formatCode' => '#,##0.00;-#,##0.00;;@']];
        $blocHeaders = function (int $row, string $a, string $b, string $total) use ($blocs, $first, $totalCol) {
            $this->text("A{$row}", $a);
            $this->text("B{$row}", $b);
            foreach ($blocs as $i => $bloc) {
                $this->text($this->cell($first + $i, $row), $bloc['area_ha'] > 0 ? $bloc['name']."\n".$this->num($bloc['area_ha']).' ha' : $bloc['name']);
            }
            $this->text($this->cell($totalCol, $row), $total);
        };
        $nom = function (int $row, string $value) use ($ws) {
            $this->text("A{$row}", $value);
            $ws->mergeCells("A{$row}:B{$row}");
        };
        $corps = function (int $r1, int $r2) use ($last, $totalCol, $qty) {
            $this->style("A{$r1}:{$last}{$r2}", $this->font(self::FONT, 11), ['alignment' => ['vertical' => 'center']]);
            $this->style("C{$r1}:".$this->cell($totalCol, $r2), ['alignment' => ['horizontal' => 'center']], $qty);
            $this->style($this->cell($totalCol, $r1).':'.$this->cell($totalCol, $r2), ['font' => ['bold' => true]]);
            $this->style("A{$r1}:A{$r2}", ['font' => ['bold' => true]]);
        };

        $this->text('A1', 'UNITÉS FERTILISANTES');
        $this->text('A2', trim($this->farm.'  —  '.$this->period, ' —'));
        $ws->mergeCells("A1:{$last}1");
        $ws->mergeCells("A2:{$last}2");
        $this->style("A1:{$last}1", $this->font(self::FONT, 16, true, 'FFFFFF'), $this->fill('375623'), $this->center());
        $this->style("A2:{$last}2", $this->font(self::FONT, 12, true, '375623'), $this->fill('E2EFDA'), $this->center());
        $ws->getRowDimension(1)->setRowHeight(30);
        $r = 4;

        if ($unites['elements']) {
            // kg brought, each bloc's surface under its name.
            $this->section($r, 'KG APPORTÉS', $last);
            $h = $r + 1;
            $blocHeaders($h, 'ÉLÉMENT', '', 'TOTAL (kg)');
            $ws->mergeCells("A{$h}:B{$h}");
            $this->header($h, $last);
            $s = $h + 1;
            $nom($s, 'Surface (ha)');
            foreach ($blocs as $i => $bloc) {
                if ($bloc['area_ha'] > 0) {
                    $ws->setCellValue($this->cell($first + $i, $s), $bloc['area_ha']);
                }
            }
            $this->formula($this->cell($totalCol, $s), '=SUM('.$blocRange($s).')');
            $this->style("A{$s}:{$last}{$s}", $this->font(self::FONT, 10, false, '595959'), ['font' => ['italic' => true]], $this->fill('F2F2F2'), $this->center());
            $k1 = $s + 1;
            $row = $k1;
            foreach ($unites['elements'] as $e) {
                $nom($row, $e['label']);
                foreach ($e['quantites'] as $i => $q) {
                    if ($q != 0) {
                        $ws->setCellValue($this->cell($first + $i, $row), round($q, 3));
                    }
                }
                $this->formula($this->cell($totalCol, $row), '=SUM('.$blocRange($row).')');
                $row++;
            }
            $k2 = $row - 1;
            $corps($k1, $k2);
            $this->table("A{$h}:{$last}{$k2}");

            // Units per hectare: the kg above over each bloc's surface, the total over the farm's.
            $r = $k2 + 2;
            $this->section($r, 'UNITÉS PAR HECTARE (kg/ha)', $last);
            $h2 = $r + 1;
            $blocHeaders($h2, 'ÉLÉMENT', '', 'FERME');
            $ws->mergeCells("A{$h2}:B{$h2}");
            $this->header($h2, $last);
            $row = $h2 + 1;
            foreach ($unites['elements'] as $j => $e) {
                $source = $k1 + $j;
                $nom($row, $e['label']);
                for ($c = $first; $c <= $totalCol; $c++) {
                    $kg = $this->cell($c, $source);
                    $surface = '$'.$this->col($c).'$'.$s;
                    $this->formula($this->cell($c, $row), "=IF(AND({$surface}>0,{$kg}<>\"\"),{$kg}/{$surface},\"\")");
                }
                $row++;
            }
            $corps($h2 + 1, $row - 1);
            $this->table("A{$h2}:{$last}".($row - 1));

            // Where each element came from.
            $r = $row + 1;
            $this->section($r, 'PROVENANCE', $last);
            $h3 = $r + 1;
            foreach (['ÉLÉMENT', 'ENGRAIS', 'kg', 'PART'] as $i => $titre) {
                $this->text($this->cell($i + 1, $h3), $titre);
            }
            $this->header($h3, 'D');
            $row = $h3 + 1;
            foreach ($unites['elements'] as $j => $e) {
                $start = $row;
                foreach ($e['sources'] as $source) {
                    $this->text("B{$row}", $source['engrais']);
                    $ws->setCellValue("C{$row}", round($source['kg'], 3));
                    $this->formula("D{$row}", '=C'.$row.'/'.$this->col($totalCol).($k1 + $j));
                    $row++;
                }
                $this->text("A{$start}", $e['label']);
                if ($row - 1 > $start) {
                    $ws->mergeCells("A{$start}:A".($row - 1));
                }
                $this->style("A{$start}:D{$start}", ['borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '7F7F7F']]]]);
            }
            $this->style('A'.($h3 + 1).':D'.($row - 1), $this->font(self::FONT, 11), ['alignment' => ['vertical' => 'center']]);
            $this->style('A'.($h3 + 1).':A'.($row - 1), ['font' => ['bold' => true]], $this->center(), $this->fill('E2EFDA'));
            $this->style('C'.($h3 + 1).':C'.($row - 1), $qty);
            $this->style('D'.($h3 + 1).':D'.($row - 1), ['numberFormat' => ['formatCode' => '0.0%']]);
            $this->table("A{$h3}:D".($row - 1));
            $r = $row + 1;
        }

        if ($unites['par_mois']) {
            $this->section($r, 'PAR MOIS (kg)', $last);
            $h = $r + 1;
            $blocHeaders($h, 'MOIS', 'ÉLÉMENT', 'TOTAL (kg)');
            $this->header($h, $last);
            $row = $h + 1;
            foreach (collect($unites['par_mois'])->groupBy('mois') as $mois => $lignes) {
                $start = $row;
                foreach ($lignes as $l) {
                    $this->text("B{$row}", $l['label']);
                    foreach ($l['quantites'] as $i => $q) {
                        if ($q != 0) {
                            $ws->setCellValue($this->cell($first + $i, $row), round($q, 3));
                        }
                    }
                    $this->formula($this->cell($totalCol, $row), '=SUM('.$blocRange($row).')');
                    $row++;
                }
                $this->text("A{$start}", ucfirst(self::MOIS[(int) substr($mois, 5, 2) - 1]).' '.substr($mois, 0, 4));
                if ($row - 1 > $start) {
                    $ws->mergeCells("A{$start}:A".($row - 1));
                }
                $this->style("A{$start}:{$last}{$start}", ['borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '7F7F7F']]]]);
            }
            $corps($h + 1, $row - 1);
            $this->style('A'.($h + 1).':A'.($row - 1), $this->center(), $this->fill('E2EFDA'));
            $this->table("A{$h}:{$last}".($row - 1));
            $r = $row + 1;
        }

        if ($unites['manquants']) {
            $this->section($r, 'NON COMPTÉS — COMPOSITION À COMPLÉTER', $last);
            $row = $r + 1;
            foreach ($unites['manquants'] as $m) {
                $this->text("A{$row}", $m['engrais']);
                $ws->mergeCells("A{$row}:B{$row}");
                $this->text("C{$row}", $m['raison']);
                $row++;
            }
            $this->style('A'.($r + 1).":{$last}".($row - 1), $this->font(self::FONT, 11, false, '9C5700'));
        } elseif (! $unites['elements']) {
            $this->text("A{$r}", 'Aucun engrais sorti sur la période.');
        }

        $ws->getColumnDimension('A')->setWidth(16);
        $ws->getColumnDimension('B')->setWidth(22);
        for ($c = $first; $c <= $totalCol; $c++) {
            $ws->getColumnDimension($this->col($c))->setWidth(14);
        }
        $ws->getStyle("A1:{$last}{$r}")->getAlignment()->setWrapText(true);
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
    }
}
