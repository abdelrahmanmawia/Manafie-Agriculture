<?php

namespace App\Exports\Groupe;

use App\Exports\Charges\FeuilleCharges;
use App\Services\ChargesFermeService;

/** One line per farm and the group's: the columns the reader consults, as on the page. */
class FermesSheet extends FeuilleCharges
{
    public function title(): string
    {
        return 'FERMES';
    }

    protected function construire(): void
    {
        $d = $this->d['domaines'];
        $colonnes = [['Ferme', fn ($l) => $l['name'], null]];
        if ($d['pointage']) {
            $colonnes[] = ["Présents aujourd'hui", fn ($l) => $l['presents'], '#,##0'];
            $colonnes[] = ['Jours à préciser', fn ($l) => $l['a_preciser'], '#,##0'];
            $colonnes[] = ['Périodes à clôturer', fn ($l) => $l['a_cloturer'], '#,##0'];
        }
        if ($d['charges']) {
            $colonnes[] = ['Surface (ha)', fn ($l) => $l['surface'], self::NOMBRE];
            foreach (ChargesFermeService::GROUPES as $g => $label) {
                if ($g !== 'investissements') {
                    $colonnes[] = [$label, fn ($l) => $l['groupes'][$g], self::MONEY];
                }
            }
            $colonnes[] = ['Total des charges', fn ($l) => $l['total'], self::MONEY];
            $colonnes[] = ['Charges / ha', fn ($l) => $l['par_ha'], self::MONEY];
            $colonnes[] = ['Période précédente', fn ($l) => $l['precedent'], self::MONEY];
            $colonnes[] = ['Écart', fn ($l) => $l['ecart'] !== null ? $l['ecart'] / 100 : null, self::PART];
            $colonnes[] = ['Récolte (kg)', fn ($l) => $l['kg'] ?: null, '#,##0'];
            $colonnes[] = ['Ventes', fn ($l) => $l['revenu'] ?: null, self::MONEY];
            $colonnes[] = ['Coût / kg', fn ($l) => $l['cout_kg'], self::MONEY];
            $colonnes[] = ['Marge', fn ($l) => $l['marge'], self::MONEY];
        }
        if ($d['stock']) {
            $colonnes[] = ['Valeur du stock', fn ($l) => $l['stock_valeur'], self::MONEY];
            $colonnes[] = ['Produits sous le minimum', fn ($l) => $l['stock_faible'], '#,##0'];
        }
        if ($d['achats']) {
            $colonnes[] = ['Factures non payées', fn ($l) => $l['impayees'], '#,##0'];
            $colonnes[] = ['Montant non payé', fn ($l) => $l['impayees_ttc'], self::MONEY];
        }

        $n = count($colonnes);
        $this->bandeau('VUE GROUPE — LES FERMES CÔTE À CÔTE', $n);
        $this->largeurs(collect(range(1, $n))->mapWithKeys(fn ($i) => [$this->col($i) => $i === 1 ? 22 : 16])->all());
        $this->entete(self::ENTETE, array_column($colonnes, 0));
        $valeurs = fn ($l) => array_map(fn ($c) => $c[1]($l), $colonnes);
        $formats = array_column($colonnes, 2);
        $first = self::ENTETE + 1;
        $row = $this->lignes($first, array_map($valeurs, $this->d['fermes']), $formats);
        // The group's line as the page gives it (per ha, per kg and the gap aren't sums).
        $this->lignes($row, [$valeurs($this->d['total'])], $formats);
        $this->style($this->range(1, $row, $n, $row), $this->font(self::FONT, 11, true), $this->fill(self::VERT_CLAIR));
        $this->ws->freezePane('B'.$first);
    }
}
