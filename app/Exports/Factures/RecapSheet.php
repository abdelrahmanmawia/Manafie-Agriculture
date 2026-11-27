<?php

namespace App\Exports\Factures;

/** The year by type, month by month (TTC), then by supplier, and the months not entered. */
class RecapSheet extends FeuilleFactures
{
    public function title(): string
    {
        return 'RÉCAP';
    }

    protected function construire(): void
    {
        $mois = array_column($this->d['mois'], 'label');
        $colonnes = count($mois) + 2;
        $this->bandeau('FACTURES — '.$this->d['annee'], $colonnes);
        $this->largeurs(['A' => 26] + collect(range(2, $colonnes))->mapWithKeys(fn ($i) => [$this->col($i) => $i === $colonnes ? 15 : 12])->all());
        $this->entete(self::ENTETE, array_merge(['Type'], $mois, ['TOTAL TTC']));

        $first = self::ENTETE + 1;
        $derniere = $this->col($colonnes);
        $avant = $this->col($colonnes - 1);
        $lignes = collect($this->d['par_type'])->values()->map(fn ($t, $i) => array_merge([$t['label']], array_map(fn ($v) => $v ?: null, $t['mois']),
            ['=SUM(B'.($first + $i).":{$avant}".($first + $i).')']))->all();
        $total = $this->lignes($first, $lignes, array_merge([null], array_fill(0, $colonnes - 1, self::NOMBRE)));
        $this->total($total, 'TOTAL', array_map(fn ($i) => $this->col($i), range(2, $colonnes)), $first, $colonnes, self::NOMBRE);
        $this->style("{$derniere}{$first}:{$derniere}{$total}", $this->font(self::FONT, 11, true));

        $r = $total + 3;
        $this->section($r, 'PAR FOURNISSEUR', 4);
        $this->entete($r + 1, ['Fournisseur', 'Factures', 'TTC', 'Dont à payer']);
        $debut = $r + 2;
        $lignes = collect($this->d['par_fournisseur'])->map(fn ($f) => [$f['fournisseur'], $f['nombre'], $f['ttc'], $f['a_payer'] ?: null])->all();
        $fin = $this->lignes($debut, $lignes, [null, '0', self::NOMBRE, self::NOMBRE]);
        $this->total($fin, 'TOTAL', ['B', 'C', 'D'], $debut, 4, self::NOMBRE);
        $this->style("B{$fin}", ['numberFormat' => ['formatCode' => '0']]);

        if ($this->d['manquantes']) {
            $r = $fin + 3;
            $this->section($r, 'NON SAISI (pas dans le total)', 3);
            $lignes = collect($this->d['manquantes'])->map(fn ($m) => [$m['fournisseur'], $m['type_label'], collect($m['mois'])->pluck('label')->implode(', ')])->all();
            $this->lignes($r + 1, $lignes, [null, null, null]);
        }
        $this->ws->freezePane('B'.$first);
    }
}
