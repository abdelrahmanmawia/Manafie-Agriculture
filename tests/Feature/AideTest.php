<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The guide follows the account's levels: a section per domain it can open, the writing steps
 * only with saisie, farm-wide pages not for a division-locked account; the Bienvenue card shows
 * a new account its first steps until it closes it.
 */
class AideTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farm = Farm::create(['name' => 'Ferme']);
    }

    private function compte(array $acces, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_technique' => 'aucun',
            'acces_irrigation' => 'aucun', 'acces_achats' => 'aucun',
        ], $acces, $extra));
    }

    public function test_un_magasinier_ne_voit_que_le_stock_en_saisie(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);

        $this->actingAs($magasinier)->get(route('aide'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Aide/Index')
                ->where('role', 'Magasinier')
                ->has('sections', 1)
                ->where('sections.0.domaine', 'stock')
                ->where('sections.0.niveau', 'saisie')
                ->where('niveaux.1.niveau', 'saisie')
                ->where('niveaux.0.niveau', 'aucun'));
    }

    public function test_un_responsable_en_consultation_na_pas_les_etapes_de_saisie(): void
    {
        $responsable = $this->compte(['acces_pointage' => 'consultation', 'acces_stock' => 'consultation', 'acces_achats' => 'consultation'], ['role' => 'farm_manager']);

        $sections = $this->actingAs($responsable)->get(route('aide'))->assertOk()->viewData('page')['props']['sections'];

        $this->assertSame(['pointage', 'stock', 'achats'], array_column($sections, 'domaine'));
        $this->assertSame(['consultation'], array_values(array_unique(array_column($sections, 'niveau'))));
        $textes = collect($sections)->flatMap(fn ($s) => array_column($s['etapes'], 'texte'))->implode(' ');
        $this->assertStringNotContainsString('Nouvelle Réception', $textes);
        $this->assertStringNotContainsString('clôturez', $textes);
        // Pointage and Stock read together: Charges de la ferme is listed.
        $this->assertContains('analytics.charges', collect($sections[0]['etapes'])->pluck('lien.route')->all());
    }

    public function test_un_compte_verrouille_sur_une_division_na_ni_achats_ni_pages_de_toute_la_ferme(): void
    {
        $division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'PERSEALAND', 'contract_type' => 'sans_contrat']);
        $pointeur = $this->compte(['acces_pointage' => 'saisie', 'acces_achats' => 'saisie', 'acces_stock' => 'consultation'], ['enterprise_id' => $division->id]);

        $page = $this->actingAs($pointeur)->get(route('aide'))->assertOk()->viewData('page')['props'];

        $this->assertSame(['pointage', 'stock'], array_column($page['sections'], 'domaine'));
        $this->assertSame('PERSEALAND', $page['division']);
        $routes = collect($page['sections'][0]['etapes'])->pluck('lien.route')->filter()->all();
        $this->assertNotContains('transport.summary.index', $routes);
    }

    public function test_un_irrigateur_a_sa_feuille_et_le_technicien_la_couvre_dans_technique(): void
    {
        $irrigateur = $this->compte(['acces_irrigation' => 'saisie']);
        $technicien = $this->compte(['acces_technique' => 'saisie', 'acces_irrigation' => 'saisie']);

        $this->assertSame(['irrigation'], array_column($this->actingAs($irrigateur)->get(route('aide'))->viewData('page')['props']['sections'], 'domaine'));
        $this->assertSame(['technique'], array_column($this->actingAs($technicien)->get(route('aide'))->viewData('page')['props']['sections'], 'domaine'));
    }

    public function test_le_super_admin_a_l_administration_en_premier(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->withSession(['active_farm_id' => $this->farm->id])->get(route('aide'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('role', 'Administrateur')
                ->where('sections.0.id', 'admin')
                ->has('sections', 5)); // irrigation is in Technique
    }

    public function test_un_compte_neuf_voit_bienvenue_jusqu_a_ne_plus_afficher(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'saisie']);

        $this->actingAs($pointeur)->get(route('aide'))
            ->assertInertia(fn (Assert $p) => $p->where('bienvenue.role', 'Pointeur')
                ->where('bienvenue.section', 'Pointage')
                ->where('bienvenue.etapes.0.lien.route', 'pointage.today')
                ->has('bienvenue.etapes', 4));

        $this->actingAs($pointeur)->from(route('aide'))->post(route('aide.vu'))->assertRedirect(route('aide'));

        $this->assertNotNull($pointeur->fresh()->guide_vu_at);
        $this->actingAs($pointeur->fresh())->get(route('aide'))->assertInertia(fn (Assert $p) => $p->where('bienvenue', null));
    }

    public function test_les_liens_du_guide_existent(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $sections = $this->actingAs($admin)->withSession(['active_farm_id' => $this->farm->id])->get(route('aide'))->viewData('page')['props']['sections'];

        foreach (collect($sections)->flatMap(fn ($s) => $s['etapes'])->pluck('lien')->filter() as $lien) {
            $this->assertNotEmpty(route($lien['route'], $lien['params'] ?? []), $lien['route']);
        }
    }
}
