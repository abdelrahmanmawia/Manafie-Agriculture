<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\JournalActivite;
use App\Models\User;
use App\Services\JournalActiviteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The activity log: logins (and failed ones), pages, actions and downloads, never what was
 * typed, read by the super admin only (JournalActiviteService, JournalActiviteController).
 */
class JournalActiviteTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private Enterprise $division;

    private User $pointeur;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farm = Farm::create(['name' => 'Farm']);
        $this->division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'A', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'email' => 'pointeur@example.test']);
        $this->admin = User::factory()->create(['role' => 'super_admin']);
    }

    private function ouvrier(): Employee
    {
        return Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->division->id, 'matricule' => '001',
            'full_name' => 'ALAOUI FATIMA', 'cin' => 'Z123456', 'base_rate' => 97.44, 'is_active' => true]);
    }

    /** Every column of every line, to check nothing typed went in. */
    private function toutLeJournal(): string
    {
        return JournalActivite::all()->map(fn ($l) => json_encode($l->getAttributes()))->implode("\n");
    }

    public function test_every_route_has_its_french_label(): void
    {
        $sans = collect(Route::getRoutes()->getRoutes())->map->getName()->filter()
            ->reject(fn ($nom) => str_starts_with($nom, 'ignition.') || str_starts_with($nom, 'sanctum.'))
            ->reject(fn ($nom) => isset(JournalActiviteService::LIBELLES[$nom]) || in_array($nom, JournalActiviteService::IGNOREES, true))
            ->values()->all();

        $this->assertSame([], $sans, 'Routes sans libellé dans JournalActiviteService::LIBELLES');
    }

    public function test_a_login_and_a_failed_one_are_logged_without_the_password(): void
    {
        $this->post(route('login'), ['email' => 'pointeur@example.test', 'password' => 'mauvais-secret'])->assertSessionHasErrors('email');
        $this->post(route('login'), ['email' => 'pointeur@example.test', 'password' => 'password'])
            ->assertCookie(JournalActiviteService::COOKIE_APPAREIL);

        $echec = JournalActivite::where('evenement', 'echec')->sole();
        $this->assertSame('pointeur@example.test', $echec->email);
        $this->assertSame($this->pointeur->id, $echec->user_id);
        $login = JournalActivite::where('evenement', 'login')->sole();
        $this->assertSame('connexion', $login->type);
        $this->assertNotNull($login->appareil_id);
        $this->assertFalse($login->alerte); // a first login isn't a "new device"
        $this->assertStringNotContainsString('mauvais-secret', $this->toutLeJournal());
    }

    public function test_repeated_failures_alert_the_super_admin(): void
    {
        foreach (range(1, JournalActiviteService::ECHECS_ALERTE) as $i) {
            $this->post(route('login'), ['email' => 'inconnu@example.test', 'password' => 'x'.$i]);
        }

        $this->assertTrue(JournalActivite::where('evenement', 'echec')->latest('id')->first()->alerte);
        $notification = DatabaseNotification::where('type', 'securite_comptes')->sole();
        $this->assertSame($this->admin->id, $notification->notifiable_id);
        $this->assertNull($notification->farm_id); // whatever farm the admin has open
    }

    public function test_a_login_from_a_new_device_alerts(): void
    {
        $this->post(route('login'), ['email' => 'pointeur@example.test', 'password' => 'password']);
        auth()->logout();
        // Another browser: no device cookie.
        $this->withCookies([])->post(route('login'), ['email' => 'pointeur@example.test', 'password' => 'password']);

        $dernier = JournalActivite::where('evenement', 'login')->latest('id')->first();
        $this->assertTrue($dernier->alerte);
        $this->assertStringContainsString('nouvel appareil', $dernier->libelle);
        $this->assertSame(1, DatabaseNotification::where('type', 'securite_comptes')->count());
    }

    public function test_pages_actions_and_downloads_say_what_not_what_was_typed(): void
    {
        Storage::fake('local');
        $employee = $this->ouvrier();
        $employee->update(['cin_photo_path' => UploadedFile::fake()->image('cin.jpg')->store('cin-cards', 'local')]);

        $this->actingAs($this->pointeur)->get(route('employees.show', $employee))->assertOk();
        $this->actingAs($this->pointeur)->put(route('employees.update', $employee), [
            'full_name' => 'ALAOUI FATIMA', 'cin' => 'Z654321', 'base_rate' => 97.44, 'enterprise_id' => $this->division->id, 'address' => 'Douar secret',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->pointeur)->get(route('employees.photo', [$employee, 'cin']))->assertOk();
        // Background data isn't a page.
        $this->actingAs($this->pointeur)->getJson(route('recherche', ['q' => 'Z654321']))->assertOk();

        $lignes = JournalActivite::orderBy('id')->get();
        $this->assertSame(['page', 'action', 'telechargement'], $lignes->pluck('type')->all());
        $this->assertSame("Fiche d'un ouvrier · ALAOUI FATIMA", $lignes[0]->libelle);
        $this->assertSame('Employee', $lignes[0]->cible_type);
        $this->assertSame($this->farm->id, $lignes[0]->farm_id);
        $this->assertSame("Modification d'un ouvrier · ALAOUI FATIMA", $lignes[1]->libelle);
        $this->assertSame('Photo de la carte nationale · ALAOUI FATIMA', $lignes[2]->libelle);
        $journal = $this->toutLeJournal();
        $this->assertStringNotContainsString('Z654321', $journal);
        $this->assertStringNotContainsString('Douar secret', $journal);
    }

    public function test_a_refused_access_is_an_alert(): void
    {
        $employee = $this->ouvrier();
        $autre = User::factory()->create(['role' => 'farm_manager', 'farm_id' => Farm::create(['name' => 'B'])->id]);

        $this->actingAs($autre)->get(route('employees.show', $employee))->assertForbidden();

        $ligne = JournalActivite::sole();
        $this->assertSame('interdit', $ligne->resultat);
        $this->assertTrue($ligne->alerte);
    }

    public function test_a_refused_save_reads_refused(): void
    {
        $this->actingAs($this->pointeur)->post(route('employees.store'), ['full_name' => '', 'base_rate' => 97.44, 'enterprise_id' => $this->division->id]);

        $this->assertSame('refuse', JournalActivite::sole()->resultat);
    }

    public function test_only_the_super_admin_reads_the_log(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id]))->get(route('journal.index'))->assertForbidden();
        $this->actingAs($this->pointeur)->get(route('journal.export'))->assertForbidden();
        $this->actingAs($this->pointeur)->get(route('employees.index'));

        $this->actingAs($this->admin)->get(route('journal.index', ['user_id' => $this->pointeur->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Journal')
                ->where('lignes.data.0.libelle', 'Ouvriers')
                ->where('lignes.data.0.compte', $this->pointeur->name)
                ->where('lignes.data.1.resultat', 'interdit')
                ->has('comptes', 3));
        $this->actingAs($this->admin)->get(route('journal.export'))->assertOk();
    }

    public function test_old_lines_are_purged(): void
    {
        $ligne = fn (string $type, $date) => JournalActivite::forceCreate(['type' => $type, 'evenement' => 'x', 'libelle' => 'x', 'created_at' => $date]);
        $ligne('page', now()->subMonths(7));
        $ligne('action', now()->subMonths(7));
        $ligne('action', now()->subMonths(25));

        $this->artisan('journal:purger')->assertSuccessful();

        $this->assertSame(['action'], JournalActivite::pluck('type')->all());
    }
}
