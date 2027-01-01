<?php

namespace App\Http\Controllers;

use App\Exports\DivisionsPointageExport;
use App\Exports\FicheJoursExport;
use App\Exports\PaiementEquipesExport;
use App\Exports\PointageExport;
use App\Exports\TransportSheetExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Equipe;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\PointageRecord;
use App\Models\Quinzaine;
use App\Services\CoutFermeService;
use App\Services\JourFerieService;
use App\Services\PayrollService;
use App\Services\RepartitionService;
use App\Services\TransportService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia; // Add this import
use Maatwebsite\Excel\Facades\Excel;

class PointageController extends Controller
{
    /** The worker's fields the Grid gets (PointageController::grid()). */
    private const GRID_EMPLOYE = ['id', 'matricule', 'full_name', 'enterprise_id', 'equipe_id', 'is_active', 'base_rate', 'complement',
        'salaire_mensuel', 'site_separe', 'quinzaine_id', 'quinzaine_closed', 'enterprise'];

    protected $payrollService;

    protected $transportService;

    public function __construct(PayrollService $payrollService, TransportService $transportService)
    {
        $this->payrollService = $payrollService;
        $this->transportService = $transportService;
    }

    public function export(Request $request, $quinzaineId)
    {
        $quinzaine = Quinzaine::with('enterprise')->findOrFail($quinzaineId);
        $this->assertQuinzaineInScope($request, $quinzaine);

        // Named like the farm's own files: "P-15102026 PERSEALAND.xlsx" (the period's last day, the division).
        $division = trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', strtoupper($quinzaine->enterprise->name)));
        $fileName = 'P-'.$quinzaine->end_date->format('dmY').' '.$division.'.xlsx';

        return Excel::download(new PointageExport($quinzaine->enterprise, $quinzaine->start_date, $quinzaine->end_date, $quinzaine), $fileName);
    }

    // New method for exporting all divisions
    public function exportAllDivisions(Request $request, Quinzaine $quinzaine)
    {
        // Unlike export() (one division's own quinzaine), this pulls payroll data for every
        // division on the farm at once — assertQuinzaineInScope() below only confirms the
        // requester can see the ONE quinzaine passed in, which let a division-locked data_entry
        // export every other division's payroll by passing their own quinzaine id. Anyone who
        // sees the whole farm is fine (assertQuinzaineInScope() bounds them to it); Pointage
        // access itself is enforced by the route group.
        abort_if($request->user()->enterprise_id, 403);

        $quinzaine->loadMissing('enterprise');
        $this->assertQuinzaineInScope($request, $quinzaine);

        $cleanLabel = str_replace([' ', '/', '\\'], '_', $quinzaine->label ?: 'Pointage');
        $fileName = 'All_Divisions_'.$cleanLabel.'.xlsx';

        return Excel::download(new DivisionsPointageExport($quinzaine), $fileName);
    }

    /**
     * "Paiement par équipe" for the quinzaine's dates: every division's paid workers grouped by
     * équipe (PaiementEquipesExport). A division-locked user gets only their own division's.
     */
    public function exportPaiementEquipes(Request $request, Quinzaine $quinzaine)
    {
        $quinzaine->loadMissing('enterprise');
        $this->assertQuinzaineInScope($request, $quinzaine);

        $cleanLabel = str_replace([' ', '/', '\\'], '_', $quinzaine->label ?: 'Pointage');

        // ?equipe= narrows it to one équipe (the button on that équipe's Grid).
        $equipe = $request->query('equipe');
        $suffix = '';
        if ($equipe === 'none') {
            $suffix = '_Sans_equipe';
        } elseif ($equipe !== null) {
            $equipeModel = Equipe::findOrFail($equipe);
            $this->assertFarmScope($request, $equipeModel->farm_id);
            $equipe = $equipeModel->id;
            $suffix = '_'.str_replace([' ', '/', '\\'], '_', $equipeModel->name);
        }

        return Excel::download(new PaiementEquipesExport($quinzaine, $request->user()->enterprise_id, $equipe), 'Paiement'.$suffix.'_'.$cleanLabel.'.xlsx');
    }

    /**
     * The fiche des jours of a period (FicheJoursExport): every transport's workers, their days,
     * H.S. and J.F., in one workbook with its RECAP. A division-locked user gets only theirs.
     */
    public function exportFicheJours(Request $request, Quinzaine $quinzaine)
    {
        $quinzaine->loadMissing('enterprise.farm');
        $this->assertQuinzaineInScope($request, $quinzaine);

        $cleanLabel = str_replace([' ', '/', '\\'], '_', $quinzaine->label ?: 'Pointage');

        return Excel::download(new FicheJoursExport($quinzaine, $request->user()->enterprise_id), 'Fiche_Jours_'.$cleanLabel.'.xlsx');
    }

    /**
     * The global export's TRANSPORT sheet on its own. Vehicles are farm-pooled, so like
     * exportAllDivisions() it covers the whole farm: not for a division-locked user.
     */
    public function exportTransport(Request $request, Quinzaine $quinzaine)
    {
        abort_if($request->user()->enterprise_id, 403);

        $quinzaine->loadMissing('enterprise.farm');
        $this->assertQuinzaineInScope($request, $quinzaine);

        $cleanLabel = str_replace([' ', '/', '\\'], '_', $quinzaine->label ?: 'Pointage');

        return Excel::download(new TransportSheetExport($quinzaine->enterprise->farm, $quinzaine->start_date->copy(), $quinzaine->end_date->copy()), 'Transport_'.$cleanLabel.'.xlsx');
    }

    /**
     * /pointage — the zone's landing page: division management (create a division, see its
     * workers/periods, jump into its quinzaine list) plus a farm-wide totals row. This is the
     * one place that owns the "Divisions de la Ferme" grid — it used to be duplicated onto the
     * Accueil/FarmDashboard page as well, which now only links here instead of repeating it.
     * The actual quinzaine list/management lives at quinzaines() below.
     */
    public function dashboard(Request $request)
    {
        $user = $request->user();

        $withCounts = [
            'employees',
            'quinzaines',
            'quinzaines as open_quinzaines_count' => fn ($q) => $q->where('is_closed', false),
        ];

        // The farm's divisions — or, for a user locked to one division, just that one (still
        // rendered as a one-card grid, for consistency); only farm-wide users get the farm
        // header with its create-division action.
        $farmId = $this->scopedFarmId($request);
        $enterprises = \App\Models\Enterprise::where('farm_id', $farmId)
            ->when($user->enterprise_id, fn ($q, $enterpriseId) => $q->where('id', $enterpriseId))
            ->withCount($withCounts)
            ->get();
        if ($user->enterprise_id) {
            $farmId = null;
        }

        $enterpriseIds = $enterprises->pluck('id');

        return Inertia::render('Pointage/Index', [
            'enterprises' => $enterprises,
            'farm' => $farmId ? Farm::find($farmId, ['id', 'name']) : null,
        ]);
    }

