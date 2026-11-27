<?php

namespace App\Exports\Irrigation;

use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Every day's sheet: the meter, the weather, who irrigated, then one line per secteur watered. */
class JournalSheet extends FeuilleIrrigation
{
    public function title(): string
    {
        return 'JOURNAL';
    }

    protected function construire(): void
    {
        $this->bandeau('JOURNAL D\'IRRIGATION', 12);
        $this->largeurs(['A' => 11, 'B' => 13, 'C' => 13, 'D' => 12, 'E' => 9, 'F' => 8, 'G' => 8, 'H' => 9, 'I' => 11, 'J' => 9, 'K' => 12, 'L' => 30]);
        $this->entete(self::ENTETE, ['Date', 'Compteur début', 'Compteur fin', 'm³ compteur', 'Pluie (mm)', 'T min', 'T max', 'Bloc', 'Secteur', 'Heures', 'm³ secteur', 'Irrigateurs']);

        $lignes = [];
        foreach ($this->d['journaux'] as $j) {
            $jour = [Date::PHPToExcel($j->date), $this->n($j->compteur_debut), $this->n($j->compteur_fin), $this->n($j->volume_m3), $this->n($j->pluie_mm), $this->n($j->t_min), $this->n($j->t_max)];
            $irrigateurs = $j->irrigateurs->pluck('full_name')->implode(', ');
            $secteurs = $j->secteurs->sortBy(fn ($l) => ($l->sector?->bloc?->name ?? '').'|'.($l->sector?->name ?? ''), SORT_NATURAL)->values();
            if ($secteurs->isEmpty()) {
                $lignes[] = array_merge($jour, ['', '', null, null, $irrigateurs]);
            }
            // The day's figures once, on its first secteur line.
            foreach ($secteurs as $i => $l) {
                $lignes[] = array_merge($i === 0 ? $jour : [Date::PHPToExcel($j->date), null, null, null, null, null, null],
                    [(string) $l->sector?->bloc?->name, (string) $l->sector?->name, (float) $l->heures, $this->n($l->volume_m3), $i === 0 ? $irrigateurs : '']);
            }
        }

        $first = self::ENTETE + 1;
        $total = $this->lignes($first, $lignes, ['dd/mm/yyyy', '#,##0.00', '#,##0.00', '#,##0.00', '0.0', '0.0', '0.0', null, null, self::NOMBRE, '#,##0.00', null]);
        if ($total > $first) {
            $this->total($total, 'TOTAL', ['D', 'E', 'J', 'K'], $first, 12, self::NOMBRE);
            $this->ws->setAutoFilter($this->range(1, self::ENTETE, 12, $total - 1));
        }
        $this->ws->freezePane('A'.$first);
    }

    private function n($v): ?float
    {
        return $v !== null ? (float) $v : null;
    }
}
