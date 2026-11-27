<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\Quinzaine;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The labour bills ("main d'œuvre": the security company...): companies the farm doesn't point,
 * billing a period from the totals they send, never their people. Each adds, whole, to the cost
 * of the pay period its dates overlap most (CoutFermeService), and is checked against the
 * contract its supplier holds (suppliers.mode_facturation and the rest), whose terms it keeps.
 * That check only compares figures the company itself sent: it can't tell who really came.
 */
class ChargeExterneService
{
    public const TYPE = 'main_oeuvre';

    /** A contract ending within this many days is flagged. */
    public const ALERTE_FIN_JOURS = 30;

    /** Keeps the contract's terms on the bill, filling only what it doesn't have yet. */
    public function appliquerContrat(Facture $facture, Supplier $supplier): void
    {
        if (! $supplier->mode_facturation) {
            return;
        }
        $termes = $supplier->mode_facturation === 'forfait'
            ? ['forfait' => $supplier->forfait]
            : ['prix_nuit' => $supplier->prix_nuit, 'prix_jour' => $supplier->prix_jour];
        $termes += ['effectif_nuit' => $supplier->effectif_nuit, 'effectif_jour' => $supplier->effectif_jour];

        foreach ($termes as $champ => $valeur) {
            $facture->{$champ} ??= $valeur;
        }
    }

    /** What the contract says the bill should cost; null when it has no price. */
    public function montantContrat(Facture $f): ?float
    {
        if ($f->forfait !== null) {
            return (float) $f->forfait;
        }
        if (($f->jours_nuit > 0 && $f->prix_nuit === null) || ($f->jours_jour > 0 && $f->prix_jour === null)
            || ($f->prix_nuit === null && $f->prix_jour === null)) {
            return null;
        }

        return round($f->jours_nuit * (float) $f->prix_nuit + $f->jours_jour * (float) $f->prix_jour, 2);
    }

    public function labelPeriode(Carbon $debut, Carbon $fin): string
    {
        return FactureService::libellePeriode($debut, $fin);
    }

    /** The farm's pay periods, newest first: [key, start_date, end_date, label]. */
    public function periodes(int $farmId): Collection
    {
        return Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->orderByDesc('start_date')->get(['start_date', 'end_date'])
            ->unique(fn ($q) => $this->cle($q->start_date, $q->end_date))
            ->map(fn ($q) => [
                'key' => $this->cle($q->start_date, $q->end_date),
                'start_date' => $q->start_date->toDateString(),
                'end_date' => $q->end_date->toDateString(),
                'label' => $this->labelPeriode($q->start_date, $q->end_date),
            ])->values();
    }

    private function cle(Carbon $debut, Carbon $fin): string
    {
        return $debut->toDateString().'_'.$fin->toDateString();
    }

    private function factures(int $farmId)
    {
        return Facture::where('farm_id', $farmId)->where('type', self::TYPE);
    }

    /** The suppliers holding a labour contract. */
    private function contrats(int $farmId): Collection
    {
        return Supplier::where('farm_id', $farmId)->whereNotNull('mode_facturation')->orderBy('name')->get();
    }

    /**
     * The labour bills and the contracts missing one, for these periods' cost to the farm: [key =>
     * [total, detail, manquantes]]. A bill counts, whole, in the farm period its dates overlap most
     * (periodeDe()): "15/10 – 31/10" is the 16–31 period's, a month goes to the half it covers most.
     *
     * @param  array<string>  $cles  period keys
     */
    public function parPeriode(int $farmId, array $cles): array
    {
        $factures = $this->factures($farmId)->with('supplier:id,name,service')->get();
        $contrats = $this->contrats($farmId)->where('is_active', true);
        // Against all the farm's periods, so a bill is in one whatever subset is asked for.
        $periodes = $this->periodes($farmId);

        $resultat = [];
        foreach ($cles as $cle) {
            [$debut, $fin] = array_map(fn ($d) => Carbon::parse($d), explode('_', $cle));
            $lignes = $factures->filter(fn ($f) => $this->periodeDe($f, $periodes) === $cle);
            $resultat[$cle] = [
                'total' => round((float) $lignes->sum('montant_ttc'), 2),
                'detail' => $lignes->map(fn ($f) => ['prestataire' => $f->supplier->name, 'service' => (string) $f->supplier->service, 'montant' => (float) $f->montant_ttc])->values()->all(),
                'manquantes' => $this->manquantesPour($debut, $fin, $contrats, $factures)
                    ->map(fn ($s) => ['id' => $s->id, 'prestataire' => $s->name, 'service' => (string) $s->service])->values()->all(),
            ];
        }

        return $resultat;
    }

