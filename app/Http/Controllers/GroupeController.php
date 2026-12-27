<?php

namespace App\Http\Controllers;

use App\Exports\VueGroupeExport;
use App\Services\ChargesFermeService;
use App\Services\StockReportPeriod;
use App\Services\VueGroupeService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Vue groupe: the group's farms side by side (VueGroupeService) — the direction's page, and the
 * super_admin's. No active farm needed: it reads every farm the account may open.
 */
class GroupeController extends Controller
{
    public function __construct(private VueGroupeService $groupe) {}

    private function parametres(Request $request): array
    {
        abort_unless($request->user()->choisitSaFerme(), 403);
        $periode = StockReportPeriod::fromInput($request->only('periode', 'mois', 'quinzaine', 'campagne', 'from', 'to'));
        $from = $periode->from ?? today()->startOfYear();
        $to = $periode->to ?? today();

        return [$periode, $from, $to, $periode->precedente($from, $to) ?? [$from->copy()->subYear(), $to->copy()->subYear()]];
    }

    public function index(Request $request)
    {
        [$periode, $from, $to, $avant] = $this->parametres($request);

        return Inertia::render('Admin/VueGroupe', $this->groupe->tableau($request->user(), $from, $to, $avant) + [
            'period' => $periode->toArray(),
            'precedente' => ['from' => $avant[0]->toDateString(), 'to' => $avant[1]->toDateString()],
            'domaines' => $this->groupe->domaines($request->user()),
            'groupes' => ChargesFermeService::GROUPES,
        ]);
    }

    public function export(Request $request)
    {
        [$periode, $from, $to, $avant] = $this->parametres($request);
        $tableau = $this->groupe->tableau($request->user(), $from, $to, $avant);
        $contexte = ['Période' => $periode->label, 'Comparée à' => $avant[0]->format('d/m/Y').' – '.$avant[1]->format('d/m/Y')];

        return Excel::download(new VueGroupeExport($tableau, $contexte, $this->groupe->domaines($request->user())), 'Vue_groupe_'.$from->format('Ymd').'_'.$to->format('Ymd').'.xlsx');
    }
}
