<?php

namespace App\Exports\Factures;

use App\Services\FactureService;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/** Every bill of the year, oldest first, one row per article. */
class FacturesSheet extends FeuilleFactures
{
    public function title(): string
    {
        return 'FACTURES';
    }

    protected function construire(): void
    {
        $this->bandeau('FACTURES — '.$this->d['annee'], 13);
        $this->largeurs(['A' => 12, 'B' => 26, 'C' => 20, 'D' => 16, 'E' => 45, 'F' => 23, 'G' => 13, 'H' => 12, 'I' => 14, 'J' => 10, 'K' => 12, 'L' => 22, 'M' => 30]);
        $this->entete(self::ENTETE, ['Date', 'Fournisseur', 'Type', 'N° facture', 'Désignation', 'Période', 'HT', 'TVA', 'TTC', 'Statut', 'Payée le', 'Fichier', 'Notes']);

        // A bill not received yet (labour) has no date of its own: the end of the period it bills.
        // Each article its own row (FactureService::articles()): the first carries the amounts, the
        // next ones repeat only what finds the bill (date, supplier, type, number, status), so a
        // filter on a product keeps its bills and the totals count each bill once.
        $lignes = [];
        $suites = [];
        $factures = collect($this->d['lignes'])->sortBy(fn ($l) => $l['date_ref'].sprintf('%010d', $l['id']))->values();
        foreach ($factures as $n => $l) {
            $date = Date::PHPToExcel(Carbon::parse($l['date_facture'] ?? $l['date_ref']));
            $statut = FactureService::STATUTS[$l['statut']] ?? '';
            $articles = $l['articles'] ?: [''];
            foreach ($articles as $i => $article) {
                $lignes[] = $i === 0 ? [
                    $date, $l['fournisseur'], $l['type_label'], (string) $l['numero'], (string) $article, (string) $l['periode'],
                    $l['montant_ht'], $l['tva'], $l['montant_ttc'], $statut,
                    $l['date_paiement'] ? Date::PHPToExcel(Carbon::parse($l['date_paiement'])) : null, (string) $l['document_name'], (string) $l['notes'],
                ] : [$date, $l['fournisseur'], $l['type_label'], (string) $l['numero'], (string) $article, null, null, null, null, $statut, null, null, null];
                $suites[] = [$n, $i > 0];
            }
        }

        $first = self::ENTETE + 1;
        $total = $this->lignes($first, $lignes, ['dd/mm/yyyy', null, null, null, null, null, self::NOMBRE, self::NOMBRE, self::NOMBRE, null, 'dd/mm/yyyy', null, null]);
        // Striped by bill, not by row, and a bill's next rows in grey: one bill reads as one block.
        foreach ($suites as $k => [$n, $suite]) {
            $r = $first + $k;
            $this->style($this->range(1, $r, 13, $r), $n % 2 === 1
                ? ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ZEBRE]]]
                : ['fill' => ['fillType' => Fill::FILL_NONE]]);
            if ($suite) {
                $this->style($this->range(1, $r, 4, $r), ['font' => ['color' => ['rgb' => '808080']]]);
                $this->style($this->range(10, $r, 10, $r), ['font' => ['color' => ['rgb' => '808080']]]);
                $this->style($this->range(1, $r - 1, 13, $r - 1), ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_NONE]]]);
            }
        }
        $this->total($total, 'TOTAL', ['G', 'H', 'I'], $first, 13, self::NOMBRE);
        if ($total > $first) {
            $this->ws->setAutoFilter($this->range(1, self::ENTETE, 13, $total - 1));
        }
        $this->ws->freezePane('A'.$first);
    }
}
