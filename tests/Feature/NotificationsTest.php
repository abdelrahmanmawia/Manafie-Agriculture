<?php

namespace Tests\Feature;

use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Equipe;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\PointageRecord;
use App\Models\Product;
use App\Models\PushSubscription;
use App\Models\Quinzaine;
use App\Models\StockInventory;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\RappelsService;
use App\Services\StockAlertService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Notifications go to the accounts whose level allows them, on the bell (and their phones), once
 * per key; the reminders only say something when there is something to do.
 */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private Enterprise $a;

    private Enterprise $b;

    private Quinzaine $qa;

    private Operation $op;

    private Bloc $bloc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->farm = Farm::create(['name' => 'Ferme']);
        $this->a = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'A', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->b = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'B', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->qa = Quinzaine::create(['enterprise_id' => $this->a->id, 'label' => '1ERE Qz novembre 2026', 'start_date' => '2026-11-01', 'end_date' => '2026-11-15', 'is_closed' => false]);
        Quinzaine::create(['enterprise_id' => $this->b->id, 'label' => '1ERE Qz novembre 2026', 'start_date' => '2026-11-01', 'end_date' => '2026-11-15', 'is_closed' => false]);
        $this->op = Operation::create(['farm_id' => $this->farm->id, 'name' => 'Irrigation', 'abbreviation' => 'Irr']);
        $this->bloc = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B1']);
    }

    private function compte(array $acces, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_technique' => 'aucun',
            'acces_irrigation' => 'aucun', 'acces_achats' => 'aucun',
        ], $acces, $extra));
    }

    private function recues(User $user): array
    {
        return DatabaseNotification::where('notifiable_id', $user->id)->pluck('type')->all();
    }

    public function test_chacun_recoit_ce_que_son_acces_permet(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'saisie']);
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $responsable = $this->compte(['acces_pointage' => 'consultation', 'acces_stock' => 'consultation'], ['role' => 'farm_manager']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $ailleurs = User::factory()->create(['role' => 'data_entry', 'farm_id' => Farm::create(['name' => 'Autre'])->id, 'acces_stock' => 'saisie']);

        $types = fn (User $u) => collect(NotificationService::typesPour($u))->pluck('type')->all();
        $this->assertSame(['pointage_equipes', 'pointage_a_preciser', 'pointage_periode_a_cloturer'], $types($pointeur));
        $this->assertSame(['stock_ordre_a_servir', 'stock_faible', 'stock_carburant'], $types($magasinier));
        $this->assertSame(['resume_jour'], $types($responsable));
        $this->assertCount(count(NotificationService::TYPES), $types($admin));

        $ids = NotificationService::destinataires($this->farm->id, 'stock_faible')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$magasinier->id, $admin->id], $ids);
        $this->assertNotContains($ailleurs->id, $ids);
    }

    public function test_une_cle_ne_part_quune_fois_par_compte(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);

        $this->assertSame(1, NotificationService::diffuser('stock_faible', $this->farm->id, 'T', 'X', null, 'cle-1'));
        $this->assertSame(0, NotificationService::diffuser('stock_faible', $this->farm->id, 'T', 'X', null, 'cle-1'));
        $this->assertSame(1, NotificationService::diffuser('stock_faible', $this->farm->id, 'T', 'X', null, 'cle-2'));
        $this->assertCount(2, $this->recues($magasinier));
        // Whoever did it isn't told.
        $this->assertSame(0, NotificationService::diffuser('stock_faible', $this->farm->id, 'T', 'X', null, null, $magasinier->id));
    }

    public function test_les_equipes_sans_present_sont_rappelees_au_pointeur(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'saisie']);
        $verrouille = $this->compte(['acces_pointage' => 'saisie'], ['enterprise_id' => $this->a->id]);
        $un = Equipe::create(['farm_id' => $this->farm->id, 'name' => 'UN', 'is_active' => true]);
        $deux = Equipe::create(['farm_id' => $this->farm->id, 'name' => 'DEUX', 'is_active' => true]);
        $w1 = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->a->id, 'matricule' => '1', 'full_name' => 'W1', 'base_rate' => 97.44, 'is_active' => true, 'equipe_id' => $un->id]);
        Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->a->id, 'matricule' => '2', 'full_name' => 'W2', 'base_rate' => 97.44, 'is_active' => true, 'equipe_id' => $deux->id]);
        PointageRecord::create(['employee_id' => $w1->id, 'quinzaine_id' => $this->qa->id, 'date' => '2026-11-02', 'present' => true, 'hours' => 0, 'rate' => 97.44, 'brut' => 97.44, 'net' => 100]);
        $rappels = app(RappelsService::class);

        $this->assertSame(1, $rappels->equipes($this->farm, Carbon::parse('2026-11-02')));
        $n = DatabaseNotification::where('notifiable_id', $pointeur->id)->sole();
        $this->assertStringContainsString('DEUX', $n->data['texte']);
        $this->assertStringNotContainsString('UN', $n->data['texte']);
        $this->assertSame([], $this->recues($verrouille), 'équipes span divisions');
        // Once a day; nothing on a Sunday, nor outside a period.
        $this->assertSame(0, $rappels->equipes($this->farm, Carbon::parse('2026-11-02')));
        $this->assertSame(0, $rappels->equipes($this->farm, Carbon::parse('2026-11-08')));
        $this->assertSame(0, $rappels->equipes($this->farm, Carbon::parse('2026-11-20')));
    }

    public function test_les_jours_a_preciser_vont_a_chaque_division(): void
    {
        $pointeur = $this->compte(['acces_pointage' => 'saisie']);
        $verrouilleB = $this->compte(['acces_pointage' => 'saisie'], ['enterprise_id' => $this->b->id]);
        $w = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->a->id, 'matricule' => '1', 'full_name' => 'W1', 'base_rate' => 97.44, 'is_active' => true]);
        foreach (['2026-11-02', '2026-11-03'] as $d) {
            PointageRecord::create(['employee_id' => $w->id, 'quinzaine_id' => $this->qa->id, 'date' => $d, 'present' => true, 'hours' => 0, 'rate' => 97.44, 'brut' => 97.44, 'net' => 100]);
        }

        app(RappelsService::class)->aPreciser($this->farm, Carbon::parse('2026-11-03'));

        $this->assertStringStartsWith('2 jour(s)', DatabaseNotification::where('notifiable_id', $pointeur->id)->sole()->data['titre']);
        $this->assertSame([], $this->recues($verrouilleB), 'nothing to do in B');
    }

    public function test_le_resume_du_jour_va_au_responsable_seulement(): void
    {
        Carbon::setTestNow('2026-11-02 12:00');
        $responsable = $this->compte(['acces_pointage' => 'consultation'], ['role' => 'farm_manager']);
        $pointeur = $this->compte(['acces_pointage' => 'saisie']);
        $w = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $this->a->id, 'matricule' => '1', 'full_name' => 'W1', 'base_rate' => 97.44, 'is_active' => true]);
        PointageRecord::create(['employee_id' => $w->id, 'quinzaine_id' => $this->qa->id, 'date' => '2026-11-02', 'present' => true,
            'operation_id' => $this->op->id, 'bloc_id' => $this->bloc->id, 'hours' => 0, 'rate' => 97.44, 'brut' => 97.44, 'net' => 100]);

        app(RappelsService::class)->resumeJour($this->farm, Carbon::parse('2026-11-02'));

        $texte = DatabaseNotification::where('notifiable_id', $responsable->id)->sole()->data['texte'];
        $this->assertStringContainsString('1 présent(s)', $texte);
        $this->assertStringContainsString('Irr 1', $texte);
        $this->assertSame([], $this->recues($pointeur));
        Carbon::setTestNow();
    }

    public function test_le_stock_faible_est_signale_une_fois(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $produit = Product::create(['farm_id' => $this->farm->id, 'name' => 'NPK', 'unit_type' => 'liters', 'min_stock_level' => 10, 'unit_cost' => 10, 'is_active' => true]);
        $stock = StockInventory::create(['product_id' => $produit->id, 'quantity_on_hand' => 5]);

        StockAlertService::syncLowStock($produit);
        StockAlertService::syncLowStock($produit);
        $this->assertSame(['stock_faible'], $this->recues($magasinier));
        $data = DatabaseNotification::where('notifiable_id', $magasinier->id)->first()->data;
        $this->assertSame('Il reste 5 litres (minimum 10 litres).', $data['texte'], 'the unit in French, as the app shows it');

        $stock->update(['quantity_on_hand' => 50]);
        StockAlertService::syncLowStock($produit);
        $stock->update(['quantity_on_hand' => 2]);
        StockAlertService::syncLowStock($produit);
        $this->assertCount(2, $this->recues($magasinier), 'gone under again');
    }

    public function test_la_cloche_ne_montre_que_les_siennes_de_sa_ferme(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $autre = $this->compte(['acces_stock' => 'saisie']);
        NotificationService::envoyer('stock_faible', [$magasinier], $this->farm->id, 'Stock faible : NPK', 'Il reste 5 kg.', '/stock/inventory');
        NotificationService::envoyer('stock_faible', [$autre], $this->farm->id, 'Pas pour lui', 'X');
        NotificationService::envoyer('stock_faible', [$magasinier], Farm::create(['name' => 'Autre'])->id, 'Autre ferme', 'X');

        $data = $this->actingAs($magasinier)->getJson(route('notifications.recentes'))->assertOk()->json();
        $this->assertSame(1, $data['non_lues']);
        $this->assertSame(['Stock faible : NPK'], array_column($data['notifications'], 'titre'));

        $id = $data['notifications'][0]['id'];
        $this->actingAs($autre)->postJson(route('notifications.lue', $id))->assertOk();
        $this->assertNull(DatabaseNotification::find($id)->read_at, 'not his');
        $this->actingAs($magasinier)->postJson(route('notifications.lue', $id))->assertOk();
        $this->assertNotNull(DatabaseNotification::find($id)->read_at);

        $this->actingAs($magasinier)->get(route('notifications.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Notifications/Index')
                ->has('notifications.data', 1)
                ->where('notifications.data.0.lue', true)
                ->has('types', 3)
                ->where('notificationsNonLues', 0));
    }

    public function test_le_telephone_recoit_a_la_fin_de_la_requete_ou_de_la_commande(): void
    {
        config(['webpush.public_key' => 'pub', 'webpush.private_key' => 'priv']);
        $envois = [];
        $this->app->instance(\App\Services\PushSender::class, new class($envois) extends \App\Services\PushSender
        {
            public function __construct(private array &$envois) {}

            public function send(array $userIds, string $titre, string $texte, ?string $url = null, ?string $tag = null): array
            {
                $this->envois[] = [$userIds, $titre, $tag];

                return ['appareils' => count($userIds), 'envoyes' => count($userIds), 'expires' => 0];
            }
        });
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $muet = $this->compte(['acces_stock' => 'saisie'], ['notifications_push_off' => ['stock_faible']]);

        $this->assertSame(2, NotificationService::diffuser('stock_faible', $this->farm->id, 'Stock faible', 'X', null, 'cle-t'));
        $this->assertSame([], $envois, 'sent when the request or command ends, not before');

        $this->app->terminate();
        $this->assertSame([[[$magasinier->id], 'Stock faible', 'cle-t']], $envois);
    }

    public function test_preferences_et_appareils(): void
    {
        $magasinier = $this->compte(['acces_stock' => 'saisie']);
        $this->actingAs($magasinier);

        $this->put(route('notifications.preferences'), ['push_off' => ['resume_jour']])->assertSessionHasErrors('push_off.0');
        $this->put(route('notifications.preferences'), ['push_off' => ['stock_carburant']])->assertSessionHasNoErrors();
        $this->assertSame(['stock_carburant'], $magasinier->fresh()->notifications_push_off);

        $cle = ['p256dh' => 'BPk', 'auth' => 'abc'];
        $this->postJson(route('notifications.push.abonner'), ['endpoint' => 'https://evil.example.com/x', 'keys' => $cle])->assertStatus(422);
        $this->postJson(route('notifications.push.abonner'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => $cle])->assertOk();
        $this->assertSame(1, PushSubscription::where('user_id', $magasinier->id)->count());

        $this->deleteJson(route('notifications.push.desabonner'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }
}
