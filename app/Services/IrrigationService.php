<?php

namespace App\Services;

use App\Models\Bloc;
use App\Models\JournalIrrigation;
use App\Models\Sector;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The daily irrigation sheets (IrrigationController): the farm has one pump and one meter, so a
 * day's m³ is split over the secteurs watered by hours × area (a bigger secteur takes more water
 * in the same hour on drip), unless a secteur's m³ is typed; and the period's figures per
 * secteur, bloc and month with the weather beside them.
 */
class IrrigationService
{
    /** An irrigator corrects today's and yesterday's sheets only; the technicien any. */
    public const JOURS_MODIFIABLES = 2;

    /**
     * Each line's m³: a typed one stays; the rest of the day's $total goes to the others by
     * hours × area, to the centime, adding up to $total exactly. Without a meter reading
     * ($total null) the lines keep only what was typed.
     *
     * @param  array<int, array{sector_id: int, heures: float, volume_m3: ?float}>  $lignes
     * @param  Collection<int, float|null>  $surfaces  area_ha by sector_id
     * @return array<int, array{sector_id: int, heures: float, volume_m3: ?float, volume_saisi: bool}>
     */
    public static function repartir(?float $total, array $lignes, Collection $surfaces): array
    {
        $lignes = array_values(array_map(fn ($l) => [
            'sector_id' => (int) $l['sector_id'],
            'heures' => round((float) $l['heures'], 2),
            'volume_m3' => isset($l['volume_m3']) && $l['volume_m3'] !== '' ? round((float) $l['volume_m3'], 2) : null,
        ], $lignes));
        foreach ($lignes as &$l) {
            $l['volume_saisi'] = $l['volume_m3'] !== null;
        }
        unset($l);

        if ($total === null) {
            return $lignes;
        }

        $saisi = array_sum(array_map(fn ($l) => $l['volume_saisi'] ? $l['volume_m3'] : 0, $lignes));
        $reste = round($total - $saisi, 2);
        if ($reste < 0) {
            throw ValidationException::withMessages(['secteurs' => 'Les m³ saisis ('.self::fmt($saisi).') dépassent ceux du compteur ('.self::fmt($total).').']);
        }

        $aRepartir = array_keys(array_filter($lignes, fn ($l) => ! $l['volume_saisi']));
        if (empty($aRepartir)) {
            if ($reste > 0) {
                throw ValidationException::withMessages(['secteurs' => self::fmt($reste).' m³ du compteur ne vont sur aucun secteur : laissez un secteur sans m³ saisis, ou corrigez.']);
            }

            return $lignes;
        }

        // A secteur with no area recorded weighs like the average one, rather than nothing.
        $connues = $surfaces->only(array_map(fn ($i) => $lignes[$i]['sector_id'], $aRepartir))->filter(fn ($a) => (float) $a > 0);
        $moyenne = $connues->isNotEmpty() ? (float) $connues->avg() : 1.0;
        $poids = [];
        foreach ($aRepartir as $i) {
            $surface = (float) ($surfaces[$lignes[$i]['sector_id']] ?? 0);
            $poids[$i] = $lignes[$i]['heures'] * ($surface > 0 ? $surface : $moyenne);
        }
        $somme = array_sum($poids);
        if ($somme <= 0) {
            throw ValidationException::withMessages(['secteurs' => 'Indiquez les heures des secteurs arrosés.']);
        }

        // In centimes, the leftover centimes to the biggest remainders: the lines add up exactly.
        $centimes = (int) round($reste * 100);
        $parts = [];
        foreach ($poids as $i => $p) {
            $exact = $centimes * $p / $somme;
            $parts[$i] = ['base' => (int) floor($exact), 'reste' => $exact - floor($exact)];
        }
        $manque = $centimes - array_sum(array_column($parts, 'base'));
        uasort($parts, fn ($a, $b) => $b['reste'] <=> $a['reste']);
        foreach (array_keys($parts) as $i) {
            if ($manque <= 0) {
                break;
            }
            $parts[$i]['base']++;
            $manque--;
        }
        foreach ($parts as $i => $part) {
            $lignes[$i]['volume_m3'] = (float) ($part['base'] / 100);
        }

        return $lignes;
    }

    /** The meter's last reading before $date: where the day's sheet starts. */
    public static function compteurPrecedent(int $farmId, Carbon|string $date): ?float
    {
        $fin = JournalIrrigation::where('farm_id', $farmId)
            ->whereDate('date', '<', Carbon::parse($date)->toDateString())
            ->whereNotNull('compteur_fin')
            ->orderByDesc('date')
            ->value('compteur_fin');

        return $fin !== null ? (float) $fin : null;
    }

