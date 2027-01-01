<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\User;
use App\Rules\CinMarocain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A CIN entered in the app is one or two letters then digits, saved in capitals without spaces;
 * one of an unusual length is saved only once confirmed. (Fictitious numbers only.)
 */
class CinMarocainTest extends TestCase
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

    private function ajouter(?string $cin, array $plus = [], string $nom = 'ALAOUI FATIMA')
    {
        return $this->actingAs($this->pointeur)->post(route('employees.store'), [
            'full_name' => $nom, 'base_rate' => 97.44, 'enterprise_id' => $this->division->id, 'cin' => $cin,
        ] + $plus);
    }

    public function test_the_rule(): void
    {
        $this->assertSame('ZX123456', CinMarocain::normaliser(' zx 123-456 '));
        foreach (['Z123456', 'ZZ12345', 'ZX123456'] as $bon) {
            $this->assertNull(CinMarocain::erreur($bon), $bon);
            $this->assertNull(CinMarocain::avertissement($bon), $bon);
        }
        foreach (['123456Z', 'ZXY12345', 'Z12A45', 'ZZ'] as $faux) {
            $this->assertNotNull(CinMarocain::erreur($faux), $faux);
        }
        // A digit short, or one too many: asked, not refused.
        $this->assertStringContainsString('court (6 caractères)', CinMarocain::avertissement('Z12345'));
        $this->assertStringContainsString('7 chiffres', CinMarocain::avertissement('Z1234567'));
        $this->assertNull(CinMarocain::erreur(null));
    }

    public function test_a_new_worker_s_cin_is_checked_and_saved_in_capitals(): void
    {
        $this->ajouter('123456')->assertSessionHasErrors('cin');
        $this->assertSame(0, Employee::count());

        $this->ajouter('z 123-456')->assertSessionHasNoErrors();
        $this->assertSame('Z123456', Employee::sole()->cin);

        // The same card typed another way is the same CIN.
        $this->ajouter('z123456', [], 'BENNANI OMAR')->assertSessionHasErrors('cin');
    }

    public function test_an_unusual_cin_is_saved_once_confirmed(): void
    {
        $this->ajouter('Z12345')->assertSessionHasErrors('cin_a_confirmer');
        $this->assertSame(0, Employee::count());

        $this->ajouter('Z12345', ['confirmer_cin' => 1])->assertSessionHasNoErrors();
        $this->assertSame('Z12345', Employee::sole()->cin);
    }

    public function test_a_cin_saved_before_the_rule_does_not_block_the_rest_of_the_form(): void
    {
        $employee = Employee::create(['farm_id' => $this->division->farm_id, 'enterprise_id' => $this->division->id, 'matricule' => '001',
            'full_name' => 'ALAOUI FATIMA', 'cin' => 'Z 12', 'base_rate' => 97.44, 'is_active' => true]);
        $modifier = fn (array $champs) => $this->actingAs($this->pointeur)->put(route('employees.update', $employee), [
            'full_name' => 'ALAOUI FATIMA', 'base_rate' => 97.44, 'enterprise_id' => $this->division->id,
        ] + $champs);

        $modifier(['cin' => 'Z 12', 'phone' => '0600000000'])->assertSessionHasNoErrors();
        $this->assertSame('0600000000', $employee->fresh()->phone);

        // A new value is checked: an unusual one asks, a right one goes through.
        $modifier(['cin' => 'Z1234567'])->assertSessionHasErrors('cin_a_confirmer');
        $modifier(['cin' => 'Z123456'])->assertSessionHasNoErrors();
        $this->assertSame('Z123456', $employee->fresh()->cin);
    }
}
