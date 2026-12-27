<?php

namespace Tests\Feature;

use App\Models\Bloc;
use App\Models\Culture;
use App\Models\Farm;
use App\Models\Harvest;
use App\Models\Parcelle;
use App\Models\Plantation;
use App\Models\Sector;
use App\Models\User;
use App\Services\CultureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A farm's crops (cultures, their varieties) and what is planted where; a secteur's and its
 * parcelles' trees are their plantations' (counted cultures only); a harvest has its culture,
 * variety and whether it was sold.
 */
class CultureTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $pointeur;

    private Bloc $bloc;

    private Sector $sector;

    private Parcelle $p1;

    private Parcelle $p2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farm = Farm::create(['name' => 'Persealand', 'box_weight_kg' => 20]);
        $this->pointeur = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie']);
        $this->bloc = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B3']);
        $this->sector = Sector::create(['bloc_id' => $this->bloc->id, 'name' => 'S1', 'area_ha' => 10, 'total_trees' => 0]);
        $this->p1 = Parcelle::create(['bloc_id' => $this->bloc->id, 'sector_id' => $this->sector->id, 'name' => 'P1', 'area_ha' => 5, 'total_trees' => 0]);
        $this->p2 = Parcelle::create(['bloc_id' => $this->bloc->id, 'sector_id' => $this->sector->id, 'name' => 'P2', 'area_ha' => 5, 'total_trees' => 0]);
    }

    private function culture(string $name, string $comptage = 'arbres', array $extra = []): Culture
    {
        $this->actingAs($this->pointeur)->post(route('farms.cultures.store', $this->farm), [
            'name' => $name, 'comptage' => $comptage, 'varietes' => $extra['varietes'] ?? '', 'grades' => $extra['grades'] ?? '',
            'unite_recolte' => $extra['unite_recolte'] ?? null, 'poids_unite_kg' => $extra['poids_unite_kg'] ?? null,
        ])->assertSessionHasNoErrors();

        return Culture::where('name', $name)->firstOrFail();
    }

    private function planter(Culture $culture, array $data)
    {
        return $this->actingAs($this->pointeur)->post(route('farms.plantations.store', $this->sector), ['culture_id' => $culture->id] + $data);
    }

    public function test_a_culture_keeps_its_varieties_grades_and_harvest_unit(): void
    {
        $banane = $this->culture('Banane', 'pieds', ['varietes' => "Grande Naine, Williams\nGrande Naine", 'grades' => 'Extra; Choix', 'unite_recolte' => 'régime', 'poids_unite_kg' => 25]);

        $this->assertSame(['Grande Naine', 'Williams'], $banane->varietes->pluck('name')->all());
        $this->assertSame(['Extra', 'Choix'], $banane->grades);
        $this->assertSame('régime', $banane->unite_recolte);
        $this->assertEquals(25, $banane->poids_unite_kg);

        // An edit adds the new varieties typed; the same name twice on a farm is refused.
        $this->actingAs($this->pointeur)->put(route('farms.cultures.update', $banane), ['name' => 'Banane', 'comptage' => 'pieds', 'varietes' => 'Williams, Dwarf Cavendish'])->assertSessionHasNoErrors();
        $this->assertSame(['Dwarf Cavendish', 'Grande Naine', 'Williams'], $banane->fresh()->varietes->pluck('name')->all());
        $this->actingAs($this->pointeur)->post(route('farms.cultures.store', $this->farm), ['name' => 'Banane', 'comptage' => 'pieds'])->assertSessionHasErrors('name');

        $this->actingAs($this->pointeur)->get(route('farms.settings', $this->farm))->assertInertia(fn (Assert $page) => $page
            ->component('Admin/FarmSettings')
            ->where('cultures.0.name', 'Banane')
            ->has('cultures.0.varietes', 3)
            ->has('comptages.surface'));
    }

    public function test_the_secteurs_and_parcelles_trees_are_their_plantations(): void
    {
        $avocat = $this->culture('Avocat', 'arbres', ['varietes' => 'Hass, Fuerte']);
        $banane = $this->culture('Banane', 'pieds');
        $legumes = $this->culture('Légumes', 'surface');
        [$fuerte, $hass] = $avocat->varietes->all();

        $this->planter($avocat, ['parcelle_id' => $this->p1->id, 'variete_id' => $hass->id, 'nombre' => 900])->assertSessionHasNoErrors();
        $this->planter($avocat, ['parcelle_id' => $this->p1->id, 'variete_id' => $fuerte->id, 'nombre' => 100])->assertSessionHasNoErrors();
        $this->planter($banane, ['parcelle_id' => $this->p2->id, 'nombre' => 400, 'surface_ha' => 0.5, 'annee_plantation' => 2024])->assertSessionHasNoErrors();
        $this->planter($legumes, ['surface_ha' => 0.3])->assertSessionHasNoErrors();

        $this->assertSame(1000, $this->p1->fresh()->total_trees);
        $this->assertSame(400, $this->p2->fresh()->total_trees);
        $this->assertSame(1400, $this->sector->fresh()->total_trees); // vegetables have no trees

        // What's needed depends on how the culture is counted; a variety of another culture or a
        // parcelle of another secteur is refused.
        $this->planter($avocat, ['surface_ha' => 1])->assertSessionHasErrors('nombre');
        $this->planter($legumes, ['nombre' => 5])->assertSessionHasErrors('surface_ha');
        $this->planter($banane, ['variete_id' => $hass->id, 'nombre' => 5])->assertSessionHasErrors('variete_id');
        $autre = Sector::create(['bloc_id' => $this->bloc->id, 'name' => 'S2']);
        $ailleurs = Parcelle::create(['bloc_id' => $this->bloc->id, 'sector_id' => $autre->id, 'name' => 'P9']);
        $this->planter($avocat, ['parcelle_id' => $ailleurs->id, 'nombre' => 5])->assertSessionHasErrors('parcelle_id');

        // Changing or removing a line follows through.
        $ligne = Plantation::where('variete_id', $fuerte->id)->first();
        $this->actingAs($this->pointeur)->put(route('farms.plantations.update', $ligne), ['culture_id' => $avocat->id, 'parcelle_id' => $this->p1->id, 'variete_id' => $fuerte->id, 'nombre' => 150])->assertSessionHasNoErrors();
        $this->assertSame(1050, $this->p1->fresh()->total_trees);
        $this->actingAs($this->pointeur)->delete(route('farms.plantations.destroy', $ligne));
        $this->assertSame(900, $this->p1->fresh()->total_trees);
        $this->assertSame(1300, $this->sector->fresh()->total_trees);

        // A culture turned to "surface" stops counting.
        $this->actingAs($this->pointeur)->put(route('farms.cultures.update', $banane), ['name' => 'Banane', 'comptage' => 'surface'])->assertSessionHasNoErrors();
        $this->assertSame(900, $this->sector->fresh()->total_trees);

        // Removing a parcelle takes its plantations and its trees with it.
        $this->actingAs($this->pointeur)->delete(route('farms.parcelles.destroy', $this->p1));
        $this->assertSame(0, $this->sector->fresh()->total_trees);
    }

    public function test_a_planted_culture_or_variety_cant_be_deleted(): void
    {
        $avocat = $this->culture('Avocat', 'arbres', ['varietes' => 'Hass, Zutano']);
        $hass = $avocat->varietes->firstWhere('name', 'Hass');
        $zutano = $avocat->varietes->firstWhere('name', 'Zutano');
        $this->planter($avocat, ['variete_id' => $hass->id, 'nombre' => 10]);

        $this->actingAs($this->pointeur)->delete(route('farms.cultures.destroy', $avocat))->assertSessionHas('error');
        $this->actingAs($this->pointeur)->delete(route('farms.varietes.destroy', $hass))->assertSessionHas('error');
        $this->actingAs($this->pointeur)->delete(route('farms.varietes.destroy', $zutano))->assertSessionHas('success');
        $this->assertDatabaseHas('varietes', ['id' => $hass->id]);
        $this->assertDatabaseMissing('varietes', ['id' => $zutano->id]);

        $vide = $this->culture('Fraise');
        $this->actingAs($this->pointeur)->delete(route('farms.cultures.destroy', $vide))->assertSessionHas('success');
    }

    public function test_only_the_pointeur_of_the_farm_changes_them(): void
    {
        $avocat = $this->culture('Avocat');
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($responsable)->post(route('farms.cultures.store', $this->farm), ['name' => 'Banane', 'comptage' => 'pieds'])->assertSessionHas('error');
        $this->actingAs($responsable)->post(route('farms.plantations.store', $this->sector), ['culture_id' => $avocat->id, 'nombre' => 5])->assertSessionHas('error');
        $this->actingAs($responsable)->get(route('farms.settings', $this->farm))->assertOk();

        $autreFerme = Farm::create(['name' => 'Autre']);
        $autre = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $autreFerme->id, 'acces_pointage' => 'saisie']);
        $this->actingAs($autre)->put(route('farms.cultures.update', $avocat), ['name' => 'X', 'comptage' => 'arbres'])->assertForbidden();
        $this->actingAs($autre)->post(route('farms.plantations.store', $this->sector), ['culture_id' => $avocat->id, 'nombre' => 5])->assertForbidden();
        $this->assertSame(1, Culture::count());
        $this->assertSame(0, Plantation::count());
    }

    public function test_a_harvest_has_its_culture_variety_and_destination(): void
    {
        $avocat = $this->culture('Avocat', 'arbres', ['varietes' => 'Hass, Fuerte']);
        $banane = $this->culture('Banane', 'pieds', ['varietes' => 'Williams', 'unite_recolte' => 'régime', 'poids_unite_kg' => 25]);
        $hass = $avocat->varietes->firstWhere('name', 'Hass');
        $williams = $banane->varietes->first();
        $this->planter($avocat, ['variete_id' => $hass->id, 'nombre' => 10]);

        $this->actingAs($this->pointeur)->get(route('harvests.index'))->assertInertia(fn (Assert $page) => $page
            ->where('cultures.0.name', 'Avocat')
            ->where('cultures.0.poids_unite_kg', 20) // the farm's box weight, none of its own
            ->where('cultures.0.secteurs.'.$this->sector->id, [$hass->id])
            ->where('cultures.1.unite', 'régime'));

        $base = ['bloc_id' => $this->bloc->id, 'sector_id' => $this->sector->id, 'date' => '2026-12-20'];
        $this->actingAs($this->pointeur)->post(route('harvests.store'), $base + ['culture_id' => $avocat->id, 'variete_id' => $hass->id, 'boxes_count' => 10, 'unit_price_dh' => 12])->assertSessionHasNoErrors();
        $this->actingAs($this->pointeur)->post(route('harvests.store'), $base + ['culture_id' => $banane->id, 'variete_id' => $williams->id, 'boxes_count' => 4, 'unit_price_dh' => 5, 'destination' => 'non_vendu'])->assertSessionHasNoErrors();

        $vendue = Harvest::where('culture_id', $avocat->id)->first();
        $this->assertSame('Hass', $vendue->variety);
        $this->assertEquals(200, $vendue->estimated_kg);
        $this->assertEquals(2400, $vendue->total_revenue_dh);
        $this->assertSame('vendu', $vendue->destination);

        $gardee = Harvest::where('culture_id', $banane->id)->first();
        $this->assertEquals(100, $gardee->estimated_kg); // 4 régimes × 25 kg
        $this->assertNull($gardee->unit_price_dh);
        $this->assertEquals(0, $gardee->total_revenue_dh);
        $this->assertSame('non_vendu', $gardee->destination);

        // Weighing it doesn't give it a revenue either.
        $this->actingAs($this->pointeur)->post(route('harvests.bulkWeigh'), ['harvest_ids' => [$gardee->id], 'weighing_type' => 'total', 'total_weight_kg' => 90]);
        $this->assertEquals(0, $gardee->fresh()->total_revenue_dh);

        // A culture is required, of this farm, and a variety of that culture.
        $this->actingAs($this->pointeur)->post(route('harvests.store'), $base + ['boxes_count' => 1])->assertSessionHasErrors('culture_id');
        $this->actingAs($this->pointeur)->post(route('harvests.store'), $base + ['culture_id' => $banane->id, 'variete_id' => $hass->id, 'boxes_count' => 1])->assertSessionHasErrors('variete_id');
        $ailleurs = Culture::create(['farm_id' => Farm::create(['name' => 'Autre'])->id, 'name' => 'Datte']);
        $this->actingAs($this->pointeur)->post(route('harvests.store'), $base + ['culture_id' => $ailleurs->id, 'boxes_count' => 1])->assertSessionHasErrors('culture_id');
        $this->assertSame(2, Harvest::count());
    }

    public function test_the_snapshot_seeder_turns_the_old_avocado_columns_into_plantations(): void
    {
        $culture = CultureService::planterAvocat($this->farm->id, [
            $this->p1->id => ['Hass' => 900, 'Fuerte' => 100, 'Lambhass' => 0, 'Zutano' => 0],
            $this->p2->id => ['Hass' => 0, 'Fuerte' => 0, 'Lambhass' => 3, 'Zutano' => 50],
        ]);

        $this->assertSame('Avocat', $culture->name);
        $this->assertEquals(20, $culture->poids_unite_kg);
        $this->assertSame(['Fuerte', 'Hass', 'Lambhass', 'Zutano'], $culture->varietes()->pluck('name')->all());
        $this->assertSame(4, Plantation::count());
        $this->assertSame(1000, $this->p1->fresh()->total_trees);
        $this->assertSame(53, $this->p2->fresh()->total_trees);
        $this->assertSame(1053, $this->sector->fresh()->total_trees);
    }

    public function test_an_operation_can_belong_to_one_culture(): void
    {
        $banane = $this->culture('Banane', 'pieds');
        $this->actingAs($this->pointeur)->post(route('farms.operations.store', $this->farm), ['name' => 'Récolte banane', 'culture_id' => $banane->id])->assertSessionHasNoErrors();
        $op = \App\Models\Operation::where('name', 'Récolte banane')->first();
        $this->assertSame($banane->id, $op->culture_id);

        // Cleared on an edit without one; another farm's culture is refused.
        $this->actingAs($this->pointeur)->put(route('farms.operations.update', $op), ['name' => 'Récolte banane', 'culture_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($op->fresh()->culture_id);
        $ailleurs = Culture::create(['farm_id' => Farm::create(['name' => 'Autre'])->id, 'name' => 'Datte']);
        $this->actingAs($this->pointeur)->put(route('farms.operations.update', $op), ['name' => 'Récolte banane', 'culture_id' => $ailleurs->id])->assertSessionHasErrors('culture_id');

        // A culture with operations isn't deleted.
        $op->fresh()->update(['culture_id' => $banane->id]);
        $this->actingAs($this->pointeur)->delete(route('farms.cultures.destroy', $banane))->assertSessionHas('error');
        $this->assertDatabaseHas('cultures', ['id' => $banane->id]);
    }

    public function test_the_migration_tags_the_banana_and_garden_operations(): void
    {
        $ops = collect(['Récolte banane', 'CONTRÔLE SERRE BANNANIER', 'Contrôle Serre', 'Jardin', 'Entretien culture bananier', 'Récolte', 'Irrigation'])
            ->mapWithKeys(fn ($n) => [$n => \App\Models\Operation::create(['farm_id' => $this->farm->id, 'name' => $n])]);
        (require database_path('migrations/2026_01_01_000068_add_culture_id_to_operations.php'))->tagger();

        $banane = Culture::where('farm_id', $this->farm->id)->where('name', 'Banane')->first();
        $legumes = Culture::where('farm_id', $this->farm->id)->where('name', 'Légumes')->first();
        $this->assertSame('pieds', $banane->comptage);
        $this->assertSame('surface', $legumes->comptage);
        foreach (['Récolte banane', 'CONTRÔLE SERRE BANNANIER', 'Contrôle Serre', 'Entretien culture bananier'] as $n) {
            $this->assertSame($banane->id, $ops[$n]->fresh()->culture_id, $n);
        }
        $this->assertSame($legumes->id, $ops['Jardin']->fresh()->culture_id);
        $this->assertNull($ops['Récolte']->fresh()->culture_id);
        $this->assertNull($ops['Irrigation']->fresh()->culture_id);
    }
}