    /**
     * "Aujourd'hui" — the morning view of the farm's two pointage steps for one day (?date=,
     * default today): each active équipe's presence (who's pointed, who's still to point) with a
     * link into its Grid on that day, then each division's days still "à préciser" (the second
     * step, by headcount or worker by worker). A division-locked user sees only their division.
     */
    public function aujourdhui(Request $request)
    {
        $user = $request->user();
        $farmId = $this->scopedFarmId($request);
        try {
            $date = Carbon::parse($request->query('date', now()->toDateString()))->toDateString();
        } catch (\Throwable) {
            $date = now()->toDateString();
        }

        // The quinzaines covering that day, one per division (the period's).
        $quinzaines = Quinzaine::with('enterprise')
            ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->when($user->enterprise_id, fn ($q, $id) => $q->where('enterprise_id', $id))
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)
            ->get()->sortBy(fn ($q) => $q->enterprise->name)->values();

        $dayRecords = PointageRecord::whereIn('quinzaine_id', $quinzaines->pluck('id'))
            ->where('nature', PointageRecord::NATURE_JOUR)->where('present', true)->whereDate('date', $date)
            ->with('operation:id,name,abbreviation', 'bloc:id,name')
            ->get(['employee_id', 'quinzaine_id', 'operation_id', 'bloc_id']);
        $present = $dayRecords->pluck('employee_id')->flip();
        // The day's work: each operation with its blocs and headcount, biggest first (as on the Accueil).
        $operations = $dayRecords->whereNotNull('operation_id')->groupBy('operation_id')
            ->map(fn ($days) => [
                'operation' => $days->first()->operation->name ?? '',
                'abreviation' => $days->first()->operation->abbreviation ?? null,
                'blocs' => $days->map(fn ($d) => $d->bloc->name ?? null)->filter()->unique()->sort()->values(),
                'effectif' => $days->pluck('employee_id')->unique()->count(),
            ])->sortByDesc('effectif')->values();
        $aPreciser = $dayRecords->whereNull('operation_id')->pluck('employee_id')->flip();

        $employees = Employee::where('farm_id', $farmId)->where('is_active', true)->whereNull('site_separe')
            ->when($user->enterprise_id, fn ($q, $id) => $q->where('enterprise_id', $id))
            ->get(['id', 'equipe_id', 'enterprise_id']);
        $equipes = Equipe::with(['chef:id,full_name', 'transportVehicle:id,code'])
            ->where('farm_id', $farmId)->where('is_active', true)->orderBy('name')->get();

        $count = fn ($members) => [
            'effectif' => $members->count(),
            'presents' => $members->filter(fn ($e) => $present->has($e->id))->count(),
            'a_preciser' => $members->filter(fn ($e) => $aPreciser->has($e->id))->count(),
        ];
        $groups = $equipes->map(fn ($equipe) => [
            'id' => $equipe->id, 'name' => $equipe->name, 'chef' => $equipe->chef?->full_name, 'vehicle' => $equipe->transportVehicle?->code,
        ] + $count($employees->where('equipe_id', $equipe->id)))->filter(fn ($g) => $g['effectif'] > 0)->values();
        $sansEquipe = $employees->whereNotIn('equipe_id', $equipes->pluck('id'));
        if ($sansEquipe->isNotEmpty()) {
            $groups->push(['id' => 'none', 'name' => 'Sans équipe', 'chef' => null, 'vehicle' => null] + $count($sansEquipe));
        }

        // The second step, per division: that day, and what's left over the whole period.
        $periodAPreciser = PointageRecord::whereIn('quinzaine_id', $quinzaines->pluck('id'))
            ->where('nature', PointageRecord::NATURE_JOUR)->where('present', true)->whereNull('operation_id')
            ->selectRaw('quinzaine_id, COUNT(*) as n')->groupBy('quinzaine_id')->pluck('n', 'quinzaine_id');
        $divisions = $quinzaines->map(fn ($q) => [
            'quinzaine_id' => $q->id, 'name' => $q->enterprise->name, 'is_closed' => (bool) $q->is_closed,
            'presents' => $dayRecords->where('quinzaine_id', $q->id)->count(),
            'a_preciser' => $dayRecords->where('quinzaine_id', $q->id)->whereNull('operation_id')->count(),
            'a_preciser_periode' => (int) ($periodAPreciser[$q->id] ?? 0),
        ]);

