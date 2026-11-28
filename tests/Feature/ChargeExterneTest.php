<?php

namespace Tests\Feature;

use App\Exports\MainOeuvreExport;
use App\Models\Enterprise;
use App\Models\Facture;
use App\Models\Farm;
use App\Models\Quinzaine;
use App\Models\QuinzaineSummary;
use App\Models\Supplier;
use App\Models\TransportSnapshot;
use App\Models\User;
use App\Services\ChargeExterneService;
use App\Services\ControleFactureService;
use App\Services\CoutFermeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * The bills tied to the pointage: a labour company's per period (its checks, the year's follow-up,
 * the farm's cost), and the interim company's and the transporter's checked against the app's figure.
 */
class ChargeExterneTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $pointeur;

    private Enterprise $division;

    private Quinzaine $octobre;

    private Supplier $gardes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 09:00');

        $this->farm = Farm::create(['name' => 'Farm']);
        $this->pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie', 'acces_achats' => 'saisie']);
        $this->division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'D', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44, 'invoiced_to_client' => false]);
        $this->octobre = Quinzaine::create(['enterprise_id' => $this->division->id, 'label' => 'Q', 'start_date' => '2026-10-16', 'end_date' => '2026-10-31', 'is_closed' => false]);
        $this->gardes = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'GARDE SARL', 'service' => 'Gardiennage', 'mode_facturation' => 'par_jour',
            'prix_nuit' => 100, 'prix_jour' => 80, 'effectif_nuit' => 17, 'effectif_jour' => 4, 'contrat_debut' => '2026-01-01', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function saisir(array $data = [])
    {
        return $this->actingAs($this->pointeur)->post(route('achats.factures.store'), $data + [
            'supplier_id' => $this->gardes->id, 'type' => 'main_oeuvre', 'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31',
            'jours_nuit' => 271, 'jours_jour' => 56, 'statut' => 'a_payer',
        ]);
    }

    private function modifier(Facture $f, array $data)
    {
        return $this->actingAs($this->pointeur)->post(route('achats.factures.update', $f), $data + [
            'supplier_id' => $f->supplier_id, 'type' => $f->type, 'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31',
        ]);
    }

    private function charge(string $start, string $end, float $montant, array $extra = []): Facture
    {
        return Facture::create($extra + ['farm_id' => $this->farm->id, 'supplier_id' => $this->gardes->id, 'type' => 'main_oeuvre',
            'periode_debut' => $start, 'periode_fin' => $end, 'date_ref' => $end, 'jours_nuit' => 10, 'jours_jour' => 5, 'montant_ttc' => $montant, 'statut' => 'payee']);
    }

    private function suivi(array $filtres = []): array
    {
        return json_decode(json_encode(app(ChargeExterneService::class)->suivi($this->farm->id, $filtres)), true);
    }

    public function test_the_amount_comes_from_the_contract_and_the_checks_from_its_headcount(): void
    {
        $this->saisir()->assertSessionHasNoErrors();

        $ligne = $this->suivi()['lignes'][0];
        $this->assertEqualsWithDelta(271 * 100 + 56 * 80, $ligne['montant_ttc'], 0.01);
        $this->assertSame(0.0, (float) $ligne['ecart_montant']);
        // 17 people × 16 days, 4 × 16.
        $this->assertSame(272, $ligne['attendu_nuit']);
        $this->assertSame(-1, $ligne['ecart_nuit']);
        $this->assertSame(64, $ligne['attendu_jour']);
        $this->assertSame(-8, $ligne['ecart_jour']);
        $this->assertSame('2QZ Octobre 2026', $ligne['periode']);
    }

    public function test_the_invoices_amount_can_differ_and_shows_the_gap(): void
    {
        $this->saisir(['montant_ttc' => 32000])->assertSessionHasNoErrors();

        $ligne = $this->suivi()['lignes'][0];
        $this->assertEqualsWithDelta(32000, $ligne['montant_ttc'], 0.01);
        $this->assertEqualsWithDelta(32000 - 31580, $ligne['ecart_montant'], 0.01);
    }

    public function test_a_flat_contract_and_one_with_no_price(): void
    {
        $forfait = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'FORFAIT', 'service' => 'Nettoyage', 'mode_facturation' => 'forfait', 'forfait' => 5000, 'is_active' => true]);
        $this->saisir(['supplier_id' => $forfait->id, 'jours_nuit' => 0, 'jours_jour' => 0])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(5000, Facture::where('supplier_id', $forfait->id)->sole()->montant_ttc, 0.01);

        $sansPrix = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'SANS PRIX', 'service' => 'Gardiennage', 'mode_facturation' => 'par_jour', 'is_active' => true]);
        $this->saisir(['supplier_id' => $sansPrix->id])->assertSessionHasErrors('montant_ttc');
        $this->saisir(['supplier_id' => $sansPrix->id, 'montant_ttc' => 1000])->assertSessionHasNoErrors();
    }

    public function test_no_days_and_no_amount_is_no_charge(): void
    {
        $this->saisir(['jours_nuit' => '', 'jours_jour' => ''])->assertSessionHasErrors('jours_nuit');
        $this->assertSame(0, Facture::count());

        // The invoice's amount alone is enough.
        $this->saisir(['jours_nuit' => '', 'jours_jour' => '', 'montant_ttc' => 2000])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(2000, Facture::sole()->montant_ttc, 0.01);
    }

    public function test_a_new_price_doesnt_rewrite_charges_already_entered(): void
    {
        $this->saisir();
        $this->gardes->update(['prix_nuit' => 200, 'effectif_nuit' => 30]);
        $charge = Facture::sole();

        // Saved again with no amount typed, it's priced at the terms it keeps.
        $this->modifier($charge, ['jours_nuit' => 270, 'jours_jour' => 56, 'statut' => 'payee'])->assertSessionHasNoErrors();

        $ligne = $this->suivi()['lignes'][0];
        $this->assertEqualsWithDelta(270 * 100 + 56 * 80, $ligne['montant_ttc'], 0.01);
        $this->assertSame(272, $ligne['attendu_nuit']);
        $this->assertSame('payee', $ligne['statut']);
    }

    public function test_a_companys_charges_dont_overlap_or_exceed_a_month(): void
    {
        $this->saisir()->assertSessionHasNoErrors();
        $this->saisir(['periode_debut' => '2026-10-20', 'periode_fin' => '2026-10-25'])->assertSessionHasErrors('periode_debut');
        $this->saisir(['periode_debut' => '2026-11-01', 'periode_fin' => '2026-12-15'])->assertSessionHasErrors('periode_fin');
        // A labour bill bills a period: none without one.
        $this->saisir(['periode_debut' => '', 'periode_fin' => ''])->assertSessionHasErrors('periode_debut');
        $this->assertSame(1, Facture::count());

        // Another company on the same dates is fine.
        $autre = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'AUTRE', 'service' => 'Nettoyage', 'mode_facturation' => 'par_jour', 'prix_jour' => 10, 'is_active' => true]);
        $this->saisir(['supplier_id' => $autre->id, 'jours_nuit' => 0])->assertSessionHasNoErrors();
    }

    public function test_the_year_totals_and_the_year_before_over_the_same_dates(): void
    {
        $this->charge('2026-01-01', '2026-01-15', 1000);
        $this->charge('2026-10-16', '2026-10-31', 3000);
        $this->charge('2025-01-01', '2025-01-15', 500);
        $this->charge('2025-10-16', '2025-10-31', 700);
        $this->charge('2025-12-01', '2025-12-15', 9000); // after this date last year: left out

        $s = $this->suivi(['annee' => 2026]);
        $this->assertEqualsWithDelta(4000, $s['totaux']['montant'], 0.01);
        $this->assertSame(20, $s['totaux']['jours_nuit']);
        $this->assertSame(10, $s['totaux']['jours_jour']);
        $this->assertEqualsWithDelta(4000 / 30, $s['totaux']['cout_jour'], 0.01);
        $this->assertEqualsWithDelta(1200, $s['precedente']['montant'], 0.01);
        $this->assertSame('2025-11-02', $s['precedente']['jusquau']);
        $this->assertSame([2026, 2025], $s['annees']);

        // A past year compares with the whole year before it.
        $this->assertEqualsWithDelta(10200, $this->suivi(['annee' => 2025])['totaux']['montant'], 0.01);
        $this->assertNull($this->suivi(['annee' => 2025])['precedente']);
    }

    public function test_filters_narrow_the_follow_up(): void
    {
        $autre = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'AUTRE', 'service' => 'Nettoyage', 'mode_facturation' => 'forfait', 'forfait' => 10, 'is_active' => true]);
        $this->charge('2026-10-16', '2026-10-31', 3000);
        $this->charge('2026-10-16', '2026-10-31', 100, ['supplier_id' => $autre->id]);
        // Other bills aren't labour.
        Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $autre->id, 'type' => 'electricite', 'date_facture' => '2026-10-20', 'date_ref' => '2026-10-20', 'montant_ttc' => 999, 'statut' => 'a_payer']);

        $this->assertEqualsWithDelta(3100, $this->suivi()['totaux']['montant'], 0.01);
        $this->assertCount(2, $this->suivi()['parPrestataire']);
        $this->assertEqualsWithDelta(100, $this->suivi(['supplier_id' => $autre->id])['totaux']['montant'], 0.01);
    }

    public function test_a_finished_period_with_nothing_entered_is_flagged_within_the_contract(): void
    {
        Quinzaine::create(['enterprise_id' => $this->division->id, 'label' => 'N', 'start_date' => '2026-11-01', 'end_date' => '2026-11-15', 'is_closed' => false]);

        // October is over and missing; November is running.
        $this->assertSame(['2026-10-16_2026-10-31'], array_column($this->suivi()['manquantes'], 'periode'));

        // Not before the contract, nor after it, nor for a company no longer active.
        $this->gardes->update(['contrat_debut' => '2026-11-01']);
        $this->assertSame([], $this->suivi()['manquantes']);
        $this->gardes->update(['contrat_debut' => '2026-01-01', 'contrat_fin' => '2026-10-10']);
        $this->assertSame([], $this->suivi()['manquantes']);
        $this->gardes->update(['contrat_fin' => null, 'is_active' => false]);
        $this->assertSame([], $this->suivi()['manquantes']);

        // A charge covering it, on other dates too, is enough.
        $this->gardes->update(['is_active' => true]);
        $this->charge('2026-10-01', '2026-10-31', 1000);
        $this->assertSame([], $this->suivi()['manquantes']);
    }

    public function test_a_contract_ending_soon_or_over_is_flagged(): void
    {
        $this->assertSame([], $this->suivi()['contrats']);

        $this->gardes->update(['contrat_fin' => '2027-06-30']);
        $this->assertSame([], $this->suivi()['contrats']);

        $this->gardes->update(['contrat_fin' => '2026-11-20']);
        $this->assertFalse($this->suivi()['contrats'][0]['expire']);

        $this->gardes->update(['contrat_fin' => '2026-10-20']);
        $this->assertTrue($this->suivi()['contrats'][0]['expire']);
    }

    public function test_a_charge_adds_to_its_periods_cost_for_the_farm_and_not_to_the_workers(): void
    {
        $periode = fn () => app(CoutFermeService::class)->parPeriode(Quinzaine::with('enterprise')->get(), $this->farm->id)['2026-10-16_2026-10-31'];

        $this->assertSame('GARDE SARL', $periode()['externes_manquantes'][0]['prestataire']);
        $this->assertEquals(0, $periode()['total']);

        $this->charge('2026-10-16', '2026-10-31', 3000);
        $this->assertEqualsWithDelta(3000, $periode()['externes'], 0.01);
        $this->assertEqualsWithDelta(3000, $periode()['total'], 0.01);
        $this->assertEquals(0, $periode()['total_hors_externes']);
        $this->assertEquals(0, $periode()['net']);
        $this->assertSame([], $periode()['externes_manquantes']);

        // On the page, whether the period is open or closed: the invoice often comes later.
        $this->octobre->update(['is_closed' => true]);
        $this->actingAs($this->pointeur)->get(route('pointage.quinzaines'))->assertInertia(fn (Assert $page) => $page
            ->where('coutsPeriodes.2026-10-16_2026-10-31.externes', fn ($v) => abs($v - 3000) < 0.01));
        $charge = Facture::sole();
        $this->modifier($charge, ['jours_nuit' => 10, 'jours_jour' => 5, 'montant_ttc' => 3500, 'statut' => 'a_payer'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(3500, $periode()['externes'], 0.01);
    }

    public function test_a_charge_counts_in_the_period_its_dates_overlap_most(): void
    {
        $periode = fn ($cle) => app(CoutFermeService::class)->parPeriode(Quinzaine::with('enterprise')->get(), $this->farm->id)[$cle];
        Quinzaine::create(['enterprise_id' => $this->division->id, 'label' => 'N', 'start_date' => '2026-11-01', 'end_date' => '2026-11-15', 'is_closed' => false]);

        // A day early, as typed by hand: still the 16–31 period's.
        $this->charge('2026-10-15', '2026-10-31', 3000);
        $this->assertEqualsWithDelta(3000, $periode('2026-10-16_2026-10-31')['externes'], 0.01);
        $this->assertSame([], $periode('2026-10-16_2026-10-31')['externes_manquantes']);

        // Across two periods: the one it covers most, never both.
        $autre = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'AUTRE', 'service' => 'Nettoyage', 'mode_facturation' => 'forfait', 'forfait' => 10, 'is_active' => true]);
        $this->charge('2026-10-28', '2026-11-10', 500, ['supplier_id' => $autre->id]);
        $this->assertEqualsWithDelta(500, $periode('2026-11-01_2026-11-15')['externes'], 0.01);
        $this->assertEqualsWithDelta(3000, $periode('2026-10-16_2026-10-31')['externes'], 0.01);

        // Outside every period: in the year's follow-up, flagged, in no period's cost.
        $this->charge('2026-03-01', '2026-03-15', 700);
        $lignes = collect($this->suivi()['lignes'])->keyBy('periode_debut');
        $this->assertNull($lignes['2026-03-01']['periode_cout']);
        $this->assertSame('2026-10-16_2026-10-31', $lignes['2026-10-15']['periode_cout']);
        $this->assertEqualsWithDelta(4200, $this->suivi()['totaux']['montant'], 0.01);
    }

    public function test_the_analyses_export_names_each_company_and_its_service(): void
    {
        $this->charge('2026-10-16', '2026-10-31', 3000);

        $wb = IOFactory::load($this->actingAs($this->pointeur)->get(route('analytics.export'))->assertOk()->baseResponse->getFile()->getPathname());
        $ligne = function (string $sheet, string $label) use ($wb) {
            $ws = $wb->getSheetByName($sheet);
            foreach ($ws->getRowIterator() as $row) {
                if (trim((string) $ws->getCell('A'.$row->getRowIndex())->getValue()) === $label) {
                    return $row->getRowIndex();
                }
            }

            return null;
        };

        // Its own sheet: the period, the company, its service, the amount, then the total.
        $ws = $wb->getSheetByName('CHARGES EXTERNES');
        $this->assertSame(['2QZ Octobre 2026', 'GARDE SARL', 'Gardiennage'], [$ws->getCell('A5')->getValue(), $ws->getCell('B5')->getValue(), $ws->getCell('C5')->getValue()]);
        $this->assertEqualsWithDelta(3000, $ws->getCell('D'.$ligne('CHARGES EXTERNES', 'TOTAL'))->getCalculatedValue(), 0.01);

        // In the farm's cost, part by part, adding up on the sheet.
        $resume = $wb->getSheetByName('RÉSUMÉ');
        $this->assertEqualsWithDelta(3000, $resume->getCell('B'.$ligne('RÉSUMÉ', 'Charges externes'))->getValue(), 0.01);
        $this->assertEqualsWithDelta(3000, $resume->getCell('B'.$ligne('RÉSUMÉ', 'TOTAL — COÛT POUR LA FERME'))->getCalculatedValue(), 0.01);

        // A single period: its days rather than a one-line list of periods.
        $this->assertContains('JOURS', $wb->getSheetNames());
        $this->assertNotContains('PÉRIODES', $wb->getSheetNames());
    }

    public function test_the_analyses_show_it_apart_from_the_figures_against_production(): void
    {
        $this->charge('2026-10-16', '2026-10-31', 3000);

        $this->actingAs($this->pointeur)->get(route('analytics.index'))->assertInertia(fn (Assert $page) => $page
            ->where('cout.externes', fn ($v) => abs($v - 3000) < 0.01)
            ->where('cout.total_ferme', fn ($v) => abs($v - 3000) < 0.01)
            ->where('cout.total', 0));
    }

    public function test_the_export_follows_the_page(): void
    {
        $this->charge('2026-10-16', '2026-10-31', 3000, ['numero' => 'F-12']);
        $this->charge('2026-01-01', '2026-01-15', 1000);
        Quinzaine::create(['enterprise_id' => $this->division->id, 'label' => 'S', 'start_date' => '2026-09-16', 'end_date' => '2026-09-30', 'is_closed' => false]);

        $path = tempnam(sys_get_temp_dir(), 'ch');
        file_put_contents($path, Excel::raw(new MainOeuvreExport(app(ChargeExterneService::class)->suivi($this->farm->id, ['annee' => 2026])), ExcelType::XLSX));
        $ws = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame('1QZ Janvier 2026', $ws->getCell('C4')->getValue());
        $this->assertSame('F-12', $ws->getCell('M5')->getValue());
        $this->assertSame('TOTAL', $ws->getCell('A6')->getValue());
        $this->assertEqualsWithDelta(4000, $ws->getCell('J6')->getCalculatedValue(), 0.01);
        $this->assertSame(20, (int) $ws->getCell('D6')->getCalculatedValue());
        // What's missing follows: the total isn't read as complete.
        $this->assertStringContainsString('NON SAISI', $ws->getCell('A8')->getValue());
        $this->assertSame('2QZ Septembre 2026', $ws->getCell('C9')->getValue());

        $this->actingAs($this->pointeur)->get(route('achats.main-oeuvre.export', ['annee' => 2026]))->assertOk()->assertDownload('Main_oeuvre_2026.xlsx');
    }

    public function test_the_companys_file_is_private_and_goes_with_its_charge(): void
    {
        Storage::fake('local');

        $this->saisir(['document' => UploadedFile::fake()->create('pointage.xlsx', 20)])->assertSessionHasNoErrors();
        $charge = Facture::sole();
        $this->assertSame('pointage.xlsx', $charge->document_name);
        Storage::disk('local')->assertExists($charge->document_path);

        $this->actingAs($this->pointeur)->get(route('achats.factures.document', ['facture' => $charge, 'telecharger' => 1]))->assertOk()->assertDownload('pointage.xlsx');
        // A pointeur reading it from Pointage gets a labour bill's file, not another bill's.
        $lecteur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($lecteur)->get(route('achats.factures.document', $charge))->assertOk();
        $elec = Facture::create(['farm_id' => $this->farm->id, 'supplier_id' => $this->gardes->id, 'type' => 'electricite', 'date_facture' => '2026-10-20', 'date_ref' => '2026-10-20', 'montant_ttc' => 10, 'statut' => 'a_payer', 'document_path' => 'x.pdf', 'document_name' => 'x.pdf']);
        $this->actingAs($lecteur)->get(route('achats.factures.document', $elec))->assertForbidden();

        // Replaced, then removed with the bill.
        $ancien = $charge->document_path;
        $this->modifier($charge, ['jours_nuit' => 271, 'jours_jour' => 56, 'statut' => 'a_payer', 'document' => UploadedFile::fake()->create('nouveau.pdf', 20)])
            ->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($ancien);
        $nouveau = $charge->fresh()->document_path;
        $this->assertSame('nouveau.pdf', $charge->fresh()->document_name);

        $this->actingAs($this->pointeur)->delete(route('achats.factures.destroy', $charge))->assertSessionHas('success');
        Storage::disk('local')->assertMissing($nouveau);

        $this->saisir(['document' => UploadedFile::fake()->create('script.php', 1)])->assertSessionHasErrors('document');
    }

    public function test_a_company_with_bills_is_deactivated_not_deleted(): void
    {
        $this->charge('2026-10-16', '2026-10-31', 3000);

        $this->actingAs($this->pointeur)->delete(route('achats.fournisseurs.destroy', $this->gardes))->assertSessionHasErrors('supplier');
        $this->assertDatabaseHas('suppliers', ['id' => $this->gardes->id]);
    }

    public function test_the_contract_is_kept_on_the_supplier(): void
    {
        // On a supplier typed here: added to the list, with its contract.
        $this->actingAs($this->pointeur)->post(route('achats.contrats.store'), ['name' => 'NOUVELLE', 'service' => 'Gardiennage', 'mode_facturation' => 'par_jour', 'prix_nuit' => 120, 'effectif_nuit' => 5])
            ->assertSessionHasNoErrors();
        $p = Supplier::where('name', 'NOUVELLE')->sole();
        $this->assertSame($this->farm->id, $p->farm_id);
        $this->assertTrue($p->is_active);
        $this->assertEqualsWithDelta(120, $p->prix_nuit, 0.01);

        // On a supplier of the list (one the magasinier receives from, say).
        $magasin = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'MAGASIN']);
        $this->actingAs($this->pointeur)->post(route('achats.contrats.store'), ['supplier_id' => $magasin->id, 'service' => 'Nettoyage', 'mode_facturation' => 'forfait', 'forfait' => 800])
            ->assertSessionHasNoErrors();
        $this->assertSame('forfait', $magasin->fresh()->mode_facturation);
        $this->assertSame(3, Supplier::count());

        $this->actingAs($this->pointeur)->put(route('achats.contrats.update', $p), ['service' => 'Gardiennage', 'mode_facturation' => 'forfait', 'forfait' => 9000, 'is_active' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($p->fresh()->is_active);
        $this->assertEqualsWithDelta(9000, $p->fresh()->forfait, 0.01);

        // Removed, the supplier stays without one; its bills keep their terms.
        $this->charge('2026-10-16', '2026-10-31', 3000, ['prix_nuit' => 100]);
        $this->actingAs($this->pointeur)->delete(route('achats.contrats.destroy', $this->gardes))->assertSessionHas('success');
        $this->assertNull($this->gardes->fresh()->mode_facturation);
        $this->assertEqualsWithDelta(100, Facture::sole()->prix_nuit, 0.01);
        $this->assertSame([], $this->suivi()['manquantes']);
    }

    public function test_interim_and_transport_bills_are_checked_not_added(): void
    {
        // An invoiced division (AGRI INTERIM) and the direct one, October's two halves closed
        // with their snapshots: the interim TTC and the transport (1 000 net + 10 %).
        $interim = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'INTERIM', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44, 'invoiced_to_client' => true]);
        $q1 = Quinzaine::create(['enterprise_id' => $interim->id, 'label' => 'A', 'start_date' => '2026-10-01', 'end_date' => '2026-10-15', 'is_closed' => true]);
        $q2 = Quinzaine::create(['enterprise_id' => $interim->id, 'label' => 'B', 'start_date' => '2026-10-16', 'end_date' => '2026-10-31', 'is_closed' => true]);
        QuinzaineSummary::create(['quinzaine_id' => $q1->id, 'total_ttc' => 10000]);
        QuinzaineSummary::create(['quinzaine_id' => $q2->id, 'total_ttc' => 12000]);
        $this->octobre->update(['is_closed' => true]);
        TransportSnapshot::create(['quinzaine_id' => $q2->id, 'net_per_day' => 62.5, 'days_count' => 16, 'subtotal' => 1000]);
        $this->gardes->update(['is_active' => false]);

        $cout = fn () => app(CoutFermeService::class)->parPeriode(Quinzaine::with('enterprise')->get(), $this->farm->id)['2026-10-16_2026-10-31'];
        $this->assertEqualsWithDelta(13100, $cout()['total'], 0.01);
        // The first half is over and cost some interim: its bill is missing, on the bills page too.
        $this->pointeur->update(['acces_achats' => 'saisie']);
        $this->actingAs($this->pointeur)->get(route('achats.factures.index'))->assertInertia(fn (Assert $page) => $page
            ->where('aSaisir.controlees.1.types.0.type', 'interim'));
        $this->assertSame(['interim'], array_column(app(ControleFactureService::class)->manquantesAnnee($this->farm->id, 2026)[1]['types'], 'type'));

        $agri = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'AGRI INTERIM']);
        $transporteur = Supplier::create(['farm_id' => $this->farm->id, 'name' => 'TRANSPORTEUR']);
        // A month's interim bill covers both halves; a quinzaine's transport bill its own.
        $this->saisir(['supplier_id' => $agri->id, 'type' => 'interim', 'periode_debut' => '2026-10-01', 'periode_fin' => '2026-10-31', 'montant_ttc' => 22500, 'jours_nuit' => 99])->assertSessionHasNoErrors();
        $this->saisir(['supplier_id' => $transporteur->id, 'type' => 'transport_personnel', 'montant_ttc' => 1100])->assertSessionHasNoErrors();
        $this->assertSame(0, Facture::where('type', 'interim')->sole()->jours_nuit);
        // Two of a type on the same dates, or longer than a month: refused.
        $this->saisir(['supplier_id' => $agri->id, 'type' => 'interim', 'montant_ttc' => 5])->assertSessionHasErrors('periode_debut');
        $this->saisir(['supplier_id' => $agri->id, 'type' => 'interim', 'periode_debut' => '2026-11-01', 'periode_fin' => '2027-01-15', 'montant_ttc' => 5])->assertSessionHasErrors('periode_fin');

        // The cost doesn't move: the app's figure stays it, the bill is checked against it.
        $this->assertEqualsWithDelta(13100, $cout()['total'], 0.01);
        $controles = collect(app(ControleFactureService::class)->controles($this->farm->id, 2026))->keyBy('type');
        $this->assertSame(['2026-10-01_2026-10-15', '2026-10-16_2026-10-31'], $controles['interim']['periodes']);
        $this->assertEqualsWithDelta(22000, $controles['interim']['calcule'], 0.01);
        $this->assertEqualsWithDelta(500, $controles['interim']['ecart'], 0.01);
        $this->assertEqualsWithDelta(1100, $controles['transport_personnel']['calcule'], 0.01);
        $this->assertEqualsWithDelta(0, $controles['transport_personnel']['ecart'], 0.01);
        // With the bill itself, so the tab opens it in its form.
        $this->assertSame('interim', $controles['interim']['ligne']['type']);
        $this->assertSame('2026-10-01', $controles['interim']['ligne']['periode_debut']);
        $this->assertSame([], app(ControleFactureService::class)->manquantesAnnee($this->farm->id, 2026));

        // On the Quinzaines page, under each period.
        $this->actingAs($this->pointeur)->get(route('pointage.quinzaines'))->assertInertia(fn (Assert $page) => $page
            ->has('coutsPeriodes.2026-10-16_2026-10-31.controles.factures', 2)
            ->where('coutsPeriodes.2026-10-16_2026-10-31.controles.manquantes', [])
            ->where('coutsPeriodes.2026-10-16_2026-10-31.total', fn ($v) => abs($v - 13100) < 0.01));
        // And on the tab, with the workbook.
        $this->actingAs($this->pointeur)->get(route('achats.main-oeuvre.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Achats/MainOeuvre')->has('controles', 2)->where('controlesManquants', []));
        $this->actingAs($this->pointeur)->get(route('achats.main-oeuvre.export'))->assertOk();

        // Only a bill tied to the pointage may wait for its invoice.
        $this->saisir(['supplier_id' => $agri->id, 'type' => 'eau', 'date_facture' => '2026-10-05', 'montant_ttc' => 5, 'statut' => 'non_recue'])->assertSessionHasErrors('statut');
    }

    public function test_who_can_see_and_change_them(): void
    {
        $charge = $this->charge('2026-10-16', '2026-10-31', 3000);

        // Consulting: read and export, no change.
        $responsable = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id, 'acces_pointage' => 'consultation']);
        $this->actingAs($responsable)->get(route('achats.main-oeuvre.index'))->assertOk();
        $this->actingAs($responsable)->get(route('achats.main-oeuvre.export'))->assertOk();
        $this->actingAs($responsable)->delete(route('achats.factures.destroy', $charge));
        $this->assertDatabaseHas('factures', ['id' => $charge->id]);

        // Farm-wide: not for a division-locked user.
        $verrouille = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'enterprise_id' => $this->division->id, 'acces_pointage' => 'saisie', 'acces_achats' => 'saisie']);
        $this->actingAs($verrouille)->get(route('achats.main-oeuvre.index'))->assertForbidden();
        $this->actingAs($verrouille)->post(route('achats.factures.store'), ['supplier_id' => $this->gardes->id])->assertForbidden();

        // Another farm's: refused.
        $autre = Farm::create(['name' => 'Autre']);
        $etranger = User::factory()->create(['role' => 'data_entry', 'farm_id' => $autre->id, 'acces_pointage' => 'saisie', 'acces_achats' => 'saisie']);
        $this->actingAs($etranger)->get(route('achats.factures.document', $charge))->assertForbidden();
        $this->actingAs($etranger)->delete(route('achats.factures.destroy', $charge))->assertForbidden();
        $this->actingAs($etranger)->put(route('achats.contrats.update', $this->gardes), ['service' => 'Y', 'mode_facturation' => 'par_jour'])->assertForbidden();
        $this->actingAs($etranger)->post(route('achats.factures.store'), ['supplier_id' => $this->gardes->id, 'type' => 'main_oeuvre', 'periode_debut' => '2026-10-16', 'periode_fin' => '2026-10-31', 'statut' => 'a_payer'])
            ->assertSessionHasErrors('supplier_id');
        $this->actingAs($etranger)->get(route('achats.main-oeuvre.index', ['supplier_id' => $this->gardes->id]))->assertSessionHasErrors('supplier_id');
    }

    public function test_the_page_renders_with_a_period_to_enter(): void
    {
        $this->actingAs($this->pointeur)->get(route('achats.main-oeuvre.index', ['ajouter' => '2026-10-16_2026-10-31', 'annee' => 2026]))
            ->assertInertia(fn (Assert $page) => $page->component('Achats/MainOeuvre')
                ->where('ajouter', '2026-10-16_2026-10-31')
                ->where('suivi.annee', 2026)
                ->where('periodes.0.label', '2QZ Octobre 2026')
                ->where('suivi.manquantes.0.periode', '2026-10-16_2026-10-31'));
    }
}
