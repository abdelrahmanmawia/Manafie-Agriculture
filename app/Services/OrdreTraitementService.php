<?php

namespace App\Services;

use App\Models\Bloc;
use App\Models\OrdreTraitement;
use App\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Treatment orders (OrdreTraitementController): what a line's dose comes to on the order's area,
 * the area itself, and the DAR — the days a bloc can't be harvested after a treatment.
 */
class OrdreTraitementService
{
    public const TYPES = [
        'fertigation' => 'Fertigation',
        'foliaire' => 'Apport foliaire',
        'phyto' => 'Traitement phyto',
        'epandage' => 'Épandage',
    ];

    /** A line's dose is per hectare, per 100 L of bouillie, or the whole quantity. */
    public const UNITES = [
        'ha' => '/ ha',
        'hl' => '/ hl de bouillie',
        'total' => 'au total',
    ];

    public const STATUTS = [
        'prevu' => 'Prévu',
        'execute' => 'Exécuté',
        'annule' => 'Annulé',
    ];

    /** The longest DAR anyone types: a year. */
    public const DAR_MAX = 365;

    public static function numero(OrdreTraitement|int $ordre): string
    {
        return 'OT-'.str_pad((string) ($ordre instanceof OrdreTraitement ? $ordre->numero : $ordre), 6, '0', STR_PAD_LEFT);
    }

    /**
     * A line's quantity for the order: dose × area (per ha), dose × the bouillie sprayed over the
     * area in hectolitres (per hl), or the dose itself (total).
     */
    public static function quantite(float $dose, string $unite, float $surfaceHa, ?float $bouillieLHa): float
    {
        return round(match ($unite) {
            'ha' => $dose * $surfaceHa,
            'hl' => $dose * ($bouillieLHa ?? 0) * $surfaceHa / 100,
            default => $dose,
        }, 2);
    }

    /** The area of the secteurs picked, or the whole bloc's when none is. */
    public static function surface(Bloc $bloc, Collection $secteurs): float
    {
        return round($secteurs->isEmpty() ? (float) $bloc->area_ha : (float) $secteurs->sum('area_ha'), 4);
    }

    /** The order's longest DAR (days), 0 when none of its products has one. */
    public static function dar(OrdreTraitement $ordre): int
    {
        return (int) $ordre->produits->max('dar_jours');
    }

    /** The first day the order's bloc can be harvested again: executed orders with a DAR only. */
    public static function recolteAutorisee(OrdreTraitement $ordre): ?Carbon
    {
        $dar = self::dar($ordre);

        return $ordre->statut === 'execute' && $ordre->date_execution && $dar > 0
            ? $ordre->date_execution->copy()->addDays($dar)
            : null;
    }

    /**
     * The executed orders whose DAR still runs on $date (the bloc can't be harvested before
     * their recolteAutorisee()), each with that date — on one bloc, and on one secteur when
     * $sectorId is given (an order on the whole bloc covers all its secteurs).
     *
     * @return Collection<int, array{ordre: OrdreTraitement, jusquau: Carbon}>
     */
    public static function darEnCours(int $farmId, ?Carbon $date = null, ?int $blocId = null, ?int $sectorId = null): Collection
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return OrdreTraitement::with(['produits.product', 'secteurs:id,name', 'bloc:id,name'])
            ->where('farm_id', $farmId)
            ->where('statut', 'execute')
            ->whereDate('date_execution', '<=', $date->toDateString())
            ->whereDate('date_execution', '>', $date->copy()->subDays(self::DAR_MAX)->toDateString())
            ->when($blocId, fn ($q) => $q->where('bloc_id', $blocId))
            ->orderBy('date_execution')
            ->get()
            ->filter(fn ($o) => ! $sectorId || $o->secteurs->isEmpty() || $o->secteurs->contains('id', $sectorId))
            ->map(fn ($o) => ['ordre' => $o, 'jusquau' => self::recolteAutorisee($o)])
            ->filter(fn ($d) => $d['jusquau'] && $d['jusquau']->gt($date))
            ->values();
    }

    /** "B2 (S1, S3)" or "B2 (tout le bloc)". */
    public static function zone(OrdreTraitement $ordre): string
    {
        return ($ordre->bloc?->name ?? '?').' ('.($ordre->secteurs->isEmpty() ? 'tout le bloc' : $ordre->secteurs->sortBy('name', SORT_NATURAL)->pluck('name')->implode(', ')).')';
    }

    /** darEnCours() as the Accueil and the Traitements page list them. */
    public static function darListe(int $farmId): array
    {
        return self::darEnCours($farmId)->map(fn ($d) => [
            'ordre_id' => $d['ordre']->id,
            'numero' => self::numero($d['ordre']),
            'zone' => self::zone($d['ordre']),
            'jusquau' => $d['jusquau']->toDateString(),
            'produits' => $d['ordre']->produits->filter(fn ($l) => $l->dar_jours > 0)->map(fn ($l) => $l->product?->name)->implode(', '),
        ])->all();
    }

    /**
     * What an order costs: what its sorties went out at once executed, else its planned
     * quantities at today's CUMP (the catalog price before any réception).
     */
    public static function cout(OrdreTraitement $ordre): float
    {
        if ($ordre->statut === 'execute') {
            return round((float) StockMovement::where('reference_type', 'manual_entry')
                ->whereIn('reference_id', $ordre->sorties()->select('id'))
                ->sum('total_cost'), 2);
        }

        return round($ordre->produits->sum(fn ($l) => (float) $l->quantite_prevue
            * (float) ($l->product?->stockInventory?->first()?->average_cost ?? $l->product?->unit_cost ?? 0)), 2);
    }
}
