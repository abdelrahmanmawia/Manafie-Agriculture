<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\Quinzaine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The interim company's and the transporter's bills against what the app computes from the
 * pointage for the same periods (CoutFermeService): the invoiced divisions' TTC, the transport
 * with the transporter's 10%. The app's figure stays the cost — counting the bill too would count
 * it twice; the bill is only checked, its gap shown. A bill covers the farm pay periods it overlaps
 * more than half of: a quinzaine's covers that one, a month's both halves. A finished period that
 * costs some interim or transport with no bill covering it is listed as missing.
 */
class ControleFactureService
{
    /** Each checked bill type, and the CoutFermeService::parPeriode() figure it's checked against. */
    public const CHIFFRES = ['interim' => 'ttc', 'transport_personnel' => 'transport'];

    public function __construct(private CoutFermeService $cout, private ChargeExterneService $externes) {}

    /** The keys of the farm periods a bill overlaps more than half of. */
    public function periodesCouvertes(Facture $f, Collection $periodes): array
    {
        if (! $f->periode_debut || ! $f->periode_fin) {
            return [];
        }

        return $periodes->filter(function ($p) use ($f) {
            $duree = Carbon::parse($p['start_date'])->diffInDays(Carbon::parse($p['end_date'])) + 1;

            return ChargeExterneService::joursCommuns($f->periode_debut, $f->periode_fin, $p['start_date'], $p['end_date']) * 2 > $duree;
        })->pluck('key')->sortBy(fn ($k) => $k)->values()->all();
    }

    /**
     * The app's figures per period key, [key => [type => amount]], from $connus (a
     * CoutFermeService::parPeriode() result already at hand) or computed for the others.
     */
    private function chiffres(int $farmId, array $cles, array $connus = []): array
    {
        $manquants = array_values(array_diff($cles, array_keys($connus)));
        if ($manquants) {
            $quinzaines = Quinzaine::with('enterprise')->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))->get()
                ->filter(fn ($q) => in_array($q->start_date->toDateString().'_'.$q->end_date->toDateString(), $manquants, true));
            $connus += $quinzaines->isEmpty() ? [] : $this->cout->parPeriode($quinzaines, $farmId);
        }

        return collect($cles)->mapWithKeys(fn ($k) => [$k => collect(self::CHIFFRES)->map(fn ($champ) => (float) ($connus[$k][$champ] ?? 0))->all()])->all();
    }

    /**
     * The checked bills — of a year (by date_ref), or those covering some of $cles — each with
     * the app's figure over the periods it covers and the gap.
     */
    public function controles(int $farmId, ?int $annee = null, ?array $cles = null, array $connus = []): array
    {
        $periodes = $this->externes->periodes($farmId);
        $libelles = $periodes->pluck('label', 'key');
        $factures = Facture::with('supplier:id,name')->where('farm_id', $farmId)->whereIn('type', array_keys(self::CHIFFRES))
            ->when($annee, fn ($q) => $q->whereYear('date_ref', $annee))
            ->orderBy('date_ref')->orderBy('id')->get()
            ->map(fn ($f) => [$f, $this->periodesCouvertes($f, $periodes)])
            ->when($cles !== null, fn ($c) => $c->filter(fn ($x) => array_intersect($x[1], $cles)));

        $chiffres = $this->chiffres($farmId, $factures->flatMap(fn ($x) => $x[1])->unique()->values()->all(), $connus);

        return $factures->map(function ($x) use ($chiffres, $libelles) {
            [$f, $couvertes] = $x;
            $calcule = $couvertes ? round(collect($couvertes)->sum(fn ($k) => $chiffres[$k][$f->type]), 2) : null;

            return [
                'id' => $f->id,
                'supplier_id' => $f->supplier_id,
                'fournisseur' => $f->supplier->name,
                'type' => $f->type,
                'type_label' => FactureService::TYPES[$f->type],
                'numero' => $f->numero,
                'periode' => FactureService::libellePeriode($f->periode_debut, $f->periode_fin),
                'periodes' => $couvertes,
                'periodes_labels' => collect($couvertes)->map(fn ($k) => $libelles[$k])->all(),
                'montant' => (float) $f->montant_ttc,
                'calcule' => $calcule,
                'ecart' => $calcule !== null ? round((float) $f->montant_ttc - $calcule, 2) : null,
                'statut' => $f->statut,
                // The bill itself, for its form.
                'ligne' => app(FactureService::class)->ligne($f),
            ];
        })->values()->all();
    }

    /**
     * Per period key: the checked bills covering it, and the types missing a bill — a finished
     * period whose interim or transport costs something with no bill of that type covering it.
     * $connus: the CoutFermeService::parPeriode() result for these keys, when at hand.
     */
    public function parPeriode(int $farmId, array $cles, array $connus = []): array
    {
        $controles = collect($this->controles($farmId, null, $cles, $connus));
        $chiffres = $this->chiffres($farmId, $cles, $connus);

        return collect($cles)->mapWithKeys(function ($k) use ($controles, $chiffres) {
            $factures = $controles->filter(fn ($c) => in_array($k, $c['periodes'], true))->values();

            return [$k => [
                'factures' => $factures->all(),
                'manquantes' => $this->manquantes($k, $chiffres[$k], $factures),
            ]];
        })->all();
    }

    /** The finished periods of a year missing a checked bill: [key, label, types]. */
    public function manquantesAnnee(int $farmId, int $annee): array
    {
        $periodes = $this->externes->periodes($farmId)
            ->filter(fn ($p) => Carbon::parse($p['end_date'])->year === $annee && Carbon::parse($p['end_date'])->lt(today()));
        if ($periodes->isEmpty()) {
            return [];
        }

        return collect($this->parPeriode($farmId, $periodes->pluck('key')->all()))
            ->filter(fn ($p) => $p['manquantes'])
            ->map(fn ($p, $k) => ['periode' => $k, 'label' => $periodes->firstWhere('key', $k)['label'], 'types' => $p['manquantes']])
            ->sortByDesc('periode')->values()->all();
    }

    private function manquantes(string $cle, array $chiffres, Collection $factures): array
    {
        if (Carbon::parse(explode('_', $cle)[1])->gte(today())) {
            return [];
        }

        return collect($chiffres)->filter(fn ($montant, $type) => $montant > 0 && ! $factures->contains('type', $type))
            ->keys()->map(fn ($type) => ['type' => $type, 'type_label' => FactureService::TYPES[$type], 'calcule' => round($chiffres[$type], 2)])->values()->all();
    }
}
