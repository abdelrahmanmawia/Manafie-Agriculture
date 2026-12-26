<?php

namespace App\Http\Controllers;

use App\Models\Harvest;
use App\Models\Bloc;
use App\Models\Parcelle;
use App\Services\OrdreTraitementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Illuminate\Support\Facades\Log; // Import Log facade
use Illuminate\Validation\ValidationException; // Import ValidationException

class HarvestController extends Controller
{
    public function index(Request $request)
    {
        $farmId = $this->scopedFarmId($request);

        if (!$farmId) {
            return Inertia::render('Admin/Harvests', [
                'harvests' => [],
                'blocs' => [],
                'varieties' => ['Hass', 'Fuerte', 'Lambhass', 'Zutano'],
                'grades' => ['Generale', 'Catégorie 1', 'Catégorie 2', 'Écart de tri'],
                'selectedFarmId' => null,
                'error' => 'Aucune ferme ne vous est assignée.'
            ]);
        }

        // Define grades with 'Generale' as an option
        $gradesOptions = ['Generale', 'Catégorie 1', 'Catégorie 2', 'Écart de tri'];

        $harvests = Harvest::with(['bloc', 'sector', 'parcelle'])
            ->where('farm_id', $farmId)
            ->orderBy('date', 'desc')
            ->paginate(15)
            ->withQueryString();

        // Get all blocs (including main blocks and specific plots) sorted by name
        $blocs = Bloc::where('farm_id', $farmId)
            ->orderBy('name')
            ->get();

        // Get all parcelles for the farm
        $parcelles = \App\Models\Parcelle::whereHas('bloc', function($q) use ($farmId) {
            $q->where('farm_id', $farmId);
        })->with('sector')->get();

        // Get all sectors for the farm
        $sectors = \App\Models\Sector::whereHas('bloc', function($q) use ($farmId) {
            $q->where('farm_id', $farmId);
        })->orderBy('name')->get();

        return Inertia::render('Admin/Harvests', [
            'harvests' => $harvests,
            'blocs' => $blocs,
            'sectors' => $sectors,
            'parcelles' => $parcelles,
            'varieties' => ['Hass', 'Fuerte', 'Lambhass', 'Zutano'],
            'grades' => $gradesOptions,
            'selectedFarmId' => $farmId,
            'farm' => \App\Models\Farm::find($farmId),
        ]);
    }

    public function store(Request $request)
    {
        $farmId = $this->resolveWriteFarmId($request);

        $validated = $request->validate([
            'bloc_id' => 'required|exists:blocs,id',
            'sector_id' => 'nullable|exists:sectors,id',
            'parcelle_id' => 'nullable|exists:parcelles,id',
            'date' => 'required|date',
            'variety' => 'required|string',
            'boxes_count' => 'nullable|integer|min:0',
            'grade' => 'nullable|string',
            'unit_price_dh' => 'nullable|numeric|min:0',
            'comments' => 'nullable|string',
            'confirmer_dar' => 'nullable|boolean',
        ]);
        $confirmerDar = (bool) ($validated['confirmer_dar'] ?? false);
        unset($validated['confirmer_dar']);

        // The bloc/sector/parcelle IDs are only checked for existence anywhere in the system by
        // the validation above, not that they belong to this actor's own farm — without this,
        // a harvest could be filed against another farm's bloc while still being farm_id-scoped
        // to this actor's own farm, corrupting per-bloc/per-farm harvest reports.
        $bloc = Bloc::find($validated['bloc_id']);
        abort_unless($bloc && $bloc->farm_id === $farmId, 403);

        if (!empty($validated['sector_id'])) {
            $sector = \App\Models\Sector::find($validated['sector_id']);
            abort_unless($sector && $sector->bloc_id === $bloc->id, 403);
        }

        if (!empty($validated['parcelle_id'])) {
            $parcelle = Parcelle::find($validated['parcelle_id']);
            abort_unless($parcelle && $parcelle->bloc_id === $bloc->id, 403);
        }

        // A treatment's DAR still running on that zone: the harvest is recorded only once confirmed
        // (it happened; the register has to show it).
        if (! $confirmerDar) {
            $dar = OrdreTraitementService::darEnCours($farmId, Carbon::parse($validated['date']), $bloc->id, $validated['sector_id'] ?? null);
            if ($dar->isNotEmpty()) {
                $d = $dar->sortByDesc('jusquau')->first();
                throw ValidationException::withMessages([
                    'dar' => 'Délai avant récolte en cours : '.OrdreTraitementService::zone($d['ordre']).' traité le '
                        .$d['ordre']->date_execution->format('d/m/Y').' ('.OrdreTraitementService::numero($d['ordre']).'), récolte autorisée à partir du '
                        .$d['jusquau']->format('d/m/Y').'.',
                ]);
            }
        }

        // Calculate estimated_kg based on boxes and farm's box weight
        $boxesCount = $validated['boxes_count'] ?? 0;
        $farm = \App\Models\Farm::find($farmId);
        $boxWeightKg = $farm ? $farm->box_weight_kg : 50; // Default to 50kg if not set
        $estimatedKg = $boxesCount * $boxWeightKg;

        // Use estimated_kg as quantity_kg for now (will be updated when weighed)
        $quantity = $estimatedKg > 0 ? $estimatedKg : ($validated['quantity_kg'] ?? 0);
        $price = $validated['unit_price_dh'] ?? 0;
        $totalRevenue = $quantity * $price;

        Harvest::create(array_merge($validated, [
            'farm_id' => $farmId,
            'quantity_kg' => $quantity,
            'estimated_kg' => $estimatedKg,
            'actual_kg' => null,
            'is_weighed' => false,
            'total_revenue_dh' => $totalRevenue
        ]));

        return redirect()->back()->with('success', 'Récolte enregistrée avec succès.');
    }

