<?php

namespace App\Exports;

use App\Exports\Concerns\WritesSheetCells;
use App\Services\OrdreTraitementService as Ot;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The register of treatments done (what export stations and GlobalG.A.P. ask for): one line per
 * product of each executed order, oldest first — where, how much, against what, by whom, and the
 * date the zone could be harvested again.
 */
class RegistreTraitementsExport implements WithEvents, WithTitle
{
    use WritesSheetCells;

    private const FONT = 'Calibri';

    private const VERT = '3B7D23';

    private const ZEBRE = 'F4F8F1';

    private const UNITES = ['kg' => 'kg', 'tonnes' => 't', 'liters' => 'L', 'meters' => 'm', 'units' => 'u', 'boxes' => 'boîtes', 'bags' => 'sacs', 'rolls' => 'rouleaux'];

    private Worksheet $ws;

    /** $avecCouts: false for an account that doesn't see prices (MasquerPrix) — the cost column stays empty. */
    public function __construct(private Collection $ordres, private Carbon $from, private Carbon $to, private ?string $ferme, private bool $avecCouts = true) {}

    public function title(): string
    {
        return 'REGISTRE';
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $event) => $this->build($event->sheet->getDelegate())];
    }

    private function build(Worksheet $ws): void
    {
        $this->ws = $ws;
        $ws->setShowGridlines(false);
        $labels = ['Date', 'N° ordre', 'Type', 'Bloc', 'Secteurs', 'Surface (ha)', 'Produit', 'Matière active', 'Cible', 'Stade', 'Dose', 'Quantité', 'Unité', $this->avecCouts ? 'Coût (DH)' : '', 'Opérateur', 'Responsable', 'DAR (j)', 'Récolte autorisée le'];
        $n = count($labels);

        $this->text('A1', 'REGISTRE DES TRAITEMENTS'.($this->ferme ? ' — '.$this->ferme : ''));
        $ws->mergeCells($this->range(1, 1, $n, 1));
        $this->style($this->range(1, 1, $n, 1), $this->font(self::FONT, 15, true, 'FFFFFF'), $this->fill(self::VERT), ['alignment' => ['vertical' => 'center', 'indent' => 1]]);
        $ws->getRowDimension(1)->setRowHeight(28);
        $this->text('A2', 'Du '.$this->from->format('d/m/Y').' au '.$this->to->format('d/m/Y').'   ·   Exporté le '.now()->format('d/m/Y à H:i'));
        $ws->mergeCells($this->range(1, 2, $n, 2));
        $this->style('A2', ['font' => ['name' => self::FONT, 'size' => 10, 'italic' => true, 'color' => ['rgb' => '595959']], 'alignment' => ['indent' => 1]]);

        $h = 4;
        foreach ($labels as $i => $label) {
            $this->text($this->cell($i + 1, $h), $label);
        }
        $this->style($this->range(1, $h, $n, $h), $this->font(self::FONT, 10, true, 'FFFFFF'), $this->fill(self::VERT), $this->center(),
            ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]]]);
        $ws->getRowDimension($h)->setRowHeight(30);

        $r = $h + 1;
        foreach ($this->ordres as $ordre) {
            $recolte = Ot::recolteAutorisee($ordre);
            $couts = \App\Models\StockMovement::where('reference_type', 'manual_entry')
                ->whereIn('reference_id', $ordre->sorties()->select('id'))
                ->get(['product_id', 'total_cost'])->groupBy('product_id');
            foreach ($ordre->produits as $ligne) {
                $unite = self::UNITES[$ligne->product?->unit_type] ?? (string) $ligne->product?->unit_type;
                $ws->setCellValue("A{$r}", \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($ordre->date_execution));
                $this->text("B{$r}", Ot::numero($ordre));
                $this->text("C{$r}", Ot::TYPES[$ordre->type] ?? $ordre->type);
                $this->text("D{$r}", (string) $ordre->bloc?->name);
                $this->text("E{$r}", $ordre->secteurs->isEmpty() ? 'Tout le bloc' : $ordre->secteurs->sortBy('name', SORT_NATURAL)->pluck('name')->implode(', '));
                $ws->setCellValue("F{$r}", (float) $ordre->surface_ha);
                $this->text("G{$r}", (string) $ligne->product?->name);
                $this->text("H{$r}", (string) $ligne->product?->matiere_active);
                $this->text("I{$r}", (string) $ordre->cible);
                $this->text("J{$r}", (string) $ordre->stade);
                $this->text("K{$r}", rtrim(rtrim(number_format((float) $ligne->dose, 3, ',', ' '), '0'), ',').' '.$unite.' '.(Ot::UNITES[$ligne->dose_unite] ?? ''));
                $ws->setCellValue("L{$r}", (float) ($ligne->quantite_reelle ?? 0));
                $this->text("M{$r}", $unite);
                if ($this->avecCouts) {
                    $ws->setCellValue("N{$r}", round((float) ($couts[$ligne->product_id] ?? collect())->sum('total_cost'), 2));
                }
                $this->text("O{$r}", (string) $ordre->operateur?->full_name);
                $this->text("P{$r}", (string) $ordre->responsable?->name);
                if ($ligne->dar_jours) {
                    $ws->setCellValue("Q{$r}", (int) $ligne->dar_jours);
                }
                if ($recolte) {
                    $ws->setCellValue("R{$r}", \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($recolte));
                }
                $range = $this->range(1, $r, $n, $r);
                $this->style($range, ['font' => ['name' => self::FONT, 'size' => 10]], ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D9D9D9']]]]);
                if ($r % 2 === 0) {
                    $this->style($range, $this->fill(self::ZEBRE));
                }
                $r++;
            }
        }

        if ($r === $h + 1) {
            $this->text("A{$r}", 'Aucun traitement exécuté sur la période.');
            $ws->mergeCells($this->range(1, $r, $n, $r));
            $this->style("A{$r}", ['font' => ['name' => self::FONT, 'italic' => true]]);
        } else {
            $last = $r - 1;
            $this->style('A'.($h + 1).":A{$last}", ['numberFormat' => ['formatCode' => 'dd/mm/yyyy']]);
            $this->style('R'.($h + 1).":R{$last}", ['numberFormat' => ['formatCode' => 'dd/mm/yyyy'], 'font' => ['bold' => true, 'color' => ['rgb' => 'C00000']]]);
            $this->style('F'.($h + 1).":F{$last}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
            $this->style('L'.($h + 1).":L{$last}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
            $this->style('N'.($h + 1).":N{$last}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
            $this->text("A{$r}", 'TOTAL');
            $this->formula("N{$r}", '=SUM(N'.($h + 1).":N{$last})");
            $this->style($this->range(1, $r, $n, $r), $this->font(self::FONT, 11, true), $this->fill('E2EFDA'),
                ['borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::VERT]]]]);
            $this->style("N{$r}", ['numberFormat' => ['formatCode' => '#,##0.00']]);
            $ws->setAutoFilter($this->range(1, $h, $n, $last));
        }

        foreach (['A' => 11, 'B' => 11, 'C' => 16, 'D' => 8, 'E' => 14, 'F' => 10, 'G' => 22, 'H' => 20, 'I' => 16, 'J' => 12, 'K' => 18, 'L' => 10, 'M' => 7, 'N' => 12, 'O' => 20, 'P' => 16, 'Q' => 8, 'R' => 13] as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }
        $ws->freezePane('A'.($h + 1));
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
    }
}
