<?php

namespace App\Http\Controllers;

use App\Exports\MainOeuvreExport;
use App\Models\Supplier;
use App\Services\ChargeExterneService;
use App\Services\ControleFactureService;
use App\Services\FactureService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The bills that touch the pointage, the second tab of Factures: the labour companies' (main
 * d'œuvre: they add to the period's cost, checked against their contract — ChargeExterneService),
 * the interim company's and the transporter's (checked against the app's figure —
 * ControleFactureService), and the labour contracts suppliers hold. Read with Achats or Pointage
 * (they're in the period's cost), written with Achats saisie (the routes). Farm-wide, so not for a
 * division-locked user. The bills themselves are saved by FactureController.
 */
class MainOeuvreController extends Controller
{
    public function __construct(private ChargeExterneService $externes, private ControleFactureService $controles) {}

    private function farmId(Request $request): int
    {
        abort_if($request->user()->enterprise_id, 403);

        return $this->resolveWriteFarmId($request);
    }

    private function filtres(Request $request, int $farmId): array
    {
        return $request->validate([
            'annee' => 'nullable|integer|min:2000|max:2100',
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('farm_id', $farmId)],
        ]);
    }

    public function index(Request $request)
    {
        $farmId = $this->farmId($request);
        $filtres = $this->filtres($request, $farmId);
        $suivi = $this->externes->suivi($farmId, $filtres);

        return Inertia::render('Achats/MainOeuvre', [
            'suivi' => $suivi,
            'filtres' => $filtres,
            'controles' => $this->controles->controles($farmId, $suivi['annee']),
            'controlesManquants' => $this->controles->manquantesAnnee($farmId, $suivi['annee']),
            'contrats' => Supplier::where('farm_id', $farmId)->whereNotNull('mode_facturation')
                ->withCount(['factures' => fn ($q) => $q->where('type', ChargeExterneService::TYPE)])->orderBy('name')->get(),
            // Opened from a period's "non saisi" line on the Quinzaines page.
            'ajouter' => $request->validate(['ajouter' => ['nullable', 'regex:/^\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}$/']])['ajouter'] ?? null,
        ] + app(FactureService::class)->formulaire($farmId));
    }

    public function export(Request $request)
    {
        $farmId = $this->farmId($request);
        $suivi = $this->externes->suivi($farmId, $this->filtres($request, $farmId));

        return Excel::download(new MainOeuvreExport($suivi, $this->controles->controles($farmId, $suivi['annee'])), "Main_oeuvre_{$suivi['annee']}.xlsx");
    }

    private function validerContrat(Request $request): array
    {
        return $request->validate([
            'service' => 'required|string|max:100',
            'mode_facturation' => 'required|in:par_jour,forfait',
            'prix_nuit' => 'nullable|numeric|min:0',
            'prix_jour' => 'nullable|numeric|min:0',
            'forfait' => 'nullable|numeric|min:0',
            'effectif_nuit' => 'nullable|integer|min:0|max:10000',
            'effectif_jour' => 'nullable|integer|min:0|max:10000',
            'contrat_debut' => 'nullable|date',
            'contrat_fin' => 'nullable|date|after_or_equal:contrat_debut',
            'is_active' => 'sometimes|boolean',
        ]);
    }

    /** A labour contract on a supplier of the list, or on one typed here (added to the list). */
    public function storeContrat(Request $request)
    {
        $farmId = $this->farmId($request);
        $validated = $request->validate([
            'supplier_id' => ['nullable', 'required_without:name', Rule::exists('suppliers', 'id')->where('farm_id', $farmId)],
            'name' => 'nullable|string|max:255',
        ]) + $this->validerContrat($request);

        $supplier = isset($validated['supplier_id'])
            ? Supplier::findOrFail($validated['supplier_id'])
            : Supplier::firstOrCreate(['farm_id' => $farmId, 'name' => trim($validated['name'])]);
        unset($validated['supplier_id'], $validated['name']);
        $supplier->update($validated);

        return redirect()->back()->with('success', 'Contrat enregistré.');
    }

    /** A new price applies from the next bill: those entered keep the terms they have. */
    public function updateContrat(Request $request, Supplier $supplier)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $supplier->farm_id);

        $supplier->update($this->validerContrat($request));

        return redirect()->back()->with('success', 'Contrat modifié.');
    }

    /** The supplier stays, without a contract: its bills keep the terms they were entered under. */
    public function destroyContrat(Request $request, Supplier $supplier)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $supplier->farm_id);

        $supplier->update(['service' => null, 'mode_facturation' => null, 'prix_nuit' => null, 'prix_jour' => null, 'forfait' => null,
            'effectif_nuit' => null, 'effectif_jour' => null, 'contrat_debut' => null, 'contrat_fin' => null]);

        return redirect()->back()->with('success', 'Contrat retiré.');
    }
}
