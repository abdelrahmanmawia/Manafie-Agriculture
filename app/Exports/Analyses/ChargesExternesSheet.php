<?php

namespace App\Exports\Analyses;

/** Each external charge in the periods covered: the company, its service, the period, the amount and its share. */
class ChargesExternesSheet extends FeuilleAnalyses
{
    public function title(): string
    {
        return 'CHARGES EXTERNES';
    }

    protected function construire(): void
    {
        $this->bandeau('CHARGES EXTERNES', 5);
        $this->largeurs(['A' => 26, 'B' => 28, 'C' => 22, 'D' => 20, 'E' => 12]);
        $this->entete(self::ENTETE, ['Période', 'Prestataire', 'Service', 'Montant', 'Part']);

        $first = self::ENTETE + 1;
        $lignes = collect($this->d['cout']['externes_detail'] ?? [])->map(fn ($c) => [$c['periode'], $c['prestataire'], $c['service'], (float) $c['montant']])->all();
        $total = $this->lignes($first, $lignes, [null, null, null, self::MONEY]);
        $this->total($total, 'TOTAL', ['D'], $first, 5);
        $this->parts('D', 'E', $first, $total);

        $this->ws->freezePane('A'.$first);
        if ($lignes !== []) {
            $this->ws->setAutoFilter($this->range(1, self::ENTETE, 5, $total - 1));
        }
    }
}
