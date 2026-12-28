<?php

namespace Tests\Feature;

use App\Exports\RegistreTraitementsExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\Harvest;
use App\Models\ManualStockEntry;
use App\Models\OrdreTraitement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Sector;
use App\Models\StockInventory;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\OrdreTraitementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Treatment orders: the technicien writes them, the magasinier executes them (their products
 * leave the magasin as sorties on the bloc), and a phyto product's DAR keeps the zone from being
 * harvested for a while.
 */
class OrdreTraitementTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $technicien;

    private User $magasinier;

    private Bloc $bloc;

    private Sector $s1;

    private Sector $s2;

    private Product $engrais;

    private Product $fongicide;

    private Employee $operateur;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 09:00');

        $this->farm = Farm::create(['name' => 'Ferme']);
        $this->technicien = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'consultation', 'acces_technique' => 'saisie', 'acces_achats' => 'consultation']);
        $this->magasinier = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'saisie', 'acces_technique' => 'aucun', 'acces_achats' => 'consultation']);

        $this->bloc = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B2', 'area_ha' => 30]);
        $this->s1 = Sector::create(['bloc_id' => $this->bloc->id, 'name' => 'S1', 'area_ha' => 10]);
        $this->s2 = Sector::create(['bloc_id' => $this->bloc->id, 'name' => 'S2', 'area_ha' => 20]);

        $engrais = ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Engrais', 'is_engrais' => true]);
        $phyto = ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Pesticides', 'is_phyto' => true]);
        $this->engrais = Product::create(['farm_id' => $this->farm->id, 'name' => 'Nitrate de potasse', 'category_id' => $engrais->id, 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 99, 'is_active' => true]);
        $this->fongicide = Product::create(['farm_id' => $this->farm->id, 'name' => 'Cuprogel', 'category_id' => $phyto->id, 'unit_type' => 'liters', 'min_stock_level' => 0, 'unit_cost' => 99, 'is_active' => true, 'matiere_active' => 'Cuivre', 'dar_jours' => 14]);
        $this->reception($this->engrais, 500, 10);
        $this->reception($this->fongicide, 20, 160);

        $division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'D', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->operateur = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => 'OP', 'full_name' => 'OPERATEUR', 'base_rate' => 97.44, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reception(Product $product, float $quantity, float $cost): void
    {
        $this->actingAs($this->magasinier)->post(route('stock.movements.in'), [
            'product_id' => $product->id, 'quantity' => $quantity, 'unit_cost' => $cost, 'date' => '2026-11-01',
        ])->assertSessionHasNoErrors();
    }

    private function onHand(Product $product): float
    {
        return (float) StockInventory::where('product_id', $product->id)->value('quantity_on_hand');
    }

    private function ordre(array $extra = []): array
    {
        return array_merge([
            'type' => 'phyto',
            'bloc_id' => $this->bloc->id,
            'secteurs' => [$this->s1->id],
            'date_prevue' => '2026-11-10',
            'bouillie_l_ha' => 1000,
            'cible' => 'Anthracnose',
            'operateur_id' => $this->operateur->id,
            'produits' => [
                ['product_id' => $this->fongicide->id, 'dose' => 0.1, 'dose_unite' => 'hl'],  // 0.1 L/hl × 1000 L/ha × 10 ha / 100 = 10 L
                ['product_id' => $this->engrais->id, 'dose' => 5, 'dose_unite' => 'ha'],        // 5 kg/ha × 10 ha = 50 kg
            ],
        ], $extra);
    }

    private function creer(array $extra = []): OrdreTraitement
    {
        $this->actingAs($this->technicien)->post(route('technique.traitements.store'), $this->ordre($extra))->assertSessionHasNoErrors();

        return OrdreTraitement::latest('id')->first();
    }

    private function executer(OrdreTraitement $ordre, array $quantites = [], string $date = '2026-11-10')
    {
        return $this->actingAs($this->magasinier)->post(route('technique.traitements.executer', $ordre), [
            'date_execution' => $date, 'quantites' => $quantites,
        ]);
    }

    public function test_an_order_computes_its_area_and_quantities_and_takes_nothing_out_yet(): void
    {
        $ordre = $this->creer();

        $this->assertSame(1, $ordre->numero);
        $this->assertSame('prevu', $ordre->statut);
        $this->assertEqualsWithDelta(10, $ordre->surface_ha, 0.001); // S1 only
        $lignes = $ordre->produits()->get()->keyBy('product_id');
        $this->assertEqualsWithDelta(10, $lignes[$this->fongicide->id]->quantite_prevue, 0.01);
        $this->assertEqualsWithDelta(50, $lignes[$this->engrais->id]->quantite_prevue, 0.01);
        $this->assertSame(14, $lignes[$this->fongicide->id]->dar_jours); // the product's DAR by default
        $this->assertSame($this->technicien->id, $ordre->responsable_id);
        $this->assertEqualsWithDelta(20, $this->onHand($this->fongicide), 0.01);
        $this->assertSame(0, ManualStockEntry::count());

        // No secteur: the whole bloc; the next order gets the next number.
        $suivant = $this->creer(['secteurs' => [], 'produits' => [['product_id' => $this->engrais->id, 'dose' => 2, 'dose_unite' => 'ha']]]);
        $this->assertSame(2, $suivant->numero);
        $this->assertEqualsWithDelta(30, $suivant->surface_ha, 0.001);
        $this->assertEqualsWithDelta(60, $suivant->produits()->value('quantite_prevue'), 0.01);
    }

    public function test_a_dose_per_hl_needs_the_bouillie_and_a_secteur_must_be_of_the_bloc(): void
    {
        $this->actingAs($this->technicien)->post(route('technique.traitements.store'), $this->ordre(['bouillie_l_ha' => null]))
            ->assertSessionHasErrors('bouillie_l_ha');

        $autre = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B3', 'area_ha' => 5]);
        $ailleurs = Sector::create(['bloc_id' => $autre->id, 'name' => 'S9', 'area_ha' => 5]);
        $this->actingAs($this->technicien)->post(route('technique.traitements.store'), $this->ordre(['secteurs' => [$ailleurs->id]]))
            ->assertSessionHasErrors('secteurs');
        $this->assertSame(0, OrdreTraitement::count());
    }

    public function test_executing_takes_the_quantities_used_out_as_sorties_on_the_bloc_at_the_cump(): void
    {
        $ordre = $this->creer();
        $ligne = $ordre->produits()->where('product_id', $this->engrais->id)->first();

        $this->executer($ordre, [$ligne->id => 45])->assertSessionHasNoErrors();

        $ordre->refresh();
        $this->assertSame('execute', $ordre->statut);
        $this->assertSame('2026-11-10', $ordre->date_execution->toDateString());
        $this->assertSame($this->magasinier->id, $ordre->execute_par);
        $this->assertEqualsWithDelta(455, $this->onHand($this->engrais), 0.01); // what was used, not what was planned
        $this->assertEqualsWithDelta(10, $this->onHand($this->fongicide), 0.01);  // a line left out: as planned

        $sorties = ManualStockEntry::where('ordre_traitement_id', $ordre->id)->get()->keyBy('product_id');
        $this->assertCount(2, $sorties);
        $sortie = $sorties[$this->fongicide->id];
        $this->assertSame('consumption', $sortie->entry_type);
        $this->assertSame($this->bloc->id, $sortie->bloc_id);
        $this->assertSame($this->s1->id, $sortie->sector_id); // its only secteur
        $this->assertSame($this->operateur->id, $sortie->employee_id);
        $movement = StockMovement::where('reference_type', 'manual_entry')->where('reference_id', $sortie->id)->sole();
        $this->assertEqualsWithDelta(1600, $movement->total_cost, 0.01); // 10 L at the CUMP 160, not the catalog 99
        $this->assertEqualsWithDelta(45, $ligne->fresh()->quantite_reelle, 0.01);

        // Done once.
        $this->executer($ordre)->assertSessionHasErrors('ordre');
        $this->assertEqualsWithDelta(10, $this->onHand($this->fongicide), 0.01);
    }

    public function test_an_execution_beyond_the_stock_takes_nothing_out(): void
    {
        $ordre = $this->creer();
        $ligne = $ordre->produits()->where('product_id', $this->fongicide->id)->first();

        $this->executer($ordre, [$ligne->id => 25])->assertSessionHasErrors("quantites.{$ligne->id}");

        $this->assertSame('prevu', $ordre->fresh()->statut);
        $this->assertEqualsWithDelta(500, $this->onHand($this->engrais), 0.01); // the engrais line didn't go either
        $this->assertSame(0, ManualStockEntry::count());
    }

    public function test_taking_an_execution_back_returns_the_products_and_its_sorties_are_the_orders_own(): void
    {
        $ordre = $this->creer();
        $this->executer($ordre)->assertSessionHasNoErrors();
        $sortie = ManualStockEntry::where('ordre_traitement_id', $ordre->id)->first();

        // A sortie of the order isn't edited or deleted on its own.
        $this->actingAs($this->magasinier)->delete(route('stock.manual-entries.destroy', $sortie->id))
            ->assertSessionHas('error', "Cette sortie vient de l'ordre de traitement OT-000001 : annulez son exécution depuis Traitements.");
        $this->actingAs($this->magasinier)->put(route('stock.manual-entries.update', $sortie->id), ['quantity' => 1])
            ->assertSessionHas('error');
        $this->assertNotNull($sortie->fresh());

        $this->actingAs($this->magasinier)->post(route('technique.traitements.annuler-execution', $ordre))->assertSessionHasNoErrors();

        $ordre->refresh();
        $this->assertSame('prevu', $ordre->statut);
        $this->assertNull($ordre->date_execution);
        $this->assertNull($ordre->produits()->first()->quantite_reelle);
        $this->assertEqualsWithDelta(20, $this->onHand($this->fongicide), 0.01);
        $this->assertEqualsWithDelta(500, $this->onHand($this->engrais), 0.01);
        $this->assertSame(0, ManualStockEntry::count());
        $this->assertSame(0, StockMovement::where('movement_type', 'out')->count());
    }

    public function test_only_a_planned_order_is_edited_or_cancelled(): void
    {
        $ordre = $this->creer();
        $this->actingAs($this->technicien)->put(route('technique.traitements.update', $ordre), $this->ordre(['secteurs' => [$this->s2->id]]))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(20, $ordre->fresh()->surface_ha, 0.001);
        $this->assertEqualsWithDelta(100, $ordre->produits()->where('product_id', $this->engrais->id)->value('quantite_prevue'), 0.01);

        $this->executer($ordre)->assertSessionHasNoErrors();
        $this->actingAs($this->technicien)->put(route('technique.traitements.update', $ordre), $this->ordre())->assertSessionHasErrors('ordre');
        $this->actingAs($this->technicien)->post(route('technique.traitements.annuler', $ordre))->assertSessionHasErrors('ordre');

        $autre = $this->creer();
        $this->actingAs($this->technicien)->post(route('technique.traitements.annuler', $autre), ['motif_annulation' => 'Pluie'])->assertSessionHasNoErrors();
        $this->assertSame('annule', $autre->fresh()->statut);
        $this->executer($autre->fresh())->assertSessionHasErrors('ordre');
    }

    public function test_the_technicien_writes_the_magasinier_executes_and_both_read(): void
    {
        $ordre = $this->creer();

        // The technicien doesn't take stock out; the magasinier doesn't write orders.
        $this->actingAs($this->technicien)->post(route('technique.traitements.executer', $ordre), ['date_execution' => '2026-11-10', 'quantites' => []])
            ->assertSessionHas('error');
        $this->actingAs($this->magasinier)->post(route('technique.traitements.store'), $this->ordre())->assertForbidden();
        $this->assertSame(1, OrdreTraitement::count());

        foreach ([$this->technicien, $this->magasinier] as $user) {
            $this->actingAs($user)->get(route('technique.traitements.index'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Technique/Traitements/Index')
                    ->where('ordres.data.0.numero', 'OT-000001')
                    ->where('ordres.data.0.zone', 'B2 (S1)')
                    ->where('employees.0.full_name', 'OPERATEUR')); // the operators to pick from
        }

        // A pointeur sees none of it; a technicien alone lands on the orders.
        $pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie', 'acces_stock' => 'aucun', 'acces_technique' => 'aucun']);
        $this->actingAs($pointeur)->get(route('technique.traitements.index'))->assertForbidden();
        $seul = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_technique' => 'saisie']);
        $this->actingAs($seul)->get(route('dashboard'))->assertRedirect(route('technique.traitements.index'));
    }

    public function test_another_farms_order_and_bloc_are_out_of_reach(): void
    {
        $ordre = $this->creer();
        $autreFerme = Farm::create(['name' => 'Autre']);
        $intrus = User::factory()->create(['role' => 'data_entry', 'farm_id' => $autreFerme->id, 'acces_stock' => 'saisie', 'acces_technique' => 'saisie']);

        $this->actingAs($intrus)->post(route('technique.traitements.annuler', $ordre))->assertForbidden();
        $this->actingAs($intrus)->post(route('technique.traitements.executer', $ordre), ['date_execution' => '2026-11-10', 'quantites' => []])->assertForbidden();
        $this->actingAs($intrus)->get(route('technique.traitements.pdf', $ordre))->assertForbidden();
        $this->actingAs($intrus)->post(route('technique.traitements.store'), $this->ordre())->assertSessionHasErrors('bloc_id');
        $this->assertSame('prevu', $ordre->fresh()->statut);
    }

    public function test_the_dar_holds_the_zone_until_its_harvest_date(): void
    {
        $ordre = $this->creer();
        $this->executer($ordre, [], '2026-11-05')->assertSessionHasNoErrors();

        $this->assertSame('2026-11-19', OrdreTraitementService::recolteAutorisee($ordre->fresh()->load('produits'))->toDateString()); // 5/11 + 14 days
        $this->assertCount(1, OrdreTraitementService::darEnCours($this->farm->id, null, $this->bloc->id, $this->s1->id));
        $this->assertCount(0, OrdreTraitementService::darEnCours($this->farm->id, null, $this->bloc->id, $this->s2->id)); // S1 only was treated
        $this->assertCount(0, OrdreTraitementService::darEnCours($this->farm->id, Carbon::parse('2026-11-19')));

        // A harvest there is held until confirmed.
        $pointeur = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie']);
        $harvest = ['bloc_id' => $this->bloc->id, 'sector_id' => $this->s1->id, 'date' => '2026-11-10', 'culture_id' => \App\Models\Culture::create(['farm_id' => $this->farm->id, 'name' => 'Avocat'])->id, 'boxes_count' => 10];
        $this->actingAs($pointeur)->post(route('harvests.store'), $harvest)
            ->assertSessionHasErrors(['dar' => 'Délai avant récolte en cours : B2 (S1) traité le 05/11/2026 (OT-000001), récolte autorisée à partir du 19/11/2026.']);
        $this->assertSame(0, Harvest::count());
        $this->actingAs($pointeur)->post(route('harvests.store'), $harvest + ['confirmer_dar' => true])->assertSessionHasNoErrors();
        $this->actingAs($pointeur)->post(route('harvests.store'), ['sector_id' => $this->s2->id] + $harvest)->assertSessionHasNoErrors();
        $this->assertSame(2, Harvest::count());

        // The Accueil lists it.
        $this->actingAs($pointeur)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('technique.dar.0.zone', 'B2 (S1)')
            ->where('technique.dar.0.jusquau', '2026-11-19'));
    }

    public function test_the_register_lists_each_product_of_the_orders_done(): void
    {
        $fait = $this->creer();
        $this->executer($fait, [], '2026-11-05')->assertSessionHasNoErrors();
        $this->creer(); // planned only: not in the register

        Excel::fake();
        $this->actingAs($this->technicien)->get(route('technique.traitements.registre', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk();
        Excel::assertDownloaded('Registre des traitements 01112026-30112026.xlsx', function (RegistreTraitementsExport $export) {
            $ws = (new \PhpOffice\PhpSpreadsheet\Spreadsheet)->getActiveSheet();
            $event = new \Maatwebsite\Excel\Events\AfterSheet(new \Maatwebsite\Excel\Sheet($ws), $export);
            $export->registerEvents()[\Maatwebsite\Excel\Events\AfterSheet::class]($event);

            $lignes = collect(range(5, 6))->map(fn ($r) => [$ws->getCell("B{$r}")->getValue(), $ws->getCell("G{$r}")->getValue(), $ws->getCell("H{$r}")->getValue(), (float) $ws->getCell("L{$r}")->getValue()]);
            $this->assertEqualsCanonicalizing([['OT-000001', 'Cuprogel', 'Cuivre', 10.0], ['OT-000001', 'Nitrate de potasse', '', 50.0]], $lignes->all());
            $this->assertSame('TOTAL', $ws->getCell('A7')->getValue());
            $this->assertSame('=SUM(N5:N6)', $ws->getCell('N7')->getValue());
            $this->assertEqualsWithDelta(2100, $ws->getCell('N7')->getCalculatedValue(), 0.01); // 1600 + 50 × 10

            return true;
        });
    }

    public function test_the_order_prints(): void
    {
        $ordre = $this->creer();
        $this->actingAs($this->magasinier)->get(route('technique.traitements.pdf', $ordre))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }
}
