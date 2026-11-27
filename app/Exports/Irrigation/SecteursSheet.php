<?php

namespace App\Exports\Irrigation;

/** Water per secteur over the period (m³/ha and mm as formulas), then per bloc. */
class SecteursSheet extends FeuilleIrrigation
{
    public function title(): string
    {
        return 'SECTEURS';
    }

    protected function construire(): void
    {
        $this->bandeau('IRRIGATION PAR SECTEUR', 8);
        $this->largeurs(['A' => 12, 'B' => 14, 'C' => 13, 'D' => 9, 'E' => 11, 'F' => 14, 'G' => 12, 'H' => 10]);
        $this->entete(self::ENTETE, ['Bloc', 'Secteur', 'Surface (ha)', 'Jours', 'Heures', 'm³', 'm³ / ha', 'mm']);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['secteurs'])->map(fn ($s) => [$s['bloc'], $s['secteur'], $s['surface_ha'], $s['jours'], $s['heures'], $s['m3']])->all();
        $total = $this->lignes($first, $lignes, [null, null, self::NOMBRE, '0', self::NOMBRE, '#,##0.00']);
        $this->mesures($first, $total);
        $this->total($total, 'TOTAL', ['C', 'E', 'F'], $first, 8, self::NOMBRE);
        $this->mesures($total, $total + 1, true);

        $row = $total + 2;
        $this->section($row, 'PAR BLOC', 8);
        $this->entete($row + 1, ['Bloc', '', 'Surface (ha)', 'Jours', 'Heures', 'm³', 'm³ / ha', 'mm']);
        $firstBloc = $row + 2;
        $lignes = collect($this->d['blocs'])->map(fn ($b) => [$b['bloc'], '', $b['surface_ha'], $b['jours'], $b['heures'], $b['m3']])->all();
        $end = $this->lignes($firstBloc, $lignes, [null, null, self::NOMBRE, '0', self::NOMBRE, '#,##0.00']);
        $this->mesures($firstBloc, $end);

        $notes = ['m³ / ha = m³ ÷ surface ; mm = m³ / ha ÷ 10 (1 mm d\'eau = 10 m³ par hectare).'];
        if (($this->d['non_reparti_m3'] ?? 0) > 0) {
            $notes[] = 'Compteur sur la période : '.number_format($this->d['compteur_m3'], 2, ',', ' ').' m³, dont '.number_format($this->d['non_reparti_m3'], 2, ',', ' ').' m³ sur aucun secteur.';
        }
        foreach ($notes as $i => $note) {
            $this->text('A'.($end + 1 + $i), $note);
            $this->style('A'.($end + 1 + $i), ['font' => ['name' => self::FONT, 'size' => 9, 'italic' => true, 'color' => ['rgb' => '595959']]]);
        }

        $this->ws->freezePane('A'.$first);
    }

    /** m³/ha (G) and mm (H) of rows $from..$to-1 as formulas. */
    private function mesures(int $from, int $to, bool $gras = false): void
    {
        for ($r = $from; $r < $to; $r++) {
            $this->formula("G{$r}", "=IF(N(C{$r})>0,F{$r}/C{$r},\"\")");
            $this->formula("H{$r}", "=IF(N(C{$r})>0,F{$r}/C{$r}/10,\"\")");
            $this->style("G{$r}:H{$r}", ['numberFormat' => ['formatCode' => '#,##0.0'], 'alignment' => ['horizontal' => 'right'], 'font' => ['bold' => $gras]]);
        }
    }
}
