<?php

namespace App\Http\Controllers;

use App\Exports\ChargesFermeExport;
use App\Models\Farm;
use App\Models\PointageRecord;
use App\Services\ChargesFermeService;
use App\Services\StockReportPeriod;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Charges de la ferme (ChargesFermeService): every charge of a period, the farm's and each
 * bloc's. It reads Pointage and Stock together, so it needs consultation on both (the
 * responsable, a super_admin), and it's farm-wide: not for a division-locked account.
 */
class ChargesFermeController extends Controller
{
    public function __construct(private ChargesFermeService $charges) {}

    private function farmId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user->peutConsulter('pointage') && $user->peutConsulter('stock'), 403);
        abort_if($user->enterprise_id, 403);

        return $this->scopedFarmId($request);
    }

    /** The period, its dates (a whole history from the first pay period), the one before, and the options. */
    private function parametres(Request $request, int $farmId): array
    {
        $validated = $request->validate([
            'bloc_id' => ['nullable', Rule::exists('blocs', 'id')->where('farm_id', $farmId)],
            'exclure' => 'nullable|string|max:500',
            'communs' => 'nullable|in:0,1',
            'cle' => ['nullable', Rule::in(array_keys(ChargesFermeService::CLES))],
        ]);
        $periode = StockReportPeriod::fromInput($request->only('periode', 'mois', 'quinzaine', 'campagne', 'from', 'to'), Farm::find($farmId)?->campagne_debut_mois ?? 9);

        $premier = PointageRecord::whereHas('quinzaine.enterprise', fn ($q) => $q->where('farm_id', $farmId))->min('date');
        $from = $periode->from ?? ($premier ? Carbon::parse($premier) : today()->startOfYear());
        $to = $periode->to ?? today();
        $precedente = match ($periode->periode) {
            'mois' => [$from->copy()->subMonthNoOverflow()->startOfMonth(), $from->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'quinzaine' => $from->day === 1
                ? [$from->copy()->subMonthNoOverflow()->day(16), $from->copy()->subDay()]
                : [$from->copy()->day(1), $from->copy()->day(15)],
            'campagne' => [$from->copy()->subYear(), $from->copy()->subDay()],
            default => null,
        };

        return [$periode, $from, $to, array_filter([
            // Nothing said: investments are left out, not being an operating charge.
            'exclure' => $request->has('exclure')
                ? array_values(array_intersect(explode(',', (string) ($validated['exclure'] ?? '')), array_keys(ChargesFermeService::COMPOSANTS)))
                : ChargesFermeService::EXCLUS_PAR_DEFAUT,
            'bloc_id' => isset($validated['bloc_id']) ? (int) $validated['bloc_id'] : null,
            'communs' => ($validated['communs'] ?? '1') === '1',
            'cle' => $validated['cle'] ?? 'surface',
            'precedente' => $precedente,
        ], fn ($v) => $v !== null)];
    }

    public function index(Request $request)
    {
        $farmId = $this->farmId($request);
        [$periode, $from, $to, $options] = $this->parametres($request, $farmId);

        return Inertia::render('Admin/ChargesFerme', [
            'donnees' => $this->charges->calculer($farmId, $from, $to, $options),
            'period' => $periode->toArray(),
            'blocs' => $this->charges->blocs($farmId)->values(),
            'groupes' => ChargesFermeService::GROUPES,
            'cles' => ChargesFermeService::CLES,
        ]);
    }

    public function export(Request $request)
    {
        $farmId = $this->farmId($request);
        [$periode, $from, $to, $options] = $this->parametres($request, $farmId);
        $donnees = $this->charges->calculer($farmId, $from, $to, $options);
        $bloc = isset($options['bloc_id']) ? $this->charges->blocs($farmId)->firstWhere('id', $options['bloc_id'])['name'] : null;
        $contexte = array_filter([
            'Ferme' => Farm::find($farmId)?->name,
            'Période' => $periode->label,
            'Bloc' => $bloc,
            'Charges communes' => $options['communs'] ? 'réparties selon '.ChargesFermeService::CLES[$options['cle']] : 'non réparties',
            'Exclues' => $options['exclure'] ? collect($options['exclure'])->map(fn ($c) => ChargesFermeService::COMPOSANTS[$c]['label'])->implode(', ') : null,
        ]);

        return Excel::download(new ChargesFermeExport($donnees, $contexte), 'Charges_ferme_'.$from->format('Ymd').'_'.$to->format('Ymd').'.xlsx');
    }
}
