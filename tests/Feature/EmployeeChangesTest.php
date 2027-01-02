<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeChange;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\Quinzaine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A worker's file keeps who changed what (EmployeeObserver), shown on their page with the RIB
 * down to its last 4 digits; the Grid and Badges pages no longer get every worker's RIB.
 */
class EmployeeChangesTest extends TestCase
{
    use RefreshDatabase;

    private Enterprise $division;

    private User $pointeur;

    protected function setUp(): void
    {
        parent::setUp();
        $farm = Farm::create(['name' => 'Farm']);
        $this->division = Enterprise::create(['farm_id' => $farm->id, 'name' => 'A', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $farm->id]);
    }

    private function rib(string $debut): string
    {
        $reste = 0;
        foreach (str_split($debut.'00') as $chiffre) {
            $reste = ($reste * 10 + (int) $chiffre) % 97;
        }

        return $debut.str_pad((string) (97 - $reste), 2, '0', STR_PAD_LEFT);
    }

    private function ouvrier(array $champs = []): Employee
    {
        return Employee::create($champs + ['farm_id' => $this->division->farm_id, 'enterprise_id' => $this->division->id, 'matricule' => '001',
            'full_name' => 'ALAOUI FATIMA', 'cin' => 'Z123456', 'base_rate' => 97.44, 'is_active' => true]);
    }

    public function test_a_change_of_rib_is_traced_with_who_made_it(): void
    {
        $ancien = $this->rib('0000000000000000111111');
        $nouveau = $this->rib('0000000000000000222222');
        $employee = $this->ouvrier(['rib' => $ancien]);

        $this->actingAs($this->pointeur)->put(route('employees.update', $employee), [
            'full_name' => 'ALAOUI FATIMA', 'cin' => 'Z123456', 'base_rate' => 97.44, 'enterprise_id' => $this->division->id, 'rib' => $nouveau, 'phone' => '0600000000',
        ])->assertSessionHasNoErrors();

        $change = EmployeeChange::where('action', 'updated')->sole();
        $this->assertSame($this->pointeur->id, $change->user_id);
        // Only the fields that matter, and only those that changed (not the phone).
        $this->assertSame(['rib' => $ancien], $change->avant);
        $this->assertSame(['rib' => $nouveau], $change->apres);

        $this->actingAs($this->pointeur)->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->where('historique.0.action', 'Modifiée')
                ->where('historique.0.par', $this->pointeur->name)
                ->where('historique.0.lignes.0.champ', 'RIB')
                ->where('historique.0.lignes.0.avant', '••••'.substr($ancien, -4))
                ->where('historique.0.lignes.0.apres', '••••'.substr($nouveau, -4))
                ->where('historique.1.action', 'Fiche créée'));
    }

    public function test_the_card_status_is_saved_traced_and_recalled(): void
    {
        $employee = $this->ouvrier();
        $donnees = ['full_name' => 'ALAOUI FATIMA', 'cin' => 'Z123456', 'base_rate' => 97.44, 'enterprise_id' => $this->division->id];

        $this->actingAs($this->pointeur)->put(route('employees.update', $employee), $donnees + ['carte_statut' => 'perdue'])
            ->assertSessionHasErrors('carte_statut');
        $this->actingAs($this->pointeur)->put(route('employees.update', $employee), $donnees + ['carte_statut' => 'a_refaire', 'carte_note' => 'Photo illisible'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['a_refaire', 'Photo illisible'], [$employee->fresh()->carte_statut, $employee->fresh()->carte_note]);
        $this->actingAs($this->pointeur)->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('employee.carte_statut', 'a_refaire')
                ->where('historique.0.lignes.0.champ', 'Carte nationale')
                ->where('historique.0.lignes.0.apres', 'À refaire'));

        // The Accueil recalls the active workers whose card is to redo or missing.
        $this->ouvrier(['matricule' => '002', 'full_name' => 'B', 'cin' => 'Z123457', 'carte_statut' => 'absente']);
        $this->ouvrier(['matricule' => '003', 'full_name' => 'C', 'cin' => 'Z123458', 'carte_statut' => 'absente', 'is_active' => false]);
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->division->farm_id]);
        $this->actingAs($responsable)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('cartes.a_refaire', 1)->where('cartes.absente', 1));
    }

    public function test_a_change_outside_the_traced_fields_leaves_no_line(): void
    {
        $employee = $this->ouvrier();
        $employee->update(['phone' => '0611111111']);

        $this->assertSame(['created'], EmployeeChange::pluck('action')->all());
    }

    public function test_the_grid_and_badges_no_longer_get_the_rib(): void
    {
        $this->ouvrier(['rib' => $this->rib('0000000000000000111111'), 'address' => 'Douar X', 'phone' => '0600000000']);
        $quinzaine = Quinzaine::create(['enterprise_id' => $this->division->id, 'label' => 'Q', 'start_date' => '2026-12-16', 'end_date' => '2026-12-31']);

        $this->actingAs($this->pointeur)->get(route('pointage.grid', $quinzaine->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('employees.0.full_name', 'ALAOUI FATIMA')
                ->missing('employees.0.rib')->missing('employees.0.address')->missing('employees.0.phone')->missing('employees.0.cin'));

        $this->actingAs($this->pointeur)->get(route('badges.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('employees.0.cin', 'Z123456')
                ->missing('employees.0.rib')->missing('employees.0.address')->missing('employees.0.phone'));
    }
}
