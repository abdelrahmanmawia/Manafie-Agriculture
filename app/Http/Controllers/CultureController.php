<?php

namespace App\Http\Controllers;

use App\Models\Culture;
use App\Models\Farm;
use App\Models\Plantation;
use App\Models\Sector;
use App\Models\Variete;
use App\Services\CultureService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A farm's crops and what is planted where, from Paramètres (Cultures tab, and each secteur of
 * the Structure tab). Farm structure is the pointeur's (the routes sit in access.domain:pointage:
 * saisie to change them); like FarmController the farm is in the URL, so a super_admin may open
 * any farm's, everyone else only their own.
 */
class CultureController extends Controller
{
    private function assertFerme(Request $request, int $farmId): void
    {
        if ($request->user()->role !== 'super_admin') {
            $this->assertFarmScope($request, $farmId);
        }
    }

    private function valider(Request $request, int $farmId, ?Culture $culture = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('cultures', 'name')->where('farm_id', $farmId)->ignore($culture?->id)],
            'comptage' => ['required', Rule::in(array_keys(CultureService::COMPTAGES))],
            'unite_recolte' => 'nullable|string|max:30',
            'poids_unite_kg' => 'nullable|numeric|min:0.01|max:1000',
            'grades' => 'nullable|string|max:1000',
            'varietes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
        ], [], ['name' => 'nom', 'poids_unite_kg' => "poids de l'unité"]);

        return [
            'name' => trim($data['name']),
            'comptage' => $data['comptage'],
            'unite_recolte' => trim($data['unite_recolte'] ?? '') ?: 'caisse',
            'poids_unite_kg' => $data['poids_unite_kg'] ?? null,
            'grades' => CultureService::liste($data['grades'] ?? null) ?: null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'varietes' => CultureService::liste($data['varietes'] ?? null),
        ];
    }

    public function store(Request $request, Farm $farm)
    {
        $this->assertFerme($request, $farm->id);
        $data = $this->valider($request, $farm->id);
        $culture = Culture::create(['farm_id' => $farm->id] + collect($data)->except('varietes')->all());
        foreach ($data['varietes'] as $nom) {
            $culture->varietes()->create(['name' => $nom]);
        }

        return redirect()->back()->with('success', "Culture « {$culture->name} » ajoutée.");
    }

    public function update(Request $request, Culture $culture)
    {
        $this->assertFerme($request, $culture->farm_id);
        $data = $this->valider($request, $culture->farm_id, $culture);
        $culture->update(collect($data)->except('varietes')->all());
        // New varieties typed on the edit are added; the existing ones are removed one by one.
        foreach ($data['varietes'] as $nom) {
            $culture->varietes()->firstOrCreate(['name' => $nom]);
        }
        // Counted or not changes what its secteurs hold.
        foreach ($culture->plantations()->distinct()->pluck('sector_id') as $sectorId) {
            CultureService::recalculer($sectorId);
        }

        return redirect()->back()->with('success', 'Culture mise à jour.');
    }

    public function destroy(Request $request, Culture $culture)
    {
        $this->assertFerme($request, $culture->farm_id);
        if ($culture->plantations()->exists() || \App\Models\Harvest::where('culture_id', $culture->id)->exists()
            || \App\Models\Operation::where('culture_id', $culture->id)->exists()) {
            return redirect()->back()->with('error', "Impossible de supprimer « {$culture->name} » : elle est plantée, a des récoltes ou des opérations. Désactivez-la plutôt.");
        }
        $culture->delete();

        return redirect()->back()->with('success', 'Culture supprimée.');
    }

    public function destroyVariete(Request $request, Variete $variete)
    {
        $this->assertFerme($request, $variete->culture->farm_id);
        if (Plantation::where('variete_id', $variete->id)->exists() || \App\Models\Harvest::where('variete_id', $variete->id)->exists()) {
            return redirect()->back()->with('error', "Impossible de supprimer la variété « {$variete->name} » : elle est plantée ou a des récoltes.");
        }
        $variete->delete();

        return redirect()->back()->with('success', 'Variété supprimée.');
    }

    private function validerPlantation(Request $request, int $farmId, int $sectorId): array
    {
        $data = $request->validate([
            'parcelle_id' => ['nullable', Rule::exists('parcelles', 'id')->where('sector_id', $sectorId)],
            'culture_id' => ['required', Rule::exists('cultures', 'id')->where('farm_id', $farmId)],
            'variete_id' => ['nullable', Rule::exists('varietes', 'id')->where('culture_id', $request->input('culture_id'))],
            'nombre' => 'nullable|integer|min:1|max:10000000',
            'surface_ha' => 'nullable|numeric|min:0.0001|max:100000',
            'annee_plantation' => 'nullable|integer|min:1900|max:'.(now()->year + 1),
        ], [], ['nombre' => 'nombre', 'surface_ha' => 'surface']);

        $culture = Culture::find($data['culture_id']);
        if ($culture->comptage !== 'surface' && empty($data['nombre'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['nombre' => 'Indiquez le nombre de '.($culture->comptage === 'arbres' ? 'arbres' : 'pieds').'.']);
        }
        if ($culture->comptage === 'surface' && empty($data['surface_ha'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['surface_ha' => 'Indiquez la surface plantée (ha).']);
        }

        return [
            'parcelle_id' => $data['parcelle_id'] ?? null,
            'culture_id' => $culture->id,
            'variete_id' => $data['variete_id'] ?? null,
            'nombre' => $data['nombre'] ?? null,
            'surface_ha' => $data['surface_ha'] ?? null,
            'annee_plantation' => $data['annee_plantation'] ?? null,
        ];
    }

    public function storePlantation(Request $request, Sector $sector)
    {
        $this->assertFerme($request, $sector->bloc->farm_id);
        Plantation::create(['sector_id' => $sector->id] + $this->validerPlantation($request, $sector->bloc->farm_id, $sector->id));
        CultureService::recalculer($sector->id);

        return redirect()->back()->with('success', 'Plantation ajoutée.');
    }

    public function updatePlantation(Request $request, Plantation $plantation)
    {
        $sector = $plantation->sector;
        $this->assertFerme($request, $sector->bloc->farm_id);
        $plantation->update($this->validerPlantation($request, $sector->bloc->farm_id, $sector->id));
        CultureService::recalculer($sector->id);

        return redirect()->back()->with('success', 'Plantation mise à jour.');
    }

    public function destroyPlantation(Request $request, Plantation $plantation)
    {
        $sectorId = $plantation->sector_id;
        $this->assertFerme($request, $plantation->sector->bloc->farm_id);
        $plantation->delete();
        CultureService::recalculer($sectorId);

        return redirect()->back()->with('success', 'Plantation retirée.');
    }
}
