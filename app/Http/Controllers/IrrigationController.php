<?php

namespace App\Http\Controllers;

use App\Exports\IrrigationExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Farm;
use App\Models\JournalIrrigation;
use App\Models\OrdreTraitement;
use App\Models\PointageRecord;
use App\Models\Sector;
use App\Services\IrrigationService;
use App\Services\OrdreTraitementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The daily irrigation sheet: written by the irrigators (Irrigation saisie: today's and
 * yesterday's only) and the technicien (Technique saisie: any day, and deleting), read by both
 * and by whoever consults Technique. The routes let in either domain (EnsureDomainAccess); the
 * day limit is checked here.
 */
class IrrigationController extends Controller
{
    public function index(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        $filters = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        $journaux = JournalIrrigation::with(['secteurs.sector.bloc', 'irrigateurs:id,full_name', 'saisiPar:id,name'])
            ->where('farm_id', $farmId)
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->orderByDesc('date')
            ->paginate(31)
            ->withQueryString();

        // Fertigation orders done on the days listed: they go with that day's water.
        $dates = $journaux->getCollection()->pluck('date')->map->toDateString()->push(now()->toDateString());
        $fertigations = OrdreTraitement::with(['bloc:id,name', 'secteurs:id,name'])
            ->where('farm_id', $farmId)->where('type', 'fertigation')->where('statut', 'execute')
            ->whereBetween('date_execution', [$dates->min(), $dates->max()])
            ->get()
            ->map(fn ($o) => ['date' => $o->date_execution->toDateString(), 'numero' => OrdreTraitementService::numero($o), 'zone' => OrdreTraitementService::zone($o), 'bloc_id' => $o->bloc_id]);

        $user = $request->user();
        $journaux->through(fn (JournalIrrigation $j) => $this->presenter($j, $user));

        return Inertia::render('Technique/Irrigation/Index', [
            'journaux' => $journaux,
            'filters' => (object) array_filter($filters),
            'blocs' => Bloc::where('farm_id', $farmId)->orderBy('name')->get(['id', 'name', 'area_ha']),
            'secteurs' => Sector::whereHas('bloc', fn ($q) => $q->where('farm_id', $farmId))->orderBy('name')->get(['id', 'name', 'bloc_id', 'area_ha']),
            'employees' => $this->employes($farmId),
            'fertigations' => $fertigations->values(),
            'today' => now()->toDateString(),
            'dateMin' => $this->toutModifier($request) ? null : now()->subDays(IrrigationService::JOURS_MODIFIABLES - 1)->toDateString(),
            'compteurDuJour' => IrrigationService::compteurPrecedent($farmId, now()),
            'feuilleDuJour' => JournalIrrigation::where('farm_id', $farmId)->whereDate('date', now()->toDateString())->value('id'),
        ]);
    }

    /** The meter's reading to start a sheet of $date from (JSON, the form asks it on a date change). */
    public function compteur(Request $request)
    {
        $validated = $request->validate(['date' => 'required|date']);
        $farmId = $this->scopedFarmId($request);

        return response()->json([
            'compteur' => IrrigationService::compteurPrecedent($farmId, $validated['date']),
            'existe' => JournalIrrigation::where('farm_id', $farmId)->whereDate('date', $validated['date'])->value('id'),
        ]);
    }

    public function store(Request $request)
    {
        $farmId = $this->resolveWriteFarmId($request);
        [$attributs, $lignes, $irrigateurs] = $this->valider($request, $farmId);

        if (JournalIrrigation::where('farm_id', $farmId)->whereDate('date', $attributs['date'])->exists()) {
            throw ValidationException::withMessages(['date' => 'La feuille du '.Carbon::parse($attributs['date'])->format('d/m/Y').' existe déjà : modifiez-la.']);
        }

        DB::transaction(function () use ($farmId, $attributs, $lignes, $irrigateurs, $request) {
            $journal = JournalIrrigation::create($attributs + ['farm_id' => $farmId, 'saisi_par' => $request->user()->id]);
            $journal->secteurs()->createMany($lignes);
            $journal->irrigateurs()->sync($irrigateurs);
        });

        return redirect()->back()->with('success', 'Feuille d\'irrigation du '.Carbon::parse($attributs['date'])->format('d/m/Y').' enregistrée.');
    }

    public function update(Request $request, JournalIrrigation $journal)
    {
        $this->assertFarmScope($request, $journal->farm_id);
        $this->assertModifiable($request, $journal->date);
        [$attributs, $lignes, $irrigateurs] = $this->valider($request, $journal->farm_id);

        if (JournalIrrigation::where('farm_id', $journal->farm_id)->whereDate('date', $attributs['date'])->whereKeyNot($journal->id)->exists()) {
            throw ValidationException::withMessages(['date' => 'Une autre feuille existe déjà pour le '.Carbon::parse($attributs['date'])->format('d/m/Y').'.']);
        }

        DB::transaction(function () use ($journal, $attributs, $lignes, $irrigateurs, $request) {
            $journal->update($attributs + ['saisi_par' => $request->user()->id]);
            $journal->secteurs()->delete();
            $journal->secteurs()->createMany($lignes);
            $journal->irrigateurs()->sync($irrigateurs);
        });

        return redirect()->back()->with('success', 'Feuille d\'irrigation du '.Carbon::parse($attributs['date'])->format('d/m/Y').' modifiée.');
    }

    /** The technicien only (the route sits in access.domain:technique). */
    public function destroy(Request $request, JournalIrrigation $journal)
    {
        $this->assertFarmScope($request, $journal->farm_id);
        $date = $journal->date->format('d/m/Y');
        $journal->delete();

        return redirect()->back()->with('success', "Feuille d'irrigation du {$date} supprimée.");
    }

    public function rapport(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        [$from, $to, $blocId] = $this->periode($request, $farmId);

        return Inertia::render('Technique/Irrigation/Rapport', [
            'rapport' => IrrigationService::rapport($farmId, $from, $to, $blocId),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'bloc_id' => $blocId],
            'blocs' => Bloc::where('farm_id', $farmId)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function export(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        [$from, $to, $blocId] = $this->periode($request, $farmId);
        $journaux = JournalIrrigation::with(['secteurs.sector.bloc', 'irrigateurs:id,full_name'])
            ->where('farm_id', $farmId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')->get();

        return Excel::download(
            new IrrigationExport(IrrigationService::rapport($farmId, $from, $to, $blocId), $journaux, $from, $to, Farm::find($farmId)?->name, $blocId ? Bloc::find($blocId)?->name : null),
            'Irrigation '.$from->format('dmY').'-'.$to->format('dmY').'.xlsx'
        );
    }

    /** The period asked (default: this month so far) and the bloc, checked against the farm. */
    private function periode(Request $request, int $farmId): array
    {
        $v = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'bloc_id' => 'nullable|integer']);
        if (! empty($v['bloc_id'])) {
            abort_unless(Bloc::where('farm_id', $farmId)->whereKey($v['bloc_id'])->exists(), 403);
        }

        return [
            Carbon::parse($v['from'] ?? now()->startOfMonth())->startOfDay(),
            Carbon::parse($v['to'] ?? now())->startOfDay(),
            ! empty($v['bloc_id']) ? (int) $v['bloc_id'] : null,
        ];
    }

    private function toutModifier(Request $request): bool
    {
        return $request->user()->peutSaisir('technique');
    }

    /** An irrigator writes today's and yesterday's sheets only. */
    private function assertModifiable(Request $request, Carbon|string $date): void
    {
        if ($this->toutModifier($request)) {
            return;
        }
        $limite = now()->subDays(IrrigationService::JOURS_MODIFIABLES - 1)->startOfDay();
        if (Carbon::parse($date)->startOfDay()->lt($limite)) {
            throw ValidationException::withMessages(['date' => 'Seules les feuilles d\'aujourd\'hui et d\'hier se modifient ici : demandez au technicien.']);
        }
    }

    private function presenter(JournalIrrigation $j, $user): array
    {
        $limite = now()->subDays(IrrigationService::JOURS_MODIFIABLES - 1)->startOfDay();
        $precedent = IrrigationService::compteurPrecedent($j->farm_id, $j->date);

        return [
            'id' => $j->id,
            'date' => $j->date->toDateString(),
            'compteur_debut' => $j->compteur_debut !== null ? (float) $j->compteur_debut : null,
            'compteur_fin' => $j->compteur_fin !== null ? (float) $j->compteur_fin : null,
            'volume_m3' => $j->volume_m3 !== null ? (float) $j->volume_m3 : null,
            // The meter doesn't start where the day before ended: water unaccounted for, or a typo.
            'ecart_compteur' => $precedent !== null && $j->compteur_debut !== null ? round((float) $j->compteur_debut - $precedent, 2) : null,
            'pluie_mm' => $j->pluie_mm !== null ? (float) $j->pluie_mm : null,
            't_min' => $j->t_min !== null ? (float) $j->t_min : null,
            't_max' => $j->t_max !== null ? (float) $j->t_max : null,
            'observations' => $j->observations,
            'irrigateurs' => $j->irrigateurs->map(fn ($e) => ['id' => $e->id, 'full_name' => $e->full_name])->values(),
            'secteurs' => $j->secteurs->sortBy(fn ($l) => ($l->sector?->bloc?->name ?? '').'|'.($l->sector?->name ?? ''), SORT_NATURAL)->map(fn ($l) => [
                'sector_id' => $l->sector_id,
                'secteur' => $l->sector?->name,
                'bloc_id' => $l->sector?->bloc_id,
                'bloc' => $l->sector?->bloc?->name,
                'heures' => (float) $l->heures,
                'volume_m3' => $l->volume_m3 !== null ? (float) $l->volume_m3 : null,
                'volume_saisi' => $l->volume_saisi,
            ])->values(),
            'heures' => round((float) $j->secteurs->sum('heures'), 2),
            'saisi_par' => $j->saisiPar?->name,
            'modifiable' => $user->peutSaisir('technique') || ($user->peutSaisir('irrigation') && $j->date->gte($limite)),
        ];
    }

    /**
     * The farm's active workers; the irrigators first: whoever was on a sheet, or pointed on an
     * irrigation operation, in the last 60 days.
     */
    private function employes(int $farmId)
    {
        $depuis = now()->subDays(60)->toDateString();
        $irrigateurs = DB::table('journal_irrigation_irrigateurs')
            ->join('journaux_irrigation', 'journaux_irrigation.id', '=', 'journal_irrigation_irrigateurs.journal_irrigation_id')
            ->where('journaux_irrigation.farm_id', $farmId)->where('journaux_irrigation.date', '>=', $depuis)
            ->pluck('employee_id')
            ->merge(PointageRecord::where('date', '>=', $depuis)->where('present', true)
                ->whereHas('operation', fn ($q) => $q->where('farm_id', $farmId)->where('name', 'like', '%irrigation%'))
                ->distinct()->pluck('employee_id'))
            ->unique()->flip();

        return Employee::where('is_active', true)->whereNull('site_separe')
            ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->orderBy('full_name')
            ->get(['id', 'full_name'])
            ->map(fn ($e) => ['id' => $e->id, 'full_name' => $e->full_name, 'irrigateur' => $irrigateurs->has($e->id)])
            ->sortBy(fn ($e) => ($e['irrigateur'] ? '0' : '1').$e['full_name'])
            ->values();
    }

    /** The sheet's fields, its secteur lines with their m³ split, and its irrigators, checked against the farm. */
    private function valider(Request $request, int $farmId): array
    {
        $v = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'compteur_debut' => 'nullable|numeric|min:0|required_with:compteur_fin',
            'compteur_fin' => 'nullable|numeric|min:0|required_with:compteur_debut',
            'pluie_mm' => 'nullable|numeric|min:0|max:500',
            't_min' => 'nullable|numeric|min:-20|max:60',
            't_max' => 'nullable|numeric|min:-20|max:60',
            'observations' => 'nullable|string|max:2000',
            'irrigateurs' => 'nullable|array',
            'irrigateurs.*' => 'integer',
            'secteurs' => 'nullable|array|max:100',
            'secteurs.*.sector_id' => 'required|integer|distinct',
            'secteurs.*.heures' => 'required|numeric|gt:0|max:24',
            'secteurs.*.volume_m3' => 'nullable|numeric|min:0',
        ], [
            'date.before_or_equal' => 'Une feuille ne se remplit pas à l\'avance.',
            'compteur_debut.required_with' => 'Relevé de début ?',
            'compteur_fin.required_with' => 'Relevé de fin ?',
            'secteurs.*.sector_id.distinct' => 'Ce secteur est déjà dans la feuille.',
            'secteurs.*.heures.required' => 'Heures ?',
            'secteurs.*.heures.gt' => 'Heures ?',
            'secteurs.*.heures.max' => '24 h au plus.',
        ]);
        $this->assertModifiable($request, $v['date']);

        if (isset($v['compteur_debut'], $v['compteur_fin']) && (float) $v['compteur_fin'] < (float) $v['compteur_debut']) {
            throw ValidationException::withMessages(['compteur_fin' => 'Le relevé de fin est plus petit que celui du début.']);
        }
        if (isset($v['t_min'], $v['t_max']) && (float) $v['t_max'] < (float) $v['t_min']) {
            throw ValidationException::withMessages(['t_max' => 'La température max est plus basse que la min.']);
        }

        $lignes = $v['secteurs'] ?? [];
        $secteurs = Sector::whereHas('bloc', fn ($q) => $q->where('farm_id', $farmId))->whereIn('id', collect($lignes)->pluck('sector_id'))->get()->keyBy('id');
        abort_unless($secteurs->count() === count($lignes), 403);
        $irrigateurs = array_values(array_unique($v['irrigateurs'] ?? []));
        abort_unless(Employee::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))->whereIn('id', $irrigateurs)->count() === count($irrigateurs), 403);

        $volume = isset($v['compteur_debut']) ? round((float) $v['compteur_fin'] - (float) $v['compteur_debut'], 2) : null;
        if ($volume > 0 && empty($lignes)) {
            throw ValidationException::withMessages(['secteurs' => 'Le compteur a tourné : indiquez les secteurs arrosés.']);
        }
        if (empty($lignes) && $volume === null && ! isset($v['pluie_mm']) && ! isset($v['t_min']) && ! isset($v['t_max'])) {
            throw ValidationException::withMessages(['secteurs' => 'Feuille vide : indiquez les secteurs arrosés, ou au moins la météo du jour.']);
        }

        $lignes = IrrigationService::repartir($volume, $lignes, $secteurs->map(fn ($s) => $s->area_ha !== null ? (float) $s->area_ha : null));

        return [[
            'date' => $v['date'],
            'compteur_debut' => $v['compteur_debut'] ?? null,
            'compteur_fin' => $v['compteur_fin'] ?? null,
            'volume_m3' => $volume,
            'pluie_mm' => $v['pluie_mm'] ?? null,
            't_min' => $v['t_min'] ?? null,
            't_max' => $v['t_max'] ?? null,
            'observations' => $v['observations'] ?? null,
        ], $lignes, $irrigateurs];
    }
}
