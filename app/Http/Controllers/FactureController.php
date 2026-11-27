<?php

namespace App\Http\Controllers;

use App\Exports\FacturesExport;
use App\Models\Facture;
use App\Models\Supplier;
use App\Services\FactureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The farm's bills, entered by the responsable d'achat (Achats saisie; the routes sit in
 * access.domain:achats): only recorded — supplier, type, number, dates, amounts, the file —
 * and added up. Farm-wide, so not for a division-locked user. The file is kept private.
 */
class FactureController extends Controller
{
    private const DISK = 'local';

    public function __construct(private FactureService $factures) {}

    private function farmId(Request $request): int
    {
        abort_if($request->user()->enterprise_id, 403);

        return $this->resolveWriteFarmId($request);
    }

    private function filtres(Request $request, int $farmId): array
    {
        return $request->validate([
            'annee' => 'nullable|integer|min:2000|max:2100',
            'type' => ['nullable', Rule::in(array_keys(FactureService::TYPES))],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('farm_id', $farmId)],
            'statut' => ['nullable', Rule::in(array_keys(FactureService::STATUTS))],
        ]);
    }

    public function index(Request $request)
    {
        $farmId = $this->farmId($request);
        $filtres = $this->filtres($request, $farmId);

        return Inertia::render('Achats/Factures/Index', [
            'suivi' => $this->factures->suivi($farmId, $filtres),
            'filtres' => $filtres,
            'fournisseurs' => Supplier::where('farm_id', $farmId)->orderBy('name')->get(['id', 'name', 'is_active']),
            // Each supplier's last bill type, suggested when it's picked again.
            'derniersTypes' => Facture::where('farm_id', $farmId)->orderBy('date_facture')->orderBy('id')->pluck('type', 'supplier_id'),
            'types' => FactureService::TYPES,
            'statuts' => FactureService::STATUTS,
        ]);
    }

    public function export(Request $request)
    {
        $farmId = $this->farmId($request);
        $filtres = $this->filtres($request, $farmId);
        $suivi = $this->factures->suivi($farmId, $filtres);
        $contexte = array_filter([
            'Année' => (string) $suivi['annee'],
            'Type' => isset($filtres['type']) ? FactureService::TYPES[$filtres['type']] : null,
            'Fournisseur' => isset($filtres['supplier_id']) ? Supplier::find($filtres['supplier_id'])->name : null,
            'Statut' => isset($filtres['statut']) ? FactureService::STATUTS[$filtres['statut']] : null,
        ]);

        return Excel::download(new FacturesExport($suivi, $contexte), "Factures_{$suivi['annee']}.xlsx");
    }

    private function valider(Request $request, int $farmId): array
    {
        $validated = $request->validate([
            'supplier_id' => ['nullable', 'required_without:nouveau_fournisseur', Rule::exists('suppliers', 'id')->where('farm_id', $farmId)],
            // A supplier typed in the form instead of picked: added to the list.
            'nouveau_fournisseur' => 'nullable|string|max:255',
            'type' => ['required', Rule::in(array_keys(FactureService::TYPES))],
            'numero' => 'nullable|string|max:100',
            'date_facture' => 'required|date',
            'periode_debut' => 'nullable|required_with:periode_fin|date',
            'periode_fin' => 'nullable|required_with:periode_debut|date|after_or_equal:periode_debut',
            'montant_ht' => 'nullable|numeric|min:0',
            'tva' => 'nullable|numeric|min:0',
            'montant_ttc' => 'required|numeric|min:0.01',
            'statut' => ['required', Rule::in(array_keys(FactureService::STATUTS))],
            'date_paiement' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,xlsx,xls|max:10240',
            'remove_document' => ['sometimes', Rule::in([true, false, 0, 1, '0', '1', 'true', 'false'])],
        ]);

        $ht = $validated['montant_ht'] ?? null;
        $tva = $validated['tva'] ?? null;
        if ($ht !== null && $tva !== null && abs($ht + $tva - $validated['montant_ttc']) > 0.05) {
            throw ValidationException::withMessages(['montant_ttc' => 'HT + TVA ne fait pas le TTC : vérifiez les montants (ou laissez HT et TVA vides).']);
        }

        return $validated;
    }

    /** Saves the bill from the form; a typed supplier is found by name or added. */
    private function enregistrer(Request $request, Facture $facture, int $farmId, array $validated): void
    {
        DB::transaction(function () use ($request, $facture, $farmId, $validated) {
            $supplierId = $validated['supplier_id'] ?? null;
            $nom = trim((string) ($validated['nouveau_fournisseur'] ?? ''));
            if (! $supplierId && $nom !== '') {
                $supplierId = Supplier::firstOrCreate(['farm_id' => $farmId, 'name' => $nom])->id;
            }
            if (! $supplierId) {
                throw ValidationException::withMessages(['supplier_id' => 'Choisissez le fournisseur.']);
            }

            // The same bill twice: same supplier, same number.
            $numero = trim((string) ($validated['numero'] ?? '')) ?: null;
            if ($numero && Facture::where('farm_id', $farmId)->where('supplier_id', $supplierId)->where('numero', $numero)
                ->where('id', '!=', $facture->id ?? 0)->exists()) {
                throw ValidationException::withMessages(['numero' => "Cette facture ({$numero}) de ce fournisseur est déjà enregistrée."]);
            }

            $facture->fill([
                'farm_id' => $farmId,
                'supplier_id' => $supplierId,
                'type' => $validated['type'],
                'numero' => $numero,
                'date_facture' => $validated['date_facture'],
                'periode_debut' => $validated['periode_debut'] ?? null,
                'periode_fin' => $validated['periode_fin'] ?? null,
                'montant_ht' => $validated['montant_ht'] ?? null,
                'tva' => $validated['tva'] ?? null,
                'montant_ttc' => $validated['montant_ttc'],
                'statut' => $validated['statut'],
                'date_paiement' => $validated['statut'] === 'payee' ? ($validated['date_paiement'] ?? null) : null,
                'notes' => $validated['notes'] ?? null,
            ]);
            $facture->saisi_par ??= $request->user()->id;

            if ($request->hasFile('document')) {
                $this->supprimerDocument($facture);
                $facture->document_path = $request->file('document')->store('factures', self::DISK);
                $facture->document_name = $request->file('document')->getClientOriginalName();
            } elseif ($request->boolean('remove_document')) {
                $this->supprimerDocument($facture);
            }

            $facture->save();
        });
    }

    private function supprimerDocument(Facture $facture): void
    {
        if ($facture->document_path) {
            Storage::disk(self::DISK)->delete($facture->document_path);
        }
        $facture->document_path = null;
        $facture->document_name = null;
    }

    public function store(Request $request)
    {
        $farmId = $this->farmId($request);
        $this->enregistrer($request, new Facture, $farmId, $this->valider($request, $farmId));

        return redirect()->back()->with('success', 'Facture enregistrée.');
    }

    public function update(Request $request, Facture $facture)
    {
        $farmId = $this->farmId($request);
        $this->assertFarmScope($request, $facture->farm_id);
        $this->enregistrer($request, $facture, $farmId, $this->valider($request, $farmId));

        return redirect()->back()->with('success', 'Facture modifiée.');
    }

    /** Marks it paid (today unless a date is given) or back to pay, from the list. */
    public function statut(Request $request, Facture $facture)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $facture->farm_id);
        $validated = $request->validate([
            'statut' => ['required', Rule::in(array_keys(FactureService::STATUTS))],
            'date_paiement' => 'nullable|date',
        ]);
        $facture->update([
            'statut' => $validated['statut'],
            'date_paiement' => $validated['statut'] === 'payee' ? ($validated['date_paiement'] ?? today()->toDateString()) : null,
        ]);

        return redirect()->back()->with('success', $validated['statut'] === 'payee' ? 'Facture marquée payée.' : 'Facture remise à payer.');
    }

    public function destroy(Request $request, Facture $facture)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $facture->farm_id);

        $this->supprimerDocument($facture);
        $facture->delete();

        return redirect()->back()->with('success', 'Facture supprimée.');
    }

    public function document(Request $request, Facture $facture)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $facture->farm_id);
        abort_unless($facture->document_path && Storage::disk(self::DISK)->exists($facture->document_path), 404);

        return Storage::disk(self::DISK)->download($facture->document_path, $facture->document_name);
    }
}
