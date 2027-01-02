<?php

namespace App\Http\Controllers;

use App\Exports\FacturesExport;
use App\Models\Facture;
use App\Models\Supplier;
use App\Services\ChargeExterneService;
use App\Services\FactureService;
use App\Services\ValorisationStockService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The farm's bills, entered by the responsable d'achat (Achats saisie; the routes sit in
 * access.domain:achats): supplier, type, number, dates, amounts, the file — added up here. A bill
 * tied to the pointage (FactureService::TYPES_POINTAGE) bills a period: a labour one (main
 * d'œuvre) keeps the days the company sent and its contract's terms, and adds to that period's
 * cost; an interim or transport one is checked against the app's figure. Farm-wide, so not for a
 * division-locked user. The file is kept private.
 */
class FactureController extends Controller
{
    private const DISK = 'local';

    public function __construct(private FactureService $factures, private ChargeExterneService $externes, private ValorisationStockService $valorisation) {}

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
            // "impayees": not paid yet, received or not.
            'statut' => ['nullable', Rule::in([...array_keys(FactureService::STATUTS), FactureService::IMPAYEES])],
            // A bill's number or its supplier's name, in part.
            'q' => 'nullable|string|max:100',
        ]);
    }

    public function index(Request $request)
    {
        $farmId = $this->farmId($request);
        $filtres = $this->filtres($request, $farmId);

        $suivi = $this->factures->suivi($farmId, $filtres);

        return Inertia::render('Achats/Factures/Index', [
            'suivi' => $suivi,
            'filtres' => $filtres,
            // Every bill missing in the year, whatever its kind, in one place: the monthly ones
            // (in suivi), the labour companies' under contract, the interim's and transporter's.
            'aSaisir' => $this->factures->aSaisir($farmId, $suivi['annee']),
            // The magasinier's réceptions no bill line prices yet: their bill to enter.
            'aValoriser' => ValorisationStockService::aValoriser($farmId)->with(['product:id,name,unit_type', 'supplier:id,name'])
                ->orderBy('date')->orderBy('id')->limit(200)->get()
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'date' => $m->date->toDateString(),
                    'product_id' => $m->product_id,
                    'produit' => $m->product?->name,
                    'unit_type' => $m->product?->unit_type,
                    'supplier_id' => $m->supplier_id,
                    'fournisseur' => $m->supplier?->name,
                    'quantite' => (float) $m->quantity,
                    'numero_bl' => $m->numero_bl,
                    'prix' => (float) $m->unit_cost,
                ]),
        ] + $this->factures->formulaire($farmId));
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
            'Statut' => isset($filtres['statut']) ? (FactureService::STATUTS[$filtres['statut']] ?? 'Non payées') : null,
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
            // One article a line (the form's list); written as typed otherwise.
            'designation' => 'nullable|string|max:2000',
            'date_facture' => 'nullable|date',
            'periode_debut' => 'nullable|required_with:periode_fin|date',
            'periode_fin' => 'nullable|required_with:periode_debut|date|after_or_equal:periode_debut',
            'jours_nuit' => 'nullable|integer|min:0|max:100000',
            'jours_jour' => 'nullable|integer|min:0|max:100000',
            'montant_ht' => 'nullable|numeric|min:0',
            'tva' => 'nullable|numeric|min:0',
            'montant_ttc' => 'nullable|numeric|min:0',
            'statut' => ['required', Rule::in(array_keys(FactureService::STATUTS))],
            'date_paiement' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            'document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,xlsx,xls|max:10240',
            'remove_document' => ['sometimes', Rule::in([true, false, 0, 1, '0', '1', 'true', 'false'])],
            // A purchase bill's products (TYPES_LIGNES), optional; they price the réceptions.
            'lignes' => 'nullable|array|max:200',
            'lignes.*.product_id' => ['required', Rule::exists('products', 'id')->where('farm_id', $farmId)],
            'lignes.*.quantite' => 'required|numeric|min:0.01|max:99999999',
            'lignes.*.prix_unitaire' => 'required|numeric|min:0|max:99999999',
        ], [
            'lignes.*.product_id.required' => 'Choisissez le produit.',
            'lignes.*.quantite.required' => 'La quantité.',
            'lignes.*.quantite.min' => 'La quantité.',
            'lignes.*.prix_unitaire.required' => 'Le prix unitaire HT.',
        ]);

        $pointage = FactureService::pointage($validated['type']);
        $erreurs = [];
        if (! $pointage && empty($validated['date_facture'])) {
            $erreurs['date_facture'] = 'La date de la facture est obligatoire.';
        }
        if ($pointage && empty($validated['periode_debut'])) {
            $erreurs['periode_debut'] = 'Indiquez la période facturée : la facture est rattachée à une période de pointage.';
        }
        if (! $pointage && $validated['statut'] === 'non_recue') {
            $erreurs['statut'] = '« Non reçue » ne vaut que pour une facture de main-d\'œuvre, d\'intérim ou de transport saisie avant la facture.';
        }
        // A labour bill may take its amount from the contract; any other needs it.
        if ($validated['type'] !== ChargeExterneService::TYPE && (float) ($validated['montant_ttc'] ?? 0) <= 0) {
            $erreurs['montant_ttc'] = 'Saisissez le montant TTC.';
        }
        $ht = $validated['montant_ht'] ?? null;
        $tva = $validated['tva'] ?? null;
        if ($ht !== null && $tva !== null && ($validated['montant_ttc'] ?? null) !== null && abs($ht + $tva - $validated['montant_ttc']) > 0.05) {
            $erreurs['montant_ttc'] = 'HT + TVA ne fait pas le TTC : vérifiez les montants (ou laissez HT et TVA vides).';
        }
        if ($erreurs) {
            throw ValidationException::withMessages($erreurs);
        }

        return $validated;
    }

    /** Saves the bill from the form; a typed supplier is found by name or added. */
    private function enregistrer(Request $request, Facture $facture, int $farmId, array $validated): void
    {
        DB::transaction(function () use ($request, $facture, $farmId, $validated) {
            // What it priced before (its supplier, its products), to re-price after.
            $avant = $facture->exists ? $this->paires($facture) : [];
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

            $type = $validated['type'];
            $pointage = FactureService::pointage($type);
            $main = $type === ChargeExterneService::TYPE;
            if ($pointage) {
                $this->verifierPeriode($facture, $supplierId, $type, Carbon::parse($validated['periode_debut']), Carbon::parse($validated['periode_fin']));
            }
            // Another supplier or type: the terms kept were the old contract's.
            if (! $main || ($facture->exists && (int) $facture->supplier_id !== (int) $supplierId)) {
                $facture->fill(['prix_nuit' => null, 'prix_jour' => null, 'forfait' => null, 'effectif_nuit' => null, 'effectif_jour' => null]);
            }

            $facture->fill([
                'farm_id' => $farmId,
                'supplier_id' => $supplierId,
                'type' => $type,
                'numero' => $numero,
                'designation' => collect(preg_split('/\R/u', (string) ($validated['designation'] ?? '')))->map(fn ($a) => trim($a))->filter()->implode("\n") ?: null,
                'date_facture' => $validated['date_facture'] ?? null,
                'periode_debut' => $validated['periode_debut'] ?? null,
                'periode_fin' => $validated['periode_fin'] ?? null,
                'jours_nuit' => $main ? (int) ($validated['jours_nuit'] ?? 0) : 0,
                'jours_jour' => $main ? (int) ($validated['jours_jour'] ?? 0) : 0,
                'montant_ht' => $validated['montant_ht'] ?? null,
                'tva' => $validated['tva'] ?? null,
                'statut' => $validated['statut'],
                'date_paiement' => $validated['statut'] === 'payee' ? ($validated['date_paiement'] ?? null) : null,
                'notes' => $validated['notes'] ?? null,
            ]);
            // A bill tied to the pointage counts on the end of the period it bills.
            $facture->date_ref = $pointage ? $facture->periode_fin : $facture->date_facture;
            $facture->saisi_par ??= $request->user()->id;

            $montant = ($validated['montant_ttc'] ?? null) !== null && (float) $validated['montant_ttc'] > 0 ? (float) $validated['montant_ttc'] : null;
            if ($main) {
                $this->externes->appliquerContrat($facture, Supplier::find($supplierId));
                // No days and no amount is no bill at all (a flat contract needs no days).
                if ($montant === null && $facture->forfait === null && $facture->jours_nuit + $facture->jours_jour === 0) {
                    throw ValidationException::withMessages(['jours_nuit' => 'Saisissez les jours de la société ou le montant de la facture.']);
                }
                $montant ??= $this->externes->montantContrat($facture);
                if ($montant === null) {
                    throw ValidationException::withMessages(['montant_ttc' => "Le contrat n'indique pas de prix pour ces jours : saisissez le montant de la facture."]);
                }
            }
            $facture->montant_ttc = $montant;

            if ($request->hasFile('document')) {
                $this->supprimerDocument($facture);
                $facture->document_path = $request->file('document')->store('factures', self::DISK);
                $facture->document_name = $request->file('document')->getClientOriginalName();
            } elseif ($request->boolean('remove_document')) {
                $this->supprimerDocument($facture);
            }

            $facture->save();

            // Its products, on a purchase bill only: replaced as a whole.
            $lignes = in_array($type, FactureService::TYPES_LIGNES, true) ? ($validated['lignes'] ?? []) : [];
            $this->valorisation->liberer($facture->lignes()->pluck('id')->all());
            $facture->lignes()->delete();
            foreach ($lignes as $ligne) {
                $facture->lignes()->create([
                    'product_id' => $ligne['product_id'],
                    'quantite' => round((float) $ligne['quantite'], 2),
                    'prix_unitaire' => round((float) $ligne['prix_unitaire'], 2),
                ]);
            }
            $facture->unsetRelation('lignes');
            $this->valorisation->revaloriser(array_merge($avant, $this->paires($facture)));
        });
    }

    /** The (product, supplier) pairs a bill's lines price. */
    private function paires(Facture $facture): array
    {
        return $facture->lignes()->pluck('product_id')->unique()
            ->map(fn ($p) => [$p, $facture->supplier_id])->values()->all();
    }

    /** A bill tied to the pointage: its length, and no other of the supplier's of that type on its dates. */
    private function verifierPeriode(Facture $facture, int $supplierId, string $type, Carbon $debut, Carbon $fin): void
    {
        $max = $type === ChargeExterneService::TYPE ? FactureService::JOURS_MAX_MAIN_OEUVRE : FactureService::JOURS_MAX_CONTROLEE;
        if ($debut->diffInDays($fin) >= $max) {
            throw ValidationException::withMessages(['periode_fin' => $type === ChargeExterneService::TYPE
                ? 'Une facture de main-d\'œuvre couvre 31 jours au plus : saisissez-en une par mois ou par période.'
                : 'Une facture d\'intérim ou de transport couvre une quinzaine ou un mois.']);
        }
        $chevauche = Facture::where('supplier_id', $supplierId)->where('type', $type)->where('id', '!=', $facture->id ?? 0)
            ->whereDate('periode_debut', '<=', $fin->toDateString())->whereDate('periode_fin', '>=', $debut->toDateString())->first();
        if ($chevauche) {
            throw ValidationException::withMessages(['periode_debut' => 'Ce fournisseur a déjà une facture de ce type sur ces dates : '
                .FactureService::libellePeriode($chevauche->periode_debut, $chevauche->periode_fin).'.']);
        }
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

        DB::transaction(function () use ($facture) {
            $paires = $this->paires($facture);
            $this->valorisation->liberer($facture->lignes()->pluck('id')->all());
            $this->supprimerDocument($facture);
            $facture->delete();
            $this->valorisation->revaloriser($paires);
        });

        return redirect()->back()->with('success', 'Facture supprimée.');
    }

    /**
     * The bill's file, shown in the browser (?telecharger=1 to download it). Read with Achats, or
     * with Pointage for a bill tied to the pointage (route in access.domain:achats,pointage).
     */
    public function document(Request $request, Facture $facture)
    {
        $this->farmId($request);
        $this->assertFarmScope($request, $facture->farm_id);
        abort_unless($request->user()->peutConsulter('achats') || FactureService::pointage($facture->type), 403);
        abort_unless($facture->document_path && Storage::disk(self::DISK)->exists($facture->document_path), 404);

        $disposition = $request->boolean('telecharger') ? 'attachment' : 'inline';

        return Storage::disk(self::DISK)->response($facture->document_path, $facture->document_name, [], $disposition);
    }
}
