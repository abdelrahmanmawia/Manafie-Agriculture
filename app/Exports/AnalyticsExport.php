<?php

namespace App\Exports;

use App\Exports\Concerns\WritesSheetCells;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithPreCalculateFormulas;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Analyses page as a workbook, for the same filters (AnalyticsService): the key figures with
 * what the farm pays part by part, the comparison with the period before when one is picked, the
 * external charges company by company, each period's net and cost, the net by operation (all of
 * them, plus what's on none, adding up to the net) and by bloc with their share, and the harvest
 * when there is one. Totals and shares are the sheet's own formulas.
 */
class AnalyticsExport implements WithEvents, WithPreCalculateFormulas, WithTitle
{
    use WritesSheetCells;

    private const FONT = 'Calibri';

    private const FILL_HEADER = 'C5D9F1';

    private const FILL_TOTAL = 'B8D4F0';

    private const MONEY = '#,##0.00';

    private Worksheet $ws;

    private int $r = 1;

    public function __construct(private array $d, private array $contexte) {}

    public function title(): string
    {
        return 'ANALYSES';
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $event) => $this->build($event->sheet->getDelegate())];
    }

    private function build(Worksheet $ws): void
    {
        $this->ws = $ws;

        $this->text('A1', 'ANALYSES & STATISTIQUES');
        $ws->mergeCells('A1:D1');
        $this->style('A1:D1', $this->font(self::FONT, 16, true, '3B7D23'), $this->center());
        $ws->getRowDimension(1)->setRowHeight(30);
        $this->r = 2;
        foreach ($this->contexte + ['Périodes' => $this->periodes(), 'Exporté le' => now()->format('d/m/Y H:i')] as $label => $value) {
            $this->ligne([$label, $value]);
            $ws->mergeCells($this->range(2, $this->r - 1, 4, $this->r - 1));
            $this->style('A'.($this->r - 1), ['font' => ['bold' => true]]);
        }
        $this->r++;

        $this->chiffresCles();
        $this->comparaison();
        $this->chargesExternes();
        $this->evolution();
        $this->netParOperation();
        $this->netParBloc();
        $this->production();

        $ws->getColumnDimension('A')->setWidth(38);
        foreach (['B', 'C', 'D', 'E'] as $col) {
            $ws->getColumnDimension($col)->setWidth(18);
        }
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
    }

    private function periodes(): string
    {
        $trend = collect($this->d['trend']);
        if ($trend->isEmpty()) {
            return '—';
        }

        return $trend->count() === 1 ? $trend->first()->label : $trend->first()->label.' → '.$trend->last()->label;
    }

    private function chiffresCles(): void
    {
        $cout = $this->d['cout'];
        $this->titre('CHIFFRES CLÉS', 2);
        if ($cout) {
            // The parts first, the total as their sum: it adds up on the sheet.
            $first = $this->r;
            foreach (['ttc' => 'TTC intérim', 'net_direct' => 'Net direct', 'marge' => 'Marge 4 % (non déclaré)', 'transport' => 'Transport (+ 10 %)', 'externes' => 'Charges externes'] as $key => $label) {
                if ($cout[$key] !== null) {
                    $this->ligne(['   '.$label, $cout[$key]]);
                }
            }
            $this->total('Coût pour la ferme'.($cout['transport'] === null ? ' (hors transport)' : ''), 'B', $first);
        }
        $this->ligne(['Net versé aux ouvriers', (float) $this->d['totalNet']], true);
        $this->ligne(['Ouvriers payés sur la période', $this->d['employeeCount']], false, '0');
        $this->ligne(['Net moyen par jour travaillé', round($this->d['netMoyenParJour'], 2)]);
        $this->ligne([($this->d['coutBaseNet'] ? 'Net' : 'Coût').' moyen / ha par quinzaine', round($this->d['avgCostPerHa'], 2)]);
        $this->r++;
    }

    /** One finished period picked: against the one before it, as on the page. */
    private function comparaison(): void
    {
        $p = $this->d['precedente'];
        if (! $p) {
            return;
        }

        $this->titre('COMPARAISON AVEC LA PÉRIODE PRÉCÉDENTE', 4);
        $this->entete(['Indicateur', 'Cette période', 'Période du '.$p['start_date']->format('d/m/Y'), 'Écart']);
        $lignes = [
            ['Net versé aux ouvriers', (float) $this->d['totalNet'], (float) $p['net'], self::MONEY],
            ['Coût pour la ferme (hors charges externes)', $this->d['cout']['total'] ?? null, $p['cout'], self::MONEY],
            [($this->d['coutBaseNet'] ? 'Net' : 'Coût').' / ha', collect($this->d['trend'])->first()?->cost_per_ha, $p['cost_per_ha'], self::MONEY],
            ['Net moyen par jour travaillé', round($this->d['netMoyenParJour'], 2), round($p['net_par_jour'], 2), self::MONEY],
            ['Ouvriers payés', $this->d['employeeCount'], $p['employes'], '0'],
        ];
        foreach ($lignes as [$label, $maintenant, $avant, $format]) {
            if ($maintenant === null || $avant === null) {
                continue;
            }
            $r = $this->r;
            $this->ligne([$label, $maintenant, $avant], false, $format);
            $this->formula("D{$r}", "=IF(C{$r}=0,\"\",(B{$r}-C{$r})/C{$r})");
            $this->style("D{$r}", ['numberFormat' => ['formatCode' => '+0.0%;-0.0%;0.0%']], $this->borders(Border::BORDER_THIN), $this->font(self::FONT, 11));
        }
        $this->r++;
    }

    /** The companies under contract: who, for what, in which period, and how much. */
    private function chargesExternes(): void
    {
        $detail = $this->d['cout']['externes_detail'] ?? [];
        if ($detail === []) {
            return;
        }

        $this->titre('CHARGES EXTERNES', 4);
        $this->entete(['Période', 'Prestataire', 'Service', 'Montant (DH)']);
        $first = $this->r;
        foreach ($detail as $d) {
            $this->ligne([$d['periode'], $d['prestataire'], $d['service'], (float) $d['montant']]);
        }
        $this->total('TOTAL CHARGES EXTERNES', 'D', $first);
        $this->r++;
    }

    private function netParOperation(): void
    {
        $this->titre('NET PAR OPÉRATION', 3);
        $this->entete(['Opération', 'Net (DH)', '% du net']);
        $first = $this->r;
        foreach ($this->d['operations'] as $op) {
            $this->ligne([$op->name, (float) $op->total_net]);
        }
        foreach ([['jf', 'J.F non travaillés (sans opération)'], ['salaires', 'Salaires fixes (sans opération)'], ['a_preciser', 'Jours à préciser']] as [$key, $label]) {
            if (($this->d['horsBlocs'][$key] ?? 0) > 0) {
                $this->ligne([$label, $this->d['horsBlocs'][$key]]);
            }
        }
        $this->total('TOTAL', 'B', $first);
        $this->parts('B', 'C', $first, $this->r - 1);
        $this->r++;
    }

    private function netParBloc(): void
    {
        $this->titre('NET PAR BLOC', 5);
        $this->entete(['Bloc', 'Surface (ha)', 'Net (DH)', 'Net / ha', '% des blocs']);
        $first = $this->r;
        foreach ($this->d['blocCosts'] as $b) {
            $this->ligne([$b->name, $b->area_ha !== null ? (float) $b->area_ha : null, (float) $b->total_net, $b->charge_per_ha]);
        }
        $t = $this->r;
        $this->total('TOTAL DES BLOCS', 'C', $first);
        $this->formula("B{$t}", "=SUM(B{$first}:B".($t - 1).')');
        $this->formula("D{$t}", "=IF(B{$t}>0,C{$t}/B{$t},\"\")");
        $this->style("A{$t}:E{$t}", $this->font(self::FONT, 11, true), $this->fill(self::FILL_TOTAL), $this->borders(Border::BORDER_THIN));
        $this->style("B{$t}:D{$t}", ['numberFormat' => ['formatCode' => self::MONEY]]);
        $this->parts('C', 'E', $first, $t);
        $this->r++;
    }

    /** Each line's share of the total line ($totalRow) in $col, written in $into. */
    private function parts(string $col, string $into, int $first, int $totalRow): void
    {
        for ($r = $first; $r < $totalRow; $r++) {
            $this->formula("{$into}{$r}", "=IF(\${$col}\${$totalRow}=0,\"\",{$col}{$r}/\${$col}\${$totalRow})");
        }
        $this->formula("{$into}{$totalRow}", "=IF({$col}{$totalRow}=0,\"\",1)");
        $this->style("{$into}{$first}:{$into}{$totalRow}", ['numberFormat' => ['formatCode' => '0.0%']], $this->borders(Border::BORDER_THIN), $this->font(self::FONT, 11));
        $this->style("{$into}{$totalRow}", $this->font(self::FONT, 11, true), $this->fill(self::FILL_TOTAL));
    }

    private function evolution(): void
    {
        $base = $this->d['coutBaseNet'] ? 'Net' : 'Coût';
        $ferme = ! $this->d['coutBaseNet'];
        $this->titre('PAR PÉRIODE', $ferme ? 5 : 3);
        $this->entete($ferme
            ? ['Période', 'Net versé (DH)', 'Coût pour la ferme (DH)', 'dont charges externes', "{$base} / ha"]
            : ['Période', 'Net versé (DH)', "{$base} / ha"]);
        $first = $this->r;
        foreach ($this->d['trend'] as $t) {
            $label = $t->label.($t->en_cours ? ' (en cours)' : '');
            $this->ligne($ferme ? [$label, (float) $t->total_net, $t->cout_ferme, $t->externes, $t->cost_per_ha] : [$label, (float) $t->total_net, $t->cost_per_ha]);
        }
        if (count($this->d['trend']) > 1) {
            $t = $this->r;
            $this->total('TOTAL', 'B', $first);
            if ($ferme) {
                foreach (['C', 'D'] as $col) {
                    $this->formula("{$col}{$t}", "=SUM({$col}{$first}:{$col}".($t - 1).')');
                }
                $this->style("A{$t}:E{$t}", $this->font(self::FONT, 11, true), $this->fill(self::FILL_TOTAL), $this->borders(Border::BORDER_THIN));
                $this->style("C{$t}:D{$t}", ['numberFormat' => ['formatCode' => self::MONEY]]);
            }
        }
        $this->r++;
    }

    private function production(): void
    {
        if ($this->d['totalHarvestKg'] <= 0) {
            return;
        }

        $this->titre('PRODUCTION', 2);
        $base = $this->d['coutBaseNet'] ? 'Net' : 'Coût';
        $this->ligne(['Total récolte (Kg)', $this->d['totalHarvestKg']]);
        $this->ligne(["Chiffre d'affaires (DH)", $this->d['totalHarvestRevenue']]);
        foreach ([["{$base} main d'œuvre / Kg", $this->d['costPerKg']], ['Rendement (Kg/ha)', $this->d['yieldPerHa']], ['Revenu / ha', $this->d['revenuePerHa']],
            ["Marge sur main-d'œuvre / ha", $this->d['margePerHa']], ["{$base} main d'œuvre % du CA", $this->d['laborCostPercentage']]] as [$label, $value]) {
            if ($value !== null) {
                $this->ligne([$label, round($value, 2)]);
            }
        }
        $this->r++;

        $this->titre('RÉCOLTE PAR VARIÉTÉ', 3);
        $this->entete(['Variété', 'Kg', 'Revenu (DH)']);
        foreach ($this->d['harvestByVariety'] as $h) {
            $this->ligne([(string) $h->variety, (float) $h->total_kg, (float) $h->total_revenue]);
        }
        $this->r++;

        $this->titre('RENDEMENT PAR BLOC', 5);
        $this->entete(['Bloc', 'Surface (ha)', 'Kg', 'Kg / ha', 'Revenu (DH)']);
        foreach ($this->d['harvestByBloc'] as $h) {
            $this->ligne([$h->name, $h->area_ha !== null ? (float) $h->area_ha : null, (float) $h->total_kg, $h->yield_per_ha, (float) $h->total_revenue]);
        }
    }

    private function titre(string $label, int $cols): void
    {
        $range = $this->range(1, $this->r, $cols, $this->r);
        $this->text($this->cell(1, $this->r), $label);
        $this->ws->mergeCells($range);
        $this->style($range, $this->font(self::FONT, 12, true), $this->fill(self::FILL_TOTAL), $this->center(), $this->outline(Border::BORDER_MEDIUM));
        $this->ws->getRowDimension($this->r)->setRowHeight(24);
        $this->r++;
    }

    private function entete(array $labels): void
    {
        foreach ($labels as $i => $label) {
            $this->text($this->cell($i + 1, $this->r), $label);
        }
        $this->style($this->range(1, $this->r, count($labels), $this->r), $this->font(self::FONT, 10, true), $this->fill(self::FILL_HEADER), $this->center(), $this->borders(Border::BORDER_THIN));
        $this->r++;
    }

    private function ligne(array $values, bool $gras = false, string $format = self::MONEY): void
    {
        foreach ($values as $i => $value) {
            if ($value === null) {
                continue;
            }
            is_string($value)
                ? $this->text($this->cell($i + 1, $this->r), $value)
                : $this->ws->setCellValue($this->cell($i + 1, $this->r), $value);
        }
        $this->style($this->range(1, $this->r, count($values), $this->r), $this->font(self::FONT, 11, $gras), $this->borders(Border::BORDER_THIN));
        if (count($values) > 1) {
            $this->style($this->range(2, $this->r, count($values), $this->r), ['numberFormat' => ['formatCode' => $format]]);
        }
        $this->r++;
    }

    private function total(string $label, string $col, int $first): void
    {
        $this->text('A'.$this->r, $label);
        $this->formula($col.$this->r, "=SUM({$col}{$first}:{$col}".($this->r - 1).')');
        $this->style("A{$this->r}:{$col}{$this->r}", $this->font(self::FONT, 11, true), $this->fill(self::FILL_TOTAL), $this->borders(Border::BORDER_THIN));
        $this->style($col.$this->r, ['numberFormat' => ['formatCode' => self::MONEY]]);
        $this->r++;
    }
}
