<?php

namespace App\Exports\Analyses;

/** The harvest over the same dates: its figures against the labour, by variety and by bloc. */
class ProductionSheet extends FeuilleAnalyses
{
    public function title(): string
    {
        return 'PRODUCTION';
    }

    protected function construire(): void
    {
        $this->bandeau('PRODUCTION', 5);
        $this->largeurs(['A' => 34, 'B' => 18, 'C' => 18, 'D' => 16, 'E' => 18]);

        $base = $this->d['coutBaseNet'] ? 'Net' : 'Coût';
        $this->entete(self::ENTETE, ['Indicateur', 'Valeur']);
        $chiffres = array_values(array_filter([
            ['Récolte (Kg)', $this->d['totalHarvestKg'], self::NOMBRE],
            ["Chiffre d'affaires", $this->d['totalHarvestRevenue'], self::MONEY],
            ["{$base} main-d'œuvre / Kg", $this->d['costPerKg'], self::MONEY],
            ['Rendement (Kg / ha)', $this->d['yieldPerHa'], self::NOMBRE],
            ['Revenu / ha', $this->d['revenuePerHa'], self::MONEY],
            ["Marge sur main-d'œuvre / ha", $this->d['margePerHa'], self::MONEY],
            ["{$base} main-d'œuvre en % du CA", $this->d['laborCostPercentage'] !== null ? $this->d['laborCostPercentage'] / 100 : null, self::PART],
        ], fn ($l) => $l[1] !== null));
        $row = self::ENTETE + 1;
        foreach ($chiffres as [$label, $valeur, $format]) {
            $row = $this->lignes($row, [[$label, is_float($valeur) ? round($valeur, 4) : $valeur]], [null, $format]);
        }

        $row += 1;
        $cultures = collect($this->d['harvestByCulture'] ?? []);
        if ($cultures->count() > 1 || $cultures->sum('kg_non_vendu') > 0) {
            $this->section($row, 'PAR CULTURE', 4);
            $this->entete($row + 1, ['Culture', 'Kg', 'dont non vendus (kg)', "Chiffre d'affaires"]);
            $first = $row + 2;
            $total = $this->lignes($first, $cultures->map(fn ($h) => [(string) $h->culture, (float) $h->total_kg, (float) $h->kg_non_vendu ?: null, (float) $h->total_revenue])->all(), [null, self::NOMBRE, self::NOMBRE, self::MONEY]);
            $this->total($total, 'TOTAL', ['B', 'C', 'D'], $first, 4);
            $this->style("B{$total}:C{$total}", ['numberFormat' => ['formatCode' => self::NOMBRE]]);
            $row = $total + 2;
        }
        $this->section($row, 'PAR VARIÉTÉ', 3);
        $this->entete($row + 1, ['Variété', 'Kg', "Chiffre d'affaires"]);
        $first = $row + 2;
        $total = $this->lignes($first, collect($this->d['harvestByVariety'])->map(fn ($h) => [(string) $h->variety, (float) $h->total_kg, (float) $h->total_revenue])->all(), [null, self::NOMBRE, self::MONEY]);
        $this->total($total, 'TOTAL', ['B', 'C'], $first, 3);
        $this->style("B{$total}", ['numberFormat' => ['formatCode' => self::NOMBRE]]);

        $row = $total + 2;
        $this->section($row, 'RENDEMENT PAR BLOC', 5);
        $this->entete($row + 1, ['Bloc', 'Surface (ha)', 'Kg', 'Kg / ha', "Chiffre d'affaires"]);
        $this->lignes($row + 2, collect($this->d['harvestByBloc'])->map(fn ($h) => [$h->name, $h->area_ha !== null ? (float) $h->area_ha : null, (float) $h->total_kg, $h->yield_per_ha, (float) $h->total_revenue])->all(),
            [null, self::NOMBRE, self::NOMBRE, self::NOMBRE, self::MONEY]);
    }
}
