<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Facture;
use App\Models\Farm;
use App\Models\Product;
use App\Models\StockInventory;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The group's direction: reads the farms it is given (or all), one at a time like the super
 * admin, never writes anything, and compares them on Vue groupe.
 */
class DirectionTest extends TestCase
{
    use RefreshDatabase;

    private Farm $a;

    private Farm $b;

    private Farm $c;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->a = Farm::create(['name' => 'Persealand']);
        $this->b = Farm::create(['name' => 'Ferme Souss']);
        $this->c = Farm::create(['name' => 'Ferme Gharb']);
        foreach ([[$this->a, 100, 10], [$this->b, 50, 4]] as [$farm, $qte, $cump]) {
            $p = Product::create(['farm_id' => $farm->id, 'name' => 'NPK', 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 1, 'is_active' => true]);
            StockInventory::create(['product_id' => $p->id, 'quantity_on_hand' => $qte, 'quantity_reserved' => 0, 'average_cost' => $cump]);
        }
        $regie = Supplier::create(['farm_id' => $this->a->id, 'name' => 'REGIE']);
        Facture::create(['farm_id' => $this->a->id, 'supplier_id' => $regie->id, 'type' => 'electricite', 'date_facture' => '2026-10-05', 'date_ref' => '2026-10-05', 'montant_ttc' => 700, 'statut' => 'a_payer']);
    }

    /** A direction account reading farms A and B (not C), the level given on each domain. */
    private function direction(array $niveaux = [], bool $toutes = false): User
    {
        $user = User::factory()->create($niveaux + [
            'role' => 'direction', 'farm_id' => null, 'toutes_fermes' => $toutes,
            'acces_pointage' => 'consultation', 'acces_stock' => 'consultation', 'acces_technique' => 'consultation',
            'acces_irrigation' => 'aucun', 'acces_achats' => 'consultation',
        ]);
        if (! $toutes) {
            $user->fermesDirection()->sync([$this->a->id, $this->b->id]);
        }

        return $user;
    }

    public function test_the_admin_creates_a_direction_account_that_cannot_be_given_saisie(): void
    {
        $base = ['name' => 'Direction', 'email' => 'dir@example.test', 'password' => 'secret-123', 'role' => 'direction',
            'acces_pointage' => 'consultation', 'acces_stock' => 'consultation', 'acces_technique' => 'aucun', 'acces_irrigation' => 'aucun', 'acces_achats' => 'consultation'];

        // No farm ticked, or a saisie level: refused.
        $this->actingAs($this->admin)->post(route('users.store'), $base)->assertSessionHasErrors('fermes');
        $this->actingAs($this->admin)->post(route('users.store'), ['fermes' => [$this->a->id], 'acces_stock' => 'saisie'] + $base)->assertSessionHasErrors('acces_stock');

        $this->actingAs($this->admin)->post(route('users.store'), ['fermes' => [$this->a->id, $this->b->id], 'farm_id' => $this->c->id] + $base)->assertSessionHasNoErrors();
        $user = User::where('email', 'dir@example.test')->sole();
        $this->assertNull($user->farm_id);
        $this->assertFalse($user->toutes_fermes);
        $this->assertEqualsCanonicalizing([$this->a->id, $this->b->id], $user->fermesLisiblesIds());

        // Every farm, those created later included: the list goes.
        $this->actingAs($this->admin)->put(route('users.update', $user), ['toutes_fermes' => true] + $base)->assertSessionHasNoErrors();
        $this->assertCount(0, $user->fermesDirection()->get());
        $this->assertCount(3, $user->fresh()->fermesLisiblesIds());
        $nouvelle = Farm::create(['name' => 'Ferme Doukkala']);
        $this->assertContains($nouvelle->id, $user->fresh()->fermesLisiblesIds());

        // A level stored as saisie still reads as consultation.
        $user->forceFill(['acces_pointage' => 'saisie'])->save();
        $this->assertSame('consultation', $user->fresh()->acces('pointage'));
        $this->assertFalse($user->fresh()->peutSaisir('pointage'));
    }

    public function test_it_opens_only_its_farms_and_lands_on_vue_groupe(): void
    {
        $user = $this->direction();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('groupe.index'));
        $this->actingAs($user)->get(route('pointage.today'))->assertRedirect(route('dashboard'));

        $this->actingAs($user)->post(route('farms.activate', $this->c))->assertForbidden();
        $this->actingAs($user)->post(route('farms.activate', $this->b))->assertRedirect(route('dashboard'));
        $this->assertSame($this->b->id, session('active_farm_id'));
        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/FarmDashboard')->where('farm.id', $this->b->id)->where('activeFarm.id', $this->b->id));
        $this->actingAs($user)->get(route('stock.inventory.index'))->assertOk();
        $this->actingAs($user)->get(route('pointage.today'))->assertOk();

        // A farm taken away while the session had it open: it reads as none.
        $user->fermesDirection()->detach($this->b->id);
        $this->actingAs($user->fresh())->get(route('stock.inventory.index'))->assertRedirect(route('dashboard'));
        $this->assertNull(session('active_farm_id'));

        $this->actingAs($user)->post(route('farms.deactivate'))->assertRedirect(route('dashboard'));
        $this->actingAs($user)->get(route('users.index'))->assertForbidden();
    }

    public function test_it_never_writes_anything(): void
    {
        $user = $this->direction();
        $this->actingAs($user)->post(route('farms.activate', $this->a));
        $produits = Product::count();

        // Inside a domain group, and on routes outside them.
        $this->actingAs($user)->from(route('stock.products.index'))->post(route('stock.products.store'), ['name' => 'Nouveau', 'unit_type' => 'kg'])
            ->assertRedirect(route('stock.products.index'))->assertSessionHas('error');
        $this->actingAs($user)->post(route('farms.store'), ['name' => 'Autre'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('enterprises.store'), ['farm_id' => $this->a->id, 'name' => 'X', 'contract_type' => 'sans_contrat', 'default_brut_rate' => 80])->assertSessionHas('error');
        $this->actingAs($user)->patchJson(route('farms.updateSettings', $this->a), ['name' => 'Renommée'])->assertForbidden();
        $this->assertSame($produits, Product::count());
        $this->assertSame(0, Enterprise::count());
        $this->assertSame('Persealand', $this->a->fresh()->name);
        $this->assertSame(3, Farm::count());

        // Its own things still go through.
        $this->actingAs($user)->post(route('aide.vu'))->assertSessionDoesntHaveErrors();
        $this->assertNotNull($user->fresh()->guide_vu_at);
        $this->actingAs($user)->post(route('logout'))->assertRedirect();
    }

    public function test_vue_groupe_puts_its_farms_side_by_side(): void
    {
        $user = $this->direction();

        $this->actingAs($user)->get(route('groupe.index', ['periode' => 'mois', 'mois' => '2026-10']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/VueGroupe')
                ->has('fermes', 2)
                ->where('fermes.0.name', 'Ferme Souss')
                ->where('fermes.0.stock_valeur', 200)
                ->where('fermes.1.name', 'Persealand')
                ->where('fermes.1.stock_valeur', 1000)
                ->where('fermes.1.impayees', 1)
                ->where('fermes.1.impayees_ttc', 700)
                ->where('total.stock_valeur', 1200)
                ->where('total.impayees_ttc', 700)
                ->where('precedente.from', '2026-09-01')
                ->where('domaines.charges', true)
                ->has('fermes.0.groupes')
                ->has('fermes.0.presents'));

        // Without Achats, no bills column; without Stock, no stock nor charges.
        $sans = $this->direction(['acces_achats' => 'aucun', 'acces_stock' => 'aucun']);
        $this->actingAs($sans)->get(route('groupe.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('domaines.achats', false)->where('domaines.charges', false)
                ->missing('fermes.0.impayees')->missing('fermes.0.stock_valeur')->missing('fermes.0.total')->has('fermes.0.presents'));

        // The super admin sees every farm; another account, none of it.
        $this->actingAs($this->admin)->get(route('groupe.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('fermes', 3));
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->a->id, 'acces_pointage' => 'consultation', 'acces_stock' => 'consultation']);
        $this->actingAs($responsable)->get(route('groupe.index'))->assertForbidden();

        $this->actingAs($user)->get(route('groupe.export', ['periode' => 'mois', 'mois' => '2026-10']))->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=Vue_groupe_20261001_20261031.xlsx');
    }

    public function test_the_guide_has_its_section(): void
    {
        $user = $this->direction();
        $this->actingAs($user)->get(route('aide'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('sections.0.id', 'groupe')->where('role', 'Direction du groupe (consultation)'));
    }
}
