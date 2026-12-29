<?php

namespace App\Services;

use App\Models\Bloc;
use App\Models\Culture;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Equipe;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\Plantation;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Quinzaine;
use App\Models\Sector;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TransportVehicle;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A new farm of the group: started from another farm's settings (copier()) — the same operation
 * names and codes, cultures, stock categories and catalog, so the farms read alike and can be
 * compared — and its "Mise en route" (etapes()): what it still lacks before it can be run.
 * Nothing about people, pointage, stock quantities or bills is ever copied.
 */
class NouvelleFermeService
{
    /** What can be copied from a model farm, in the order it is copied. */
    public const ELEMENTS = [
        'cultures' => 'Les cultures et leurs variétés',
        'operations' => 'Les opérations (noms et codes)',
        'categories' => 'Les catégories de stock',
        'produits' => 'Le catalogue des produits (sans quantités ni prix)',
        'reglages' => 'Le poids par caisse et le mois de début de campagne',
    ];

    /**
     * Copies $elements of $modele into $ferme (a farm just created, empty). Products need their
     * categories, so 'produits' brings 'categories' with it. Returns how many of each were copied.
     */
    public function copier(Farm $modele, Farm $ferme, array $elements): array
    {
        $elements = array_values(array_intersect(array_keys(self::ELEMENTS), $elements));
        if (in_array('produits', $elements, true) && ! in_array('categories', $elements, true)) {
            $elements[] = 'categories';
        }
        $copie = array_fill_keys($elements, 0);

        DB::transaction(function () use ($modele, $ferme, $elements, &$copie) {
            $cultures = [];
            if (in_array('cultures', $elements, true)) {
                foreach (Culture::where('farm_id', $modele->id)->where('is_active', true)->with('varietes')->get() as $c) {
                    $nouvelle = Culture::create(['farm_id' => $ferme->id] + $c->only(['name', 'comptage', 'unite_recolte', 'poids_unite_kg', 'grades', 'is_active']));
                    foreach ($c->varietes as $v) {
                        $nouvelle->varietes()->create(['name' => $v->name]);
                    }
                    $cultures[$c->id] = $nouvelle->id;
                    $copie['cultures']++;
                }
            }

            if (in_array('operations', $elements, true)) {
                foreach (Operation::where('farm_id', $modele->id)->orderBy('id')->get() as $o) {
                    Operation::create(['farm_id' => $ferme->id, 'name' => $o->name, 'abbreviation' => $o->abbreviation, 'unit_rate' => $o->unit_rate,
                        'culture_id' => $o->culture_id ? ($cultures[$o->culture_id] ?? null) : null]);
                    $copie['operations']++;
                }
            }

            $categories = [];
            if (in_array('categories', $elements, true)) {
                foreach (ProductCategory::where('farm_id', $modele->id)->where('is_active', true)->get() as $cat) {
                    $categories[$cat->id] = ProductCategory::create(['farm_id' => $ferme->id]
                        + $cat->only(['name', 'is_vehicle_related', 'is_carburant', 'is_engrais', 'is_phyto', 'is_active']))->id;
                    $copie['categories']++;
                }
            }

            if (in_array('produits', $elements, true)) {
                foreach (Product::where('farm_id', $modele->id)->where('is_active', true)->get() as $p) {
                    if ($p->category_id && ! isset($categories[$p->category_id])) {
                        continue; // its category is inactive: not part of the catalog
                    }
                    Product::create(['farm_id' => $ferme->id, 'category_id' => $p->category_id ? $categories[$p->category_id] : null,
                        'name' => $p->name, 'unit_type' => $p->unit_type, 'matiere_active' => $p->matiere_active, 'dar_jours' => $p->dar_jours,
                        'composition' => $p->composition, 'densite' => $p->densite,
                        // The farm's own minimum and cost come with its own stock.
                        'min_stock_level' => 0, 'unit_cost' => 0, 'is_active' => true]);
                    $copie['produits']++;
                }
            }

            if (in_array('reglages', $elements, true)) {
                $ferme->update($modele->only(['box_weight_kg', 'campagne_debut_mois']));
                $copie['reglages'] = 1;
            }
        });

        return $copie;
    }

