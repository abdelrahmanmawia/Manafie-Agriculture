<?php

namespace Tests\Feature;

use App\Exports\Irrigation\SecteursSheet;
use App\Exports\IrrigationExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\JournalIrrigation;
use App\Models\Sector;
use App\Models\User;
use App\Services\IrrigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * The daily irrigation sheet: one pump meter for the farm, its day's m³ split over the secteurs
 * watered by hours × area; the irrigators write today's and yesterday's sheets only, the
 * technicien any; the report per secteur, bloc and month with the weather.
 */
class IrrigationTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $technicien;

    private User $irrigateur;

    private Bloc $b1;

    private Bloc $b2;

    private Sector $s1;

    private Sector $s2;

    private Sector $s3;

    private Employee $ouvrier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 18:00');

        $this->farm = Farm::create(['name' => 'Ferme']);
        $this->technicien = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'consultation', 'acces_technique' => 'saisie', 'acces_irrigation' => 'aucun']);
        $this->irrigateur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'aucun', 'acces_stock' => 'aucun', 'acces_technique' => 'aucun', 'acces_irrigation' => 'saisie']);

        $this->b1 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B1', 'area_ha' => 30]);
        $this->b2 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B2', 'area_ha' => 20]);
        $this->s1 = Sector::create(['bloc_id' => $this->b1->id, 'name' => 'S1', 'area_ha' => 10]);
        $this->s2 = Sector::create(['bloc_id' => $this->b1->id, 'name' => 'S2', 'area_ha' => 20]);
        $this->s3 = Sector::create(['bloc_id' => $this->b2->id, 'name' => 'S1', 'area_ha' => 20]);

        $division = Enterprise::create(['farm_id' => $this->farm->id, 'name' => 'D', 'contract_type' => 'avec_contrat', 'default_brut_rate' => 97.44]);
        $this->ouvrier = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => 'IR', 'full_name' => 'SAQQA', 'base_rate' => 97.44, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function feuille(array $extra = []): array
    {
        return array_merge([
            'date' => '2026-11-27',
            'compteur_debut' => 1000,
            'compteur_fin' => 1100,
            'pluie_mm' => 2.5,
            't_min' => 8,
            't_max' => 21,
            'irrigateurs' => [$this->ouvrier->id],
            'secteurs' => [
                ['sector_id' => $this->s1->id, 'heures' => 2],
                ['sector_id' => $this->s2->id, 'heures' => 2],
            ],
        ], $extra);
    }

    private function enregistrer(User $user, array $extra = [])
    {
        return $this->actingAs($user)->post(route('technique.irrigation.store'), $this->feuille($extra));
    }

    public function test_the_days_m3_split_by_hours_times_area_to_the_centime(): void
    {
        $surfaces = collect([1 => 10.0, 2 => 20.0, 3 => 20.0]);

        $lignes = collect(IrrigationService::repartir(100, [['sector_id' => 1, 'heures' => 2], ['sector_id' => 2, 'heures' => 2]], $surfaces))->keyBy('sector_id');
        $this->assertSame(33.33, $lignes[1]['volume_m3']);
        $this->assertSame(66.67, $lignes[2]['volume_m3']); // adds up to 100.00 exactly

        // A typed line stays, the rest goes to the others; more typed than counted is refused.
        $lignes = collect(IrrigationService::repartir(100, [['sector_id' => 1, 'heures' => 2, 'volume_m3' => 40], ['sector_id' => 2, 'heures' => 1], ['sector_id' => 3, 'heures' => 2]], $surfaces))->keyBy('sector_id');
        $this->assertSame([40.0, true], [$lignes[1]['volume_m3'], $lignes[1]['volume_saisi']]);
        $this->assertSame(20.0, $lignes[2]['volume_m3']); // 1 h × 20 ha against 2 h × 20 ha
        $this->assertSame(40.0, $lignes[3]['volume_m3']);
        $this->expectException(ValidationException::class);
        IrrigationService::repartir(100, [['sector_id' => 1, 'heures' => 2, 'volume_m3' => 120]], $surfaces);
    }

    public function test_a_sheet_records_the_meter_the_weather_the_irrigators_and_the_split(): void
    {
        $this->enregistrer($this->irrigateur)->assertSessionHasNoErrors();

        $journal = JournalIrrigation::with('secteurs', 'irrigateurs')->sole();
        $this->assertEqualsWithDelta(100, $journal->volume_m3, 0.001);
        $this->assertEqualsWithDelta(2.5, $journal->pluie_mm, 0.001);
        $this->assertSame([$this->ouvrier->id], $journal->irrigateurs->pluck('id')->all());
        $this->assertSame($this->irrigateur->id, $journal->saisi_par);
        $volumes = $journal->secteurs->pluck('volume_m3', 'sector_id');
        $this->assertEqualsWithDelta(33.33, $volumes[$this->s1->id], 0.001);
        $this->assertEqualsWithDelta(66.67, $volumes[$this->s2->id], 0.001);

        // One sheet a day; the next one starts where the meter stopped.
        $this->enregistrer($this->technicien)->assertSessionHasErrors(['date' => 'La feuille du 27/11/2026 existe déjà : modifiez-la.']);
        Carbon::setTestNow('2026-11-28 08:00');
        $this->actingAs($this->irrigateur)->getJson(route('technique.irrigation.compteur', ['date' => '2026-11-28']))
            ->assertExactJson(['compteur' => 1100, 'existe' => null]);
    }

    public function test_impossible_or_empty_sheets_are_refused(): void
    {
        $this->enregistrer($this->technicien, ['compteur_fin' => 900])->assertSessionHasErrors('compteur_fin');
        $this->enregistrer($this->technicien, ['secteurs' => []])->assertSessionHasErrors(['secteurs' => 'Le compteur a tourné : indiquez les secteurs arrosés.']);
        $this->enregistrer($this->technicien, ['t_min' => 25])->assertSessionHasErrors('t_max');
        $this->enregistrer($this->technicien, ['date' => '2026-11-28'])->assertSessionHasErrors('date');
        $this->assertSame(0, JournalIrrigation::count());

        // A rainy day with no watering is a sheet of its own.
        $this->enregistrer($this->technicien, ['compteur_debut' => null, 'compteur_fin' => null, 'secteurs' => [], 'pluie_mm' => 12])->assertSessionHasNoErrors();
        $this->assertNull(JournalIrrigation::sole()->volume_m3);
    }

    public function test_an_irrigator_writes_today_and_yesterday_only_and_nothing_else(): void
    {
        $this->enregistrer($this->irrigateur, ['date' => '2026-11-26'])->assertSessionHasNoErrors();
        $this->enregistrer($this->irrigateur, ['date' => '2026-11-25'])
            ->assertSessionHasErrors(['date' => 'Seules les feuilles d\'aujourd\'hui et d\'hier se modifient ici : demandez au technicien.']);

        // An older sheet stays the technicien's.
        $this->enregistrer($this->technicien, ['date' => '2026-11-20'])->assertSessionHasNoErrors();
        $ancienne = JournalIrrigation::whereDate('date', '2026-11-20')->sole();
        $this->actingAs($this->irrigateur)->put(route('technique.irrigation.update', $ancienne), $this->feuille(['date' => '2026-11-20', 'pluie_mm' => 9]))->assertSessionHasErrors('date');
        $this->actingAs($this->technicien)->put(route('technique.irrigation.update', $ancienne), $this->feuille(['date' => '2026-11-20', 'pluie_mm' => 9]))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(9, $ancienne->fresh()->pluie_mm, 0.001);

        $this->actingAs($this->irrigateur)->delete(route('technique.irrigation.destroy', $ancienne))->assertForbidden();
        $this->actingAs($this->irrigateur)->get(route('technique.traitements.index'))->assertForbidden();
        $this->actingAs($this->irrigateur)->get(route('stock.dashboard'))->assertForbidden();
        $this->actingAs($this->irrigateur)->get(route('dashboard'))->assertRedirect(route('technique.irrigation.index'));

        $this->actingAs($this->technicien)->delete(route('technique.irrigation.destroy', $ancienne))->assertSessionHasNoErrors();
        $this->assertSame(1, JournalIrrigation::count());
    }

    public function test_both_read_the_sheets_and_a_pointeur_doesnt(): void
    {
        $this->enregistrer($this->irrigateur)->assertSessionHasNoErrors();

        $this->actingAs($this->irrigateur)->get(route('technique.irrigation.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Technique/Irrigation/Index')
                ->where('journaux.data.0.volume_m3', 100)
                ->where('journaux.data.0.modifiable', true)
                ->where('dateMin', '2026-11-26')
                ->where('employees.0.full_name', 'SAQQA'));
        $this->actingAs($this->technicien)->get(route('technique.irrigation.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('dateMin', null));

        $pointeur = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_pointage' => 'saisie', 'acces_stock' => 'aucun']);
        $this->actingAs($pointeur)->get(route('technique.irrigation.index'))->assertForbidden();
    }

    public function test_another_farms_sheet_and_secteurs_are_out_of_reach(): void
    {
        $this->enregistrer($this->technicien)->assertSessionHasNoErrors();
        $journal = JournalIrrigation::sole();
        $autre = Farm::create(['name' => 'Autre']);
        $intrus = User::factory()->create(['role' => 'data_entry', 'farm_id' => $autre->id, 'acces_technique' => 'saisie']);

        $this->actingAs($intrus)->put(route('technique.irrigation.update', $journal), $this->feuille())->assertForbidden();
        $this->actingAs($intrus)->delete(route('technique.irrigation.destroy', $journal))->assertForbidden();
        $this->actingAs($intrus)->post(route('technique.irrigation.store'), $this->feuille())->assertForbidden(); // our secteurs
        $this->assertSame(1, JournalIrrigation::count());
    }

    public function test_the_report_gives_each_secteur_and_bloc_its_water_and_the_months_weather(): void
    {
        $this->enregistrer($this->technicien, ['date' => '2026-11-26', 'compteur_debut' => 900, 'compteur_fin' => 1000, 'pluie_mm' => 0, 't_min' => 6, 't_max' => 19,
            'secteurs' => [['sector_id' => $this->s3->id, 'heures' => 5]]])->assertSessionHasNoErrors();
        $this->enregistrer($this->technicien)->assertSessionHasNoErrors();
        // Counted but put on no secteur yet.
        $this->enregistrer($this->technicien, ['date' => '2026-10-31', 'compteur_debut' => 800, 'compteur_fin' => 850, 'secteurs' => [], 'pluie_mm' => 4])->assertSessionHasErrors('secteurs');

        $r = IrrigationService::rapport($this->farm->id, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $s1 = collect($r['secteurs'])->firstWhere('sector_id', $this->s1->id);
        $this->assertSame([1, 2.0, 33.33, 3.33, 0.3], [$s1['jours'], $s1['heures'], $s1['m3'], $s1['m3_ha'], $s1['mm']]);
        $b1 = collect($r['blocs'])->firstWhere('bloc_id', $this->b1->id);
        $this->assertSame([100.0, 3.33], [$b1['m3'], $b1['m3_ha']]); // over the bloc's 30 ha
        $this->assertSame(200.0, $r['total']['m3']);
        $this->assertSame(4.0, $r['total']['m3_ha']); // 200 m³ over 50 ha
        $this->assertSame(['pluie_mm' => 2.5, 'jours_pluie' => 1, 't_min' => 7.0, 't_max' => 20.0, 'releves' => 2], $r['meteo']);
        $this->assertSame(['2026-11'], collect($r['mois'])->pluck('mois')->all());
        $this->assertSame(0.0, $r['non_reparti_m3']);

        $page = $this->actingAs($this->technicien)->get(route('technique.irrigation.rapport', ['from' => '2026-11-01', 'to' => '2026-11-30', 'bloc_id' => $this->b2->id]));
        $page->assertOk()->assertInertia(fn (Assert $p) => $p->component('Technique/Irrigation/Rapport')
            ->where('rapport.total.m3', 100)
            ->has('rapport.secteurs', 1));
    }

    public function test_the_export_writes_the_water_per_secteur_with_live_formulas(): void
    {
        $this->enregistrer($this->technicien)->assertSessionHasNoErrors();

        Excel::fake();
        $this->actingAs($this->technicien)->get(route('technique.irrigation.export', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk();
        Excel::assertDownloaded('Irrigation 01112026-30112026.xlsx', function (IrrigationExport $export) {
            $this->assertSame(['SECTEURS', 'MOIS', 'JOURNAL'], array_map(fn ($s) => $s->title(), $export->sheets()));
            $sheet = $export->sheets()[0];
            $this->assertInstanceOf(SecteursSheet::class, $sheet);
            $ws = (new \PhpOffice\PhpSpreadsheet\Spreadsheet)->getActiveSheet();
            $sheet->registerEvents()[AfterSheet::class](new AfterSheet(new \Maatwebsite\Excel\Sheet($ws), $sheet));

            // B1 S1, B1 S2, B2 S1, then TOTAL.
            $this->assertSame(['S1', 'S2', 'S1', 'TOTAL'], [$ws->getCell('B5')->getValue(), $ws->getCell('B6')->getValue(), $ws->getCell('B7')->getValue(), $ws->getCell('A8')->getValue()]);
            $this->assertEqualsWithDelta(33.33, $ws->getCell('F5')->getValue(), 0.001);
            $this->assertEqualsWithDelta(3.333, $ws->getCell('G5')->getCalculatedValue(), 0.001);
            $this->assertEqualsWithDelta(0.3333, $ws->getCell('H5')->getCalculatedValue(), 0.0001);
            $this->assertEqualsWithDelta(100, $ws->getCell('F8')->getCalculatedValue(), 0.001);
            $this->assertEqualsWithDelta(2, $ws->getCell('G8')->getCalculatedValue(), 0.001); // 100 m³ over the 50 ha of secteurs

            return true;
        });
    }
}
