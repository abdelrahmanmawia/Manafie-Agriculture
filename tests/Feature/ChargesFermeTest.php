<?php

namespace Tests\Feature;

use App\Models\Bloc;
use App\Models\Culture;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Equipe;
use App\Models\Facture;
use App\Models\Farm;
use App\Models\FuelTransaction;
use App\Models\Harvest;
use App\Models\JournalIrrigation;
use App\Models\JournalIrrigationSecteur;
use App\Models\ManualStockEntry;
use App\Models\Operation;
use App\Models\Plantation;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Quinzaine;
use App\Models\Sector;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TransportCompany;
use App\Models\TransportVehicle;
use App\Models\User;
use App\Services\ChargesFermeService;
use App\Services\CoutFermeService;
use App\Services\StockReportPeriod;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Charges de la ferme: every charge of a period — the pointage's labour on the blocs its days
 * were worked on, the stock that went out, the fuel, the bills — the farm's and each bloc's, the
 * common ones spread by a key, any charge left out on request.
 */
class ChargesFermeTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $pointeur;

    private Bloc $b1;

    private Bloc $b2;

    private Sector $s2;

    private Product $engrais;

    /** @var array<string, Quinzaine> */
    private array $q = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 09:00');

        $this->farm = Farm::create(['name' => 'Farm']);
        $this->pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id]);
        $dm = Operation::create(['farm_id' => $this->farm->id, 'name' => 'Desherbage manuel', 'abbreviation' => 'D.M']);
        // B1: 10 ha, 1 000 trees; B2: 30 ha, 3 000 trees.
        $this->b1 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B1', 'area_ha' => 10]);
        $this->b2 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B2', 'area_ha' => 30]);
        Sector::create(['bloc_id' => $this->b1->id, 'name' => 'S1', 'area_ha' => 10, 'total_trees' => 1000]);
        $this->s2 = Sector::create(['bloc_id' => $this->b2->id, 'name' => 'S1', 'area_ha' => 30, 'total_trees' => 3000]);

        $company = TransportCompany::create(['farm_id' => $this->farm->id, 'name' => 'hafilaty', 'is_active' => true]);
        $bus = TransportVehicle::create(['farm_id' => $this->farm->id, 'transport_company_id' => $company->id, 'code' => 'T1', 'price_per_person' => 50, 'is_active' => true]);
        $equipe = Equipe::create(['farm_id' => $this->farm->id, 'name' => 'E1', 'transport_vehicle_id' => $bus->id, 'is_active' => true]);

        // The interim's worker on B1, the non-declared division's on B2, two days each.
        foreach (['interim' => [true, true, $this->b1], 'non_declare' => [false, false, $this->b2]] as $cle => [$facture, $declaree, $bloc]) {
            $division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => strtoupper($cle), 'contract_type' => 'avec_contrat',
                'default_brut_rate' => 97.44, 'invoiced_to_client' => $facture, 'mo_declaree' => $declaree]);
            $this->q[$cle] = Quinzaine::create(['enterprise_id' => $division->id, 'label' => 'Q', 'start_date' => '2026-10-16', 'end_date' => '2026-10-31', 'is_closed' => false]);
            $w = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => $cle, 'full_name' => strtoupper($cle),
                'base_rate' => 97.44, 'complement' => 9.13, 'is_active' => true, 'equipe_id' => $equipe->id]);
            foreach (['2026-10-16', '2026-10-17'] as $date) {
                $this->actingAs($this->pointeur)->post('/pointage/cell', [
                    'employee_id' => $w->id, 'quinzaine_id' => $this->q[$cle]->id, 'date' => $date, 'operation_id' => $dm->id, 'bloc_id' => $bloc->id, 'hours' => 0,
                ])->assertSessionHasNoErrors();
            }
        }

        $categorie = ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Engrais', 'is_engrais' => true, 'is_active' => true]);
        $this->engrais = Product::create(['farm_id' => $this->farm->id, 'category_id' => $categorie->id, 'name' => 'NPK', 'unit_type' => 'kg', 'min_stock_level' => 0, 'unit_cost' => 10, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sortie(?Bloc $bloc, float $cout, string $date = '2026-10-20'): void
    {
        $e = ManualStockEntry::create(['farm_id' => $this->farm->id, 'product_id' => $this->engrais->id, 'entry_type' => 'consumption',
            'quantity' => 1, 'bloc_id' => $bloc?->id, 'date' => $date, 'entered_by' => $this->pointeur->id]);
        StockMovement::create(['product_id' => $this->engrais->id, 'movement_type' => 'out', 'quantity' => 1, 'unit_cost' => $cout, 'total_cost' => $cout,
            'reference_type' => 'manual_entry', 'reference_id' => $e->id, 'date' => $date]);
    }

    private function calculer(array $options = [], string $from = '2026-10-16', string $to = '2026-10-31'): array
    {
        return app(ChargesFermeService::class)->calculer($this->farm->id, Carbon::parse($from), Carbon::parse($to), $options);
    }

    private function composant(array $d, string $cle): float
    {
        return collect($d['composants'])->firstWhere('cle', $cle)['montant'];
    }

    public function test_labour_goes_on_its_blocs_and_adds_up_to_the_farm_cost(): void
    {
        $cout = app(CoutFermeService::class)->parPeriode(Quinzaine::with('enterprise')->get(), $this->farm->id)['2026-10-16_2026-10-31'];
        $d = $this->calculer();
        $blocs = collect($d['blocs'])->keyBy('name');

        $this->assertEqualsWithDelta($cout['ttc'], $this->composant($d, 'interim'), 0.01);
        $this->assertEqualsWithDelta($cout['net_direct'] + $cout['marge'], $this->composant($d, 'mo_directe'), 0.01);
        $this->assertEqualsWithDelta($cout['transport'], $this->composant($d, 'transport'), 0.01);
        $this->assertGreaterThan(0, $cout['transport']);
        // The whole labour is the period's cost for the farm, and the blocs add up to it.
        $this->assertEqualsWithDelta($cout['total'], $d['total'], 0.02);
        $this->assertEqualsWithDelta($d['total'], $blocs->sum('total'), 0.02);
        // Each day on its bloc: the interim's on B1, the non-declared's on B2, the transport half each.
        $this->assertEqualsWithDelta($cout['ttc'] + $cout['transport'] / 2, $blocs['B1']['total'], 0.02);
        $this->assertEqualsWithDelta($cout['net_direct'] + $cout['marge'] + $cout['transport'] / 2, $blocs['B2']['total'], 0.02);
        $this->assertSame('Desherbage manuel', collect($d['composants'])->firstWhere('cle', 'interim')['details'][0]['detail']);
    }

    public function test_stock_fuel_and_bills_and_the_common_charges(): void
    {
        $this->sortie($this->b1, 400);
        $this->sortie(null, 800); // no bloc: common
        $this->sortie($this->b1, 999, '2026-11-02'); // outside the period
        FuelTransaction::create(['farm_id' => $this->farm->id, 'product_id' => $this->engrais->id, 'transaction_type' => 'fueling', 'quantity_liters' => 10, 'total_cost' => 1200, 'date' => '2026-10-18']);
        $regie = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'REGIE']);
        // October's electricity: 16 of its 31 days are in the period.
        Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $regie->id, 'type' => 'electricite', 'date_facture' => '2026-11-05', 'date_ref' => '2026-11-05',
            'periode_debut' => '2026-10-01', 'periode_fin' => '2026-10-31', 'montant_ttc' => 3100, 'statut' => 'a_payer']);
        // The interim's bill isn't a charge: the pointage already counts it.
        Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $regie->id, 'type' => 'interim', 'date_ref' => '2026-10-31',
            'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31', 'montant_ttc' => 99999, 'statut' => 'a_payer']);

        $sans = $this->calculer(['exclure' => array_keys(collect(ChargesFermeService::COMPOSANTS)->only(['mo_directe', 'interim', 'salaires_fixes', 'transport'])->all())]);
        $this->assertEqualsWithDelta(1200, $this->composant($sans, 'engrais'), 0.01);
        $this->assertEqualsWithDelta(1200, $this->composant($sans, 'carburant'), 0.01);
        $this->assertEqualsWithDelta(1600, $this->composant($sans, 'electricite'), 0.01);
        $this->assertEqualsWithDelta(4000, $sans['total'], 0.01);
        $this->assertEqualsWithDelta(3600, $sans['communs'], 0.01);
        // The common 3 600 by area (1 : 3): B1 its 400 + 900, B2 2 700.
        $blocs = collect($sans['blocs'])->keyBy('name');
        $this->assertEqualsWithDelta(1300, $blocs['B1']['total'], 0.01);
        $this->assertEqualsWithDelta(900, $blocs['B1']['communs'], 0.01);
        $this->assertEqualsWithDelta(2700, $blocs['B2']['total'], 0.01);
        $this->assertEqualsWithDelta(130, $blocs['B1']['par_ha'], 0.01);
        $this->assertEqualsWithDelta(1.3, $blocs['B1']['par_arbre'], 0.001);

        // Electricity goes by the m³ pumped when the period has irrigation sheets (all on B2 here).
        $j = JournalIrrigation::create(['farm_id' => $this->farm->id, 'date' => '2026-10-20', 'volume_m3' => 500]);
        JournalIrrigationSecteur::create(['journal_irrigation_id' => $j->id, 'sector_id' => $this->s2->id, 'heures' => 5, 'volume_m3' => 500]);
        $blocs = collect($this->calculer(['exclure' => ['mo_directe', 'interim', 'salaires_fixes', 'transport']])['blocs'])->keyBy('name');
        $this->assertEqualsWithDelta(400 + (800 + 1200) * 0.25, $blocs['B1']['total'], 0.01);
        $this->assertEqualsWithDelta((800 + 1200) * 0.75 + 1600, $blocs['B2']['total'], 0.01);
    }

    public function test_a_bill_over_several_months_goes_in_the_months_it_covers(): void
    {
        $assureur = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'ASSUREUR']);
        // A year of insurance billed in March: 365 days, 30 of them in November.
        Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $assureur->id, 'type' => 'assurance', 'numero' => 'A1', 'date_facture' => '2026-03-10', 'date_ref' => '2026-03-10',
            'periode_debut' => '2026-03-01', 'periode_fin' => '2027-02-28', 'montant_ttc' => 36500, 'statut' => 'payee']);
        $exclure = ['mo_directe', 'interim', 'salaires_fixes', 'transport'];

        // November alone: its 30 days, put in November — not in March, the bill's month.
        $novembre = $this->calculer(['exclure' => $exclure], '2026-11-01', '2026-11-30');
        $this->assertEqualsWithDelta(3000, $this->composant($novembre, 'assurance'), 0.01);
        $this->assertSame(['2026-11'], collect($novembre['mois'])->pluck('mois')->all());

        // October 16 – December 10: 16 + 30 + 10 days, each month its own, still one bill.
        $d = $this->calculer(['exclure' => $exclure], '2026-10-16', '2026-12-10');
        $this->assertEqualsWithDelta(5600, $this->composant($d, 'assurance'), 0.01);
        $mois = collect($d['mois'])->keyBy('mois');
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $mois->keys()->all());
        $this->assertEqualsWithDelta(1600, $mois['2026-10']['total'], 0.01);
        $this->assertEqualsWithDelta(3000, $mois['2026-11']['total'], 0.01);
        $this->assertEqualsWithDelta(1000, $mois['2026-12']['total'], 0.01);
        $assurance = collect($d['composants'])->firstWhere('cle', 'assurance');
        $this->assertSame(1, $assurance['lignes']);
        $this->assertSame(1, $assurance['details'][0]['nombre']);
    }

    public function test_purchase_bills_count_until_the_stock_is_followed_and_investments_stay_out(): void
    {
        $f = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'FOURNISSEUR']);
        $facture = fn ($type, $date, $montant) => Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $f->id, 'type' => $type,
            'date_facture' => $date, 'date_ref' => $date, 'montant_ttc' => $montant, 'statut' => 'payee']);
        $facture('achats', '2026-10-18', 5000);
        $facture('carburant', '2026-10-25', 2000);
        $facture('investissement', '2026-10-20', 900000);
        $sansMo = ['exclure' => ['mo_directe', 'interim', 'salaires_fixes', 'transport', 'investissement']];

        // No stock followed yet: the purchases are the charge, common to the blocs.
        $d = $this->calculer($sansMo);
        $this->assertEqualsWithDelta(5000, $this->composant($d, 'achats'), 0.01);
        $this->assertEqualsWithDelta(2000, $this->composant($d, 'carburant'), 0.01);
        $this->assertEqualsWithDelta(7000, $d['total'], 0.01);

        // Investments: out unless asked for.
        $this->assertEqualsWithDelta(907000, $this->calculer(['exclure' => ['mo_directe', 'interim', 'salaires_fixes', 'transport']])['total'], 0.01);
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'consultation', 'acces_stock' => 'consultation']);
        $this->actingAs($responsable)->get(route('analytics.charges', ['periode' => 'mois', 'mois' => '2026-10']))
            ->assertInertia(fn (Assert $page) => $page->where('donnees.options.exclure', ['investissement']));
        $this->actingAs($responsable)->get(route('analytics.charges', ['periode' => 'mois', 'mois' => '2026-10', 'exclure' => '']))
            ->assertInertia(fn (Assert $page) => $page->where('donnees.options.exclure', []));

        // The stock followed from 22/10: the fuel bill of the 25th is its fill-ups' now, the purchase of the 18th still counts.
        $this->sortie($this->b1, 100, '2026-10-22');
        $d = $this->calculer($sansMo);
        $this->assertEqualsWithDelta(5000, $this->composant($d, 'achats'), 0.01);
        $this->assertEqualsWithDelta(0, $this->composant($d, 'carburant'), 0.01);
        $this->assertSame('2026-10-22', app(ChargesFermeService::class)->debutStock($this->farm->id)->toDateString());
    }

    public function test_charges_left_out_not_spread_and_one_bloc(): void
    {
        $this->sortie($this->b1, 400);
        $this->sortie(null, 800);
        $tout = $this->calculer();

        $sansEngrais = $this->calculer(['exclure' => ['engrais']]);
        $this->assertEqualsWithDelta($tout['total'] - 1200, $sansEngrais['total'], 0.01);
        $this->assertTrue(collect($sansEngrais['composants'])->firstWhere('cle', 'engrais')['exclu']);

        // Not spread: the blocs carry their own, the common charges are a line apart.
        $apart = $this->calculer(['communs' => false]);
        $this->assertEqualsWithDelta(800, $apart['non_reparti'], 0.01);
        $this->assertEqualsWithDelta($tout['total'] - 800, collect($apart['blocs'])->sum('total'), 0.02);

        // One bloc: its own charges and its share; per tree by the trees key.
        $b1 = $this->calculer(['bloc_id' => $this->b1->id, 'cle' => 'arbres']);
        $this->assertEqualsWithDelta(collect($this->calculer(['cle' => 'arbres'])['blocs'])->firstWhere('name', 'B1')['total'], $b1['total'], 0.01);
        $this->assertArrayNotHasKey('blocs', $b1);
        $this->assertEquals(10, $b1['surface']);
        $this->assertEqualsWithDelta(200, $b1['communs'], 0.01); // 800 × 1 000 / 4 000 trees
    }

    public function test_the_dearer_bloc_is_flagged_with_its_cause(): void
    {
        $this->sortie($this->b1, 20000);
        $d = $this->calculer(['exclure' => ['mo_directe', 'interim', 'salaires_fixes', 'transport']]);

        $this->assertCount(1, $d['anomalies']);
        $this->assertSame('B1', $d['anomalies'][0]['bloc']);
        $this->assertSame('Engrais', $d['anomalies'][0]['cause']);
    }

    public function test_harvest_gives_the_cost_per_kg_and_the_margin(): void
    {
        Harvest::create(['farm_id' => $this->farm->id, 'bloc_id' => $this->b2->id, 'date' => '2026-10-25', 'variety' => 'Hass', 'quantity_kg' => 1000, 'total_revenue_dh' => 50000]);
        $d = $this->calculer();

        $this->assertEqualsWithDelta(1000, $d['recolte']['kg'], 0.01);
        $this->assertEqualsWithDelta($d['total'] / 1000, $d['recolte']['cout_kg'], 0.01);
        $this->assertEqualsWithDelta(50000 - $d['total'], $d['recolte']['marge'], 0.01);
        $b2 = collect($d['blocs'])->firstWhere('name', 'B2');
        $this->assertEqualsWithDelta($b2['total'] / 1000, $b2['cout_kg'], 0.01);
        $this->assertNull(collect($d['blocs'])->firstWhere('name', 'B1')['cout_kg']);
        $this->assertFalse(collect($d['fiabilite'])->contains(fn ($p) => str_contains($p['texte'], 'Aucune récolte')));
    }

    public function test_what_makes_the_figures_incomplete_is_said(): void
    {
        $this->sortie(null, 800);
        $textes = collect($this->calculer()['fiabilite'])->pluck('texte');

        $this->assertTrue($textes->contains(fn ($t) => str_contains($t, '1 sortie(s) de stock sans Bloc')));
        $this->assertTrue($textes->contains(fn ($t) => str_contains($t, 'non clôturée')));
        $this->assertTrue($textes->contains(fn ($t) => str_contains($t, 'Aucune récolte')));
    }

    public function test_the_page_the_export_and_who_sees_them(): void
    {
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'consultation', 'acces_stock' => 'consultation']);
        $this->actingAs($responsable)->get(route('analytics.charges', ['periode' => 'mois', 'mois' => '2026-10', 'exclure' => 'engrais,inconnu', 'cle' => 'jours']))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/ChargesFerme')
                ->where('donnees.options.exclure', ['engrais'])->where('donnees.options.cle', 'jours')
                ->where('donnees.precedente.from', '2026-09-01')->where('period.label', 'Octobre 2026')->has('blocs', 2));

        $wb = IOFactory::load($this->actingAs($responsable)->get(route('analytics.charges.export', ['periode' => 'mois', 'mois' => '2026-10']))->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertSame(['CHARGES', 'BLOCS', 'MOIS'], $wb->getSheetNames());
        $total = $this->calculer([], '2026-10-01', '2026-10-31')['total'];
        $ws = $wb->getSheetByName('CHARGES');
        foreach ($ws->getRowIterator() as $row) {
            if ($ws->getCell('A'.$row->getRowIndex())->getValue() === 'TOTAL') {
                $this->assertEqualsWithDelta($total, $ws->getCell('C'.$row->getRowIndex())->getCalculatedValue(), 0.02);
            }
        }

        // Pointage and Stock together, farm-wide.
        $magasinier = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'saisie']);
        $this->actingAs($magasinier)->get(route('analytics.charges'))->assertForbidden();
        $verrouille = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'enterprise_id' => $this->q['interim']->enterprise_id]);
        $this->actingAs($verrouille)->get(route('analytics.charges'))->assertForbidden();
        $autre = Bloc::create(['farm_id' => Farm::create(['name' => 'Autre'])->id, 'name' => 'X']);
        $this->actingAs($responsable)->get(route('analytics.charges', ['bloc_id' => $autre->id]))->assertSessionHasErrors('bloc_id');
    }

    public function test_the_campaign_runs_from_the_farms_month(): void
    {
        $p = StockReportPeriod::fromInput(['periode' => 'campagne'], 9);
        $this->assertSame(['2026-09-01', '2027-08-31', 'Campagne 2026/27'], [$p->from->toDateString(), $p->to->toDateString(), $p->label]);
        $p = StockReportPeriod::fromInput(['periode' => 'campagne', 'campagne' => '2025'], 1);
        $this->assertSame(['2025-01-01', '2025-12-31', 'Campagne 2025'], [$p->from->toDateString(), $p->to->toDateString(), $p->label]);

        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->patch(route('farms.updateSettings', $this->farm), ['name' => 'Farm', 'box_weight_kg' => 20, 'campagne_debut_mois' => 10])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->farm->fresh()->campagne_debut_mois);

        // The campaign before is the one compared with.
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id]);
        $this->actingAs($responsable)->get(route('analytics.charges', ['periode' => 'campagne', 'campagne' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->where('donnees.periode.from', '2026-10-01')->where('donnees.precedente.from', '2025-10-01'));
    }

    public function test_each_culture_gets_its_operations_and_a_share_of_the_rest_by_area(): void
    {
        $avocat = Culture::create(['farm_id' => $this->farm->id, 'name' => 'Avocat', 'comptage' => 'arbres']);
        $banane = Culture::create(['farm_id' => $this->farm->id, 'name' => 'Banane', 'comptage' => 'pieds']);
        // B1 (10 ha): avocado only. B2 (30 ha): 2 000 avocado trees, and 10 ha of banana typed —
        // so 20 ha of avocado, 10 of banana.
        $s1 = Sector::where('bloc_id', $this->b1->id)->first();
        Plantation::create(['sector_id' => $s1->id, 'culture_id' => $avocat->id, 'nombre' => 1000]);
        Plantation::create(['sector_id' => $this->s2->id, 'culture_id' => $avocat->id, 'nombre' => 2000]);
        Plantation::create(['sector_id' => $this->s2->id, 'culture_id' => $banane->id, 'surface_ha' => 10]);

        // A day on an operation done for the banana goes to it, whatever its bloc.
        $recolte = Operation::create(['farm_id' => $this->farm->id, 'name' => 'Récolte banane', 'culture_id' => $banane->id]);
        $w = Employee::where('matricule', 'non_declare')->first();
        $this->actingAs($this->pointeur)->post('/pointage/cell', [
            'employee_id' => $w->id, 'quinzaine_id' => $this->q['non_declare']->id, 'date' => '2026-10-18', 'operation_id' => $recolte->id, 'bloc_id' => $this->b1->id, 'hours' => 0,
        ])->assertSessionHasNoErrors();
        // A sortie on B2's secteur is shared there by area; one on B3, where nothing is planted, has no culture.
        $this->sortie($this->b2, 300);
        ManualStockEntry::latest('id')->first()->update(['sector_id' => $this->s2->id]);
        $b3 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B3', 'area_ha' => 5]);
        $this->sortie($b3, 50);
        Harvest::create(['farm_id' => $this->farm->id, 'bloc_id' => $this->b1->id, 'culture_id' => $avocat->id, 'date' => '2026-10-20', 'variety' => 'Hass', 'quantity_kg' => 500, 'total_revenue_dh' => 6000]);
        Harvest::create(['farm_id' => $this->farm->id, 'bloc_id' => $this->b2->id, 'culture_id' => $banane->id, 'date' => '2026-10-20', 'variety' => 'Banane', 'quantity_kg' => 100, 'destination' => 'non_vendu', 'total_revenue_dh' => 0]);

        $d = $this->calculer();
        $cultures = collect($d['cultures'])->keyBy('name');
        $blocs = collect($d['blocs'])->keyBy('name');
        $jourRecolte = collect(collect($d['composants'])->firstWhere('cle', 'mo_directe')['details'])->firstWhere('detail', 'Récolte banane')['montant'];

        $this->assertEqualsWithDelta($blocs['B2']['total'] / 3 + $jourRecolte, $cultures['Banane']['total'], 0.02);
        $this->assertEqualsWithDelta($blocs['B1']['total'] - $jourRecolte + $blocs['B2']['total'] * 2 / 3, $cultures['Avocat']['total'], 0.02);
        $this->assertEqualsWithDelta($blocs['B3']['total'], $cultures['Sans culture']['total'], 0.01);
        $this->assertEqualsWithDelta($d['total'], $cultures->sum('total'), 0.03);
        $this->assertEquals(30, $cultures['Avocat']['surface']);
        $this->assertSame(3000, $cultures['Avocat']['plants']);
        $this->assertEquals(10, $cultures['Banane']['surface']);
        $this->assertEqualsWithDelta($cultures['Avocat']['total'] / 3000, $cultures['Avocat']['par_plant'], 0.01);
        $this->assertEquals(6000, $cultures['Avocat']['revenu']);
        $this->assertEquals(100, $cultures['Banane']['kg_non_vendu']);
        $this->assertEqualsWithDelta(-$cultures['Banane']['total'], $cultures['Banane']['marge'], 0.01); // nothing sold
        $this->assertTrue(collect($d['fiabilite'])->contains(fn ($p) => str_contains($p['texte'], 'Sans culture')));

        // One bloc: only its charges, by its cultures.
        $b2 = collect($this->calculer(['bloc_id' => $this->b2->id])['cultures'])->keyBy('name');
        $this->assertEqualsWithDelta($blocs['B2']['total'] / 3, $b2['Banane']['total'], 0.02);
        $this->assertEquals(20, $b2['Avocat']['surface']);
        $this->assertFalse($b2->has('Sans culture'));

        // The export has a sheet for them.
        $wb = IOFactory::load($this->actingAs(User::factory()->create(['role' => 'super_admin']))->withSession(['active_farm_id' => $this->farm->id])
            ->get(route('analytics.charges.export', ['periode' => 'dates', 'from' => '2026-10-16', 'to' => '2026-10-31']))->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertSame(['CHARGES', 'BLOCS', 'CULTURES', 'MOIS'], $wb->getSheetNames());
        $feuille = $wb->getSheetByName('CULTURES');
        $this->assertSame(['Avocat', 'Banane', 'Sans culture'], [$feuille->getCell('A5')->getValue(), $feuille->getCell('A6')->getValue(), $feuille->getCell('A7')->getValue()]);
    }

    public function test_a_farm_without_cultures_has_no_culture_table(): void
    {
        $this->assertSame([], $this->calculer()['cultures']);
    }
}