    /**
     * The period's water: per secteur and bloc (hours, m³, m³/ha, mm), per month with the
     * weather, and the m³ of the meter not put on any secteur.
     */
    public static function rapport(int $farmId, Carbon $from, Carbon $to, ?int $blocId = null): array
    {
        $journaux = JournalIrrigation::with('secteurs')
            ->where('farm_id', $farmId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->get();

        $blocs = Bloc::where('farm_id', $farmId)->when($blocId, fn ($q) => $q->whereKey($blocId))->get()->keyBy('id');
        $secteurs = Sector::whereIn('bloc_id', $blocs->keys())->get()->keyBy('id');
        $lignes = $journaux->flatMap(fn ($j) => $j->secteurs->map(fn ($l) => $l->setAttribute('date', $j->date)))
            ->filter(fn ($l) => $secteurs->has($l->sector_id));

        $chiffres = function (Collection $ls, ?float $surface) {
            $m3 = round((float) $ls->sum('volume_m3'), 2);
            $m3Ha = $surface > 0 ? round($m3 / $surface, 2) : null;

            return [
                'jours' => $ls->pluck('date')->map(fn ($d) => $d->toDateString())->unique()->count(),
                'heures' => round((float) $ls->sum('heures'), 2),
                'm3' => $m3,
                'm3_ha' => $m3Ha,
                'mm' => $m3Ha !== null ? round($m3Ha / 10, 1) : null,
            ];
        };

        $parSecteur = $secteurs
            ->sortBy(fn ($s) => sprintf('%s|%s', $blocs[$s->bloc_id]->name, $s->name), SORT_NATURAL)
            ->map(fn ($s) => ['bloc_id' => $s->bloc_id, 'bloc' => $blocs[$s->bloc_id]->name, 'sector_id' => $s->id, 'secteur' => $s->name, 'surface_ha' => $s->area_ha !== null ? (float) $s->area_ha : null]
                + $chiffres($lignes->where('sector_id', $s->id), (float) $s->area_ha))
            ->values();

        $parBloc = $blocs->sortBy('name', SORT_NATURAL)->map(function ($b) use ($secteurs, $lignes, $chiffres) {
            $ids = $secteurs->where('bloc_id', $b->id)->keys();
            $surface = (float) ($b->area_ha ?: $secteurs->whereIn('id', $ids)->sum('area_ha'));

            return ['bloc_id' => $b->id, 'bloc' => $b->name, 'surface_ha' => $surface ?: null] + $chiffres($lignes->whereIn('sector_id', $ids), $surface);
        })->values();

        $surfaceTotale = (float) $parBloc->sum('surface_ha');
        $meteo = fn (Collection $js) => [
            'pluie_mm' => round((float) $js->sum('pluie_mm'), 1),
            'jours_pluie' => $js->filter(fn ($j) => (float) $j->pluie_mm > 0)->count(),
            't_min' => $js->whereNotNull('t_min')->isNotEmpty() ? round((float) $js->whereNotNull('t_min')->avg('t_min'), 1) : null,
            't_max' => $js->whereNotNull('t_max')->isNotEmpty() ? round((float) $js->whereNotNull('t_max')->avg('t_max'), 1) : null,
        ];

        $mois = $journaux->groupBy(fn ($j) => $j->date->format('Y-m'))->map(function ($js, $cle) use ($lignes, $meteo) {
            $ls = $lignes->filter(fn ($l) => $l->date->format('Y-m') === $cle);

            return [
                'mois' => $cle,
                'label' => ucfirst(Carbon::parse($cle.'-01')->locale('fr')->translatedFormat('F Y')),
                'feuilles' => $js->count(),
                'heures' => round((float) $ls->sum('heures'), 2),
                'm3' => round((float) $ls->sum('volume_m3'), 2),
            ] + $meteo($js);
        })->values();

        // What the meter counted that went on no secteur (a sheet with no lines, or before a split).
        $compteur = round((float) $journaux->sum('volume_m3'), 2);
        $reparti = round((float) $journaux->flatMap->secteurs->sum('volume_m3'), 2);

        return [
            'secteurs' => $parSecteur,
            'blocs' => $parBloc,
            'total' => ['surface_ha' => $surfaceTotale ?: null] + $chiffres($lignes, $surfaceTotale),
            'mois' => $mois,
            'meteo' => $meteo($journaux) + ['releves' => $journaux->filter(fn ($j) => $j->pluie_mm !== null || $j->t_min !== null || $j->t_max !== null)->count()],
            'feuilles' => $journaux->count(),
            'compteur_m3' => $compteur,
            'non_reparti_m3' => $blocId ? null : max(0.0, round($compteur - $reparti, 2)),
        ];
    }

    private static function fmt(float $v): string
    {
        return number_format($v, 2, ',', ' ');
    }
}
