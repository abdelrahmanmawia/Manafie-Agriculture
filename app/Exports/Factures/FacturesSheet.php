<?php

namespace App\Exports\Factures;

use App\Services\FactureService;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Every bill of the year, oldest first. */
class FacturesSheet extends FeuilleFactures
{
    public function title(): string
    {
        return 'FACTURES';
    }

    protected function construire(): void
    {
        $this->bandeau('FACTURES — '.$this->d['annee'], 12);
        $this->largeurs(['A' => 12, 'B' => 26, 'C' => 20, 'D' => 16, 'E' => 23, 'F' => 13, 'G' => 12, 'H' => 14, 'I' => 10, 'J' => 12, 'K' => 22, 'L' => 30]);
        $this->entete(self::ENTETE, ['Date', 'Fournisseur', 'Type', 'N° facture', 'Période', 'HT', 'TVA', 'TTC', 'Statut', 'Payée le', 'Fichier', 'Notes']);

        // A bill not received yet (labour) has no date of its own: the end of the period it bills.
        $lignes = collect($this->d['lignes'])->sortBy(fn ($l) => $l['date_ref'].sprintf('%010d', $l['id']))->map(fn ($l) => [
            Date::PHPToExcel(Carbon::parse($l['date_facture'] ?? $l['date_ref'])), $l['fournisseur'], $l['type_label'], (string) $l['numero'], (string) $l['periode'],
            $l['montant_ht'], $l['tva'], $l['montant_ttc'], FactureService::STATUTS[$l['statut']] ?? '',
            $l['date_paiement'] ? Date::PHPToExcel(Carbon::parse($l['date_paiement'])) : null, (string) $l['document_name'], (string) $l['notes'],
        ])->values()->all();

        $first = self::ENTETE + 1;
        $total = $this->lignes($first, $lignes, ['dd/mm/yyyy', null, null, null, null, self::NOMBRE, self::NOMBRE, self::NOMBRE, null, 'dd/mm/yyyy', null, null]);
        $this->total($total, 'TOTAL', ['F', 'G', 'H'], $first, 12, self::NOMBRE);
        if ($total > $first) {
            $this->ws->setAutoFilter($this->range(1, self::ENTETE, 12, $total - 1));
        }
        $this->ws->freezePane('A'.$first);
    }
}
