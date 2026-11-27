<?php

namespace App\Exports\Irrigation;

/** Month by month: sheets, hours, m³ beside the rain and the temperatures. */
class MoisSheet extends FeuilleIrrigation
{
    public function title(): string
    {
        return 'MOIS';
    }

    protected function construire(): void
    {
        $this->bandeau('IRRIGATION ET MÉTÉO PAR MOIS', 8);
        $this->largeurs(['A' => 18, 'B' => 10, 'C' => 11, 'D' => 14, 'E' => 12, 'F' => 12, 'G' => 12, 'H' => 12]);
        $this->entete(self::ENTETE, ['Mois', 'Feuilles', 'Heures', 'm³', 'Pluie (mm)', 'Jours de pluie', 'T min moy.', 'T max moy.']);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['mois'])->map(fn ($m) => [$m['label'], $m['feuilles'], $m['heures'], $m['m3'], $m['pluie_mm'], $m['jours_pluie'], $m['t_min'], $m['t_max']])->all();
        $total = $this->lignes($first, $lignes, [null, '0', self::NOMBRE, '#,##0.00', '0.0', '0', '0.0', '0.0']);
        $this->total($total, 'TOTAL', ['B', 'C', 'D', 'E', 'F'], $first, 8, self::NOMBRE);
        $this->style("B{$total}", ['numberFormat' => ['formatCode' => '0']]);
        $this->style("E{$total}", ['numberFormat' => ['formatCode' => '0.0']]);
        $this->style("F{$total}", ['numberFormat' => ['formatCode' => '0']]);
        $meteo = $this->d['meteo'];
        foreach (['G' => $meteo['t_min'], 'H' => $meteo['t_max']] as $col => $v) {
            if ($v !== null) {
                $this->ws->setCellValue("{$col}{$total}", $v);
                $this->style("{$col}{$total}", ['numberFormat' => ['formatCode' => '0.0'], 'alignment' => ['horizontal' => 'right']]);
            }
        }
        $this->ws->freezePane('A'.$first);
    }
}
