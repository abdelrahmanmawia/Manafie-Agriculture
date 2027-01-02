<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Facture;
use App\Models\Farm;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FactureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** The responsable d'achat's bills, the one supplier list, and who can do what in Achats. */
class FactureTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $acheteur;

    private Supplier $regie;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 09:00');

        $this->farm = Farm::create(['name' => 'Farm']);
        $this->acheteur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id,
            'acces_pointage' => 'aucun', 'acces_stock' => 'consultation', 'acces_achats' => 'saisie']);
        $this->regie = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'REGIE ELEC']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function facture(array $attrs = []): Facture
    {
        $attrs += ['farm_id' => $this->farm->id, 'supplier_id' => $this->regie->id, 'type' => 'electricite',
            'date_facture' => '2026-10-05', 'montant_ttc' => 1000, 'statut' => 'a_payer'];

        return Facture::create($attrs + ['date_ref' => $attrs['date_facture']]);
    }

    public function test_a_bill_is_recorded_with_its_file_and_a_new_supplier(): void
    {
        Storage::fake('local');

        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), [
            'nouveau_fournisseur' => 'EAUX DU NORD', 'type' => 'eau', 'numero' => 'F-120', 'date_facture' => '2026-11-03',
            'periode_debut' => '2026-10-01', 'periode_fin' => '2026-10-31', 'montant_ht' => 1000, 'tva' => 70, 'montant_ttc' => 1070,
            'designation' => '  Eau d\'irrigation octobre  ', 'statut' => 'a_payer', 'document' => UploadedFile::fake()->create('facture.pdf', 50, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $f = Facture::with('supplier')->sole();
        $this->assertSame('EAUX DU NORD', $f->supplier->name);
        $this->assertSame($this->farm->id, $f->supplier->farm_id);
        $this->assertSame($this->acheteur->id, $f->saisi_par);
        $this->assertSame("Eau d'irrigation octobre", $f->designation);
        $this->assertEqualsWithDelta(1070, $f->montant_ttc, 0.01);
        Storage::disk('local')->assertExists($f->document_path);
        // Shown in the browser; downloaded on request.
        $vu = $this->actingAs($this->acheteur)->get(route('achats.factures.document', $f))->assertOk();
        $this->assertStringStartsWith('inline', $vu->headers->get('content-disposition'));
        $this->assertStringContainsString('facture.pdf', $vu->headers->get('content-disposition'));
        $this->actingAs($this->acheteur)->get(route('achats.factures.document', ['facture' => $f, 'telecharger' => 1]))->assertOk()->assertDownload('facture.pdf');

        // Typed again, the supplier is found, not added twice; editing keeps the bill's own number.
        $this->actingAs($this->acheteur)->post(route('achats.factures.update', $f), [
            'nouveau_fournisseur' => 'EAUX DU NORD', 'type' => 'eau', 'numero' => 'F-120', 'date_facture' => '2026-11-03',
            'montant_ttc' => 1100, 'statut' => 'payee', 'date_paiement' => '2026-11-20', 'remove_document' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, Supplier::count());
        $f->refresh();
        $this->assertEqualsWithDelta(1100, $f->montant_ttc, 0.01);
        $this->assertSame('2026-11-20', $f->date_paiement->toDateString());
        $this->assertNull($f->document_path);
        $this->assertNull($f->designation);
    }

    public function test_the_amounts_and_the_same_bill_twice_are_checked(): void
    {
        $base = ['supplier_id' => $this->regie->id, 'type' => 'electricite', 'date_facture' => '2026-11-03', 'statut' => 'a_payer'];

        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $base + ['montant_ht' => 1000, 'tva' => 200, 'montant_ttc' => 1000])
            ->assertSessionHasErrors('montant_ttc');
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $base + ['montant_ttc' => 0])->assertSessionHasErrors('montant_ttc');
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), ['type' => 'eau', 'date_facture' => '2026-11-03', 'montant_ttc' => 5, 'statut' => 'a_payer'])
            ->assertSessionHasErrors('supplier_id');

        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $base + ['numero' => 'E-77', 'montant_ttc' => 900])->assertSessionHasNoErrors();
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $base + ['numero' => 'E-77', 'montant_ttc' => 900])->assertSessionHasErrors('numero');
        // The same number from another supplier is another bill.
        $autre = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'TELECOM']);
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), ['supplier_id' => $autre->id, 'numero' => 'E-77'] + $base + ['montant_ttc' => 300])->assertSessionHasNoErrors();
        $this->assertSame(2, Facture::count());
    }

    public function test_the_year_is_added_up_against_the_year_before_over_the_same_dates(): void
    {
        $eau = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'EAUX']);
        $this->facture(['date_facture' => '2026-01-10', 'montant_ttc' => 1000, 'montant_ht' => 900, 'tva' => 100, 'statut' => 'payee']);
        $this->facture(['date_facture' => '2026-10-05', 'montant_ttc' => 1500]);
        $this->facture(['supplier_id' => $eau->id, 'type' => 'eau', 'date_facture' => '2026-10-20', 'montant_ttc' => 500]);
        $this->facture(['date_facture' => '2025-06-10', 'montant_ttc' => 2000]);
        $this->facture(['date_facture' => '2025-12-15', 'montant_ttc' => 7000]); // after 27/11 last year: not compared

        $s = app(FactureService::class)->suivi($this->farm->id, []);

        $this->assertSame(2026, $s['annee']);
        $this->assertSame(3, $s['totaux']['nombre']);
        $this->assertEqualsWithDelta(3000, $s['totaux']['ttc'], 0.01);
        $this->assertEqualsWithDelta(2000, $s['totaux']['a_payer'], 0.01);
        $this->assertEqualsWithDelta(100, $s['totaux']['tva'], 0.01);
        $this->assertEqualsWithDelta(2000, $s['precedente']['ttc'], 0.01);
        $this->assertEqualsWithDelta(50.0, $s['precedente']['ecart'], 0.01);
        $this->assertEqualsWithDelta(2000, $s['mois'][9]['ttc'], 0.01); // October
        $this->assertSame('electricite', $s['par_type'][0]['type']);
        $this->assertEqualsWithDelta(2500, $s['par_type'][0]['ttc'], 0.01);
        $this->assertEqualsWithDelta(1500, $s['par_fournisseur'][0]['a_payer'], 0.01);
        $this->assertSame([2026, 2025], $s['annees']);

        $filtre = app(FactureService::class)->suivi($this->farm->id, ['type' => 'eau']);
        $this->assertEqualsWithDelta(500, $filtre['totaux']['ttc'], 0.01);

        // Not paid yet, received or not.
        $this->facture(['type' => 'main_oeuvre', 'date_facture' => null, 'date_ref' => '2026-10-31', 'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31', 'montant_ttc' => 300, 'statut' => 'non_recue']);
        $impayees = app(FactureService::class)->suivi($this->farm->id, ['statut' => FactureService::IMPAYEES]);
        $this->assertSame(3, $impayees['totaux']['nombre']);
        $this->assertEqualsWithDelta(2300, $impayees['totaux']['ttc'], 0.01);
        $this->actingAs($this->acheteur)->get(route('achats.factures.index', ['statut' => 'impayees']))->assertOk()->assertSessionHasNoErrors();

        // Searched by number, designation or supplier, in part.
        Facture::where('date_facture', '2026-10-05')->update(['numero' => 'EL-2026-10', 'designation' => 'Consommation pompe forage']);
        $this->assertSame(1, app(FactureService::class)->suivi($this->farm->id, ['q' => 'forage'])['totaux']['nombre']);
        $this->assertSame(1, app(FactureService::class)->suivi($this->farm->id, ['q' => '2026-10'])['totaux']['nombre']);
        $this->assertSame(1, app(FactureService::class)->suivi($this->farm->id, ['q' => 'eaux'])['totaux']['nombre']);
        $this->assertSame(0, app(FactureService::class)->suivi($this->farm->id, ['q' => 'introuvable'])['totaux']['nombre']);
    }

    public function test_the_accueil_shows_the_bills_to_pay_and_to_enter_to_achats_only(): void
    {
        // Monthly electricity from July, August missing; November's not paid.
        foreach (['2026-07-05', '2026-09-05', '2026-10-05'] as $d) {
            $this->facture(['date_facture' => $d, 'statut' => 'payee']);
        }
        $this->facture(['date_facture' => '2026-11-03', 'montant_ttc' => 450]);

        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_achats' => 'consultation']);
        $this->actingAs($responsable)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('achats.impayees', 1)
            ->where('achats.impayees_ttc', fn ($v) => abs($v - 450) < 0.01)
            ->where('achats.a_saisir', 1)); // August: expected from the first bill on (July), till October

        $sans = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_achats' => 'aucun']);
        $this->actingAs($sans)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('achats', null));
    }

    public function test_a_missing_month_of_a_monthly_bill_is_listed(): void
    {
        // January by its period, February to October by their dates, March missing.
        $this->facture(['date_facture' => '2026-02-03', 'periode_debut' => '2026-01-01', 'periode_fin' => '2026-01-31']);
        foreach ([2, 4, 5, 6, 7, 8, 9, 10] as $m) {
            $this->facture(['date_facture' => sprintf('2026-%02d-20', $m)]);
        }
        // A bimonthly bill entered with its period covers both months.
        $tel = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'TELECOM']);
        foreach ([['2026-07-01', '2026-08-31'], ['2026-09-01', '2026-10-31']] as [$d, $f]) {
            $this->facture(['supplier_id' => $tel->id, 'type' => 'telephone', 'date_facture' => $f, 'periode_debut' => $d, 'periode_fin' => $f]);
        }
        // One bill alone, a one-off type, an inactive supplier: nothing expected.
        $seul = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'EAUX']);
        $this->facture(['supplier_id' => $seul->id, 'type' => 'eau', 'date_facture' => '2026-03-01']);
        $garage = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'GARAGE']);
        $this->facture(['supplier_id' => $garage->id, 'type' => 'entretien', 'date_facture' => '2026-01-10']);
        $this->facture(['supplier_id' => $garage->id, 'type' => 'entretien', 'date_facture' => '2026-06-10']);
        $ancien = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'ANCIEN', 'is_active' => false]);
        $this->facture(['supplier_id' => $ancien->id, 'date_facture' => '2026-01-10']);
        $this->facture(['supplier_id' => $ancien->id, 'date_facture' => '2026-02-10']);

        $manquantes = app(FactureService::class)->manquantes($this->farm->id, 2026);

        $this->assertCount(1, $manquantes);
        $this->assertSame('REGIE ELEC', $manquantes[0]['fournisseur']);
        $this->assertSame(['2026-03'], array_column($manquantes[0]['mois'], 'mois'));
        // November isn't finished: not expected yet. A future year expects nothing.
        $this->assertSame([], app(FactureService::class)->manquantes($this->farm->id, 2027));
    }

    public function test_a_bill_is_marked_paid_and_back(): void
    {
        $f = $this->facture();

        $this->actingAs($this->acheteur)->patch(route('achats.factures.statut', $f), ['statut' => 'payee'])->assertSessionHas('success');
        $this->assertSame('2026-11-27', $f->fresh()->date_paiement->toDateString());
        $this->actingAs($this->acheteur)->patch(route('achats.factures.statut', $f), ['statut' => 'a_payer']);
        $this->assertNull($f->fresh()->date_paiement);
        $this->assertSame('a_payer', $f->fresh()->statut);

        $this->actingAs($this->acheteur)->delete(route('achats.factures.destroy', $f))->assertSessionHas('success');
        $this->assertSame(0, Facture::count());
    }

    public function test_a_supplier_with_bills_is_kept(): void
    {
        $this->facture();

        $this->actingAs($this->acheteur)->delete(route('achats.fournisseurs.destroy', $this->regie))->assertSessionHasErrors('supplier');
        $this->assertDatabaseHas('suppliers', ['id' => $this->regie->id]);

        $this->actingAs($this->acheteur)->get(route('achats.fournisseurs.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Achats/Fournisseurs/Index')
                ->where('suppliers.0.factures_count', 1));
        $this->actingAs($this->acheteur)->get(route('achats.fournisseurs.show', $this->regie))
            ->assertInertia(fn (Assert $page) => $page->component('Achats/Fournisseurs/Show')
                ->where('facturesStats.nombre', 1)->where('factures.0.type_label', 'Électricité'));
    }

    public function test_who_can_do_what_in_achats(): void
    {
        $f = $this->facture();
        $prest = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'GARDE', 'service' => 'Gardiennage', 'mode_facturation' => 'forfait', 'forfait' => 9000, 'is_active' => true]);
        $charge = ['supplier_id' => $prest->id, 'type' => 'main_oeuvre', 'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31', 'statut' => 'non_recue'];

        // The responsable consults: reads and exports, changes nothing.
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_achats' => 'consultation']);
        $this->actingAs($responsable)->get(route('achats.factures.index'))->assertOk();
        $this->actingAs($responsable)->get(route('achats.factures.export'))->assertOk()->assertDownload('Factures_2026.xlsx');
        $this->actingAs($responsable)->post(route('achats.factures.store'), ['supplier_id' => $this->regie->id, 'type' => 'eau', 'date_facture' => '2026-11-01', 'montant_ttc' => 10, 'statut' => 'a_payer'])
            ->assertSessionHas('error');
        $this->actingAs($responsable)->patch(route('achats.factures.statut', $f), ['statut' => 'payee']);
        $this->assertSame('a_payer', $f->fresh()->statut);

        // The magasinier reads the supplier list, no longer keeps it, and sees no bill.
        $magasinier = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'saisie']);
        $this->actingAs($magasinier)->get(route('achats.fournisseurs.index'))
            ->assertInertia(fn (Assert $page) => $page->where('voitFactures', false)->missing('suppliers.0.factures_count'));
        $this->actingAs($magasinier)->get(route('achats.fournisseurs.show', $this->regie))
            ->assertInertia(fn (Assert $page) => $page->where('factures', null));
        $this->actingAs($magasinier)->post(route('achats.fournisseurs.store'), ['name' => 'NOUVEAU'])->assertForbidden();
        $this->assertSame(2, Supplier::count()); // REGIE ELEC and GARDE, nothing added
        $this->actingAs($magasinier)->get(route('achats.factures.index'))->assertForbidden();

        // The pointeur reads the labour bills (they're in the period's cost), doesn't enter them.
        $pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie', 'acces_stock' => 'aucun']);
        $this->actingAs($pointeur)->get(route('achats.main-oeuvre.index'))->assertOk();
        $this->actingAs($pointeur)->get(route('achats.factures.index'))->assertForbidden();
        $this->actingAs($pointeur)->post(route('achats.factures.store'), $charge)->assertForbidden();
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), $charge)->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(9000, Facture::where('type', 'main_oeuvre')->sole()->montant_ttc, 0.01);

        // Farm-wide: not for a division-locked account; another farm's: refused.
        $division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'D', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44, 'invoiced_to_client' => false]);
        $verrouille = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'acces_achats' => 'saisie']);
        $this->actingAs($verrouille)->get(route('achats.factures.index'))->assertForbidden();
        $autre = Farm::create(['name' => 'Autre']);
        $etranger = User::factory()->create(['role' => 'data_entry', 'farm_id' => $autre->id, 'acces_achats' => 'saisie']);
        $this->actingAs($etranger)->delete(route('achats.factures.destroy', $f))->assertForbidden();
        $this->actingAs($etranger)->get(route('achats.factures.document', $f))->assertForbidden();
        $this->actingAs($etranger)->post(route('achats.factures.store'), ['supplier_id' => $this->regie->id, 'type' => 'eau', 'date_facture' => '2026-11-01', 'montant_ttc' => 10, 'statut' => 'a_payer'])
            ->assertSessionHasErrors('supplier_id');
        $this->assertSame(2, Facture::count()); // the bill and the labour one, nothing from the other farm
    }

    public function test_an_achats_only_account_lands_on_the_bills(): void
    {
        $seul = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_achats' => 'saisie']);

        $this->actingAs($seul)->get(route('dashboard'))->assertRedirect(route('achats.factures.index'));
        $this->actingAs($seul)->get(route('achats.factures.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Achats/Factures/Index')->where('types.electricite', 'Électricité')
                ->where('aSaisir.main_oeuvre', [])->where('aSaisir.controlees', []));
    }

    public function test_the_workbook_adds_up_the_bills(): void
    {
        $this->facture(['date_facture' => '2026-01-10', 'montant_ttc' => 1000, 'numero' => 'A1', 'designation' => 'Engrais NPK 20-20-20']);
        $this->facture(['date_facture' => '2026-10-05', 'montant_ttc' => 1500.5, 'type' => 'eau']);

        $wb = IOFactory::load($this->actingAs($this->acheteur)->get(route('achats.factures.export', ['annee' => 2026]))->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertSame(['RÉCAP', 'FACTURES'], $wb->getSheetNames());

        $total = function (string $sheet) use ($wb) {
            $ws = $wb->getSheetByName($sheet);
            foreach ($ws->getRowIterator() as $row) {
                if ($ws->getCell('A'.$row->getRowIndex())->getValue() === 'TOTAL') {
                    return [$ws, $row->getRowIndex()];
                }
            }
            $this->fail("no TOTAL on {$sheet}");
        };
        [$ws, $r] = $total('FACTURES');
        $this->assertEqualsWithDelta(2500.5, $ws->getCell("I{$r}")->getCalculatedValue(), 0.01);
        $this->assertSame('Désignation', $ws->getCell('E4')->getValue());
        $this->assertSame('Engrais NPK 20-20-20', $ws->getCell('E5')->getValue());
        [$ws, $r] = $total('RÉCAP');
        $this->assertEqualsWithDelta(2500.5, $ws->getCell("N{$r}")->getCalculatedValue(), 0.01);
        $this->assertEqualsWithDelta(1000, $ws->getCell("B{$r}")->getCalculatedValue(), 0.01);
    }

    public function test_each_article_of_a_bill_has_its_own_line(): void
    {
        // Cut at ", ": not in brackets, not in a decimal, not in a titled designation.
        $this->assertSame(['Ammonitrate', 'urée'], FactureService::decouper('Ammonitrate, urée'));
        $this->assertSame(['Valasun 20 kg (1 000)', 'Valamus 20 L (800)'], FactureService::decouper('Valasun 20 kg (1 000), Valamus 20 L (800)'));
        $this->assertSame(['5 véhicules (quads, Skoda, Peugeot)'], FactureService::decouper('5 véhicules (quads, Skoda, Peugeot)'));
        $this->assertSame(['Tube acier 35×3,8 (491 m)'], FactureService::decouper('Tube acier 35×3,8 (491 m)'));
        $this->assertSame(['Électricité — novembre 2025, 89 324 kWh'], FactureService::decouper('Électricité — novembre 2025, 89 324 kWh'));
        // Lines (the form's list) are the articles, a comma in one is kept.
        $this->assertSame(['Un', 'Deux, trois'], FactureService::decouper("Un\n\nDeux, trois "));
        $this->assertSame([], FactureService::decouper('  '));

        $this->facture(['date_facture' => '2026-02-13', 'montant_ttc' => 1010, 'numero' => '0041/2026', 'type' => 'achats', 'designation' => 'Ammonitrate, urée', 'statut' => 'payee']);
        $this->facture(['date_facture' => '2026-04-30', 'montant_ttc' => 500, 'numero' => 'B2', 'type' => 'achats', 'designation' => 'Calcinit']);

        $this->actingAs($this->acheteur)->get(route('achats.factures.index', ['annee' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->where('suivi.lignes.0.articles', ['Calcinit'])->where('suivi.lignes.1.articles', ['Ammonitrate', 'urée']));

        // In the workbook: a row per article, the amounts on the first only, the bill found again on the next.
        $wb = IOFactory::load($this->actingAs($this->acheteur)->get(route('achats.factures.export', ['annee' => 2026]))->assertOk()->baseResponse->getFile()->getPathname());
        $ws = $wb->getSheetByName('FACTURES');
        $this->assertSame(['Ammonitrate', '0041/2026', 1010], [$ws->getCell('E5')->getValue(), $ws->getCell('D5')->getValue(), (int) $ws->getCell('I5')->getValue()]);
        $this->assertSame(['urée', '0041/2026', null, 'Payée'], [$ws->getCell('E6')->getValue(), $ws->getCell('D6')->getValue(), $ws->getCell('I6')->getValue(), $ws->getCell('J6')->getValue()]);
        $this->assertSame('Calcinit', $ws->getCell('E7')->getValue());
        $this->assertSame('TOTAL', $ws->getCell('A8')->getValue());
        $this->assertEqualsWithDelta(1510, $ws->getCell('I8')->getCalculatedValue(), 0.01);

        // The form's list: one article a line, empty fields dropped; a long repair bill fits.
        $parts = collect(range(1, 30))->map(fn ($i) => "Pièce détachée numéro {$i} pour tracteur")->all();
        $this->actingAs($this->acheteur)->post(route('achats.factures.store'), [
            'supplier_id' => $this->regie->id, 'type' => 'entretien', 'numero' => 'R-1', 'date_facture' => '2026-05-02', 'montant_ttc' => 800,
            'statut' => 'a_payer', 'designation' => "  Dynamo MT3 \n\n Batterie, quad\n".implode("\n", $parts),
        ])->assertSessionHasNoErrors();
        $f = Facture::where('numero', 'R-1')->sole();
        $this->assertStringStartsWith("Dynamo MT3\nBatterie, quad\nPièce", $f->designation);
        $this->assertCount(32, FactureService::decouper($f->designation));
        $this->actingAs($this->acheteur)->get(route('achats.factures.index', ['annee' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->where('suivi.lignes.0.articles_designation.1', 'Batterie, quad'));
    }

    public function test_an_account_is_given_achats_from_the_users_page(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Acheteur', 'email' => 'achat@example.test', 'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123',
            'role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'consultation', 'acces_achats' => 'saisie',
        ])->assertSessionHasNoErrors();

        $this->assertSame('saisie', User::where('email', 'achat@example.test')->value('acces_achats'));
    }
}
