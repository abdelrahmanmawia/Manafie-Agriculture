<?php

namespace App\Exports\Charges;

use App\Services\ChargesFermeService;

/** Each charge with its share and what it is, the total as a formula, then the key figures and the warnings. */
class ResumeSheet extends FeuilleCharges
{
    public function title(): string
    {
        return 'CHARGES';
    }

    protected function construire(): void
    {
        $d = $this->d;
        $this->bandeau('CHARGES DE LA FERME', 5);
        $this->largeurs(['A' => 30, 'B' => 18, 'C' => 16, 'D' => 10, 'E' => 90]);
        $this->entete(self::ENTETE, ['Charge', 'Groupe', 'Montant', 'Part', "Ce que c'est"]);

        $first = self::ENTETE + 1;
        $lignes = collect($d['composants'])->reject(fn ($c) => $c['exclu'])->map(fn ($c) => [
            $c['label'], ChargesFermeService::GROUPES[$c['groupe']], $c['montant'], null, $c['description'],
        ])->values()->all();
        $total = $this->lignes($first, $lignes, [null, null, self::MONEY, null, null]);
        $this->total($total, 'TOTAL', ['C'], $first, 5);
        $this->parts('C', 'D', $first, $total);

        $r = $total + 2;
        $this->section($r, 'EN CHIFFRES', 5);
        $chiffres = array_filter([
            ['Surface (ha)', $d['surface'], '#,##0.00'],
            ['Arbres', $d['arbres'] ?: null, '#,##0'],
            ['Coût / ha', $d['par_ha'], self::MONEY],
            ['Coût / arbre', $d['par_arbre'], self::MONEY],
            ['Récolte (kg)', $d['recolte']['kg'] ?: null, '#,##0.00'],
            ['Coût / kg', $d['recolte']['cout_kg'], self::MONEY],
            ["Chiffre d'affaires", $d['recolte']['kg'] > 0 ? $d['recolte']['revenu'] : null, self::MONEY],
            ['Marge', $d['recolte']['marge'], self::MONEY],
            ['Période précédente', $d['precedente']['total'] ?? null, self::MONEY],
        ], fn ($c) => $c[1] !== null);
        foreach ($chiffres as [$label, $valeur, $format]) {
            $r++;
            $this->text("A{$r}", $label);
            $this->ws->setCellValue("C{$r}", $valeur);
            $this->style("C{$r}", ['numberFormat' => ['formatCode' => $format], 'alignment' => ['horizontal' => 'right']]);
        }

        if (! empty($d['fiabilite'])) {
            $r += 2;
            $this->section($r, 'À SAVOIR SUR CES CHIFFRES', 5);
            foreach ($d['fiabilite'] as $p) {
                $r++;
                $this->text("A{$r}", $p['texte']);
                $this->ws->mergeCells("A{$r}:E{$r}");
            }
        }
        $this->ws->freezePane('A'.$first);
    }
}
