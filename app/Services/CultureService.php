<?php

namespace App\Services;

use App\Models\Culture;
use App\Models\Parcelle;
use App\Models\Plantation;
use App\Models\Sector;

/**
 * A farm's crops: a culture (avocat, banane, légumes…) with its varieties, harvest unit and
 * grades, and what is planted where (Plantation: a secteur, or one of its parcelles). The trees
 * or plants a secteur and a parcelle hold (`total_trees`, what the reports' "par arbre" and the
 * charges' "arbres" key read) are the sum of their plantations of a counted culture — kept in
 * step by recalculer(), never typed.
 */
class CultureService
{
    /** How a culture is counted where it grows. */
    public const COMPTAGES = ['arbres' => 'Arbres', 'pieds' => 'Pieds (plants)', 'surface' => 'Surface seulement (ha)'];

    /** The avocado's four varieties, as the parcelles counted them before cultures (migration 000067). */
    public const COLONNES_AVOCAT = ['hass_trees' => 'Hass', 'fuerte_trees' => 'Fuerte', 'lambhass_trees' => 'Lambhass', 'zutano_trees' => 'Zutano'];

    public const GRADES_DEFAUT = ['Generale', 'Catégorie 1', 'Catégorie 2', 'Écart de tri'];

    /** The weight of a harvest unit when its culture has none: the farm's old one, else 50 kg. */
    public static function poidsUnite(?Culture $culture, $farm): float
    {
        return (float) ($culture?->poids_unite_kg ?: ($farm?->box_weight_kg ?: 50));
    }

    /** "a, b" or one a line → ['a', 'b'], blanks and repeats dropped. */
    public static function liste(?string $texte): array
    {
        return collect(preg_split('/[\r\n,;]+/', (string) $texte))->map(fn ($v) => trim($v))->filter()->unique()->values()->all();
    }

    /** A secteur's and its parcelles' trees/plants again from their plantations. */
    public static function recalculer(int $sectorId): void
    {
        $comptees = Plantation::where('sector_id', $sectorId)
            ->whereHas('culture', fn ($q) => $q->where('comptage', '!=', 'surface'))
            ->get(['parcelle_id', 'nombre']);

        foreach (Parcelle::where('sector_id', $sectorId)->get() as $parcelle) {
            $parcelle->update(['total_trees' => (int) $comptees->where('parcelle_id', $parcelle->id)->sum('nombre')]);
        }
        Sector::whereKey($sectorId)->first()?->update(['total_trees' => (int) $comptees->sum('nombre')]);
    }

    /**
     * A farm's "Avocat" culture from trees counted per parcelle and variety
     * ([parcelle_id => ['Hass' => n, …]], as the old columns held them) — for the snapshot seeder.
     * Its secteurs' and parcelles' totals then follow the plantations.
     */
    public static function planterAvocat(int $farmId, array $arbresParParcelle): ?Culture
    {
        $parcelles = Parcelle::whereIn('sector_id', Sector::whereHas('bloc', fn ($q) => $q->where('farm_id', $farmId))->pluck('id'))
            ->whereIn('id', array_keys($arbresParParcelle))->get(['id', 'sector_id']);
        if ($parcelles->isEmpty()) {
            return null;
        }
        $farm = \App\Models\Farm::find($farmId);
        $culture = Culture::firstOrCreate(['farm_id' => $farmId, 'name' => 'Avocat'], [
            'comptage' => 'arbres', 'unite_recolte' => 'caisse', 'poids_unite_kg' => $farm->box_weight_kg ?: 50, 'grades' => self::GRADES_DEFAUT,
        ]);
        $varietes = collect(self::COLONNES_AVOCAT)->mapWithKeys(fn ($nom) => [$nom => $culture->varietes()->firstOrCreate(['name' => $nom])->id]);
        foreach ($parcelles as $p) {
            foreach ($arbresParParcelle[$p->id] as $nom => $nombre) {
                if ($nombre > 0) {
                    Plantation::create(['sector_id' => $p->sector_id, 'parcelle_id' => $p->id, 'culture_id' => $culture->id, 'variete_id' => $varietes[$nom] ?? null, 'nombre' => $nombre]);
                }
            }
        }
        foreach ($parcelles->pluck('sector_id')->unique() as $sectorId) {
            self::recalculer($sectorId);
        }

        return $culture;
    }

