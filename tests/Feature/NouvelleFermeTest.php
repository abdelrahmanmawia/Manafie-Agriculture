<?php

namespace Tests\Feature;

use App\Models\Bloc;
use App\Models\Culture;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\Plantation;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Sector;
use App\Models\User;
use App\Services\NouvelleFermeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A new farm of the group starts from another farm's settings (the same operations, cultures,
 * stock categories and catalog — never people, pointage, stock or bills) and its "Mise en route"
 * says what it still lacks.
 */
class NouvelleFermeTest extends TestCase
{
    use RefreshDatabase;

    private Farm $modele;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->modele = Farm::create(['name' => 'Persealand', 'box_weight_kg' => 60, 'campagne_debut_mois' => 10]);
        $banane = Culture::create(['farm_id' => $this->modele->id, 'name' => 'Banane', 'comptage' => 'pieds', 'unite_recolte' => 'régime', 'grades' => ['Extra', 'Cat 1']]);
        $banane->varietes()->create(['name' => 'Williams']);
        Culture::create(['farm_id' => $this->modele->id, 'name' => 'Ancienne', 'is_active' => false]);
        Operation::create(['farm_id' => $this->modele->id, 'name' => 'Récolte bananier', 'abbreviation' => 'Réc.B', 'culture_id' => $banane->id]);
        Operation::create(['farm_id' => $this->modele->id, 'name' => 'Gardiennage / Nuit', 'abbreviation' => 'G.N', 'unit_rate' => 10]);
        $engrais = ProductCategory::create(['farm_id' => $this->modele->id, 'name' => 'Engrais', 'is_engrais' => true, 'is_active' => true]);
        Product::create(['farm_id' => $this->modele->id, 'category_id' => $engrais->id, 'name' => 'NPK', 'unit_type' => 'kg', 'min_stock_level' => 50, 'unit_cost' => 12, 'is_active' => true]);
        Product::create(['farm_id' => $this->modele->id, 'category_id' => $engrais->id, 'name' => 'Arrêté', 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 0, 'is_active' => false]);
    }

    public function test_a_new_farm_takes_the_model_farms_settings(): void
    {
        $this->actingAs($this->admin)->post(route('farms.store'), [
            'name' => 'Ferme Souss', 'modele_id' => $this->modele->id, 'copier' => array_keys(NouvelleFermeService::ELEMENTS),
        ])->assertRedirect(route('farms.mise-en-route'))->assertSessionHas('success');

        $ferme = Farm::where('name', 'Ferme Souss')->first();
        $this->assertSame($ferme->id, session('active_farm_id'));
        $this->assertEquals(60, $ferme->box_weight_kg);
        $this->assertSame(10, (int) $ferme->campagne_debut_mois);

        // Active cultures with their varieties; an operation keeps its culture — the new farm's.
        $banane = Culture::where('farm_id', $ferme->id)->sole();
        $this->assertSame(['Extra', 'Cat 1'], $banane->grades);
        $this->assertSame(['Williams'], $banane->varietes->pluck('name')->all());
        $ops = Operation::where('farm_id', $ferme->id)->get()->keyBy('abbreviation');
        $this->assertSame($banane->id, $ops['Réc.B']->culture_id);
        $this->assertEquals(10, $ops['G.N']->unit_rate);

        // The catalog without the model's quantities, minimum or cost; inactive products stay behind.
        $categorie = ProductCategory::where('farm_id', $ferme->id)->sole();
        $this->assertTrue((bool) $categorie->is_engrais);
        $npk = Product::where('farm_id', $ferme->id)->sole();
        $this->assertSame([$categorie->id, 'NPK', 0.0, 0.0], [$npk->category_id, $npk->name, (float) $npk->min_stock_level, (float) $npk->unit_cost]);

        // The model farm itself is untouched.
        $this->assertSame(2, Operation::where('farm_id', $this->modele->id)->count());
    }

    public function test_a_farm_can_start_empty_or_take_only_part(): void
    {
        $this->actingAs($this->admin)->post(route('farms.store'), ['name' => 'Vide'])->assertSessionHasNoErrors();
        $vide = Farm::where('name', 'Vide')->first();
        $this->assertSame(0, Operation::where('farm_id', $vide->id)->count());

        // The products bring their categories; an operation of a culture not copied has none.
        $this->actingAs($this->admin)->post(route('farms.store'), ['name' => 'Partielle', 'modele_id' => $this->modele->id, 'copier' => ['operations', 'produits']]);
        $partielle = Farm::where('name', 'Partielle')->first();
        $this->assertSame(1, ProductCategory::where('farm_id', $partielle->id)->count());
        $this->assertSame(1, Product::where('farm_id', $partielle->id)->count());
        $this->assertSame(0, Culture::where('farm_id', $partielle->id)->count());
        $this->assertNull(Operation::where('farm_id', $partielle->id)->where('abbreviation', 'Réc.B')->value('culture_id'));
        $this->assertEquals(50, $partielle->box_weight_kg); // the default, not the model's

        // Same name twice, a manager or an unknown element: refused.
        $this->actingAs($this->admin)->post(route('farms.store'), ['name' => 'Vide'])->assertSessionHasErrors('name');
        $this->actingAs($this->admin)->post(route('farms.store'), ['name' => 'Autre', 'modele_id' => $this->modele->id, 'copier' => ['ouvriers']])->assertSessionHasErrors('copier.0');
        $manager = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->modele->id]);
        $this->actingAs($manager)->post(route('farms.store'), ['name' => 'Interdite'])->assertForbidden();
    }

    public function test_the_mise_en_route_follows_what_the_farm_has(): void
    {
        $ferme = Farm::create(['name' => 'Neuve']);
        $service = app(NouvelleFermeService::class);
        $etapes = collect($service->etapes($ferme))->keyBy('cle');
        $this->assertSame([0, 9], $service->avancement($etapes->all()));
        $this->assertSame('Aucun bloc', $etapes['structure']['etat']);

        $bloc = Bloc::create(['farm_id' => $ferme->id, 'name' => 'B1', 'area_ha' => 10]);
        $sector = Sector::create(['bloc_id' => $bloc->id, 'name' => 'S1']);
        $etapes = collect($service->etapes($ferme))->keyBy('cle');
        $this->assertFalse($etapes['structure']['fait']);
        $this->assertStringContainsString('1 sans surface', $etapes['structure']['etat']);

        $sector->update(['area_ha' => 10]);
        $culture = Culture::create(['farm_id' => $ferme->id, 'name' => 'Avocat']);
        Plantation::create(['sector_id' => $sector->id, 'culture_id' => $culture->id, 'nombre' => 100]);
        Operation::create(['farm_id' => $ferme->id, 'name' => 'Irrigation', 'abbreviation' => 'Irr']);
        Enterprise::create(['farm_id' => $ferme->id, 'name' => 'D1', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        User::factory()->create(['role' => 'data_entry', 'farm_id' => $ferme->id, 'acces_pointage' => 'saisie', 'acces_stock' => 'aucun']);
        $etapes = collect($service->etapes($ferme))->keyBy('cle');
        foreach (['structure', 'cultures', 'operations', 'divisions'] as $cle) {
            $this->assertTrue($etapes[$cle]['fait'], $cle);
        }
        // An account is enough; nobody in saisie Stock is said (the super admin can do it).
        $this->assertTrue($etapes['comptes']['fait']);
        $this->assertStringContainsString('personne en saisie Stock', $etapes['comptes']['etat']);
        $this->assertSame([5, 9], $service->avancement($etapes->all()));
    }

    public function test_who_sees_the_mise_en_route(): void
    {
        $ferme = Farm::create(['name' => 'Neuve']);

        $this->actingAs($this->admin)->withSession(['active_farm_id' => $ferme->id])->get(route('farms.mise-en-route'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/MiseEnRoute')->where('farm.name', 'Neuve')->where('faites', 0)->where('total', 9)->has('etapes', 11));
        // The Hub shows each farm's progress, and the Accueil a farm still being set up.
        $this->flushSession();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/SuperDashboard')->where('farms.0.mise_en_route', [0, 9])->has('elements', 5));
        $this->actingAs($this->admin)->withSession(['active_farm_id' => $ferme->id])->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('miseEnRoute', ['faites' => 0, 'total' => 9]));
        // Not once the farm has closed a period.
        $division = Enterprise::create(['farm_id' => $ferme->id, 'name' => 'D1', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        \App\Models\Quinzaine::create(['enterprise_id' => $division->id, 'label' => 'Q', 'start_date' => '2026-10-01', 'end_date' => '2026-10-15', 'is_closed' => true]);
        $this->actingAs($this->admin)->withSession(['active_farm_id' => $ferme->id])->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('miseEnRoute', null));

        $manager = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $ferme->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($manager)->get(route('farms.mise-en-route'))->assertOk();
        $pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $ferme->id, 'acces_pointage' => 'saisie']);
        $this->actingAs($pointeur)->get(route('farms.mise-en-route'))->assertForbidden();

        // Every step's link exists.
        foreach (app(NouvelleFermeService::class)->etapes($ferme) as $e) {
            $this->assertNotEmpty(route($e['route'], $e['params']));
        }
    }

    public function test_a_step_can_be_passed_and_the_reminder_hidden(): void
    {
        $ferme = Farm::create(['name' => 'Neuve']);
        $session = ['active_farm_id' => $ferme->id];

        // A step the farm has no use for counts as done, until taken back.
        $this->actingAs($this->admin)->withSession($session)->post(route('farms.mise-en-route.passer', [$ferme, 'stock']))->assertRedirect();
        $this->actingAs($this->admin)->withSession($session)->get(route('farms.mise-en-route'))
            ->assertInertia(fn (Assert $p) => $p->where('faites', 1)->where('etapes.9.cle', 'stock')->where('etapes.9.passee', true)->where('peutModifier', true));
        $this->actingAs($this->admin)->post(route('farms.mise-en-route.passer', [$ferme, 'stock']));
        $this->assertSame([], $ferme->fresh()->mise_en_route_passees);
        $this->actingAs($this->admin)->post(route('farms.mise-en-route.passer', [$ferme, 'inconnue']))->assertNotFound();

        // Hidden: no more on the Accueil nor the Hub; the page still opens, and it comes back.
        $this->actingAs($this->admin)->post(route('farms.mise-en-route.masquer', $ferme))->assertSessionHas('success');
        $this->actingAs($this->admin)->withSession($session)->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('miseEnRoute', null));
        $this->flushSession();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('farms.0.mise_en_route', null));
        $this->actingAs($this->admin)->withSession($session)->get(route('farms.mise-en-route'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->whereNot('farm.mise_en_route_masquee_at', null));
        $this->actingAs($this->admin)->post(route('farms.mise-en-route.masquer', $ferme), ['masquer' => false]);
        $this->assertNull($ferme->fresh()->mise_en_route_masquee_at);

        // The farm's responsable may; another farm's, or a pointeur, may not.
        $manager = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $ferme->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($manager)->post(route('farms.mise-en-route.masquer', $ferme))->assertRedirect();
        $autre = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->modele->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($autre)->post(route('farms.mise-en-route.passer', [$ferme, 'stock']))->assertForbidden();
        $pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $ferme->id, 'acces_pointage' => 'saisie']);
        $this->actingAs($pointeur)->post(route('farms.mise-en-route.masquer', $ferme))->assertForbidden();
    }
}