    /** The key of the farm period a bill's dates overlap most (the later one on a tie), or null when they overlap none. */
    public function periodeDe(Facture $facture, Collection $periodes): ?string
    {
        if (! $facture->periode_debut || ! $facture->periode_fin) {
            return null;
        }
        $meilleure = null;
        $jours = 0;
        foreach ($periodes->sortBy('start_date') as $p) {
            $commun = self::joursCommuns($facture->periode_debut, $facture->periode_fin, $p['start_date'], $p['end_date']);
            if ($commun > 0 && $commun >= $jours) {
                [$meilleure, $jours] = [$p['key'], $commun];
            }
        }

        return $meilleure;
    }

    public static function joursCommuns(Carbon $debutA, Carbon $finA, string $debutB, string $finB): int
    {
        $debut = max($debutA->toDateString(), $debutB);
        $fin = min($finA->toDateString(), $finB);

        return $debut <= $fin ? Carbon::parse($debut)->diffInDays(Carbon::parse($fin)) + 1 : 0;
    }

    /** The suppliers under contract with no labour bill for a finished period. */
    private function manquantesPour(Carbon $debut, Carbon $fin, Collection $contrats, Collection $factures): Collection
    {
        if ($fin->gte(today())) {
            return collect();
        }

        return $contrats->filter(function ($s) use ($debut, $fin, $factures) {
            $depuis = $s->contrat_debut ?? $s->created_at->copy()->startOfDay();
            if ($fin->lt($depuis) || ($s->contrat_fin && $debut->gt($s->contrat_fin))) {
                return false;
            }

            return $factures->where('supplier_id', $s->id)
                ->filter(fn ($f) => $f->periode_debut->lte($fin) && $f->periode_fin->gte($debut))->isEmpty();
        });
    }