    /**
     * Where each culture grows, as weights to share a cost by: per secteur and per bloc, each
     * culture's share of the planted area ([id => [culture_id => weight]], adding up to 1), and
     * each culture's area and plants on each bloc. A plantation's area is its own when typed;
     * otherwise what's left of its parcelle (or, on the whole secteur, of the secteur outside its
     * planted parcelles), shared among such lines by their number of plants. A place with plants
     * but no area to go by is shared by plants.
     */
    public static function repartition(int $farmId): array
    {
        $sectors = Sector::with(['parcelles:id,sector_id,area_ha', 'plantations.culture:id,comptage'])
            ->whereHas('bloc', fn ($q) => $q->where('farm_id', $farmId))->get(['id', 'bloc_id', 'area_ha']);

        $parSecteur = [];
        $parBloc = [];
        foreach ($sectors as $sector) {
            $surfaces = [];
            $plants = [];
            $lieux = $sector->plantations->groupBy(fn ($p) => (int) $p->parcelle_id);
            $airesParcelles = $sector->parcelles->pluck('area_ha', 'id');
            $occupee = $lieux->keys()->filter()->sum(fn ($id) => (float) ($airesParcelles[$id] ?? 0));
            foreach ($lieux as $parcelleId => $lignes) {
                $aire = $parcelleId ? (float) ($airesParcelles[$parcelleId] ?? 0) : max((float) $sector->area_ha - $occupee, 0);
                $reste = max($aire - (float) $lignes->sum('surface_ha'), 0);
                $sansAire = $lignes->filter(fn ($p) => ! $p->surface_ha);
                $nombre = (float) $sansAire->sum(fn ($p) => $p->nombre ?: 1);
                foreach ($lignes as $p) {
                    $surfaces[$p->culture_id] = ($surfaces[$p->culture_id] ?? 0)
                        + ($p->surface_ha ? (float) $p->surface_ha : ($nombre > 0 ? $reste * ($p->nombre ?: 1) / $nombre : 0));
                    if ($p->culture?->comptage !== 'surface') {
                        $plants[$p->culture_id] = ($plants[$p->culture_id] ?? 0) + (int) $p->nombre;
                    }
                }
            }
            if (! $surfaces) {
                continue;
            }
            $parSecteur[$sector->id] = self::normaliser(array_sum($surfaces) > 0 ? $surfaces : $plants);
            foreach ($surfaces as $cultureId => $ha) {
                $parBloc[$sector->bloc_id]['surface'][$cultureId] = ($parBloc[$sector->bloc_id]['surface'][$cultureId] ?? 0) + $ha;
                $parBloc[$sector->bloc_id]['plants'][$cultureId] = ($parBloc[$sector->bloc_id]['plants'][$cultureId] ?? 0) + ($plants[$cultureId] ?? 0);
            }
        }

        return [
            'secteurs' => array_filter($parSecteur),
            'blocs' => array_filter(array_map(fn ($b) => self::normaliser(array_sum($b['surface']) > 0 ? $b['surface'] : $b['plants']), $parBloc)),
            'surfaces' => array_map(fn ($b) => $b['surface'], $parBloc),
            'plants' => array_map(fn ($b) => $b['plants'], $parBloc),
        ];
    }

    private static function normaliser(array $valeurs): array
    {
        $total = array_sum($valeurs);

        return $total > 0 ? array_map(fn ($v) => $v / $total, $valeurs) : [];
    }
}
