<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Equipe;
use App\Models\Facture;
use App\Models\Farm;
use App\Models\Product;
use App\Models\Quinzaine;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The search box lists only what the account could open: each kind by its domain level, in its
 * farm, a division-locked account its division only and nothing farm-wide; every link opens.
 */
class RechercheTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private Enterprise $nord;

    private Enterprise $sud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farm = Farm::create(['name' => 'Ferme']);
        $this->nord = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'NORD', 'contract_type' => 'sans_contrat']);
        $this->sud = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'SUD', 'contract_type' => 'sans_contrat']);

        Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->nord->id, 'matricule' => 'N1', 'full_name' => 'ALAMI FATIMA', 'cin' => 'X100200', 'base_rate' => 97, 'is_active' => true]);
        Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->sud->id, 'matricule' => 'S1', 'full_name' => 'BENALI FATIMA', 'base_rate' => 97, 'is_active' => false]);
        Quinzaine::create(['enterprise_id' => $this->nord->id, 'label' => '1ère quinzaine décembre', 'start_date' => '2026-12-01', 'end_date' => '2026-12-15', 'is_closed' => true]);
        Quinzaine::create(['enterprise_id' => $this->sud->id, 'label' => '1ère quinzaine décembre', 'start_date' => '2026-12-01', 'end_date' => '2026-12-15', 'is_closed' => false]);
        Quinzaine::create(['enterprise_id' => $this->nord->id, 'label' => '2ème quinzaine décembre', 'start_date' => '2026-12-16', 'end_date' => '2026-12-31', 'is_closed' => false]);
        Equipe::create(['farm_id' => $this->farm->id, 'name' => 'FATIMA EQUIPE', 'is_active' => true]);
        Product::create(['farm_id' => $this->farm->id, 'name' => 'FATIMA BIO engrais', 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 10, 'is_active' => true]);
        $fournisseur = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'FATIMA SERVICES', 'is_active' => true]);
        Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $fournisseur->id, 'type' => 'electricite', 'numero' => 'FA-2026-77', 'designation' => 'Entretien transformateur', 'date_facture' => '2026-10-20', 'date_ref' => '2026-10-20', 'montant_ttc' => 120, 'statut' => 'a_payer']);

        // Another farm's of the same name are never listed.
        $autre = Farm::create(['name' => 'Autre']);
        $div = Enterprise::create(['farm_id' => $autre->id, 'name' => 'X', 'contract_type' => 'sans_contrat']);
        Employee::create(['farm_id' => $autre->id, 'enterprise_id' => $div->id, 'matricule' => 'A1', 'full_name' => 'AUTRE FATIMA', 'base_rate' => 97, 'is_active' => true]);
        Supplier::create(['farm_id' => $autre->id, 'name' => 'FATIMA AILLEURS', 'is_active' => true]);
    }

    private function compte(array $acces, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_technique' => 'aucun',
            'acces_irrigation' => 'aucun', 'acces_achats' => 'aucun',
        ], $acces, $extra));
    }

    private function groupes(User $user, string $q): array
    {
        $groupes = $this->actingAs($user)->getJson(route('recherche', ['q' => $q]))->assertOk()->json('groupes');

        return collect($groupes)->mapWithKeys(fn ($g) => [$g['type'] => array_column($g['resultats'], 'titre')])->all();
    }

    public function test_un_super_admin_trouve_tout_dans_sa_ferme_active(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withSession(['active_farm_id' => $this->farm->id]);

        $groupes = $this->groupes($admin, 'fatima');

        $this->assertSame(['ALAMI FATIMA', 'BENALI FATIMA'], $groupes['employe']);
        $this->assertSame(['FATIMA EQUIPE'], $groupes['equipe']);
        $this->assertSame(['FATIMA BIO engrais'], $groupes['produit']);
        $this->assertSame(['FATIMA SERVICES'], $groupes['fournisseur']);
        $this->assertSame(['N° FA-2026-77 · FATIMA SERVICES'], $groupes['facture']);
        $this->assertArrayNotHasKey('quinzaine', $groupes);
        // A bill is also found by what it is for.
        $this->assertSame(['facture' => ['N° FA-2026-77 · FATIMA SERVICES']], $this->groupes($admin, 'transformateur'));
    }

    public function test_un_super_admin_sans_ferme_active_ne_trouve_rien(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->assertSame([], $this->groupes($admin, 'fatima'));
    }

    public function test_chaque_type_suit_le_niveau_du_compte(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $this->assertSame(['produit', 'fournisseur'], array_keys($this->groupes($magasinier, 'fatima')));

        $achats = $this->compte(['acces_achats' => 'consultation']);
        $this->assertSame(['fournisseur', 'facture'], array_keys($this->groupes($achats, 'fatima')));

        $pointeur = $this->compte(['acces_pointage' => 'saisie']);
        $this->assertSame(['employe', 'equipe'], array_keys($this->groupes($pointeur, 'fatima')));
    }

    public function test_un_compte_verrouille_ne_voit_que_sa_division_et_rien_de_toute_la_ferme(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'saisie', 'acces_achats' => 'saisie', 'acces_stock' => 'consultation'], ['enterprise_id' => $this->nord->id]);

        $groupes = $this->groupes($pointeur, 'fatima');
        $this->assertSame(['ALAMI FATIMA'], $groupes['employe']);
        $this->assertArrayNotHasKey('facture', $groupes);
        $this->assertArrayNotHasKey('fournisseur', $groupes);

        $this->assertCount(2, $this->groupes($pointeur, 'décembre')['quinzaine']);
    }

    public function test_une_quinzaine_se_trouve_par_son_nom_une_date_ou_un_mois(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'consultation']);

        $this->assertCount(2, $this->groupes($pointeur, '1ère quinzaine')['quinzaine']);
        $this->assertCount(2, $this->groupes($pointeur, '15/12/2026')['quinzaine']);
        $this->assertCount(1, $this->groupes($pointeur, '20/12/2026')['quinzaine']);
        $this->assertCount(3, $this->groupes($pointeur, 'decembre 2026')['quinzaine']);
        $this->assertCount(3, $this->groupes($pointeur, '12/2026')['quinzaine']);
        $this->assertArrayNotHasKey('quinzaine', $this->groupes($pointeur, 'novembre 2026'));
    }

    public function test_un_ouvrier_se_trouve_par_son_cin_et_ses_mots_dans_le_desordre(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'consultation']);

        $this->assertSame(['ALAMI FATIMA'], $this->groupes($pointeur, 'x100200')['employe']);
        $this->assertSame(['ALAMI FATIMA'], $this->groupes($pointeur, 'fatima alami')['employe']);
    }

    public function test_les_liens_ouvrent_leur_page(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withSession(['active_farm_id' => $this->farm->id]);

        $groupes = $this->actingAs($admin)->getJson(route('recherche', ['q' => 'fatima']))->json('groupes');
        $groupes = array_merge($groupes, $this->actingAs($admin)->getJson(route('recherche', ['q' => 'décembre']))->json('groupes'));

        foreach ($groupes as $groupe) {
            foreach ($groupe['resultats'] as $r) {
                $this->assertStringStartsWith('/', $r['url']);
                $this->actingAs($admin)->get($r['url'])->assertOk();
            }
        }
    }

    public function test_moins_de_deux_lettres_ne_cherche_rien(): void
    {
        $this->assertSame([], $this->groupes($this->compte(['acces_pointage' => 'saisie']), 'f'));
    }
}
