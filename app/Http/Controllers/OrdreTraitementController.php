<?php

namespace App\Http\Controllers;

use App\Exports\RegistreTraitementsExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Farm;
use App\Models\ManualStockEntry;
use App\Models\OrdreTraitement;
use App\Models\Product;
use App\Models\Sector;
use App\Models\StockInventory;
use App\Models\StockMovement;
use App\Services\OrdreTraitementService as Ot;
use App\Services\StockAlertService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Treatment orders: the technicien (Technique saisie) writes, edits and cancels them; the
 * magasinier (Stock saisie) executes them — their products go out of the magasin as
 * "consumption" sorties on the order's bloc — or takes an execution back. Both read them. The
 * route groups gate that by HTTP method (EnsureDomainAccess).
 */
class OrdreTraitementController extends Controller
{
    public function index(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(Ot::TYPES))],
            'statut' => ['nullable', Rule::in(array_keys(Ot::STATUTS))],
            'bloc_id' => 'nullable|integer',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        // An order's date is the day it was done, or the day it's planned for.
        $jour = 'COALESCE(date_execution, date_prevue)';
        $ordres = OrdreTraitement::with(['bloc:id,name', 'secteurs:id,name', 'produits.product.stockInventory', 'operateur:id,full_name', 'responsable:id,name', 'executePar:id,name'])
            ->where('farm_id', $farmId)
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($filters['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($filters['bloc_id'] ?? null, fn ($q, $v) => $q->where('bloc_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereRaw("{$jour} >= ?", [$d]))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereRaw("{$jour} <= ?", [$d]))
            // The ones to do first, then the latest.
            ->orderByRaw("CASE WHEN statut = 'prevu' THEN 0 ELSE 1 END")
            ->orderByRaw("{$jour} DESC")
            ->orderByDesc('numero')
            ->paginate(50)
            ->withQueryString();
        $ordres->through(fn (OrdreTraitement $o) => $this->presenter($o));

        $products = Product::with('category:id,name,is_engrais,is_phyto,is_carburant')
            ->where('farm_id', $farmId)
            ->where('is_active', true)
            ->whereHas('category', fn ($q) => $q->where('is_carburant', false))
            ->orderBy('name')
            ->get(['id', 'name', 'category_id', 'unit_type', 'unit_cost', 'matiere_active', 'dar_jours', 'composition', 'densite'])
            ->map(function (Product $p) {
                $inventory = StockInventory::where('product_id', $p->id)->first();

                return [
                    'id' => $p->id, 'name' => $p->name, 'unit_type' => $p->unit_type,
                    'categorie' => $p->category?->name, 'is_phyto' => (bool) $p->category?->is_phyto, 'is_engrais' => (bool) $p->category?->is_engrais,
                    'matiere_active' => $p->matiere_active, 'dar_jours' => $p->dar_jours,
                    // A fertiliser's content: the form shows the units per ha the order plans.
                    'composition' => $p->category?->is_engrais ? $p->composition : null, 'densite' => $p->densite,
                    'stock' => (float) ($inventory?->quantity_on_hand ?? 0),
                    'cump' => (float) ($inventory?->average_cost ?? $p->unit_cost ?? 0),
                ];
            });

        return Inertia::render('Technique/Traitements/Index', [
            'ordres' => $ordres,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'blocs' => Bloc::where('farm_id', $farmId)->orderBy('name')->get(['id', 'name', 'area_ha']),
            'sectors' => Sector::whereHas('bloc', fn ($q) => $q->where('farm_id', $farmId))->orderBy('name')->get(['id', 'name', 'bloc_id', 'area_ha']),
            'products' => $products,
            'employees' => Employee::where('is_active', true)->whereNull('site_separe')
                ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
                ->orderBy('full_name')->get(['id', 'full_name']),
            'types' => Ot::TYPES,
            'unites' => Ot::UNITES,
            'statuts' => Ot::STATUTS,
            'darEnCours' => Ot::darListe($farmId),
            'aServir' => OrdreTraitement::where('farm_id', $farmId)->where('statut', 'prevu')->count(),
        ]);
    }

    private function presenter(OrdreTraitement $o): array
    {
        $recolte = Ot::recolteAutorisee($o);

        return [
            'id' => $o->id,
            'numero' => Ot::numero($o),
            'type' => $o->type,
            'statut' => $o->statut,
            'bloc_id' => $o->bloc_id,
            'bloc' => $o->bloc?->name,
            'zone' => Ot::zone($o),
            'secteur_ids' => $o->secteurs->pluck('id')->all(),
            'surface_ha' => (float) $o->surface_ha,
            'date_prevue' => $o->date_prevue->toDateString(),
            'date_execution' => $o->date_execution?->toDateString(),
            'cible' => $o->cible,
            'stade' => $o->stade,
            'methode' => $o->methode,
            'bouillie_l_ha' => $o->bouillie_l_ha !== null ? (float) $o->bouillie_l_ha : null,
            'operateur_id' => $o->operateur_id,
            'operateur' => $o->operateur?->full_name,
            'responsable' => $o->responsable?->name,
            'execute_par' => $o->executePar?->name,
            'observations' => $o->observations,
            'motif_annulation' => $o->motif_annulation,
            'produits' => $o->produits->map(fn ($l) => [
                'id' => $l->id,
                'product_id' => $l->product_id,
                'name' => $l->product?->name,
                'unit_type' => $l->product?->unit_type,
                'matiere_active' => $l->product?->matiere_active,
                'dose' => (float) $l->dose,
                'dose_unite' => $l->dose_unite,
                'quantite_prevue' => (float) $l->quantite_prevue,
                'quantite_reelle' => $l->quantite_reelle !== null ? (float) $l->quantite_reelle : null,
                'dar_jours' => $l->dar_jours,
            ])->values(),
            'dar' => Ot::dar($o),
            'recolte_autorisee' => $recolte?->toDateString(),
            'dar_en_cours' => $recolte && $recolte->isFuture(),
            'cout' => Ot::cout($o),
        ];
    }

    public function store(Request $request)
    {
        $farmId = $this->resolveWriteFarmId($request);
        [$attributs, $lignes, $secteurs] = $this->valider($request, $farmId);

        $ordre = DB::transaction(function () use ($farmId, $attributs, $lignes, $secteurs, $request) {
            // Numbered per farm; the lock keeps two orders written at once from sharing a number.
            $dernier = (int) OrdreTraitement::where('farm_id', $farmId)->lockForUpdate()->max('numero');
            $ordre = OrdreTraitement::create($attributs + [
                'farm_id' => $farmId, 'numero' => $dernier + 1, 'statut' => 'prevu', 'responsable_id' => $request->user()->id,
            ]);
            $ordre->secteurs()->sync($secteurs);
            $ordre->produits()->createMany($lignes);

            return $ordre;
        });
        $ordre->load('bloc', 'secteurs');
        \App\Services\NotificationService::diffuser('stock_ordre_a_servir', $farmId,
            'Ordre '.Ot::numero($ordre).' à servir',
            (Ot::TYPES[$ordre->type] ?? $ordre->type).' sur '.Ot::zone($ordre).' le '.$ordre->date_prevue->format('d/m').' : '.count($lignes).' produit(s).',
            route('technique.traitements.index', [], false), 'ordre_cree:'.$ordre->id, $request->user()->id);

        return redirect()->back()->with('success', 'Ordre '.Ot::numero($ordre).' enregistré.');
    }

    public function update(Request $request, OrdreTraitement $ordre)
    {
        $this->assertFarmScope($request, $ordre->farm_id);
        $this->assertPrevu($ordre, 'modifié');
        [$attributs, $lignes, $secteurs] = $this->valider($request, $ordre->farm_id);

        DB::transaction(function () use ($ordre, $attributs, $lignes, $secteurs) {
            $ordre->update($attributs);
            $ordre->secteurs()->sync($secteurs);
            $ordre->produits()->delete();
            $ordre->produits()->createMany($lignes);
        });

        return redirect()->back()->with('success', 'Ordre '.Ot::numero($ordre).' modifié.');
    }

    /** An order not done: it stays listed, cancelled, with why. */
    public function annuler(Request $request, OrdreTraitement $ordre)
    {
        $this->assertFarmScope($request, $ordre->farm_id);
        $this->assertPrevu($ordre, 'annulé');
        $validated = $request->validate(['motif_annulation' => 'nullable|string|max:255']);

        $ordre->update(['statut' => 'annule', 'motif_annulation' => $validated['motif_annulation'] ?? null]);

        return redirect()->back()->with('success', 'Ordre '.Ot::numero($ordre).' annulé.');
    }

    /**
     * The order done: the quantities really used go out of the magasin, one "consumption"
     * sortie per product on the order's bloc (its secteur when it has only one), at the CUMP —
     * all or none, refused when the magasin doesn't hold them. A line used up to 0 has no sortie.
     */
    public function executer(Request $request, OrdreTraitement $ordre)
    {
        $this->assertFarmScope($request, $ordre->farm_id);
        $validated = $request->validate([
            'date_execution' => 'required|date|before_or_equal:today',
            'operateur_id' => ['nullable', Rule::exists('employees', 'id')],
            'quantites' => 'nullable|array', // by line; a line left out goes as planned
            'quantites.*' => 'nullable|numeric|min:0',
        ], [
            'date_execution.before_or_equal' => 'Un ordre ne s\'exécute pas dans le futur.',
        ]);
        if (! empty($validated['operateur_id'])) {
            abort_unless(Employee::whereHas('enterprise', fn ($q) => $q->where('farm_id', $ordre->farm_id))->whereKey($validated['operateur_id'])->exists(), 403);
        }

        $sorties = DB::transaction(function () use ($ordre, $validated, $request) {
            $ordre = OrdreTraitement::lockForUpdate()->findOrFail($ordre->id);
            $this->assertPrevu($ordre, 'exécuté');
            $ordre->load('produits.product', 'secteurs');

            $quantites = $ordre->produits->mapWithKeys(fn ($l) => [$l->id => (float) ($validated['quantites'][$l->id] ?? $l->quantite_prevue)]);
            if ($quantites->sum() <= 0) {
                throw ValidationException::withMessages(['quantites' => 'Aucune quantité utilisée : annulez l\'ordre plutôt.']);
            }

            $secteur = $ordre->secteurs->count() === 1 ? $ordre->secteurs->first()->id : null;
            $note = Ot::numero($ordre).' · '.(Ot::TYPES[$ordre->type] ?? $ordre->type);
            $sorties = 0;
            // Locked in product order, like a sortie of several products.
            foreach ($ordre->produits->sortBy('product_id') as $ligne) {
                $quantite = round($quantites[$ligne->id], 2);
                $ligne->update(['quantite_reelle' => $quantite]);
                if ($quantite <= 0) {
                    continue;
                }
                $inventory = $this->lockedInventoryFor($ligne->product_id);
                if ($quantite > (float) $inventory->quantity_on_hand) {
                    throw ValidationException::withMessages([
                        "quantites.{$ligne->id}" => 'Stock insuffisant : '.max(0, (float) $inventory->quantity_on_hand).' '.$ligne->product?->unit_type.' au magasin.',
                    ]);
                }
                $cump = (float) ($inventory->average_cost ?? $ligne->product?->unit_cost ?? 0);
                $entry = ManualStockEntry::create([
                    'farm_id' => $ordre->farm_id,
                    'product_id' => $ligne->product_id,
                    'entry_type' => 'consumption',
                    'quantity' => $quantite,
                    'employee_id' => $validated['operateur_id'] ?? $ordre->operateur_id,
                    'bloc_id' => $ordre->bloc_id,
                    'sector_id' => $secteur,
                    'ordre_traitement_id' => $ordre->id,
                    'date' => $validated['date_execution'],
                    'entered_by' => $request->user()->id,
                    'notes' => $note,
                ]);
                StockMovement::create([
                    'product_id' => $ligne->product_id,
                    'movement_type' => 'out',
                    'quantity' => $quantite,
                    'unit_cost' => $cump,
                    'total_cost' => round($cump * $quantite, 2),
                    'reference_type' => 'manual_entry',
                    'reference_id' => $entry->id,
                    'performed_by' => $request->user()->id,
                    'date' => $validated['date_execution'],
                    'notes' => $note,
                ]);
                $inventory->quantity_on_hand -= $quantite;
                $inventory->save();
                StockAlertService::syncLowStock($ligne->product);
                $sorties++;
            }

            $ordre->update([
                'statut' => 'execute',
                'date_execution' => $validated['date_execution'],
                'operateur_id' => $validated['operateur_id'] ?? $ordre->operateur_id,
                'execute_par' => $request->user()->id,
            ]);

            return $sorties;
        });
        $ordre->refresh()->load('bloc', 'secteurs');
        \App\Services\NotificationService::diffuser('technique_ordre_execute', $ordre->farm_id,
            'Ordre '.Ot::numero($ordre).' exécuté',
            Ot::zone($ordre).' le '.$ordre->date_execution->format('d/m').' : '.$sorties.' produit(s) sorti(s) du magasin.',
            route('technique.traitements.index', [], false), null, $request->user()->id);

        return redirect()->back()->with('success', 'Ordre '.Ot::numero($ordre)." exécuté : {$sorties} produit(s) sorti(s) du magasin.");
    }

    /** An execution taken back: its sorties go, their quantities back to the magasin, the order is "prévu" again. */
    public function annulerExecution(Request $request, OrdreTraitement $ordre)
    {
        $this->assertFarmScope($request, $ordre->farm_id);

        DB::transaction(function () use ($ordre) {
            $ordre = OrdreTraitement::lockForUpdate()->findOrFail($ordre->id);
            if ($ordre->statut !== 'execute') {
                throw ValidationException::withMessages(['ordre' => 'Cet ordre n\'est pas exécuté.']);
            }
            foreach ($ordre->sorties()->with('product')->orderBy('product_id')->get() as $entry) {
                $inventory = $this->lockedInventoryFor($entry->product_id);
                $inventory->quantity_on_hand += $entry->quantity;
                $inventory->save();
                StockMovement::where('reference_type', 'manual_entry')->where('reference_id', $entry->id)->delete();
                $entry->delete();
                StockAlertService::syncLowStock($entry->product);
            }
            $ordre->produits()->update(['quantite_reelle' => null]);
            $ordre->update(['statut' => 'prevu', 'date_execution' => null, 'execute_par' => null]);
        });
        $ordre->load('bloc', 'secteurs');
        \App\Services\NotificationService::diffuser('technique_ordre_execute', $ordre->farm_id,
            'Exécution de '.Ot::numero($ordre).' annulée',
            Ot::zone($ordre).' : les produits sont revenus au magasin, l\'ordre est de nouveau prévu.',
            route('technique.traitements.index', [], false), null, $request->user()->id);

        return redirect()->back()->with('success', 'Exécution de '.Ot::numero($ordre).' annulée : les produits sont revenus au magasin.');
    }

    /** The order as handed to the operator, to sign. */
    public function pdf(Request $request, OrdreTraitement $ordre)
    {
        $this->assertFarmScope($request, $ordre->farm_id);
        $ordre->load('bloc', 'secteurs', 'produits.product', 'operateur', 'responsable', 'executePar');

        return Pdf::loadView('exports.ordre_traitement', [
            'ordre' => $ordre,
            'numero' => Ot::numero($ordre),
            'type' => Ot::TYPES[$ordre->type] ?? $ordre->type,
            'zone' => Ot::zone($ordre),
            'unites' => Ot::UNITES,
            'recolte' => Ot::recolteAutorisee($ordre),
            'farm' => Farm::find($ordre->farm_id),
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait')->download(Ot::numero($ordre).'.pdf');
    }

    /** The register of treatments done over a period (default: this year), one line per product. */
    public function registre(Request $request)
    {
        $farmId = $this->scopedFarmId($request);
        $validated = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'type' => ['nullable', Rule::in(array_keys(Ot::TYPES))]]);
        $from = Carbon::parse($validated['from'] ?? now()->startOfYear());
        $to = Carbon::parse($validated['to'] ?? now());

        $ordres = OrdreTraitement::with('bloc', 'secteurs', 'produits.product', 'operateur', 'responsable')
            ->where('farm_id', $farmId)
            ->where('statut', 'execute')
            ->whereBetween('date_execution', [$from->toDateString(), $to->toDateString()])
            ->when($validated['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->orderBy('date_execution')->orderBy('numero')
            ->get();

        return Excel::download(new RegistreTraitementsExport($ordres, $from, $to, Farm::find($farmId)?->name, $request->user()->voitPrix()),
            'Registre des traitements '.$from->format('dmY').'-'.$to->format('dmY').'.xlsx');
    }

    private function assertPrevu(OrdreTraitement $ordre, string $action): void
    {
        if ($ordre->statut !== 'prevu') {
            throw ValidationException::withMessages(['ordre' => 'Cet ordre est '.mb_strtolower(Ot::STATUTS[$ordre->statut] ?? $ordre->statut).' : il ne peut plus être '.$action.'.']);
        }
    }

    /**
     * The order's fields, its product lines with their planned quantities, and its secteurs:
     * everything checked against the farm (bloc, secteurs of that bloc, products, operator).
     */
    private function valider(Request $request, int $farmId): array
    {
        $v = $request->validate([
            'type' => ['required', Rule::in(array_keys(Ot::TYPES))],
            'bloc_id' => ['required', Rule::exists('blocs', 'id')->where('farm_id', $farmId)],
            'secteurs' => 'nullable|array',
            'secteurs.*' => 'integer',
            'surface_ha' => 'nullable|numeric|gt:0',
            'date_prevue' => 'required|date',
            'cible' => 'nullable|string|max:255',
            'stade' => 'nullable|string|max:255',
            'methode' => 'nullable|string|max:255',
            'bouillie_l_ha' => 'nullable|numeric|min:0',
            'operateur_id' => 'nullable|integer',
            'observations' => 'nullable|string|max:2000',
            'produits' => 'required|array|min:1|max:30',
            'produits.*.product_id' => 'required|distinct|integer',
            'produits.*.dose' => 'required|numeric|gt:0',
            'produits.*.dose_unite' => ['required', Rule::in(array_keys(Ot::UNITES))],
            'produits.*.dar_jours' => 'nullable|integer|min:0|max:'.Ot::DAR_MAX,
        ], [
            'produits.required' => 'Ajoutez au moins un produit.',
            'produits.*.product_id.distinct' => 'Ce produit est déjà dans l\'ordre.',
            'produits.*.dose.required' => 'Dose ?',
            'produits.*.dose.gt' => 'Dose ?',
        ]);

        $bloc = Bloc::findOrFail($v['bloc_id']);
        $secteurs = Sector::where('bloc_id', $bloc->id)->whereIn('id', $v['secteurs'] ?? [])->get();
        if ($secteurs->count() !== count(array_unique($v['secteurs'] ?? []))) {
            throw ValidationException::withMessages(['secteurs' => 'Un secteur choisi n\'est pas dans ce bloc.']);
        }
        if (! empty($v['operateur_id'])) {
            abort_unless(Employee::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))->whereKey($v['operateur_id'])->exists(), 403);
        }

        $products = Product::with('category')->whereIn('id', collect($v['produits'])->pluck('product_id'))->get()->keyBy('id');
        $surface = (float) ($v['surface_ha'] ?? Ot::surface($bloc, $secteurs));
        if ($surface <= 0) {
            throw ValidationException::withMessages(['surface_ha' => 'Surface à traiter ? (le bloc n\'a pas de surface enregistrée)']);
        }
        $bouillie = isset($v['bouillie_l_ha']) ? (float) $v['bouillie_l_ha'] : null;

        $lignes = [];
        foreach ($v['produits'] as $i => $ligne) {
            $product = $products[$ligne['product_id']] ?? null;
            abort_unless($product && $product->farm_id === $farmId, 403);
            if ($product->category?->is_carburant) {
                throw ValidationException::withMessages(["produits.{$i}.product_id" => 'Le carburant se sort en plein, pas dans un ordre.']);
            }
            if ($ligne['dose_unite'] === 'hl' && ! $bouillie) {
                throw ValidationException::withMessages(['bouillie_l_ha' => 'Une dose par hl demande le volume de bouillie (L/ha).']);
            }
            $quantite = Ot::quantite((float) $ligne['dose'], $ligne['dose_unite'], $surface, $bouillie);
            if ($quantite <= 0) {
                throw ValidationException::withMessages(["produits.{$i}.dose" => 'Quantité nulle : dose trop petite.']);
            }
            $lignes[] = [
                'product_id' => $product->id,
                'dose' => $ligne['dose'],
                'dose_unite' => $ligne['dose_unite'],
                'quantite_prevue' => $quantite,
                'dar_jours' => $ligne['dar_jours'] ?? $product->dar_jours,
            ];
        }

        $attributs = [
            'type' => $v['type'],
            'bloc_id' => $bloc->id,
            'surface_ha' => $surface,
            'date_prevue' => $v['date_prevue'],
            'cible' => $v['cible'] ?? null,
            'stade' => $v['stade'] ?? null,
            'methode' => $v['methode'] ?? null,
            'bouillie_l_ha' => $bouillie,
            'operateur_id' => $v['operateur_id'] ?? null,
            'observations' => $v['observations'] ?? null,
        ];

        return [$attributs, $lignes, $secteurs->pluck('id')->all()];
    }
}
