<?php

namespace App\Http\Controllers;

use App\Models\Facture;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\FactureService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The farm's one supplier list: the responsable d'achat keeps it (Achats saisie — the write routes
 * sit in access.domain:achats), the magasinier picks from it on a réception and reads it
 * (access.domain:achats,stock); its bills and its réceptions.
 */
class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        // The bills only for whoever has Achats: the magasinier reads the réceptions.
        $factures = $request->user()->peutConsulter('achats');

        return Inertia::render('Achats/Fournisseurs/Index', [
            'suppliers' => Supplier::where('farm_id', $farmId)
                ->withCount(['stockMovements as receptions_count' => fn ($q) => $q->where('movement_type', 'in')->whereNull('annulation_id')])
                ->when($factures, fn ($q) => $q->withCount('factures')->withSum('factures', 'montant_ttc'))
                ->orderBy('name')
                ->get(['id', 'name', 'is_active']),
            'voitFactures' => $factures,
        ]);
    }

    public function show(Request $request, Supplier $supplier)
    {
        $this->assertFarmScope($request, $supplier->farm_id);

        $supplier->load(['stockMovements' => fn ($q) => $q->orderByDesc('date')->with('product')]);
        // A cancelled réception stays listed (marked) but delivered nothing.
        $delivered = $supplier->stockMovements->whereNull('annulation_id');

        // Its bills only for whoever has Achats: the magasinier reads the réceptions.
        $factures = $request->user()->peutConsulter('achats')
            ? Facture::where('supplier_id', $supplier->id)->orderByDesc('date_ref')->orderByDesc('id')->get()
            : null;

        return Inertia::render('Achats/Fournisseurs/Show', [
            'supplier' => $supplier,
            'factures' => $factures?->map(fn ($f) => [
                'id' => $f->id, 'type_label' => FactureService::TYPES[$f->type] ?? $f->type, 'numero' => $f->numero,
                'date_facture' => ($f->date_facture ?? $f->date_ref)->toDateString(), 'periode' => $f->periode_debut && $f->periode_fin ? FactureService::libellePeriode($f->periode_debut, $f->periode_fin) : null, 'montant_ttc' => $f->montant_ttc, 'statut' => $f->statut, 'document_name' => $f->document_name,
            ]),
            'facturesStats' => $factures ? [
                'nombre' => $factures->count(),
                'ttc' => round((float) $factures->sum('montant_ttc'), 2),
                'a_payer' => round((float) $factures->where('statut', 'a_payer')->sum('montant_ttc'), 2),
            ] : null,
            'stats' => [
                'total_deliveries' => $delivered->count(),
                'total_value' => (float) $delivered->sum('total_cost'),
                'distinct_products' => $delivered->pluck('product_id')->unique()->count(),
                'last_delivery_date' => $delivered->max('date'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $farmId = $this->resolveWriteFarmId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('suppliers', 'name')->where('farm_id', $farmId)],
        ]);

        Supplier::create([
            'farm_id' => $farmId,
            'name' => $validated['name'],
        ]);

        return redirect()->back()->with('success', 'Fournisseur créé avec succès.');
    }

    public function update(Request $request, Supplier $supplier)
    {
        $this->assertFarmScope($request, $supplier->farm_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('suppliers', 'name')->where('farm_id', $supplier->farm_id)->ignore($supplier->id)],
            'is_active' => 'boolean',
        ]);

        $supplier->update($validated);

        return redirect()->back()->with('success', 'Fournisseur mis à jour.');
    }

    public function destroy(Request $request, Supplier $supplier)
    {
        $this->assertFarmScope($request, $supplier->farm_id);

        if (StockMovement::where('supplier_id', $supplier->id)->exists() || $supplier->factures()->exists()) {
            return redirect()->back()->withErrors([
                'supplier' => 'Ce fournisseur a des réceptions ou des factures enregistrées et ne peut pas être supprimé. Désactivez-le plutôt.',
            ]);
        }

        $supplier->delete();

        return redirect()->back()->with('success', 'Fournisseur supprimé avec succès.');
    }
}