        return Inertia::render('Pointage/Aujourdhui', [
            'operations' => $operations,
            'couts' => $this->coutsDuJour($quinzaines, $date, $farmId, ! $user->enterprise_id),
            'date' => $date,
            'today' => now()->toDateString(),
            'reference' => ($quinzaines->firstWhere('is_closed', false) ?? $quinzaines->first())?->only(['id', 'label', 'start_date', 'end_date']),
            'equipes' => $groups,
            'divisions' => $divisions,
            'totals' => ['effectif' => $employees->count(), 'presents' => $present->count(), 'a_preciser' => $aPreciser->count()],
        ]);
    }

    /**
     * What the day costs (Aujourd'hui): `net` — what its days pay the workers (fixed monthly
     * salaries aren't a day's); `main_oeuvre` — what the farm pays for them, each division as its
     * fiche bills it (an invoiced division's days at its quinzaine's TTC over its net, the way
     * Charges de la ferme shares it, a non-declared one + 4 %, a declared one its net);
     * `transport` — that day's vehicles + the transporter's 10 %, farm-wide, so null for a
     * division-locked user.
     */
    private function coutsDuJour($quinzaines, string $date, int $farmId, bool $avecTransport): array
    {
        $couts = $quinzaines->isEmpty() ? [] : app(CoutFermeService::class)->parQuinzaine($quinzaines);
        $nets = PointageRecord::whereIn('quinzaine_id', $quinzaines->pluck('id'))
            ->where('nature', PointageRecord::NATURE_JOUR)->whereDate('date', $date)
            ->groupBy('quinzaine_id')->selectRaw('quinzaine_id, SUM(net) as net')->pluck('net', 'quinzaine_id');

        $net = 0.0;
        $mainOeuvre = 0.0;
        foreach ($nets as $quinzaineId => $jour) {
            $c = $couts[$quinzaineId];
            $net += (float) $jour;
            $mainOeuvre += (float) $jour * ($c['net'] > 0 ? $c['cout'] / $c['net'] : 1.0);
        }

        $transport = null;
        if ($avecTransport) {
            $jour = Carbon::parse($date);
            $transport = round(collect(app(TransportService::class)->daily($jour, $jour, $farmId)['days'])
                ->sum(fn ($parJour) => $parJour[$date]['cost'] ?? 0) * TransportService::FACTURATION, 2);
        }

        return ['net' => round($net, 2), 'main_oeuvre' => round($mainOeuvre, 2), 'transport' => $transport];
    }

    /**
     * One day's change history for a worker (PointageRecordObserver → pointage_changes), newest
     * first, in words: who, when, and what changed. Fetched by the Grid's day dialog.
     */
    public function historique(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|integer',
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'date' => 'required|date',
        ]);
        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);

        $farmId = $quinzaine->enterprise->farm_id;
        // The worker's day in every quinzaine the user may see for these dates, so a day moved
        // from another division (ChangementDivisionService) keeps its history before the move.
        $visibles = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->when($request->user()->enterprise_id, fn ($q) => $q->where('enterprise_id', $request->user()->enterprise_id))
            ->with('enterprise:id,name')->get()->mapWithKeys(fn ($q) => [$q->id => $q->enterprise->name ?? "#{$q->id}"]);
        $changes = \App\Models\PointageChange::with('user:id,name')
            ->where('employee_id', $validated['employee_id'])->whereIn('quinzaine_id', $visibles->keys())
            ->whereDate('date', $validated['date'])
            ->latest('id')->get();

        $operations = Operation::where('farm_id', $farmId)->get()->mapWithKeys(fn ($o) => [$o->id => $o->abbreviation ?: $o->name]);
        $blocs = Bloc::where('farm_id', $farmId)->pluck('name', 'id');
        $labels = ['quinzaine_id' => 'Division', 'present' => 'Présence', 'operation_id' => 'Opération', 'bloc_id' => 'Bloc', 'hours' => 'H.S', 'quantity' => 'Quantité', 'is_jf' => 'Jour férié', 'net' => 'Net'];
        $show = fn ($field, $value) => match (true) {
            $value === null => '—',
            in_array($field, ['present', 'is_jf'], true) => $value ? 'oui' : 'non',
            $field === 'quinzaine_id' => $visibles[$value] ?? "#{$value}",
            $field === 'operation_id' => $operations[$value] ?? "#{$value}",
            $field === 'bloc_id' => $blocs[$value] ?? "#{$value}",
            $field === 'net' => number_format((float) $value, 2, ',', ' ').' DH',
            default => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'),
        };

        return response()->json($changes->map(function ($change) use ($labels, $show) {
            $avant = $change->avant ?? [];
            $apres = $change->apres ?? [];
            $lignes = [];
            foreach ($labels as $field => $label) {
                if (! array_key_exists($field, $avant) && ! array_key_exists($field, $apres)) {
                    continue;
                }
                $lignes[] = match ($change->action) {
                    'created' => "{$label} : ".$show($field, $apres[$field] ?? null),
                    'deleted' => "{$label} : ".$show($field, $avant[$field] ?? null),
                    default => "{$label} : ".$show($field, $avant[$field] ?? null).' → '.$show($field, $apres[$field] ?? null),
                };
            }

            return [
                'quand' => $change->created_at->format('d/m/Y H:i'),
                'qui' => $change->user?->name ?? 'Système',
                'action' => ['created' => 'Saisi', 'updated' => 'Modifié', 'deleted' => 'Supprimé'][$change->action] ?? $change->action,
                'nature' => $change->nature,
                'lignes' => $lignes,
            ];
        }));
    }

    public function quinzaines(Request $request)
    {
        // Farm first, then the division: the user's own if they're locked to one, else the
        // ?enterprise_id= filter (validated to be in the farm). That filter used to be ignored
        // for a farm_manager, whose page shows it all the same.
        $farmId = $this->scopedFarmId($request);
        $enterpriseId = $this->scopedEnterpriseId($request, $farmId);

        $quinzaines = Quinzaine::with('enterprise')
            ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->when($enterpriseId, fn ($q) => $q->where('enterprise_id', $enterpriseId))
            ->orderByDesc('start_date')
            ->get();

        // Each division's progress in the period: who and how much is pointed, and how many
        // present days still wait for their operation ("à préciser" — closing refuses them).
        $stats = PointageRecord::whereIn('quinzaine_id', $quinzaines->pluck('id'))
            ->selectRaw('quinzaine_id, COUNT(DISTINCT employee_id) as ouvriers, SUM(net) as net')
            ->selectRaw('SUM(CASE WHEN present = ? AND nature = ? THEN 1 ELSE 0 END) as jours', [true, PointageRecord::NATURE_JOUR])
            ->selectRaw('SUM(CASE WHEN present = ? AND nature = ? AND operation_id IS NULL THEN 1 ELSE 0 END) as a_preciser', [true, PointageRecord::NATURE_JOUR])
            ->groupBy('quinzaine_id')
            ->get()->keyBy('quinzaine_id');
        // What each division costs the farm (TTC when invoiced, net + 4% when not declared, net
        // otherwise), and per period with its transport — only on the whole farm's page, since
        // transport isn't per division.
        $couts = app(\App\Services\CoutFermeService::class);
        $parQuinzaine = $couts->parQuinzaine($quinzaines);
        $quinzaines->each(fn ($q) => $q->setAttribute('stats', [
            'ouvriers' => (int) ($stats[$q->id]->ouvriers ?? 0),
            'jours' => (int) ($stats[$q->id]->jours ?? 0),
            'net' => round((float) ($stats[$q->id]->net ?? 0), 2),
            'a_preciser' => (int) ($stats[$q->id]->a_preciser ?? 0),
        ] + array_intersect_key($parQuinzaine[$q->id], array_flip(['fiche', 'ttc', 'marge', 'cout']))));

        // With each period, the interim and transport bills checked against these figures.
        $coutsPeriodes = null;
        if (! $enterpriseId) {
            $coutsPeriodes = $couts->parPeriode($quinzaines, $farmId);
            foreach (app(\App\Services\ControleFactureService::class)->parPeriode($farmId, array_keys($coutsPeriodes), $coutsPeriodes) as $cle => $controle) {
                $coutsPeriodes[$cle]['controles'] = $controle;
            }
        }

        return Inertia::render('Pointage/Quinzaines', [
            'quinzaines' => $quinzaines,
            'enterprises' => $this->selectableEnterprises($request),
            'coutsPeriodes' => $coutsPeriodes,
            'divisionFiltree' => $enterpriseId,
            'aujourdhui' => today()->toDateString(),
        ]);
    }

    public function grid(Request $request, $quinzaineId)
    {
        $user = $request->user();
        $quinzaine = Quinzaine::with('enterprise')->findOrFail($quinzaineId);
        $this->assertQuinzaineInScope($request, $quinzaine);

        $enterpriseId = $quinzaine->enterprise_id;
        $farmId = $quinzaine->enterprise->farm_id;

        // Two ways to pick who appears in the grid:
        //  - division (default): the quinzaine's own enterprise, as always;
        //  - equipe: one chef d'équipe's team — or "none", the workers in no équipe — whatever
        //    their division. This is the farm's first pointage step (the chefs' sheets); each
        //    person is pointed against THEIR OWN division's quinzaine for the same dates, so
        //    payroll/closing stay per division (see the per-employee quinzaine_id below). "toutes"
        //    lists everyone of every division the same way, with whoever has days in the period.
        $mode = $request->query('mode') === 'equipe' ? 'equipe' : 'division';
        $equipeId = $request->query('equipe');
        $equipes = Equipe::with('chef:id,full_name')
            ->where('farm_id', $farmId)->where('is_active', true)
            ->withCount(['employees' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')->get(['id', 'name', 'chef_employee_id']);

        if ($mode === 'equipe') {
            // No (or an unknown) équipe chosen yet → an empty grid that asks the user to pick one.
            $toutes = $equipeId === 'toutes';
            $equipe = in_array($equipeId, ['none', 'toutes'], true) ? null : $equipes->firstWhere('id', (int) $equipeId);
            $employees = ($toutes || $equipeId === 'none' || $equipe)
                ? Employee::with('enterprise')->where('farm_id', $farmId)->whereNull('site_separe')
                    ->when($toutes,
                        // Like the division Grid, whoever has days in the period stays listed.
                        fn ($q) => $q->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', PointageRecord::whereIn('quinzaine_id', Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
                            ->whereDate('start_date', $quinzaine->start_date)->whereDate('end_date', $quinzaine->end_date)->select('id'))->select('employee_id'))),
                        // "Sans équipe" also lists the members of a deactivated équipe, so nobody drops out.
                        fn ($q) => $q->where('is_active', true)->when($equipe, fn ($q) => $q->where('equipe_id', $equipe->id), fn ($q) => $q->where(fn ($q) => $q->whereNull('equipe_id')
                            ->orWhereIn('equipe_id', Equipe::where('farm_id', $farmId)->where('is_active', false)->select('id')))))
                    // An enterprise-scoped user never sees other divisions' people, same as elsewhere.
                    ->when($user->enterprise_id, fn ($q) => $q->where('enterprise_id', $user->enterprise_id))
                    ->orderBy('full_name')->get()
                    // The chef's own line first, like on the paper sheet.
                    ->sortByDesc(fn ($e) => $equipe && $e->id === $equipe->chef_employee_id)->values()
                : new \Illuminate\Database\Eloquent\Collection;
            $sameDates = Quinzaine::whereIn('enterprise_id', $employees->pluck('enterprise_id')->unique())
                ->whereDate('start_date', $quinzaine->start_date)->whereDate('end_date', $quinzaine->end_date)
                ->get()->keyBy('enterprise_id');
        } else {
            $mode = 'division';
            // Plus anyone with days in this quinzaine who has since left the division (or been
            // deactivated): their days stay here, shown read-only (writes require the division).
            $employees = Employee::where(fn ($q) => $q->where('enterprise_id', $enterpriseId)->where('is_active', true))
                ->orWhereIn('id', PointageRecord::where('quinzaine_id', $quinzaine->id)->select('employee_id'))
                ->get();
            // A worker of another site isn't pointed here: not a row, their own table below it. A
            // closed period keeps the ones it closed with, whatever became of them since.
            $sitesFiges = $this->payrollService->sitesFiges($quinzaine);
            [$autresSites, $employees] = $employees->partition(fn ($e) => $sitesFiges === null ? $e->site_separe !== null : isset($sitesFiges[$e->id]));
            $autresSites = $autresSites->map(fn ($e) => isset($sitesFiges[$e->id]) ? $this->payrollService->employeFige($e, $sitesFiges[$e->id]) : $e)->values();
            $employees = $employees->values();
            $sameDates = collect([$enterpriseId => $quinzaine]);
        }
        $employees->each(function ($e) use ($sameDates) {
            $q = $sameDates->get($e->enterprise_id);
            $e->setAttribute('quinzaine_id', $q?->id);
            $e->setAttribute('quinzaine_closed', $q ? (bool) $q->is_closed : true);
            // Only what the Grid shows or prices with: not the worker's RIB, CNSS number, birth
            // date, address or phone, which every Pointage reader would otherwise get in the page.
            $e->setVisible(self::GRID_EMPLOYE);
        });
        $quinzaineIds = $sameDates->pluck('id')->all();
        $operations = Operation::where('farm_id', $quinzaine->enterprise->farm_id)->get();
        $blocs = Bloc::where('farm_id', $quinzaine->enterprise->farm_id)->get();

        // Generate the 15-16 days period
        $period = CarbonPeriod::create($quinzaine->start_date, $quinzaine->end_date);
        $days = [];
        foreach ($period as $date) {
            $days[] = $date->format('Y-m-d');
        }

        // Fetch existing records for this quinzaine, filtering to only those within the date range
        // A fixed monthly salary is a record too (SalaireFixeService) but not a day: it's left out
        // of the day cells and passed apart, for the TOTAL NET column.
        $salairesFixes = PointageRecord::whereIn('quinzaine_id', $quinzaineIds)
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('nature', PointageRecord::NATURE_SALAIRE)
            ->pluck('net', 'employee_id')->map(fn ($net) => (float) $net); // a number, not MySQL's "3500.00"

        // A row shows the days of the quinzaine it is pointed against (the division Grid: this one,
        // moved workers included); the same worker's days in any other division come apart as
        // `ailleurs`, shown read-only — a day there can't be pointed here (presentAilleurs).
        $rowQuinzaine = $employees->mapWithKeys(fn ($e) => [$e->id => $mode === 'division' ? $quinzaine->id : $e->quinzaine_id]);
        $jours = PointageRecord::with('quinzaine.enterprise:id,name', 'operation:id,abbreviation')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('nature', PointageRecord::NATURE_JOUR)
            ->whereDate('date', '>=', $quinzaine->start_date)
            ->whereDate('date', '<=', $quinzaine->end_date)
            ->get()
            ->partition(fn ($r) => $r->quinzaine_id === $rowQuinzaine[$r->employee_id]);
        $records = $jours[0]->each->setRelations([])
            ->groupBy(['employee_id', fn ($item) => $item->date->format('Y-m-d')]);
        $ailleurs = $jours[1]->groupBy('employee_id')->map(fn ($days) => $days->mapWithKeys(fn ($r) => [$r->date->format('Y-m-d') => [
            'division' => $r->quinzaine->enterprise->name ?? '',
            'present' => (bool) $r->present,
            'operation' => $r->operation->abbreviation ?? null,
        ]]));

        return Inertia::render('Pointage/Grid', [
            'quinzaine' => $quinzaine,
            'employees' => $employees,
            'operations' => $operations,
            'blocs' => $blocs,
            'days' => $days,
            'existingRecords' => $records,
            'ailleurs' => $ailleurs,
            'mode' => $mode,
            'equipeId' => $mode === 'equipe' && $equipeId ? (in_array($equipeId, ['none', 'toutes'], true) ? $equipeId : (int) $equipeId) : null,
            'equipes' => $equipes,
            'salairesFixes' => $salairesFixes,
            'autresSites' => ($autresSites ?? collect())->map(fn ($e) => [
                'id' => $e->id, 'site' => $e->site_separe, 'nom' => $e->full_name, 'cin' => $e->cin,
                'salaire' => (float) $e->salaire_mensuel,
                'paye' => PointageRecord::where('employee_id', $e->id)->where('quinzaine_id', $quinzaine->id)->where('nature', PointageRecord::NATURE_SALAIRE)->exists(),
                'ttc' => round($this->payrollService->invoicingSiteSepare($e)['total_ttc'], 2),
            ]),
            // The same dates in the farm's other divisions (only their own for a division-locked
            // user), for the division switcher.
            'divisions' => Quinzaine::with('enterprise:id,name')
                ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
                ->when($user->enterprise_id, fn ($q) => $q->where('enterprise_id', $user->enterprise_id))
                ->whereDate('start_date', $quinzaine->start_date)->whereDate('end_date', $quinzaine->end_date)
                ->get(['id', 'enterprise_id', 'is_closed'])
                ->map(fn ($q) => ['quinzaine_id' => $q->id, 'name' => $q->enterprise->name ?? '', 'is_closed' => (bool) $q->is_closed])
                ->sortBy('name')->values(),
        ]);
    }

    public function updateCell(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'operation_id' => 'nullable|exists:operations,id',
            'bloc_id' => 'nullable|exists:blocs,id',
            'date' => 'required|date',
            'hours' => 'nullable|numeric|min:0',
            'quantity' => 'nullable|numeric|min:0',
            'is_jf' => 'nullable|boolean',
            // Present, operation still to be entered ("à préciser") — the équipe step.
            'present' => 'nullable|boolean',
        ]);
        // An operation without its bloc (or the reverse) used to be dropped silently — the day
        // then became "à préciser", or was deleted when it wasn't present.
        if (filled($validated['operation_id'] ?? null) xor filled($validated['bloc_id'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(filled($validated['operation_id'] ?? null)
                ? ['bloc_id' => "Choisissez le bloc de l'opération."]
                : ['operation_id' => "Choisissez l'opération faite sur ce bloc."]);
        }

        $validated += ['operation_id' => null, 'bloc_id' => null];

        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);

        // employee_id was only checked with exists:employees,id — an employee from a
        // completely different enterprise/farm could otherwise be written into this
        // quinzaine (mismatched data, and a cross-tenant write via an ID the caller
        // isn't actually scoped to).
        $employee = Employee::findOrFail($validated['employee_id']);
        abort_unless($employee->enterprise_id === $quinzaine->enterprise_id, 403);

        // Same reasoning as employee_id above: exists:operations,id / exists:blocs,id only
        // proves the ID exists SOMEWHERE, not that it belongs to this farm — an operation/bloc
        // ID from a different farm would otherwise be writable into this quinzaine's records.
        $farmId = $quinzaine->enterprise->farm_id;
        $operationRecord = null;
        if ($validated['operation_id']) {
            $operationRecord = Operation::findOrFail($validated['operation_id']);
            abort_unless($operationRecord->farm_id === $farmId, 403);
        }
        if ($validated['bloc_id']) {
            $blocRecord = Bloc::findOrFail($validated['bloc_id']);
            abort_unless($blocRecord->farm_id === $farmId, 403);
        }

        if (! $this->dateInQuinzaine($validated['date'], $quinzaine)) {
            return redirect()->back()->withErrors(['date' => 'Cette date est en dehors de la période de la quinzaine.']);
        }

        return $this->writeWhileOpen($quinzaine, fn () => $this->writeCell($validated, $quinzaine, $employee, $operationRecord));
    }

    /**
     * "Tous présents" of the équipe Grid: marks the given workers present that day, operation
     * still to be entered (RepartitionService::markPresent()). Each lands in their own division's
     * quinzaine for the same dates; a division-locked user only reaches their own division.
     */
    public function markPresence(Request $request, RepartitionService $repartition)
    {
        $validated = $request->validate([
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'date' => 'required|date',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'integer',
        ]);

        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);
        if (! $this->dateInQuinzaine($validated['date'], $quinzaine)) {
            return redirect()->back()->withErrors(['date' => 'Cette date est en dehors de la période de la quinzaine.']);
        }

        $employees = Employee::whereIn('id', $validated['employee_ids'])
            ->where('farm_id', $quinzaine->enterprise->farm_id)
            ->where('is_active', true)
            ->when($request->user()->enterprise_id, fn ($q) => $q->where('enterprise_id', $request->user()->enterprise_id))
            ->get();

        [$added, $ailleurs] = $repartition->markPresent($quinzaine, Carbon::parse($validated['date'])->format('Y-m-d'), $employees);

        $redirect = redirect()->back()->with('success', "{$added} ouvrier(s) marqué(s) présent(s).");

        return $ailleurs ? $redirect->withErrors(['date' => 'Déjà présent(s) ce jour-là dans une autre division, non marqué(s) ici : '.implode(', ', $ailleurs).'.']) : $redirect;
    }

    /**
     * Enters a division's operations for one day by headcount ("B1 Irrigation 4") instead of
     * worker by worker; RepartitionService::repartir() assigns the day's "à préciser" workers.
     * From the équipe Grid (employee_ids: the team's workers) it splits that équipe's day across
     * their divisions instead (repartirEquipe()).
     */
    public function repartir(Request $request, RepartitionService $repartition)
    {
        $validated = $request->validate([
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'date' => 'required|date',
            'lignes' => 'required|array|min:1',
            'lignes.*.bloc_id' => 'required|exists:blocs,id',
            'lignes.*.operation_id' => 'required|exists:operations,id',
            'lignes.*.effectif' => 'required|integer|min:0',
            'employee_ids' => 'sometimes|array|min:1',
            'employee_ids.*' => 'integer',
        ]);

        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);
        if (! $this->dateInQuinzaine($validated['date'], $quinzaine)) {
            return redirect()->back()->withErrors(['date' => 'Cette date est en dehors de la période de la quinzaine.']);
        }

        $farmId = $quinzaine->enterprise->farm_id;
        $blocs = Bloc::where('farm_id', $farmId)->whereIn('id', array_column($validated['lignes'], 'bloc_id'))->get()->keyBy('id');
        $operations = Operation::where('farm_id', $farmId)->whereIn('id', array_column($validated['lignes'], 'operation_id'))->get()->keyBy('id');

        $lignes = [];
        foreach ($validated['lignes'] as $ligne) {
            $bloc = $blocs->get($ligne['bloc_id']);
            $operation = $operations->get($ligne['operation_id']);
            abort_unless($bloc && $operation, 403);
            if ($operation->unit_rate) {
                return redirect()->back()->withErrors(['repartition' => "{$operation->name} est payée à la quantité : saisissez-la ouvrier par ouvrier."]);
            }
            $lignes[] = $ligne + ['label' => "{$bloc->name} · {$operation->name}"];
        }

        $date = Carbon::parse($validated['date'])->format('Y-m-d');
        $message = fn ($assigned, $left) => "{$assigned} ouvrier(s) affecté(s)".($left ? ", {$left} encore à préciser." : '.');

        if (isset($validated['employee_ids'])) {
            // The équipe's workers of this farm — and of their own division only, for a
            // division-locked account (same as "tous présents").
            $employeeIds = Employee::whereIn('id', $validated['employee_ids'])
                ->where('farm_id', $farmId)
                ->when($request->user()->enterprise_id, fn ($q) => $q->where('enterprise_id', $request->user()->enterprise_id))
                ->pluck('id');
            [$assigned, $left] = $repartition->repartirEquipe($quinzaine, $date, $employeeIds, $lignes);

            return redirect()->back()->with('success', $message($assigned, $left));
        }

        return $this->writeWhileOpen($quinzaine, function () use ($repartition, $quinzaine, $date, $lignes, $message) {
            [$assigned, $left] = $repartition->repartir($quinzaine, $date, $lignes);

            return redirect()->back()->with('success', $message($assigned, $left));
        });
    }

    /**
     * Records dated outside their quinzaine are invisible in the Grid/summary (both filter to
     * start..end) but still counted by generateSnapshot() and payroll history — pay nobody can
     * see or correct. Only a date inside the period may be written.
     */
    private function dateInQuinzaine(string $date, Quinzaine $quinzaine): bool
    {
        $day = Carbon::parse($date)->startOfDay();

        return $day->betweenIncluded($quinzaine->start_date->copy()->startOfDay(), $quinzaine->end_date->copy()->startOfDay());
    }

    /**
     * Runs a pointage write with the quinzaine row share-locked and is_closed re-read under that
     * lock. EnterpriseController::closeQuinzaine() takes the same row FOR UPDATE, so a close waits
     * for in-flight cell writes and any write arriving after it sees the period closed — before,
     * a save landing mid-close could slip into a "frozen" period after its snapshot was taken.
     * Shared (not exclusive) so concurrent cell writes on the same quinzaine don't serialize.
     */
    private function writeWhileOpen(Quinzaine $quinzaine, \Closure $write)
    {
        return DB::transaction(function () use ($quinzaine, $write) {
            if (Quinzaine::whereKey($quinzaine->id)->sharedLock()->value('is_closed')) {
                return redirect()->back()->withErrors(['date' => 'Cette période est clôturée et ne peut plus être modifiée.']);
            }

            return $write();
        });
    }

    private function writeCell(array $validated, Quinzaine $quinzaine, Employee $employee, ?Operation $operationRecord)
    {
        $hasOperation = $validated['operation_id'] && $validated['bloc_id'];
        $present = $hasOperation || ! empty($validated['present']);

        // Not present, and not a paid holiday either -> plain absence, no pay: delete the
        // record. If is_jf IS set though, this is a public holiday the employee did NOT work —
        // still owed one day's pay, just never the worked+JF double (see PayrollService::
        // calculate()'s $worked param) — so it's saved as a record instead of deleted.
        if (! $present && empty($validated['is_jf'])) {
            PointageRecord::where('employee_id', $validated['employee_id'])
                ->where('quinzaine_id', $validated['quinzaine_id'])
                ->where('nature', PointageRecord::NATURE_JOUR)
                ->whereDate('date', $validated['date'])
                ->get()->each->delete(); // one by one: each deletion goes to the change history

            return redirect()->back();
        }

        if ($present && $ailleurs = app(RepartitionService::class)->presentAilleurs($employee->id, $validated['date'], $quinzaine->id)) {
            return redirect()->back()->withErrors(['date' => app(RepartitionService::class)->messageAilleurs($ailleurs, $employee->full_name)]);
        }

        $identity = [
            'employee_id' => $validated['employee_id'],
            'quinzaine_id' => $validated['quinzaine_id'],
            'date' => Carbon::parse($validated['date'])->format('Y-m-d'),
        ];

        // No operation: either present with the operation still "à préciser" (paid as a worked
        // day — the operation doesn't change a day's pay — H.S./J.F. included), or the unworked
        // paid holiday (one NET/J, never anything else).
        if (! $hasOperation) {
            $hs = $present ? ($validated['hours'] ?? 0) : 0;
            $isJf = $present ? (bool) ($validated['is_jf'] ?? false) : true;
            $calc = $this->payrollService->calculate(
                $quinzaine->enterprise->contract_type,
                $quinzaine->enterprise->default_brut_rate,
                $hs,
                $employee->complement,
                $isJf,
                $quinzaine->enterprise->invoiced_to_client,
                $present
            );

            $this->upsertPointageRecord($identity, [
                'present' => $present,
                'operation_id' => null,
                'bloc_id' => null,
                'hours' => $hs,
                'quantity' => null,
                'is_jf' => $isJf,
                'rate' => $quinzaine->enterprise->default_brut_rate,
                'brut' => $calc['brut'],
                'net' => $calc['total_net'],
            ]);

            return redirect()->back();
        }

        $operation = $operationRecord;
        $quantity = $validated['quantity'] ?? null;

        if ($operation->unit_rate && $quantity > 0) {
            // Piece-rate: pay = quantity * the operation's own rate, independent of the
            // enterprise's rate/employee's complement — no HS/JF concept for piece-rate work.
            $this->upsertPointageRecord($identity, [
                'present' => true,
                'operation_id' => $validated['operation_id'],
                'bloc_id' => $validated['bloc_id'],
                'hours' => 0,
                'quantity' => $quantity,
                'is_jf' => false,
                'rate' => $operation->unit_rate,
                'brut' => $operation->unit_rate,
                'net' => $quantity * $operation->unit_rate,
            ]);

            return redirect()->back();
        }

        $hs = $validated['hours'] ?? 0;
        $isJf = $validated['is_jf'] ?? false;

        $calc = $this->payrollService->calculate(
            $quinzaine->enterprise->contract_type,
            $quinzaine->enterprise->default_brut_rate,
            $hs,
            $employee->complement,
            $isJf,
            $quinzaine->enterprise->invoiced_to_client
        );

        $this->upsertPointageRecord($identity, [
            'present' => true,
            'operation_id' => $validated['operation_id'],
            'bloc_id' => $validated['bloc_id'],
            'hours' => $hs,
            'quantity' => null,
            'is_jf' => $isJf,
            'rate' => $quinzaine->enterprise->default_brut_rate,
            'brut' => $calc['brut'],
            'net' => $calc['total_net'],
        ]);

        return back();
    }

    /**
     * Single point of write for one employee/quinzaine/date cell — replaces the old
     * delete-then-create pattern, which was two separate non-atomic statements. A double
     * submission of the same save (e.g. a double-click on "Enregistrer") could have its two
     * requests interleave between those statements and each end up inserting its own row for
     * the same day instead of the second cleanly replacing the first — confirmed as the exact
     * cause of a real duplicate-record bug (two 2QZ Août 2026 employees each had an extra
     * `pointage_records` row for the same date, double-counting that day's net). Look-up-then-
     * write closes almost all of that window; the unique index on
     * (employee_id, quinzaine_id, date) is the real backstop — it turns the rare remaining race
     * into a caught constraint violation instead of a silent duplicate, so the catch below just
     * retries as a plain update.
     *
     * The look-up uses whereDate(), not updateOrCreate()'s plain `date = 'Y-m-d'`: Eloquent's
     * date cast stores 'Y-m-d 00:00:00', which a string compare (SQLite) never matches — the
     * create then hit the unique index and the fallback update matched nothing, silently
     * dropping the edit. Same reasoning as PointageScanController::sync()'s own look-up.
     */
    private function upsertPointageRecord(array $identity, array $values): void
    {
        // Every write through here is a manual Grid entry: clearing scan_uuid marks the record
        // as hand-entered, which PointageScanController::sync() then never overwrites (a scan
        // would otherwise reset the H.S./JF typed in here).
        $values['scan_uuid'] = null;

        $existing = fn () => PointageRecord::where('employee_id', $identity['employee_id'])
            ->where('quinzaine_id', $identity['quinzaine_id'])
            ->where('nature', PointageRecord::NATURE_JOUR)
            ->whereDate('date', $identity['date']);

        try {
            DB::transaction(function () use ($existing, $identity, $values) {
                $record = $existing()->first();
                // The day keeps the vehicle it was first entered with (TransportService): moving
                // the worker to another équipe later doesn't move this day to the new vehicle.
                if (! $record || $record->transport_vehicle_id === null) {
                    $values['transport_vehicle_id'] = $this->transportService->riderVehicleId($identity['employee_id']);
                }
                $record ? $record->update($values) : PointageRecord::create($identity + $values);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            $existing()->update($values);
        }
    }

    /**
     * "Coller sur les jours restants" — applies one already-entered day's Operation+Bloc+H.S. to
     * several other dates for the same employee in a single request, for the common case of an
     * ouvrier doing the same job (and clocking the same overtime) every day of the quinzaine.
     * Deliberately narrower than updateCell(): no piece-rate (a copied quantity would be
     * meaningless — each day's quantity is real work, not something to duplicate), no JF — that
     * still goes through the single-cell modal so it's entered deliberately, not accidentally
     * propagated. Also supports clearing days when operation_id and bloc_id are null.
     */
    public function updateCellBulk(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'operation_id' => 'nullable|exists:operations,id',
            'bloc_id' => 'nullable|exists:blocs,id',
            'dates' => 'required|array|min:1',
            'dates.*' => 'date',
            'hours' => 'nullable|numeric|min:0',
            'is_jf' => 'nullable|boolean',
            // No operation + present: the days are pasted as "P" (present, operation à préciser).
            'present' => 'nullable|boolean',
        ]);

        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);

        $employee = Employee::findOrFail($validated['employee_id']);
        abort_unless($employee->enterprise_id === $quinzaine->enterprise_id, 403);

        // Same reasoning as updateCell(): exists:operations,id / exists:blocs,id only proves
        // the ID exists somewhere, not that it belongs to this farm.
        $farmId = $quinzaine->enterprise->farm_id;
        if ($validated['operation_id']) {
            abort_unless(Operation::where('id', $validated['operation_id'])->where('farm_id', $farmId)->exists(), 403);
        }
        if ($validated['bloc_id']) {
            abort_unless(Bloc::where('id', $validated['bloc_id'])->where('farm_id', $farmId)->exists(), 403);
        }

        foreach ($validated['dates'] as $date) {
            if (! $this->dateInQuinzaine($date, $quinzaine)) {
                return redirect()->back()->withErrors(['date' => 'Cette date est en dehors de la période de la quinzaine.']);
            }
        }

        return $this->writeWhileOpen($quinzaine, fn () => $this->writeCellBulk($validated, $quinzaine, $employee));
    }

    private function writeCellBulk(array $validated, Quinzaine $quinzaine, Employee $employee)
    {
        $presentSeulement = (! $validated['operation_id'] || ! $validated['bloc_id']) && ! empty($validated['present']);

        // No operation and not "present": a clear — delete all records for the dates
        if ((! $validated['operation_id'] || ! $validated['bloc_id']) && ! $presentSeulement) {
            foreach ($validated['dates'] as $date) {
                PointageRecord::where('employee_id', $employee->id)
                    ->where('quinzaine_id', $quinzaine->id)
                    ->where('nature', PointageRecord::NATURE_JOUR)
                    ->whereDate('date', Carbon::parse($date)->format('Y-m-d'))
                    ->get()->each->delete(); // one by one, for the change history
            }

            return back();
        }

        if (! $presentSeulement) {
            $operation = Operation::find($validated['operation_id']);
            if ($operation->unit_rate) {
                return redirect()->back()->withErrors(['date' => 'Impossible de coller une opération à la quantité sur plusieurs jours — chaque jour a sa propre quantité.']);
            }
        }

        // All or nothing: a day already present in another division stops the whole paste.
        $repartition = app(RepartitionService::class);
        foreach ($validated['dates'] as $date) {
            if ($ailleurs = $repartition->presentAilleurs($employee->id, Carbon::parse($date)->format('Y-m-d'), $quinzaine->id)) {
                return redirect()->back()->withErrors(['date' => $repartition->messageAilleurs($ailleurs, $employee->full_name)]);
            }
        }

        $hs = $presentSeulement ? 0 : ($validated['hours'] ?? 0);

        $calc = $this->payrollService->calculate(
            $quinzaine->enterprise->contract_type,
            $quinzaine->enterprise->default_brut_rate,
            $hs,
            $employee->complement,
            false,
            $quinzaine->enterprise->invoiced_to_client
        );

        foreach ($validated['dates'] as $date) {
            $this->upsertPointageRecord(
                [
                    'employee_id' => $employee->id,
                    'quinzaine_id' => $quinzaine->id,
                    'date' => Carbon::parse($date)->format('Y-m-d'),
                ],
                [
                    'present' => true,
                    'operation_id' => $presentSeulement ? null : $validated['operation_id'],
                    'bloc_id' => $presentSeulement ? null : $validated['bloc_id'],
                    'hours' => $hs,
                    'quantity' => null,
                    'is_jf' => false,
                    'rate' => $quinzaine->enterprise->default_brut_rate,
                    'brut' => $calc['brut'],
                    'net' => $calc['total_net'],
                ]
            );
        }

        return redirect()->back();
    }

    /**
     * "Jour férié" on a Grid day header: marks the holiday for every open division of the farm
     * covering that date (only the user's own division if they're locked to one). Who is owed
     * what is JourFerieService's business; the result per division is flashed back for the
     * Grid's summary modal.
     */
    public function markJourFerie(Request $request, JourFerieService $jourFerie)
    {
        return $this->applyJourFerie($request, fn ($farmId, $enterpriseId, $date) => $jourFerie->mark($farmId, $enterpriseId, $date), 'mark');
    }

    public function unmarkJourFerie(Request $request, JourFerieService $jourFerie)
    {
        return $this->applyJourFerie($request, fn ($farmId, $enterpriseId, $date) => $jourFerie->unmark($farmId, $enterpriseId, $date), 'unmark');
    }

    private function applyJourFerie(Request $request, \Closure $apply, string $action)
    {
        $validated = $request->validate([
            'quinzaine_id' => 'required|exists:quinzaines,id',
            'date' => 'required|date',
        ]);

        $quinzaine = Quinzaine::with('enterprise')->findOrFail($validated['quinzaine_id']);
        $this->assertQuinzaineInScope($request, $quinzaine);

        if ($quinzaine->is_closed) {
            return redirect()->back()->withErrors(['date' => 'Cette période est clôturée et ne peut plus être modifiée.']);
        }
        if (! $this->dateInQuinzaine($validated['date'], $quinzaine)) {
            return redirect()->back()->withErrors(['date' => 'Cette date est en dehors de la période de la quinzaine.']);
        }

        $date = Carbon::parse($validated['date']);
        $divisions = $apply($quinzaine->enterprise->farm_id, $request->user()->enterprise_id, $date);

        return redirect()->back()->with('jourFerie', [
            'action' => $action,
            'date' => $date->toDateString(),
            'divisions' => $divisions,
        ]);
    }

    public function summary(Request $request, $quinzaineId)
    {
        $quinzaine = Quinzaine::with('enterprise')->findOrFail($quinzaineId);
        $this->assertQuinzaineInScope($request, $quinzaine);
        $request->validate(['employee_ids' => 'sometimes|array', 'employee_ids.*' => 'integer', 'toutes' => 'sometimes|boolean']);

        // The équipe Grid (employee_ids: its workers) sums those workers across their divisions'
        // quinzaines for the same dates, like its rows — not the reference division. "toutes":
        // every worker of the Grid's all-divisions view (too many to send in a URL).
        $quinzaineIds = [$quinzaine->id];
        $employeeIds = null;
        if ($request->filled('employee_ids') || $request->boolean('toutes')) {
            $quinzaineIds = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $quinzaine->enterprise->farm_id))
                ->when($request->user()->enterprise_id, fn ($q) => $q->where('enterprise_id', $request->user()->enterprise_id))
                ->whereDate('start_date', $quinzaine->start_date)->whereDate('end_date', $quinzaine->end_date)
                ->pluck('id')->all();
            $employeeIds = $request->boolean('toutes')
                ? Employee::where('farm_id', $quinzaine->enterprise->farm_id)->whereNull('site_separe')->pluck('id')->all()
                : $request->input('employee_ids');
        }

        // Inner-joining operations/blocs would silently drop paid-holiday records that have no
        // operation/bloc (see PointageController::updateCell()) from dailyTotals — left join so
        // their net still counts toward the total, they just can't be placed in the matrix below.
        $records = PointageRecord::whereIn('quinzaine_id', $quinzaineIds)
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('pointage_records.employee_id', $employeeIds))
            ->leftJoin('operations', 'pointage_records.operation_id', '=', 'operations.id')
            ->leftJoin('blocs', 'pointage_records.bloc_id', '=', 'blocs.id')
            ->join('employees', 'pointage_records.employee_id', '=', 'employees.id')
            ->select(
                'pointage_records.*',
                'operations.name as op_name',
                'blocs.name as bloc_name',
                'employees.complement'
            )
            ->get();

        $allBlocs = Bloc::where('farm_id', $quinzaine->enterprise->farm_id)->pluck('name')->toArray();
        $allOps = Operation::where('farm_id', $quinzaine->enterprise->farm_id)->pluck('name')->toArray();

        // Generate date range
        $period = \Carbon\CarbonPeriod::create($quinzaine->start_date, $quinzaine->end_date);
        $days = [];
        foreach ($period as $date) {
            $days[] = $date->format('Y-m-d');
        }

        $blocMatrices = [];
        foreach ($allBlocs as $bloc) {
            $blocMatrices[$bloc] = [];
            foreach ($allOps as $op) {
                $blocMatrices[$bloc][$op] = [];
                foreach ($days as $day) {
                    $blocMatrices[$bloc][$op][$day] = 0;
                }
            }
        }

        $dailyTotals = array_fill_keys($days, 0);
        $salaires = 0.0;

        foreach ($records as $record) {
            // A fixed monthly salary isn't a day's pay: it's added to the total, not to its day.
            if ($record->nature === PointageRecord::NATURE_SALAIRE) {
                $salaires += (float) $record->net;

                continue;
            }

            // Skip records that fall outside the current date range (e.g., after editing quinzaine dates)
            $dateKey = $record->date->format('Y-m-d');
            if (! in_array($dateKey, $days)) {
                continue;
            }

            // Read the record's own stored net directly rather than recomputing via
            // calculate() — piece-rate records (quantity set) were computed from the
            // Operation's unit_rate, not the enterprise's rate/employee's complement, so
            // recomputing here would silently show the wrong total for them.
            // A record with no operation/bloc (unworked paid holiday) has nowhere to sit in the
            // matrix, but its net must still count toward the day's total.
            if ($record->bloc_name !== null && $record->op_name !== null) {
                $blocMatrices[$record->bloc_name][$record->op_name][$dateKey] += $record->net;
            }
            $dailyTotals[$dateKey] += $record->net;
        }

        return response()->json([
            'bloc_matrices' => $blocMatrices,
            'blocs' => $allBlocs,
            'operations' => $allOps,
            'days' => $days,
            'daily_totals' => $dailyTotals,
            'salaires' => round($salaires, 2),
        ]);
    }
}
