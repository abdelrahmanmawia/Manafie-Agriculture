<?php

namespace Tests\Feature\Stock;

use App\Exports\SuiviEngraisExport;
use App\Models\Bloc;
use App\Models\Farm;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\StockReportPeriod;
use App\Services\SuiviEngraisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** A fertiliser's composition and the fertilising units its sorties bring per bloc and hectare. */
class CompositionEngraisTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $magasinier;

    private ProductCategory $engrais;

    private Product $nitrate;

    private Product $acide;

    private Product $npk;

    private Bloc $b1;

    private Bloc $b2;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-27');

        $this->farm = Farm::create(['name' => 'Test Farm']);
        $this->magasinier = User::factory()->create(['role' => 'data_entry', 'farm_id' => $this->farm->id, 'acces_stock' => 'saisie', 'acces_technique' => 'saisie', 'acces_achats' => 'consultation']);
        $this->engrais = ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Engrais', 'is_engrais' => true]);
        $product = fn ($name, $unit, $composition = null, $densite = null) => Product::create([
            'farm_id' => $this->farm->id, 'category_id' => $this->engrais->id, 'name' => $name, 'unit_type' => $unit,
            'composition' => $composition, 'densite' => $densite, 'min_stock_level' => 0, 'unit_cost' => 0, 'is_active' => true,
        ]);
        $this->nitrate = $product('NITRATE DE CALCIUM', 'kg', ['N' => 15.5, 'CaO' => 26]);
        $this->acide = $product('ACIDE NITRIQUE', 'liters', ['N' => 13], 1.38);
        $this->npk = $product('NPK', 'kg');
        $this->b1 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B1', 'area_ha' => 10]);
        $this->b2 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B2', 'area_ha' => 20]);

        foreach ([$this->nitrate, $this->acide, $this->npk] as $p) {
            $this->actingAs($this->magasinier)->post(route('stock.movements.in'), [
                'product_id' => $p->id, 'quantity' => 1000, 'unit_cost' => 2, 'date' => '2026-09-01',
            ])->assertSessionHasNoErrors();
        }
        $this->sortie($this->nitrate, 100, $this->b1, '2026-09-20');
        $this->sortie($this->nitrate, 200, $this->b2, '2026-10-05');
        $this->sortie($this->acide, 50, $this->b1, '2026-10-10');
        $this->sortie($this->npk, 20, $this->b1, '2026-10-10');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sortie(Product $product, float $quantity, Bloc $bloc, string $date): void
    {
        $this->actingAs($this->magasinier)->post(route('stock.manual-entries.store'), [
            'product_id' => $product->id, 'entry_type' => 'consumption', 'quantity' => $quantity, 'date' => $date, 'bloc_id' => $bloc->id,
        ])->assertSessionHasNoErrors();
    }

    private function suivi(array $periode = ['periode' => 'tout']): array
    {
        return SuiviEngraisService::build($this->farm->id, StockReportPeriod::fromInput($periode));
    }

    public function test_the_composition_is_saved_from_the_form_on_an_engrais_only(): void
    {
        $vide = ['N' => '', 'P2O5' => '', 'K2O' => '', 'CaO' => '', 'MgO' => '', 'SO3' => '', 'Fe' => '', 'Zn' => '', 'Mn' => '', 'B' => '', 'Cu' => '', 'Mo' => ''];
        $this->actingAs($this->magasinier)->post(route('stock.products.store'), [
            'name' => 'MAP', 'category_id' => $this->engrais->id, 'unit_type' => 'kg', 'composition' => ['N' => '12', 'P2O5' => '61'] + $vide,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['N' => 12, 'P2O5' => 61], Product::where('name', 'MAP')->first()->composition);

        // More than 100 % is refused.
        $this->actingAs($this->magasinier)->post(route('stock.products.store'), [
            'name' => 'Faux', 'category_id' => $this->engrais->id, 'unit_type' => 'kg', 'composition' => ['N' => '60', 'K2O' => '50'] + $vide,
        ])->assertSessionHasErrors('composition');
        $this->assertNull(Product::where('name', 'Faux')->first());

        // Not an engrais: nothing kept.
        $outils = ProductCategory::create(['farm_id' => $this->farm->id, 'name' => 'Outils']);
        $this->actingAs($this->magasinier)->post(route('stock.products.store'), [
            'name' => 'Pelle', 'category_id' => $outils->id, 'unit_type' => 'units', 'composition' => ['N' => '10'] + $vide,
        ])->assertSessionHasNoErrors();
        $this->assertNull(Product::where('name', 'Pelle')->first()->composition);

        // An edit clears an element, sets the density; one without the composition leaves it.
        $this->actingAs($this->magasinier)->put(route('stock.products.update', $this->acide), [
            'composition' => ['N' => '13', 'SO3' => '5'] + $vide, 'densite' => '1.4',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->magasinier)->put(route('stock.products.update', $this->acide), ['min_stock_level' => 10])->assertSessionHasNoErrors();
        $this->assertSame(['N' => 13, 'SO3' => 5], $this->acide->fresh()->composition);
        $this->assertEquals(1.4, $this->acide->fresh()->densite);
    }

    public function test_the_report_gives_each_elements_units_per_bloc_and_hectare(): void
    {
        $unites = $this->suivi()['unites'];

        $n = collect($unites['elements'])->firstWhere('element', 'N');
        // B1: 100 kg × 15.5 % + 50 L × 1.38 × 13 % ; B2: 200 kg × 15.5 %.
        $this->assertEqualsWithDelta([24.47, 31], $n['quantites'], 0.001);
        $this->assertEqualsWithDelta(55.47, $n['total'], 0.001);
        $this->assertEqualsWithDelta([2.447, 1.55], $n['doses'], 0.001);
        $this->assertEqualsWithDelta(55.47 / 30, $n['dose_totale'], 0.001);
        $this->assertSame(['NITRATE DE CALCIUM', 'ACIDE NITRIQUE'], array_column($n['sources'], 'engrais'));
        $this->assertEqualsWithDelta(46.5 / 55.47 * 100, $n['sources'][0]['part'], 0.01);
        $cao = collect($unites['elements'])->firstWhere('element', 'CaO');
        $this->assertEqualsWithDelta([26, 52], $cao['quantites'], 0.001);
        $this->assertSame(['N', 'CaO'], array_column($unites['elements'], 'element'));

        // The NPK has no composition: left out, and said.
        $this->assertSame([['NPK', 'composition non renseignée']], array_map(fn ($m) => [$m['engrais'], $m['raison']], $unites['manquants']));
        // Two months: month by month.
        $this->assertSame(['2026-09', '2026-09', '2026-10', '2026-10'], array_column($unites['par_mois'], 'mois'));

        // Litres without a density can't be weighed.
        $this->acide->update(['densite' => null]);
        $manquants = $this->suivi()['unites']['manquants'];
        $this->assertSame('densité (kg/L) non renseignée', collect($manquants)->firstWhere('engrais', 'ACIDE NITRIQUE')['raison']);

        // The page has them, the magasinier included (no price in them).
        $this->actingAs($this->magasinier)->get(route('stock.reports.suivi-engrais', ['periode' => 'tout']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('suivi.unites.elements.0.element', 'N')->has('suivi.unites.manquants', 2));
    }

    public function test_the_workbook_has_a_unites_sheet_with_its_formulas(): void
    {
        $period = StockReportPeriod::fromInput(['periode' => 'mois', 'mois' => '2026-10']);
        $path = tempnam(sys_get_temp_dir(), 'unites').'.xlsx';
        file_put_contents($path, Excel::raw(new SuiviEngraisExport(SuiviEngraisService::build($this->farm->id, $period), $period->label, 'Test Farm'), ExcelType::XLSX));
        $book = IOFactory::load($path);
        $this->assertSame(['SUIVI ENGRAIS', 'UNITÉS'], $book->getSheetNames());
        $ws = $book->getSheetByName('UNITÉS');

        $ligne = function (string $section, string $label) use ($ws) {
            $dans = false;
            for ($r = 1; $r <= $ws->getHighestRow(); $r++) {
                if (str_starts_with((string) $ws->getCell("A{$r}")->getValue(), $section)) {
                    $dans = true;
                } elseif ($dans && $ws->getCell("A{$r}")->getValue() === $label) {
                    return $r;
                }
            }
            $this->fail("No {$label} under {$section}");
        };
        // October: B1 = 50 L × 1.38 × 13 % = 8.97, B2 = 31; C = B1, D = B2, E = TOTAL.
        $kg = $ligne('KG APPORTÉS', 'N');
        $this->assertEqualsWithDelta([8.97, 31, 39.97], [$ws->getCell("C{$kg}")->getCalculatedValue(), $ws->getCell("D{$kg}")->getCalculatedValue(), $ws->getCell("E{$kg}")->getCalculatedValue()], 0.001);
        $ha = $ligne('UNITÉS PAR HECTARE', 'N');
        $this->assertEqualsWithDelta([0.897, 1.55, 39.97 / 30], [$ws->getCell("C{$ha}")->getCalculatedValue(), $ws->getCell("D{$ha}")->getCalculatedValue(), $ws->getCell("E{$ha}")->getCalculatedValue()], 0.001);
        $source = $ligne('PROVENANCE', 'N');
        $this->assertSame('NITRATE DE CALCIUM', $ws->getCell("B{$source}")->getValue());
        $this->assertEqualsWithDelta(31 / 39.97, $ws->getCell("D{$source}")->getCalculatedValue(), 0.001);
        $this->assertSame('NPK', $ws->getCell('A'.$ligne('NON COMPTÉS', 'NPK'))->getValue());
    }

    public function test_an_order_form_gets_the_engrais_composition(): void
    {
        $this->actingAs($this->magasinier)->get(route('technique.traitements.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('products', fn ($products) => collect($products)->firstWhere('name', 'ACIDE NITRIQUE')['composition'] === ['N' => 13]
                && collect($products)->firstWhere('name', 'ACIDE NITRIQUE')['densite'] == 1.38));
    }
}
