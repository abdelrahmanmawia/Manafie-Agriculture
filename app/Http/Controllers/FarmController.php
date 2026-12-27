<?php

namespace App\Http\Controllers;

use App\Models\Bloc;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\Parcelle;
use App\Models\Sector;
use App\Services\NouvelleFermeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class FarmController extends Controller
{
    /**
     * Every farm-structure action here is either a super_admin-only, whole-app-scope action
     * (creating/deleting a farm), or a farm-scoped one that only that farm's own farm_manager
     * (or a super_admin) may touch — plus a data_entry granted Pointage access
     * (canAccessPointage()), since blocs/sectors/parcelles/operations are what pointage records
     * attribute work to. Never a stock-only data_entry, and never another farm's manager.
     *
     * Unlike Pointage/Stock's own pages, every route here already carries the target farm's id
     * in the URL (route-model-bound $farm) — there's no ambiguity to resolve from session, so a
     * super_admin isn't required to have that farm "active" first, unlike EnterpriseController's
     * settings (which only have an enterprise_id/session to go on, no farm id of their own).
     */
    private function assertFarmManagerAccess(Request $request, int $farmId): void
    {
        // Outside the Pointage route group: reading the settings needs consultation, changing
        // them saisie (the pointeur's).
        abort_unless($request->isMethod('GET') ? $request->user()->peutConsulter('pointage') : $request->user()->peutSaisir('pointage'), 403);

        if ($request->user()->role === 'super_admin') {
            return;
        }

        $this->assertFarmScope($request, $farmId);
    }

    public function index()
    {
        return Inertia::render('Admin/SuperDashboard', [
            'farms' => Farm::with('enterprises')->get(),
            'enterprises' => Enterprise::withCount(['employees', 'quinzaines'])->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:farms,name',
            // Another farm's settings to start from (NouvelleFermeService::copier()).
            'modele_id' => 'nullable|integer|exists:farms,id',
            'copier' => 'array',
            'copier.*' => ['string', Rule::in(array_keys(NouvelleFermeService::ELEMENTS))],
        ], ['name.unique' => 'Une ferme porte déjà ce nom.']);

        $farm = Farm::create(['name' => $validated['name']]);
        $message = 'Ferme créée.';
        if (! empty($validated['modele_id']) && ! empty($validated['copier'])) {
            $modele = Farm::findOrFail($validated['modele_id']);
            $copie = app(NouvelleFermeService::class)->copier($modele, $farm, $validated['copier']);
            $parts = collect(['cultures' => 'cultures', 'operations' => 'opérations', 'categories' => 'catégories', 'produits' => 'produits'])
                ->filter(fn ($l, $k) => isset($copie[$k]))->map(fn ($l, $k) => "{$copie[$k]} {$l}");
            $message .= " Repris de {$modele->name} : ".$parts->push(isset($copie['reglages']) ? 'les réglages' : null)->filter()->implode(', ').'.';
        }

        // Straight into its setup: the new farm becomes the active one.
        session(['active_farm_id' => $farm->id]);

        return redirect()->route('farms.mise-en-route')->with('success', $message);
    }

    /**
     * The active farm's "Mise en route": what it still lacks before it can be run, each step
     * opening the page that does it. For whoever sets a farm up or follows it (super_admin,
     * responsable); the steps' links are filtered by the reader's own access in the page.
     */
    public function miseEnRoute(Request $request, NouvelleFermeService $service)
    {
        abort_unless(in_array($request->user()->role, ['super_admin', 'farm_manager', 'direction'], true), 403);
        $farm = Farm::findOrFail($this->scopedFarmId($request));
        $etapes = $service->etapes($farm);
        [$faites, $total] = $service->avancement($etapes);

        return Inertia::render('Admin/MiseEnRoute', [
            'farm' => $farm->only(['id', 'name', 'mise_en_route_masquee_at']),
            'peutModifier' => $request->user()->role === 'super_admin' || $request->user()->role === 'farm_manager',
            'etapes' => $etapes,
            'faites' => $faites,
            'total' => $total,
        ]);
    }

    /** Who may change a farm's Mise en route: the super admin, or that farm's responsable. */
    private function assertMiseEnRoute(Request $request, Farm $farm): void
    {
        $user = $request->user();
        abort_unless($user->role === 'super_admin' || ($user->role === 'farm_manager' && (int) $user->farm_id === $farm->id), 403);
    }

    /** Pass a step the farm has no use for (counted as done), or take it back. */
    public function passerEtape(Request $request, Farm $farm, string $cle, NouvelleFermeService $service)
    {
        $this->assertMiseEnRoute($request, $farm);
        abort_unless(in_array($cle, $service->cles(), true), 404);
        $passees = collect($farm->mise_en_route_passees ?? []);
        $farm->update(['mise_en_route_passees' => ($passees->contains($cle) ? $passees->reject(fn ($c) => $c === $cle) : $passees->push($cle))->values()->all()]);

        return redirect()->back();
    }

    /** No more reminder on the Accueil and the Hub (the page stays in Paramètres), or back. */
    public function masquerMiseEnRoute(Request $request, Farm $farm)
    {
        $this->assertMiseEnRoute($request, $farm);
        $masquer = $request->boolean('masquer', true);
        $farm->update(['mise_en_route_masquee_at' => $masquer ? now() : null]);

        return redirect()->back()->with('success', $masquer ? "La mise en route n'est plus rappelée sur l'accueil." : "La mise en route est de nouveau rappelée sur l'accueil.");
    }

    /**
     * Set this farm as the super admin's active farm for the rest of their session.
     * Everything they do in Pointage/Stock is scoped to it until they switch or leave.
     */
    public function activate(Request $request, Farm $farm)
    {
        // The direction switches between its own farms only.
        abort_unless($request->user()->choisitSaFerme() && in_array($farm->id, $request->user()->fermesLisiblesIds(), true), 403);

        session(['active_farm_id' => $farm->id]);

        return $request->input('suite') === 'mise-en-route' ? redirect()->route('farms.mise-en-route') : redirect()->route('dashboard');
    }

    public function deactivate(Request $request)
    {
        abort_unless($request->user()->choisitSaFerme(), 403);

        session()->forget('active_farm_id');

        return redirect()->route('dashboard');
    }

    public function settings(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        return Inertia::render('Admin/FarmSettings', [
            'farm' => $farm->load(['sectors.parcelles', 'sectors.plantations', 'parcelles']),
            'cultures' => $farm->cultures()->with('varietes:id,culture_id,name')->get(),
            'comptages' => \App\Services\CultureService::COMPTAGES,
            'gradesDefaut' => \App\Services\CultureService::GRADES_DEFAUT,
            'operations' => Operation::where('farm_id', $farm->id)->get(),
            'blocs' => Bloc::where('farm_id', $farm->id)->get(),
        ]);
    }

    public function updateSettings(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        $request->validate([
            'name' => 'required|string|max:255',
            // Each culture has its own harvest unit weight now; this one stays the fallback.
            'box_weight_kg' => 'nullable|numeric|min:1|max:1000',
            // The month the campaign (season) starts, for "Campagne" in the reports.
            'campagne_debut_mois' => 'nullable|integer|min:1|max:12',
        ]);

        $farm->update([
            'name' => $request->name,
            'box_weight_kg' => $request->box_weight_kg ?? $farm->box_weight_kg,
            'campagne_debut_mois' => $request->campagne_debut_mois ?? $farm->campagne_debut_mois,
        ]);

        return redirect()->back()->with('success', 'Paramètres de ferme mis à jour.');
    }

    public function addOperation(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'abbreviation' => 'nullable|string|max:50',
            'unit_rate' => 'nullable|numeric|min:0',
            'culture_id' => ['nullable', \Illuminate\Validation\Rule::exists('cultures', 'id')->where('farm_id', $farm->id)],
        ]);

        Operation::create([
            'name' => $validated['name'],
            'abbreviation' => $validated['abbreviation'] ?? null,
            'unit_rate' => $validated['unit_rate'] ?? null,
            'culture_id' => $validated['culture_id'] ?? null,
            'farm_id' => $farm->id,
        ]);

        return redirect()->back()->with('success', 'Opération ajoutée.');
    }

    /**
     * unit_rate needs its own update path (not just create/delete): it's a piece-rate price
     * ("10 DH per meter") that can legitimately change between periods, and deleting+recreating
     * the Operation to change it would break the FK from existing PointageRecords.
     */
    public function updateOperation(Request $request, Operation $operation)
    {
        $this->assertFarmManagerAccess($request, $operation->farm_id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'abbreviation' => 'nullable|string|max:50',
            'unit_rate' => 'nullable|numeric|min:0',
            'culture_id' => ['nullable', \Illuminate\Validation\Rule::exists('cultures', 'id')->where('farm_id', $operation->farm_id)],
        ]);

        $operation->update($validated + ['culture_id' => null]);

        return redirect()->back()->with('success', 'Opération mise à jour.');
    }

    public function addBloc(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        Bloc::create([
            'name' => $request->name,
            'farm_id' => $farm->id,
        ]);

        return redirect()->back()->with('success', 'Bloc ajouté.');
    }

    public function addSector(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        // bloc_id must belong to THIS farm — plain exists:blocs,id let a manager attach a
        // sector to another farm's bloc just by passing its id under their own farm's URL.
        $request->validate([
            'bloc_id' => ['required', Rule::exists('blocs', 'id')->where('farm_id', $farm->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'area_m2' => 'nullable|numeric',
            'area_ha' => 'nullable|numeric',
            'spacing' => 'nullable|string|max:50',
        ]);

        // Its trees/plants are its plantations' (CultureService::recalculer()), added afterwards.
        Sector::create([
            'bloc_id' => $request->bloc_id,
            'name' => $request->name,
            'description' => $request->description,
            'area_m2' => $request->area_m2 ?? 0,
            'area_ha' => $request->area_ha ?? 0,
            'total_trees' => 0,
            'spacing' => $request->spacing,
        ]);

        return redirect()->back()->with('success', 'Secteur ajouté.');
    }

    public function addParcelle(Request $request, Farm $farm)
    {
        $this->assertFarmManagerAccess($request, $farm->id);

        // Same farm check as addSector(), plus the sector must sit under the chosen bloc.
        $request->validate([
            'bloc_id' => ['required', Rule::exists('blocs', 'id')->where('farm_id', $farm->id)],
            'sector_id' => ['required', Rule::exists('sectors', 'id')->where('bloc_id', $request->bloc_id)],
            'name' => 'required|string|max:255',
            'area_m2' => 'nullable|numeric',
            'area_ha' => 'nullable|numeric',
            'spacing' => 'nullable|string|max:50',
        ]);

        Parcelle::create([
            'bloc_id' => $request->bloc_id,
            'sector_id' => $request->sector_id,
            'name' => $request->name,
            'area_m2' => $request->area_m2 ?? 0,
            'area_ha' => $request->area_ha ?? 0,
            'spacing' => $request->spacing ?? '6*3',
            'total_trees' => 0,
        ]);

        return redirect()->back()->with('success', 'Parcelle ajoutée.');
    }

    public function deleteSector(Request $request, Sector $sector)
    {
        $this->assertFarmManagerAccess($request, $sector->bloc->farm_id);

        return $this->deleteUnlessReferenced($sector, 'Secteur supprimé.', 'ce secteur');
    }

    public function deleteParcelle(Request $request, Parcelle $parcelle)
    {
        $this->assertFarmManagerAccess($request, $parcelle->bloc->farm_id);

        $sectorId = $parcelle->sector_id;
        $reponse = $this->deleteUnlessReferenced($parcelle, 'Parcelle supprimée.', 'cette parcelle');
        // Its plantations went with it.
        if ($sectorId) {
            \App\Services\CultureService::recalculer($sectorId);
        }

        return $reponse;
    }

    public function deleteOperation(Request $request, Operation $operation)
    {
        $this->assertFarmManagerAccess($request, $operation->farm_id);

        return $this->deleteUnlessReferenced($operation, 'Opération supprimée.', 'cette opération');
    }

    public function deleteBloc(Request $request, Bloc $bloc)
    {
        $this->assertFarmManagerAccess($request, $bloc->farm_id);

        return $this->deleteUnlessReferenced($bloc, 'Bloc supprimé.', 'ce bloc');
    }

    /**
     * Pointage records, harvests and stock sorties all reference blocs/operations (and sorties
     * reference sectors/parcelles) with restrict FKs — see migration 000042. Before that,
     * pointage/harvests cascaded, so deleting an operation or bloc here silently wiped payroll
     * history; now the DB refuses and this turns that into a message instead of a raw 500. Same
     * pattern as EnterpriseController::deleteOperation()/deleteBloc().
     */
    private function deleteUnlessReferenced($model, string $success, string $label)
    {
        try {
            $model->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            return redirect()->back()->with(
                'error',
                "Impossible de supprimer {$label} : des données liées (pointages, récoltes ou sorties de stock) l'en empêchent."
            );
        }

        return redirect()->back()->with('success', $success);
    }

    public function destroy(Request $request, Farm $farm)
    {
        abort_unless($request->user()->role === 'super_admin', 403);

        $farmId = $farm->id;

        // A farm with any pointage or stock history can't be deleted: its payroll rows restrict
        // employee deletes (migration 000042) and its stock movements restrict deleting the
        // users who performed them. Previously this surfaced as a raw 500.
        //
        // Everything else goes with the farm. The rows that point at the farm's blocs, products and
        // vehicles are deleted first, explicitly: MySQL doesn't order the cascades, so deleting the
        // farm straight away hit those restrict keys before their own farm cascade ran (SQLite
        // happened to go in the right order). One transaction, so a refusal leaves it all intact.
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($farm) {
                $products = \App\Models\Product::where('farm_id', $farm->id)->select('id');
                \App\Models\OrdreTraitement::where('farm_id', $farm->id)->delete();
                \App\Models\JournalIrrigation::where('farm_id', $farm->id)->delete();
                \App\Models\Facture::where('farm_id', $farm->id)->delete();
                \App\Models\ManualStockEntry::where('farm_id', $farm->id)->delete();
                \App\Models\FuelTransaction::where('farm_id', $farm->id)->delete();
                \App\Models\Harvest::where('farm_id', $farm->id)->delete();
                \App\Models\StockAlert::whereIn('product_id', $products)->delete();
                \App\Models\StockInventory::whereIn('product_id', $products)->delete();
                $farm->delete();
            });
        } catch (\Illuminate\Database\QueryException $e) {
            return redirect()->back()->with(
                'error',
                'Impossible de supprimer cette ferme : elle contient un historique de pointage ou de stock.'
            );
        }

        // If this was the super_admin's active farm, the session pointer now dangles — the
        // dashboard route (EnterpriseController::index) does Farm::findOrFail(active_farm_id)
        // and would 404 on the very next request otherwise.
        if ((int) session('active_farm_id') === $farmId) {
            session()->forget('active_farm_id');
        }

        return redirect()->route('dashboard')->with('success', 'Ferme et toutes les données associées supprimées.');
    }
}
