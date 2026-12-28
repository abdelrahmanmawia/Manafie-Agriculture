<?php

namespace Tests\Feature;

use App\Models\Facture;
use App\Models\Farm;
use App\Models\FuelTransaction;
use App\Models\Product;
use App\Models\StockInventory;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ValorisationStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The magasinier works in quantities (MasquerPrix: no price sent to him, none taken from him);
 * the responsable d'achat's purchase bill lines price his réceptions and set the reference
 * price, and the CUMP is replayed so the sorties follow (ValorisationStockService).
 */
class ValorisationStockTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $magasinier;

    private User $acheteur;

    private Supplier $fournisseur;

    private Product $engrais;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00');

        $this->farm = Farm::create(['name' => 'Ferme']);
        $this->magasinier = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'saisie', 'acces_achats' => 'aucun']);
        $this->acheteur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'consultation', 'acces_achats' => 'saisie']);
        $this->fournisseur = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'AGRO SUD']);
        $this->engrais = Product::create(['farm_id' => $this->farm->id, 'name' => 'NPK', 'unit_type' => 'kg',
            'min_stock_level' => 0, 'unit_cost' => 10, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function recevoir(float $quantite, string $date, array $plus = [], ?User $par = null): void
    {
        $this->actingAs($par ?? $this->magasinier)->post(route('stock.movements.in'), [
            'product_id' => $this->engrais->id, 'quantity' => $quantite, 'supplier_id' => $this->fournisseur->id, 'date' => $date,
        ] + $plus)->assertSessionHasNoErrors();
    }

    private function sortir(float $quantite, string $date): void
    {
        $this->actingAs($this->magasinier)->post(route('stock.manual-entries.store'), [
            'product_id' => $this->engrais->id, 'entry_type' => 'consumption', 'quantity' => $quantite, 'date' => $date,
        ])->assertSessionHasNoErrors();
    }

    private function facturer(array $lignes, string $date = '2026-11-15', array $plus = [])
    {
        return $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $plus + [
            'supplier_id' => $this->fournisseur->id, 'type' => 'achats', 'numero' => 'F-'.$date, 'date_facture' => $date,
            'montant_ttc' => 5000, 'statut' => 'a_payer', 'lignes' => $lignes,
        ]);
    }

    private function cump(): float
    {
        return (float) StockInventory::where('product_id', $this->engrais->id)->value('average_cost');
    }

    public function test_the_magasinier_gets_no_price_and_his_price_is_ignored(): void
    {
        $this->recevoir(100, '2026-11-01', ['unit_cost' => 99]);
        $reception = StockMovement::sole();
        $this->assertEqualsWithDelta(10, (float) $reception->unit_cost, 0.01, 'his typed price is not taken: the reference price is');

        $this->actingAs($this->magasinier)->get(route('stock.movements.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.voit_prix', false)
                ->where('stockMovements.data.0.quantity', '100.00')
                ->missing('stockMovements.data.0.unit_cost')
                ->missing('stockMovements.data.0.total_cost')
                ->missing('products.0.unit_cost'));
        $this->actingAs($this->magasinier)->get(route('stock.products.index'))->assertOk()
            ->assertDontSee('unit_cost', false)->assertDontSee('average_cost', false)
            // The page is rendered again without its prices: Ziggy's routes must still be in it.
            ->assertSee('const Ziggy', false);

        // The reports that are only money are not his.
        $this->actingAs($this->magasinier)->get(route('stock.reports.inventory-value'))->assertForbidden();
        $this->actingAs($this->magasinier)->get(route('stock.reports.cost-per-vehicle'))->assertForbidden();

        // A product he edits keeps the price he can't see.
        $this->actingAs($this->magasinier)->put(route('stock.products.update', $this->engrais), [
            'name' => 'NPK 20', 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 1, 'is_active' => true,
        ]);
        $this->assertEqualsWithDelta(10, (float) $this->engrais->fresh()->unit_cost, 0.01);

        // Whoever sees prices still has them.
        $this->actingAs($this->acheteur)->get(route('stock.movements.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.voit_prix', true)->has('stockMovements.data.0.unit_cost'));
    }

    public function test_bill_lines_price_the_receptions_and_the_sorties_follow(): void
    {
        $this->recevoir(100, '2026-11-01');
        $this->recevoir(50, '2026-11-05');
        $this->sortir(40, '2026-11-06');
        $this->recevoir(30, '2026-11-10');
        $this->assertEqualsWithDelta(10, $this->cump(), 0.01);

        // One line for the first two réceptions (150 kg at 12), the third has no bill yet.
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 150, 'prix_unitaire' => 12]])->assertSessionHasNoErrors();

        $receptions = StockMovement::where('movement_type', 'in')->orderBy('id')->get();
        $this->assertSame([12.0, 12.0, 12.0], $receptions->map(fn ($m) => (float) $m->unit_cost)->all(),
            'the unbilled one takes the new reference price');
        $this->assertNotNull($receptions[0]->facture_ligne_id);
        $this->assertNotNull($receptions[1]->facture_ligne_id);
        $this->assertNull($receptions[2]->facture_ligne_id, 'à valoriser');
        $this->assertEqualsWithDelta(12, (float) $this->engrais->fresh()->unit_cost, 0.01, 'the latest line is the reference price');
        $this->assertEqualsWithDelta(12, $this->cump(), 0.01);
        $sortie = StockMovement::where('movement_type', 'out')->sole();
        $this->assertEqualsWithDelta(480, (float) $sortie->total_cost, 0.01, 'the sortie is re-priced at the CUMP of its time');
        $this->assertSame(1, ValorisationStockService::aValoriser($this->farm->id)->count());

        // The second bill prices the last réception at 15: CUMP (110 × 12 + 30 × 15) / 140.
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 30, 'prix_unitaire' => 15]], '2026-11-18')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(15, (float) $receptions[2]->fresh()->unit_cost, 0.01);
        $this->assertEqualsWithDelta(round((110 * 12 + 30 * 15) / 140, 2), $this->cump(), 0.01);
        $this->assertSame(0, ValorisationStockService::aValoriser($this->farm->id)->count());

        // A réception arriving later takes what is left of no line: à valoriser at the reference.
        $this->recevoir(10, '2026-11-19');
        $this->assertEqualsWithDelta(15, (float) StockMovement::where('movement_type', 'in')->latest('id')->first()->unit_cost, 0.01);
        $this->assertSame(1, ValorisationStockService::aValoriser($this->farm->id)->count());

        // The responsable d'achat sees them on the bills page.
        $this->actingAs($this->acheteur)->get(route('achats.factures.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('aValoriser', 1)->where('aValoriser.0.quantite', 10)
                ->has('produits', 1)->where('typesLignes', ['achats', 'carburant']));
    }

    public function test_a_line_with_quantity_left_prices_the_next_reception(): void
    {
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 80, 'prix_unitaire' => 11]])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(11, (float) $this->engrais->fresh()->unit_cost, 0.01);

        $this->recevoir(50, '2026-11-16');
        $this->recevoir(30, '2026-11-17');
        $this->recevoir(5, '2026-11-18');
        $lies = StockMovement::where('movement_type', 'in')->orderBy('id')->pluck('facture_ligne_id');
        $this->assertNotNull($lies[0]);
        $this->assertNotNull($lies[1]);
        $this->assertNull($lies[2], 'past the line\'s 80 kg');
    }

    public function test_deleting_or_editing_a_bill_puts_its_receptions_back(): void
    {
        $this->engrais->update(['unit_cost' => 0]);
        $this->recevoir(100, '2026-11-01');
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 100, 'prix_unitaire' => 12]], '2026-11-02');
        $ancienne = Facture::sole();
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 1, 'prix_unitaire' => 9]], '2026-11-01', ['numero' => 'AUTRE']);
        $this->assertEqualsWithDelta(12, (float) StockMovement::where('movement_type', 'in')->sole()->unit_cost, 0.01);

        // Lines edited: re-matched on the new price.
        $this->actingAs($this->acheteur)->post(route('achats.factures.update', $ancienne), [
            'supplier_id' => $this->fournisseur->id, 'type' => 'achats', 'numero' => 'F-1', 'date_facture' => '2026-11-02',
            'montant_ttc' => 5000, 'statut' => 'a_payer', 'lignes' => [['product_id' => $this->engrais->id, 'quantite' => 100, 'prix_unitaire' => 13]],
        ])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(13, (float) StockMovement::where('movement_type', 'in')->sole()->unit_cost, 0.01);
        $this->assertEqualsWithDelta(13, $this->cump(), 0.01);

        // Deleted: the réception goes back to the reference price without it (the other bill's 9).
        $this->actingAs($this->acheteur)->delete(route('achats.factures.destroy', $ancienne))->assertSessionHasNoErrors();
        $reception = StockMovement::where('movement_type', 'in')->sole();
        $this->assertNull($reception->facture_ligne_id);
        $this->assertEqualsWithDelta(9, (float) $reception->unit_cost, 0.01);
        $this->assertEqualsWithDelta(9, (float) $this->engrais->fresh()->unit_cost, 0.01);
        $this->assertEqualsWithDelta(9, $this->cump(), 0.01);
    }

    public function test_only_purchase_bills_keep_lines(): void
    {
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 5, 'prix_unitaire' => 3]], '2026-11-02', ['type' => 'entretien'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, Facture::sole()->lignes()->count());
        $this->assertEqualsWithDelta(10, (float) $this->engrais->fresh()->unit_cost, 0.01);

        $this->facturer([['product_id' => null, 'quantite' => 0, 'prix_unitaire' => '']], '2026-11-03')
            ->assertSessionHasErrors(['lignes.0.product_id', 'lignes.0.quantite', 'lignes.0.prix_unitaire']);
    }

    public function test_a_cancelled_reception_frees_its_line(): void
    {
        $this->recevoir(40, '2026-11-01');
        $this->recevoir(40, '2026-11-02');
        $this->facturer([['product_id' => $this->engrais->id, 'quantite' => 40, 'prix_unitaire' => 12]]);
        [$premiere, $seconde] = StockMovement::where('movement_type', 'in')->orderBy('id')->get()->all();
        $this->assertNotNull($premiere->facture_ligne_id);
        $this->assertNull($seconde->facture_ligne_id);

        $this->actingAs($this->magasinier)->post(route('stock.movements.annuler', $premiere), ['motif' => 'Doublon'])->assertSessionHasNoErrors();
        $this->assertNull($premiere->fresh()->facture_ligne_id);
        $this->assertNotNull($seconde->fresh()->facture_ligne_id, 'the line goes to the réception still in stock');
        $this->assertEqualsWithDelta(12, $this->cump(), 0.01);
        $this->assertEqualsWithDelta(40, (float) StockInventory::where('product_id', $this->engrais->id)->value('quantity_on_hand'), 0.01);
    }

    public function test_the_replay_finds_the_cump_the_movements_left(): void
    {
        // A price typed by someone who sees prices, counts, a cancellation and sorties.
        $this->recevoir(100, '2026-11-01', ['unit_cost' => 8], $this->acheteurStock());
        $this->sortir(30, '2026-11-02');
        $this->recevoir(50, '2026-11-03', ['unit_cost' => 14], $this->acheteurStock());
        $this->sortir(20, '2026-11-04');
        $this->actingAs($this->magasinier)->post(route('stock.inventory.comptage.store'), [
            'date' => '2026-11-05', 'lignes' => [['product_id' => $this->engrais->id, 'counted_quantity' => 95]],
        ]);
        $this->recevoir(20, '2026-11-06', ['unit_cost' => 20], $this->acheteurStock());
        $derniere = StockMovement::where('movement_type', 'in')->latest('id')->first();
        $this->actingAs($this->magasinier)->post(route('stock.movements.annuler', $derniere), ['motif' => 'Erreur'])->assertSessionHasNoErrors();
        $this->sortir(10, '2026-11-07');

        $avant = StockMovement::orderBy('id')->get(['id', 'unit_cost', 'total_cost'])->toArray();
        $cump = $this->cump();
        $this->assertEqualsWithDelta($cump, app(ValorisationStockService::class)->rejouer($this->engrais->id, false), 0.01);
        app(ValorisationStockService::class)->rejouer($this->engrais->id);
        $this->assertEqualsWithDelta($cump, $this->cump(), 0.01);
        foreach (StockMovement::orderBy('id')->get(['id', 'unit_cost', 'total_cost'])->toArray() as $i => $m) {
            $this->assertEqualsWithDelta((float) $avant[$i]['total_cost'], (float) $m['total_cost'], 0.011, "movement {$m['id']}");
        }
    }

    public function test_a_fill_up_follows_the_new_price(): void
    {
        $categorie = \App\Models\ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Carburant', 'is_carburant' => true]);
        $gasoil = Product::create(['farm_id' => $this->farm->id, 'category_id' => $categorie->id, 'name' => 'Gasoil', 'unit_type' => 'liters',
            'min_stock_level' => 0, 'unit_cost' => 10, 'is_active' => true]);
        $vehicule = \App\Models\Vehicle::create(['farm_id' => $this->farm->id, 'asset_type' => 'vehicle', 'name' => 'Tracteur', 'type' => 'tractor', 'status' => 'active']);
        $this->actingAs($this->magasinier)->post(route('stock.movements.in'), [
            'product_id' => $gasoil->id, 'quantity' => 500, 'supplier_id' => $this->fournisseur->id, 'date' => '2026-11-01',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->magasinier)->post(route('stock.manual-entries.store'), [
            'product_id' => $gasoil->id, 'entry_type' => 'consumption', 'quantity' => 100, 'date' => '2026-11-02', 'vehicle_id' => $vehicule->id,
        ])->assertSessionHasNoErrors();

        $this->facturer([['product_id' => $gasoil->id, 'quantite' => 500, 'prix_unitaire' => 11.5]], '2026-11-03', ['type' => 'carburant'])
            ->assertSessionHasNoErrors();
        $plein = FuelTransaction::sole();
        $this->assertEqualsWithDelta(11.5, (float) $plein->unit_price_per_liter, 0.01);
        $this->assertEqualsWithDelta(1150, (float) $plein->total_cost, 0.01);
    }

    /** Stock saisie and Achats: sees and types prices (the super admin's case). */
    private function acheteurStock(): User
    {
        return User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'saisie', 'acces_achats' => 'saisie']);
    }
}
