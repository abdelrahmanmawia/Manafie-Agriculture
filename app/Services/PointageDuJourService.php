<?php

namespace App\Services;

use App\Models\Farm;
use App\Models\PointageRecord;
use App\Models\Quinzaine;

/**
 * Today's pointage on a farm, as the Accueil shows it and the responsable's daily summary
 * (RappelsService::resumeJour) sends it: present today, days « à préciser », today's
 * operations, and what the open periods cost so far.
 */
class PointageDuJourService
{
    public static function pour(Farm $farm): array
    {
        $quinzaineIds = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farm->id))->pluck('id');
        $openIds = Quinzaine::whereIn('id', $quinzaineIds)->where('is_closed', false)->pluck('id');
        $jours = fn ($ids) => PointageRecord::whereIn('quinzaine_id', $ids)->where('nature', PointageRecord::NATURE_JOUR)->where('present', true);
        // What the open periods cost the farm: TTC of the invoiced divisions, net (+ 4% when not
        // declared) of the direct ones, and their transport (CoutFermeService).
        $periodes = app(CoutFermeService::class)->parPeriode(Quinzaine::with('enterprise')->whereIn('id', $openIds)->get(), $farm->id);
        $cout = collect($periodes);
        // Today's work: the workers on each operation and the blocs it's on, biggest first.
        $operationsJour = (clone $jours($quinzaineIds))->whereDate('date', now()->toDateString())->whereNotNull('operation_id')
            ->with('operation:id,name,abbreviation', 'bloc:id,name')->get(['operation_id', 'bloc_id', 'employee_id'])
            ->groupBy('operation_id')
            ->map(fn ($days) => [
                'operation' => $days->first()->operation->name ?? '',
                'abreviation' => $days->first()->operation->abbreviation ?? null,
                'blocs' => $days->map(fn ($d) => $d->bloc->name ?? null)->filter()->unique()->sort()->values(),
                'effectif' => $days->pluck('employee_id')->unique()->count(),
            ])
            ->sortByDesc('effectif')->values();

        return [
            'presents' => (clone $jours($quinzaineIds))->whereDate('date', now()->toDateString())->distinct()->count('employee_id'),
            'a_preciser_jour' => (clone $jours($quinzaineIds))->whereDate('date', now()->toDateString())->whereNull('operation_id')->count(),
            'operations_jour' => $operationsJour,
            'jours_periode' => (clone $jours($openIds))->count(),
            'net_periode' => round((float) PointageRecord::whereIn('quinzaine_id', $openIds)->sum('net'), 2),
            'cout_periode' => [
                'ttc' => round($cout->sum('ttc'), 2),
                'net_direct' => round($cout->sum('net_direct'), 2),
                'marge' => round($cout->sum('marge'), 2),
                'transport' => round($cout->sum('transport'), 2),
                'externes' => round($cout->sum('externes'), 2),
                'total' => round($cout->sum('total'), 2),
            ],
            'a_preciser_periode' => (clone $jours($openIds))->whereNull('operation_id')->count(),
        ];
    }
}
