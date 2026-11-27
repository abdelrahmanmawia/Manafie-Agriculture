<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The farm's bills, as the responsable d'achat enters them: only recorded and added up, by year,
 * type, supplier and month. A bill belongs to the year and month of its date. A recurring bill
 * (electricity, water, telephone) is expected every month once its supplier has sent two: a
 * finished month no bill covers (its period, else its date) is listed as "non saisi".
 */
class FactureService
{
    public const TYPES = [
        'electricite' => 'Électricité',
        'eau' => 'Eau',
        'telephone' => 'Téléphone & Internet',
        'entretien' => 'Entretien & réparation',
        'location' => 'Location',
        'assurance' => 'Assurance',
        'autre' => 'Autre',
    ];

    /** The bills that come every month. */
    public const RECURRENTS = ['electricite', 'eau', 'telephone'];

    public const STATUTS = ['a_payer' => 'À payer', 'payee' => 'Payée'];

    private const MOIS = ['Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public function suivi(int $farmId, array $filtres): array
    {
        $annee = (int) ($filtres['annee'] ?? today()->year);
        $base = fn () => Facture::query()->where('farm_id', $farmId)
            ->when($filtres['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filtres['supplier_id'] ?? null, fn ($q, $s) => $q->where('supplier_id', $s))
            ->when($filtres['statut'] ?? null, fn ($q, $s) => $q->where('statut', $s));

        $factures = $base()->with('supplier:id,name')->whereYear('date_facture', $annee)
            ->orderByDesc('date_facture')->orderByDesc('id')->get();

        // The year before over the same dates: a year still running against a whole one would read as a fall.
        $limite = $annee === today()->year ? today()->subYear() : Carbon::create($annee - 1, 12, 31);
        $avant = (float) $base()->whereYear('date_facture', $annee - 1)->whereDate('date_facture', '<=', $limite->toDateString())->sum('montant_ttc');

        $ttc = round((float) $factures->sum('montant_ttc'), 2);

        return [
            'annee' => $annee,
            'annees' => $this->annees($farmId),
            'lignes' => $factures->map(fn ($f) => $this->ligne($f))->values()->all(),
            'totaux' => [
                'nombre' => $factures->count(),
                'ttc' => $ttc,
                'ht' => round((float) $factures->sum(fn ($f) => $f->montant_ht ?? 0), 2),
                'tva' => round((float) $factures->sum(fn ($f) => $f->tva ?? 0), 2),
                'a_payer' => round((float) $factures->where('statut', 'a_payer')->sum('montant_ttc'), 2),
                'nombre_a_payer' => $factures->where('statut', 'a_payer')->count(),
            ],
            'precedente' => [
                'annee' => $annee - 1,
                'jusqu_au' => $limite->toDateString(),
                'ttc' => round($avant, 2),
                'ecart' => $avant > 0 ? round(($ttc - $avant) / $avant * 100, 1) : null,
            ],
            'mois' => $this->parMois($factures),
            'par_type' => $factures->groupBy('type')->map(fn ($g, $type) => [
                'type' => $type,
                'label' => self::TYPES[$type] ?? $type,
                'nombre' => $g->count(),
                'ttc' => round((float) $g->sum('montant_ttc'), 2),
                'mois' => array_column($this->parMois($g), 'ttc'),
            ])->sortByDesc('ttc')->values()->all(),
            'par_fournisseur' => $factures->groupBy('supplier_id')->map(fn ($g) => [
                'supplier_id' => $g->first()->supplier_id,
                'fournisseur' => $g->first()->supplier->name,
                'nombre' => $g->count(),
                'ttc' => round((float) $g->sum('montant_ttc'), 2),
                'a_payer' => round((float) $g->where('statut', 'a_payer')->sum('montant_ttc'), 2),
            ])->sortByDesc('ttc')->values()->all(),
            'manquantes' => $this->manquantes($farmId, $annee, $filtres),
        ];
    }

    public function ligne(Facture $f): array
    {
        return [
            'id' => $f->id,
            'supplier_id' => $f->supplier_id,
            'fournisseur' => $f->supplier->name,
            'type' => $f->type,
            'type_label' => self::TYPES[$f->type] ?? $f->type,
            'numero' => $f->numero,
            'date_facture' => $f->date_facture->toDateString(),
            'periode_debut' => $f->periode_debut?->toDateString(),
            'periode_fin' => $f->periode_fin?->toDateString(),
            'periode' => $f->periode_debut && $f->periode_fin ? $f->periode_debut->format('d/m/Y').' – '.$f->periode_fin->format('d/m/Y') : null,
            'montant_ht' => $f->montant_ht,
            'tva' => $f->tva,
            'montant_ttc' => $f->montant_ttc,
            'statut' => $f->statut,
            'date_paiement' => $f->date_paiement?->toDateString(),
            'notes' => $f->notes,
            'document_name' => $f->document_name,
        ];
    }

    /** The twelve months' totals of these bills. */
    private function parMois(Collection $factures): array
    {
        return collect(range(1, 12))->map(fn ($m) => [
            'mois' => $m,
            'label' => self::MOIS[$m - 1],
            'ttc' => round((float) $factures->filter(fn ($f) => $f->date_facture->month === $m)->sum('montant_ttc'), 2),
        ])->all();
    }

    /** The months ('Y-m') a bill covers: those of its period, else the one of its date. */
    public function moisCouverts(Facture $f): array
    {
        if (! $f->periode_debut || ! $f->periode_fin) {
            return [$f->date_facture->format('Y-m')];
        }
        $mois = [];
        for ($m = $f->periode_debut->copy()->startOfMonth(); $m->lte($f->periode_fin); $m->addMonth()) {
            $mois[] = $m->format('Y-m');
        }

        return $mois;
    }

    /**
     * Each active supplier's recurring bills (two at least, of one type) with a finished month of the
     * year that none covers, from the first month they cover.
     */
    public function manquantes(int $farmId, int $annee, array $filtres = []): array
    {
        $dernier = today()->startOfMonth()->subMonth();
        if ($annee > $dernier->year) {
            return [];
        }
        $finAnnee = Carbon::create($annee, 12, 1);
        $fin = $dernier->lt($finAnnee) ? $dernier : $finAnnee;

        $actifs = Supplier::where('farm_id', $farmId)->where('is_active', true)->pluck('name', 'id');
        $resultat = [];
        Facture::where('farm_id', $farmId)->whereIn('type', self::RECURRENTS)
            ->whereIn('supplier_id', $actifs->keys())
            ->when($filtres['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filtres['supplier_id'] ?? null, fn ($q, $s) => $q->where('supplier_id', $s))
            ->get()
            ->groupBy(fn ($f) => $f->supplier_id.'|'.$f->type)
            ->each(function ($groupe) use (&$resultat, $annee, $fin, $actifs) {
                if ($groupe->count() < 2) {
                    return;
                }
                $couverts = $groupe->flatMap(fn ($f) => $this->moisCouverts($f))->unique();
                $debut = Carbon::createFromFormat('Y-m-d', $couverts->min().'-01')->startOfMonth();
                if ($debut->year < $annee) {
                    $debut = Carbon::create($annee, 1, 1);
                }
                $manque = [];
                for ($m = $debut->copy(); $m->lte($fin); $m->addMonth()) {
                    if (! $couverts->contains($m->format('Y-m'))) {
                        $manque[] = ['mois' => $m->format('Y-m'), 'label' => self::MOIS[$m->month - 1].' '.$m->year];
                    }
                }
                if ($manque) {
                    $f = $groupe->first();
                    $resultat[] = ['supplier_id' => $f->supplier_id, 'fournisseur' => $actifs[$f->supplier_id], 'type' => $f->type, 'type_label' => self::TYPES[$f->type], 'mois' => $manque];
                }
            });

        return collect($resultat)->sortBy('fournisseur')->values()->all();
    }

    private function annees(int $farmId): array
    {
        return Facture::where('farm_id', $farmId)->pluck('date_facture')->map(fn ($d) => $d->year)
            ->push(today()->year)->unique()->sortDesc()->values()->all();
    }
}