    /**
     * What the farm needs before it can be run, in the order it is set up: each step done or not,
     * a short state, and the page that does it (its domain, for whoever can open it). `optionnel`
     * steps don't count against the farm being ready.
     */
    public function etapes(Farm $farm): array
    {
        $f = $farm->id;
        $blocs = Bloc::where('farm_id', $f)->get(['id', 'area_ha']);
        $secteurs = Sector::whereIn('bloc_id', $blocs->pluck('id'))->get(['id', 'area_ha']);
        $sansSurface = $blocs->filter(fn ($b) => ! ((float) $b->area_ha > 0))->count() + $secteurs->filter(fn ($s) => ! ((float) $s->area_ha > 0))->count();
        $cultures = Culture::where('farm_id', $f)->count();
        $plantations = Plantation::whereIn('sector_id', $secteurs->pluck('id'))->count();
        $operations = Operation::where('farm_id', $f)->count();
        $divisions = Enterprise::where('farm_id', $f)->get(['id', 'contract_type', 'invoiced_to_client', 'mo_declaree']);
        $quinzaines = Quinzaine::whereIn('enterprise_id', $divisions->pluck('id'))->count();
        $ouvriers = Employee::where('farm_id', $f)->where('is_active', true)->whereNull('site_separe')->count();
        $sansEquipe = Employee::where('farm_id', $f)->where('is_active', true)->whereNull('site_separe')->whereNull('equipe_id')->count();
        $equipes = Equipe::where('farm_id', $f)->where('is_active', true)->count();
        $vehicules = TransportVehicle::where('farm_id', $f)->where('is_active', true)->count();
        $comptes = User::where('farm_id', $f)->get();
        $saisie = fn (string $domaine) => $comptes->contains(fn ($u) => $u->peutSaisir($domaine));
        $produits = Product::where('farm_id', $f)->where('is_active', true)->count();
        $stockOuvert = StockMovement::whereHas('product', fn ($q) => $q->where('farm_id', $f))->exists();
        $fournisseurs = Supplier::where('farm_id', $f)->where('is_active', true)->count();
        $settings = ['route' => 'farms.settings', 'params' => ['farm' => $f], 'domaine' => 'pointage'];
        $passees = $farm->mise_en_route_passees ?? [];

        // A step the farm has no use for is passed (counted as done) until someone takes it back.
        return array_map(fn ($e) => $e + ['passee' => ! $e['fait'] && in_array($e['cle'], $passees, true)], [
            ['cle' => 'structure', 'titre' => 'Blocs et secteurs', 'fait' => $blocs->isNotEmpty() && $secteurs->isNotEmpty() && $sansSurface === 0,
                'etat' => $blocs->isEmpty() ? 'Aucun bloc' : "{$blocs->count()} blocs, {$secteurs->count()} secteurs".($sansSurface ? " — {$sansSurface} sans surface" : ''),
                'aide' => 'Chaque bloc et secteur avec sa surface : les charges par hectare en dépendent.'] + $settings,
            ['cle' => 'cultures', 'titre' => 'Cultures et ce qui est planté où', 'fait' => $cultures > 0 && $plantations > 0,
                'etat' => $cultures ? "{$cultures} cultures, {$plantations} plantations" : 'Aucune culture',
                'aide' => 'Dans chaque secteur, « Ce qui est planté » : les coûts par culture et par arbre en dépendent.'] + $settings,
            ['cle' => 'operations', 'titre' => 'Opérations', 'fait' => $operations > 0, 'etat' => $operations ? "{$operations} opérations" : 'Aucune opération',
                'aide' => 'Les travaux pointés chaque jour, avec leur code de la fiche.'] + $settings,
            ['cle' => 'divisions', 'titre' => 'Divisions', 'fait' => $divisions->isNotEmpty(), 'etat' => $divisions->isEmpty() ? 'Aucune division' : "{$divisions->count()} divisions",
                'aide' => 'Une par fiche de pointage : intérim, déclarée ou à la tâche, chacune avec son tarif.', 'route' => 'pointage.index', 'params' => [], 'domaine' => 'pointage'],
            ['cle' => 'ouvriers', 'titre' => 'Ouvriers', 'fait' => $ouvriers > 0, 'etat' => $ouvriers ? "{$ouvriers} ouvriers actifs" : 'Aucun ouvrier',
                'aide' => 'Chacun dans sa division, avec son CIN et son RIB.', 'route' => 'employees.index', 'params' => [], 'domaine' => 'pointage'],
            ['cle' => 'equipes', 'titre' => 'Équipes', 'fait' => $equipes > 0,
                'etat' => $equipes ? "{$equipes} équipes".($sansEquipe ? " — {$sansEquipe} ouvriers sans équipe" : '') : 'Aucune équipe',
                'aide' => "Le pointage du matin se fait par équipe, chef d'équipe en tête.", 'route' => 'equipes.index', 'params' => [], 'domaine' => 'pointage'],
            ['cle' => 'transport', 'titre' => 'Transport du personnel', 'fait' => $vehicules > 0, 'optionnel' => true,
                'etat' => $vehicules ? "{$vehicules} véhicules" : 'Aucun véhicule actif', 'aide' => 'Seulement si un transporteur amène les ouvriers.',
                'route' => 'transport.vehicles.index', 'params' => [], 'domaine' => 'pointage'],
            ['cle' => 'quinzaine', 'titre' => 'Première quinzaine', 'fait' => $quinzaines > 0, 'etat' => $quinzaines ? "{$quinzaines} quinzaines" : 'Aucune période ouverte',
                'aide' => 'Ouverte pour toutes les divisions à la fois.', 'route' => 'pointage.quinzaines', 'params' => [], 'domaine' => 'pointage'],
            // The super admin can run a farm's pointage or stock himself: a missing saisie is said, not required.
            ['cle' => 'comptes', 'titre' => 'Comptes', 'fait' => $comptes->isNotEmpty(),
                'etat' => $comptes->isEmpty() ? 'Aucun compte' : "{$comptes->count()} comptes".($saisie('pointage') ? '' : ' — personne en saisie Pointage (le super admin seulement)').($saisie('stock') ? '' : ' — personne en saisie Stock (le super admin seulement)'),
                'aide' => 'Au moins le pointeur (saisie Pointage) et le magasinier (saisie Stock).', 'route' => 'users.index', 'params' => [], 'domaine' => 'admin'],
            ['cle' => 'stock', 'titre' => 'Catalogue et stock de départ', 'fait' => $produits > 0 && $stockOuvert,
                'etat' => ! $produits ? 'Aucun produit' : "{$produits} produits".($stockOuvert ? '' : ' — stock de départ pas encore compté'),
                'aide' => 'Le stock de départ se saisit par un comptage (Inventaire → Comptage).', 'route' => 'stock.inventory.comptage', 'params' => [], 'domaine' => 'stock'],
            ['cle' => 'fournisseurs', 'titre' => 'Fournisseurs', 'fait' => $fournisseurs > 0, 'optionnel' => true,
                'etat' => $fournisseurs ? "{$fournisseurs} fournisseurs" : 'Aucun fournisseur', 'aide' => 'Pour les réceptions et les factures.',
                'route' => 'achats.fournisseurs.index', 'params' => [], 'domaine' => 'achats'],
        ]);
    }

    /** The steps' keys, to pass one. */
    public function cles(): array
    {
        return ['structure', 'cultures', 'operations', 'divisions', 'ouvriers', 'equipes', 'transport', 'quinzaine', 'comptes', 'stock', 'fournisseurs'];
    }

    /** [done, counted]: the required steps done (or passed) over the required steps. */
    public function avancement(array $etapes): array
    {
        $requises = array_filter($etapes, fn ($e) => empty($e['optionnel']));

        return [count(array_filter($requises, fn ($e) => $e['fait'] || ! empty($e['passee']))), count($requises)];
    }
}