    public function bulkWeigh(Request $request)
    {
        try {
            $validated = $request->validate([
                'harvest_ids' => 'required|array',
                'harvest_ids.*' => 'exists:harvests,id',
                'weighing_type' => 'required|in:total,individual',
                'total_weight_kg' => 'required_if:weighing_type,total|numeric|min:0',
                'individual_weights' => 'required_if:weighing_type,individual|array',
                'individual_weights.*' => 'numeric|min:0',
            ]);
        } catch (ValidationException $e) {
            Log::error('Validation failed in bulkWeigh:', ['errors' => $e->errors()]);
            throw $e; // Re-throw the exception so Inertia can catch it
        }

        $harvestIds = $validated['harvest_ids'];
        $weighingBatchId = 'WB-' . strtoupper(uniqid());
        $now = now();

        // Security check - ensure all harvests belong to user's farm
        $harvests = Harvest::whereIn('id', $harvestIds)->get();

        foreach ($harvests as $harvest) {
            $this->assertFarmScope($request, $harvest->farm_id);
        }

        // All or nothing: a failure part-way through used to leave the batch half weighed, with
        // some harvests carrying the new weighing_batch_id and others not.
        DB::transaction(function () use ($validated, $harvests, $weighingBatchId, $now) {
            if ($validated['weighing_type'] === 'total') {
                // Distribute total weight proportionally by box count. A harvest with no box count
                // weighs as one box — on BOTH sides of the ratio: the denominator used to be the raw
                // box sum while each zero-box harvest still took a one-box share, so the shares
                // added up to more than the weight actually entered.
                $totalWeight = $validated['total_weight_kg'];
                $boxesOf = fn ($harvest) => $harvest->boxes_count ?: 1;
                $totalBoxes = $harvests->sum($boxesOf);

                foreach ($harvests as $harvest) {
                    $actualKg = ($totalWeight / $totalBoxes) * $boxesOf($harvest);
                    $unitPriceDh = $harvest->unit_price_dh ?? 0;
                    $totalRevenue = $actualKg * $unitPriceDh;

                    $harvest->update([
                        'actual_kg' => $actualKg,
                        'quantity_kg' => $actualKg, // Update quantity to actual
                        'is_weighed' => true,
                        'weighed_at' => $now,
                        'weighing_batch_id' => $weighingBatchId,
                        'total_revenue_dh' => $totalRevenue
                    ]);
                }
            } else {
                // Individual weights provided
                $individualWeights = $validated['individual_weights'];
                foreach ($harvests as $harvest) {
                    $actualKg = $individualWeights[$harvest->id] ?? $harvest->estimated_kg;
                    $unitPriceDh = $harvest->unit_price_dh ?? 0;
                    $totalRevenue = $actualKg * $unitPriceDh;

                    $harvest->update([
                        'actual_kg' => $actualKg,
                        'quantity_kg' => $actualKg,
                        'is_weighed' => true,
                        'weighed_at' => $now,
                        'weighing_batch_id' => $weighingBatchId,
                        'total_revenue_dh' => $totalRevenue
                    ]);
                }
            }
        });

        return redirect()->back()->with('success', count($harvestIds) . ' récolte(s) pesée(s) avec succès.');
    }

    public function destroy(Harvest $harvest, Request $request)
    {
        $this->assertFarmScope($request, $harvest->farm_id);

        $harvest->delete();

        return redirect()->back()->with('success', 'Récolte supprimée.');
    }
}