    /**
     * The labour bills of a year: each with its checks, the totals, the year before over the same
     * dates (a year still running against a whole one would read as a fall), what's missing, and
     * the contracts ending. A bill belongs to the year it ends in.
     */
    public function suivi(int $farmId, array $filtres): array
    {
        $annee = (int) ($filtres['annee'] ?? today()->year);
        $supplierId = $filtres['supplier_id'] ?? null;

        $base = fn () => $this->factures($farmId)->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId));

        $factures = $base()->with('supplier')->whereYear('date_ref', $annee)->orderByDesc('date_ref')->orderByDesc('id')->get();
        $periodes = $this->periodes($farmId);
        $lignes = $factures->map(fn ($f) => $this->ligne($f) + ['periode_cout' => $this->periodeDe($f, $periodes)])->values();

        $limite = $annee === today()->year ? today()->subYear() : Carbon::create($annee - 1, 12, 31);
        $avant = $base()->whereYear('date_ref', $annee - 1)->whereDate('date_ref', '<=', $limite->toDateString())->get();
        $montant = round((float) $factures->sum('montant_ttc'), 2);
        $joursNuit = (int) $factures->sum('jours_nuit');
        $joursJour = (int) $factures->sum('jours_jour');

        $concernes = $this->contrats($farmId)->where('is_active', true)
            ->when($supplierId, fn ($c) => $c->where('id', (int) $supplierId));
        $toutes = $this->factures($farmId)->get();
        $manquantes = $periodes
            ->filter(fn ($p) => Carbon::parse($p['end_date'])->year === $annee)
            ->flatMap(fn ($p) => $this->manquantesPour(Carbon::parse($p['start_date']), Carbon::parse($p['end_date']), $concernes, $toutes)
                ->map(fn ($s) => ['supplier_id' => $s->id, 'prestataire' => $s->name, 'service' => (string) $s->service, 'periode' => $p['key'], 'label' => $p['label']]))
            ->values();

        return [
            'annee' => $annee,
            'annees' => $this->annees($farmId),
            'lignes' => $lignes,
            'totaux' => [
                'montant' => $montant,
                'jours_nuit' => $joursNuit,
                'jours_jour' => $joursJour,
                'cout_jour' => $joursNuit + $joursJour > 0 ? round($montant / ($joursNuit + $joursJour), 2) : null,
                'periodes' => $factures->count(),
            ],
            'precedente' => $avant->isEmpty() ? null : [
                'annee' => $annee - 1,
                'jusquau' => $limite->toDateString(),
                'montant' => round((float) $avant->sum('montant_ttc'), 2),
                'jours' => (int) $avant->sum('jours_nuit') + (int) $avant->sum('jours_jour'),
            ],
            'parPrestataire' => $factures->groupBy('supplier_id')->map(fn ($g) => [
                'prestataire' => $g->first()->supplier->name,
                'service' => (string) $g->first()->supplier->service,
                'montant' => round((float) $g->sum('montant_ttc'), 2),
                'jours' => (int) $g->sum('jours_nuit') + (int) $g->sum('jours_jour'),
            ])->sortByDesc('montant')->values(),
            'manquantes' => $manquantes,
            'contrats' => $this->contratsAVoir($concernes),
        ];
    }

    /** A labour bill's line (FactureService::ligne()) with its checks against the terms it keeps. */
    public function ligne(Facture $f): array
    {
        $jours = $f->periode_debut && $f->periode_fin ? $f->periode_debut->diffInDays($f->periode_fin) + 1 : 0;
        $attenduNuit = $f->effectif_nuit !== null ? $f->effectif_nuit * $jours : null;
        $attenduJour = $f->effectif_jour !== null ? $f->effectif_jour * $jours : null;
        $contrat = $this->montantContrat($f);
        $total = $f->jours_nuit + $f->jours_jour;

        return app(FactureService::class)->ligne($f) + [
            'prestataire' => $f->supplier->name,
            'service' => (string) $f->supplier->service,
            'prix_nuit' => $f->prix_nuit,
            'prix_jour' => $f->prix_jour,
            'forfait' => $f->forfait,
            'attendu_nuit' => $attenduNuit,
            'attendu_jour' => $attenduJour,
            'ecart_nuit' => $attenduNuit !== null ? $f->jours_nuit - $attenduNuit : null,
            'ecart_jour' => $attenduJour !== null ? $f->jours_jour - $attenduJour : null,
            'montant_contrat' => $contrat,
            'ecart_montant' => $contrat !== null ? round((float) $f->montant_ttc - $contrat, 2) : null,
            'cout_jour' => $total > 0 ? round((float) $f->montant_ttc / $total, 2) : null,
        ];
    }

    private function annees(int $farmId): array
    {
        return $this->factures($farmId)->pluck('date_ref')->map(fn ($d) => $d->year)
            ->merge($this->periodes($farmId)->map(fn ($p) => Carbon::parse($p['end_date'])->year))
            ->push(today()->year)
            ->unique()->sortDesc()->values()->all();
    }

    private function contratsAVoir(Collection $contrats): array
    {
        return $contrats->filter(fn ($s) => $s->contrat_fin && $s->contrat_fin->lte(today()->addDays(self::ALERTE_FIN_JOURS)))
            ->map(fn ($s) => ['prestataire' => $s->name, 'contrat_fin' => $s->contrat_fin->toDateString(), 'expire' => $s->contrat_fin->lt(today())])
            ->values()->all();
    }
}
