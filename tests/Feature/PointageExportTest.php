<?php

namespace Tests\Feature;

use App\Exports\DivisionsPointageExport;
use App\Exports\PointageExport;
use App\Models\Bloc;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\Farm;
use App\Models\Operation;
use App\Models\PointageRecord;
use App\Models\Quinzaine;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/**
 * The division fiches are live Excel workbooks laid out like the farm's own: their formulas,
 * evaluated, must give what the system pays and invoices.
 */
class PointageExportTest extends TestCase
{
    use RefreshDatabase;

    private Farm $farm;

    private User $manager;

    private Operation $dm;

    private Operation $irr;

    private Bloc $b1;

    private Bloc $b2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->farm = Farm::create(['name' => 'Farm']);
        $this->manager = User::factory()->create(['role' => 'farm_manager', 'farm_id' => $this->farm->id]);
        $this->dm = Operation::create(['farm_id' => $this->farm->id, 'name' => 'Desherbage manuel', 'abbreviation' => 'D.M']);
        $this->irr = Operation::create(['farm_id' => $this->farm->id, 'name' => 'Irrigation', 'abbreviation' => 'Irr']);
        $this->b1 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B1']);
        $this->b2 = Bloc::create(['farm_id' => $this->farm->id, 'name' => 'B2']);
    }

    private function division(array $attributes = []): Enterprise
    {
        return Enterprise::create($attributes + [
            'farm_id' => $this->farm->id, 'name' => 'PERSEALAND', 'contract_type' => 'avec_contrat',
            'default_brut_rate' => 97.44, 'invoiced_to_client' => false,
        ]);
    }

    private function quinzaine(Enterprise $division, string $start = '2026-10-01', string $end = '2026-10-15'): Quinzaine
    {
        return Quinzaine::create(['enterprise_id' => $division->id, 'label' => 'Q', 'start_date' => $start, 'end_date' => $end, 'is_closed' => false]);
    }

    private function worker(Enterprise $division, string $matricule, float $complement = 0): Employee
    {
        return Employee::create([
            'farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => $matricule,
            'full_name' => "NOM{$matricule} PRENOM", 'last_name' => "NOM{$matricule}", 'first_name' => 'PRENOM',
            'cin' => "CIN{$matricule}", 'cnss_number' => "1{$matricule}00000", 'rib' => '225330061806507661010229', 'complement' => $complement,
            'base_rate' => 97.44, 'is_active' => true,
        ]);
    }

    /** Enters a day through the Grid, as a user would. */
    private function work(Employee $employee, Quinzaine $quinzaine, string $date, array $overrides = []): void
    {
        $this->actingAs($this->manager)->post('/pointage/cell', $overrides + [
            'employee_id' => $employee->id, 'quinzaine_id' => $quinzaine->id,
            'operation_id' => $this->dm->id, 'bloc_id' => $this->b1->id, 'date' => $date,
        ])->assertSessionHasNoErrors();
    }

    private function sheet(Quinzaine $quinzaine): Worksheet
    {
        $q = $quinzaine->fresh('enterprise');

        return $this->load(new PointageExport($q->enterprise, $q->start_date, $q->end_date, $q))->getActiveSheet();
    }

    private function load(object $export): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'fiche').'.xlsx';
        file_put_contents($path, Excel::raw($export, ExcelType::XLSX));

        return IOFactory::load($path);
    }

    /** Header label → column letter, for the fiche's header row. */
    private function columns(Worksheet $ws, int $headerRow): array
    {
        $columns = [];
        foreach ($ws->getRowIterator($headerRow, $headerRow)->current()->getCellIterator() as $cell) {
            if ($cell->getValue() !== null) {
                $columns[trim((string) $cell->getValue())] = $cell->getColumn();
            }
        }

        return $columns;
    }

    private function value(Worksheet $ws, string $cell): float
    {
        return (float) $ws->getCell($cell)->getCalculatedValue();
    }

    /** The footer value next to a label, wherever the fiche put it (searched from the bottom: the
     * non-declared fiche's "A LA TACHE" also titles its day columns, up top). */
    private function footer(Worksheet $ws, string $label): float
    {
        for ($r = $ws->getHighestRow(); $r >= 1; $r--) {
            foreach ($ws->getRowIterator($r, $r)->current()->getCellIterator() as $cell) {
                if ($cell->getValue() === $label) {
                    $col = $cell->getColumn();
                    do {
                        $col++;
                        $value = $ws->getCell($col.$cell->getRow())->getValue();
                    } while ($value === null);

                    return $this->value($ws, $col.$cell->getRow());
                }
            }
        }
        $this->fail("No footer line {$label}");
    }

    public function test_the_fiche_follows_the_division(): void
    {
        $this->assertSame(PointageExport::FICHE_FACTURE, PointageExport::ficheFor($this->division(['invoiced_to_client' => true, 'name' => 'A'])));
        $this->assertSame(PointageExport::FICHE_DECLAREE, PointageExport::ficheFor($this->division(['name' => 'B'])));
        $this->assertSame(PointageExport::FICHE_NON_DECLAREE, PointageExport::ficheFor($this->division(['name' => 'C', 'mo_declaree' => false])));
    }

    public function test_declared_fiche_lays_out_codes_and_its_totals_equal_what_is_paid(): void
    {
        $division = $this->division();
        $q = $this->quinzaine($division);
        $a = $this->worker($division, '001', 18.13);
        $b = $this->worker($division, '002');
        $this->work($a, $q, '2026-10-01');
        $this->work($a, $q, '2026-10-02', ['hours' => 2]);
        $this->work($a, $q, '2026-10-03', ['bloc_id' => $this->b2->id, 'operation_id' => $this->irr->id]);
        $this->work($b, $q, '2026-10-01', ['is_jf' => true]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);

        $this->assertSame('PERSEALAND', $ws->getCell('A1')->getValue());
        $this->assertSame('1re Quinzaine octobre 2026', $ws->getCell('D2')->getValue());
        $this->assertSame(['N°', 'NOM', 'PRENOM', 'CIN', 'CNSS', 'RIB'], array_slice(array_keys($col), 0, 6));
        $this->assertSame('001', $ws->getCell('A6')->getValue());
        $this->assertSame('100100000', $ws->getCell('E6')->getValue());
        $this->assertSame('225330061806507661010229', $ws->getCell($col['RIB'].'6')->getValue());
        $this->assertSame('B1|D.M', $ws->getCell('G6')->getValue());
        $this->assertSame('B1|D.M|+2', $ws->getCell('H6')->getValue());
        $this->assertSame('B2|Irr', $ws->getCell('I6')->getValue());
        $this->assertEquals(109.0, $ws->getCell($col['SAL  NET / J'].'6')->getValue());
        $this->assertEqualsWithDelta(18.13, $this->value($ws, $col['COMP'].'6'), 0.001);
        $this->assertEquals(3, $this->value($ws, $col['TOTAL'].'6'));

        $paid = fn (Employee $e) => (float) PointageRecord::where('employee_id', $e->id)->sum('net');
        $this->assertEqualsWithDelta($paid($a), $this->value($ws, $col['TOTAL NET'].'6'), 0.05);
        $this->assertEqualsWithDelta($paid($b), $this->value($ws, $col['TOTAL NET'].'7'), 0.05);
        $this->assertEqualsWithDelta($paid($a) + $paid($b), $this->value($ws, 'B3'), 0.05);
        // The bloc tables add up to the same thing.
        $this->assertEqualsWithDelta(0, $this->footer($ws, 'ECART'), 0.05);
    }

    public function test_bloc_tables_charge_each_hs_and_jf_to_the_operation_it_was_worked_on(): void
    {
        $division = $this->division();
        $q = $this->quinzaine($division);
        $worker = $this->worker($division, '001');
        $this->work($worker, $q, '2026-10-01', ['hours' => 2]);
        $this->work($worker, $q, '2026-10-02');
        $this->work($worker, $q, '2026-10-03');
        $this->work($worker, $q, '2026-10-04', ['bloc_id' => $this->b2->id, 'operation_id' => $this->irr->id, 'hours' => 3, 'is_jf' => true]);
        // An unworked J.F. has no operation: it goes to the worker's main one (B1 D.M).
        PointageRecord::create([
            'employee_id' => $worker->id, 'quinzaine_id' => $q->id, 'date' => '2026-10-05', 'is_jf' => true, 'present' => false,
            'hours' => 0, 'rate' => 97.44, 'brut' => 97.44, 'net' => 90.87,
        ]);

        $ws = $this->sheet($q);
        $this->assertArrayNotHasKey('OP H.S / J.F', $this->columns($ws, 5));

        // A bloc table line, by abbreviation; its J.F / H.SUP columns from the header just above.
        $line = function (string $abbr) use ($ws) {
            foreach ($ws->getRowIterator() as $row) {
                $r = $row->getRowIndex();
                if ($ws->getCell('G'.$r)->getValue() === $abbr && $ws->getCell('F'.$r)->getValue() !== 'OPERATIONS') {
                    $header = $this->columns($ws, $r - 1);

                    return ['jf' => $this->value($ws, $header['J.F'].$r), 'hs' => $this->value($ws, $header['H.SUP'].$r)];
                }
            }
            $this->fail("No bloc line {$abbr}");
        };

        $this->assertEqualsWithDelta(2 * 11.36, $line('D.M')['hs'], 0.001);
        $this->assertEqualsWithDelta(90.87, $line('D.M')['jf'], 0.001);
        $this->assertEqualsWithDelta(3 * 11.36, $line('Irr')['hs'], 0.001);
        $this->assertEqualsWithDelta(90.87, $line('Irr')['jf'], 0.001);
        $this->assertEqualsWithDelta(0, $this->footer($ws, 'ECART'), 0.05);
    }

    /** @dataProvider ficheDivisions */
    public function test_a_day_with_hs_shows_them_and_still_counts_in_its_operation(array $attributes): void
    {
        $division = $this->division($attributes);
        $q = $this->quinzaine($division);
        $worker = $this->worker($division, '001');
        $this->work($worker, $q, '2026-10-01');
        $this->work($worker, $q, '2026-10-02', ['hours' => 1.5]);
        $this->work($worker, $q, '2026-10-03', ['hours' => 2, 'operation_id' => null, 'bloc_id' => null, 'present' => true]);

        $ws = $this->sheet($q);
        $cells = [];
        $header = null;
        foreach ($ws->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $cells[] = $cell->getValue();
                if ($cell->getValue() === 'OPERATIONS') {
                    $header ??= $row->getRowIndex();
                }
            }
        }
        $this->assertContains('B1|D.M|+1.5', $cells);
        $this->assertContains('P|+2', $cells);

        // Two days on D.M in the bloc table, the "P" day still waiting for its operation.
        $total = $this->columns($ws, $header)['Total'].($header + 1);
        $expected = isset($attributes['mo_declaree']) || isset($attributes['invoiced_to_client']) ? 2.0 : 2 * 90.87;
        $this->assertEqualsWithDelta($expected, $this->value($ws, $total), 0.05);
    }

    public static function ficheDivisions(): array
    {
        return [
            'declared' => [['name' => 'D']],
            'invoiced' => [['name' => 'I', 'invoiced_to_client' => true]],
            'non declared' => [['name' => 'N', 'mo_declaree' => false]],
        ];
    }

    public function test_a_day_still_a_preciser_shows_p_and_is_paid(): void
    {
        $division = $this->division();
        $q = $this->quinzaine($division);
        $worker = $this->worker($division, '001');
        $this->work($worker, $q, '2026-10-01');
        $this->work($worker, $q, '2026-10-02', ['operation_id' => null, 'bloc_id' => null, 'present' => true]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);

        $this->assertSame('P', $ws->getCell('H6')->getValue());
        $this->assertEquals(2, $this->value($ws, $col['TOTAL'].'6'));
        $this->assertEqualsWithDelta((float) PointageRecord::sum('net'), $this->value($ws, $col['TOTAL NET'].'6'), 0.05);
    }

    public function test_invoiced_fiche_bills_like_payroll_for_both_invoicing_formulas(): void
    {
        $division = $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $payroll = app(PayrollService::class);

        foreach ([['2026-12-01', '2026-12-15'], ['2026-10-01', '2026-10-15'], ['2026-09-16', '2026-09-30']] as $i => [$start, $end]) {
            $q = $this->quinzaine($division, $start, $end);
            $worker = $this->worker($division, "00{$i}", 19.13);
            $this->work($worker, $q, $start, ['hours' => 3]);
            $this->work($worker, $q, date('Y-m-d', strtotime($start.' +1 day')), ['is_jf' => true]);
            $this->work($worker, $q, date('Y-m-d', strtotime($start.' +2 day')));

            $ws = $this->sheet($q);
            $col = $this->columns($ws, 4);
            $expected = $payroll->invoicingForRecords('avec_contrat', PointageRecord::where('quinzaine_id', $q->id)->get(), 19.13, true, $q->start_date);

            $this->assertEqualsWithDelta($expected['net_factur_j'], $this->value($ws, $col['NET FACTUR J'].'5'), 0.01, $start);
            $this->assertEqualsWithDelta($expected['total_ttc'], $this->value($ws, $col['TOTAL TTC'].'5'), 0.05, $start);
            $this->assertEqualsWithDelta($expected['total_ttc'], $this->value($ws, 'C3'), 0.05, $start);
            // The operation tables bill too: the blocs add up to the workers' TTC.
            $this->assertEqualsWithDelta($expected['total_ttc'], $this->footer($ws, 'TOTAL FACTURE AVEC MARGE 4% ET 20% DE TVA'), 0.05, $start);
            // The formula in words, as a note over the NET FACTUR J header.
            $note = $ws->getComment($col['NET FACTUR J'].'4')->getText()->getPlainText();
            $this->assertStringContainsString('NET FACTUR J =', $note, $start);
            $this->assertStringContainsString(match ($start) {
                '2026-12-01' => 'J.F CH × SAL NET / J + H.S × 11,36 × 1,0674',
                '2026-10-01' => '(J.F CH + H.S) × SAL BRUT / J / 8',
                default => 'J.F CH × SAL BRUT / J + H.S',
            }, $note, $start);
        }
    }

    public function test_invoiced_bloc_tables_bill_each_day_at_net_factur_j(): void
    {
        $division = $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $q = $this->quinzaine($division);
        $a = $this->worker($division, '001', 18.27);
        $b = $this->worker($division, '002');
        // Three blocs' worth of operations, H.S. and a worked J.F., an unworked J.F. on top.
        $this->work($a, $q, '2026-10-01', ['hours' => 3]);
        $this->work($a, $q, '2026-10-02', ['bloc_id' => $this->b2->id, 'operation_id' => $this->irr->id, 'is_jf' => true]);
        $this->work($b, $q, '2026-10-01');
        $this->work($b, $q, '2026-10-02', ['bloc_id' => $this->b2->id, 'operation_id' => $this->irr->id]);
        PointageRecord::create(['employee_id' => $b->id, 'quinzaine_id' => $q->id, 'date' => '2026-10-03', 'is_jf' => true, 'present' => false,
            'hours' => 0, 'rate' => 97.44, 'brut' => 97.44, 'net' => 90.87]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 4);
        $ttc = $this->value($ws, $col['TOTAL TTC'].'5') + $this->value($ws, $col['TOTAL TTC'].'6');
        $this->assertEqualsWithDelta($ttc, $this->footer($ws, 'TOTAL FACTURE AVEC MARGE 4% ET 20% DE TVA'), 0.01);
        $this->assertEqualsWithDelta($ttc, $this->value($ws, 'C3'), 0.01);

        // The D.M line of the first day: one day of each worker, at their own NET FACTUR J.
        foreach ($ws->getRowIterator() as $row) {
            $r = $row->getRowIndex();
            if ($ws->getCell('G'.$r)->getValue() === 'D.M' && $ws->getCell('F'.$r)->getValue() !== 'OPERATIONS') {
                $header = $this->columns($ws, $r - 1);
                $this->assertArrayHasKey('TOT FACTURE', $header);
                $this->assertEqualsWithDelta($this->value($ws, $col['NET FACTUR J'].'5') + $this->value($ws, $col['NET FACTUR J'].'6'), $this->value($ws, $header['TOT FACTURE'].$r), 0.01);
                $this->assertEquals(2, $this->value($ws, $header['Total'].$r));
                $this->assertEquals(3, $this->value($ws, $header['H.SUP'].$r));

                return;
            }
        }
        $this->fail('No D.M line');
    }

    /** The farm's own "ASSILAH" table (P-30092026 PERSEALAND AGRI INTERIM.xlsx): 3500 a month, 5946.28 TTC. */
    public function test_a_worker_of_another_site_has_their_own_table_and_is_not_pointed(): void
    {
        $division = $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $q = $this->quinzaine($division, '2026-09-16', '2026-09-30');
        $premiere = $this->quinzaine($division, '2026-10-01', '2026-10-15');
        $ouvrier = $this->worker($division, '001');
        $this->work($ouvrier, $q, '2026-09-16');
        $yahya = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => '002', 'full_name' => 'AUTRE SITE',
            'last_name' => 'AUTRE', 'first_name' => 'SITE', 'cin' => 'ZZ000001', 'rib' => '000000000000000000000097', 'base_rate' => 97.44, 'is_active' => true,
            'salaire_mensuel' => 3500, 'site_separe' => 'ASSILAH', 'salaire_brut_mensuel' => 3422.72]);
        app(\App\Services\SalaireFixeService::class)->syncEmployee($yahya);

        // Paid once, in the second quinzaine, as any fixed salary.
        $this->assertSame(1, PointageRecord::where('employee_id', $yahya->id)->count());
        $this->assertEquals(3500, PointageRecord::where('employee_id', $yahya->id)->sole()->net);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 4);
        $this->assertSame('001', $ws->getCell('A5')->getValue());
        $this->assertNotSame('AUTRE', $ws->getCell('B6')->getValue()); // not in the main table

        $titre = null;
        foreach ($ws->getRowIterator() as $row) {
            if ($ws->getCell('A'.$row->getRowIndex())->getValue() === 'ASSILAH') {
                $titre = $row->getRowIndex();
            }
        }
        $this->assertNotNull($titre);
        $ligne = $titre + 2;
        $this->assertSame('AUTRE', $ws->getCell('B'.$ligne)->getValue());
        $this->assertSame('000000000000000000000097', $ws->getCell('F'.$ligne)->getValue());
        $this->assertEquals(3500, $ws->getCell('G'.$ligne)->getValue());
        $this->assertEqualsWithDelta(122.77, $this->value($ws, $col['SAL  NET / J'].$ligne), 0.01);
        $this->assertEquals(26, $this->value($ws, $col['TOTAL'].$ligne));
        $this->assertEqualsWithDelta(3500, $this->value($ws, $col['TOTAL NET'].$ligne), 0.01);
        $this->assertEqualsWithDelta(228.70, $this->value($ws, $col['NET FACTUR J'].$ligne), 0.01);
        $this->assertEqualsWithDelta(5946.28, $this->value($ws, $col['TOTAL TTC'].$ligne), 0.01);

        // The formulas are the service's; the footer and LA SOMME count it.
        $calcul = app(PayrollService::class)->invoicingSiteSepare($yahya);
        $this->assertEqualsWithDelta($calcul['total_ttc'], $this->value($ws, $col['TOTAL TTC'].$ligne), 0.01);
        $ttcOuvrier = $this->value($ws, $col['TOTAL TTC'].'5');
        $this->assertEqualsWithDelta($ttcOuvrier + 5946.28, $this->value($ws, 'C3'), 0.05);
        $this->assertEqualsWithDelta($ttcOuvrier + 5946.28, $this->footer($ws, 'TOTAL FACTURE AVEC MARGE 4% ET 20% DE TVA'), 0.05);

        // The farm's cost and the closing snapshot too.
        $couts = app(\App\Services\CoutFermeService::class)->parQuinzaine(Quinzaine::with('enterprise')->whereKey($q->id)->get());
        $this->assertEqualsWithDelta($ttcOuvrier + 5946.28, $couts[$q->id]['ttc'], 0.05);
        $this->assertEqualsWithDelta($ttcOuvrier + 5946.28, app(PayrollService::class)->generateSnapshot($q)->total_ttc, 0.05);

        // The Grid: no row, not in a team's list, their own table.
        $this->actingAs($this->manager)->get(route('pointage.grid', $q->id))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 1)
                ->where('employees.0.id', $ouvrier->id)
                ->where('autresSites.0.site', 'ASSILAH')
                ->where('autresSites.0.nom', 'AUTRE SITE')
                ->where('autresSites.0.paye', true)
                ->where('autresSites.0.ttc', fn ($v) => abs($v - 5946.28) < 0.01));
        $this->actingAs($this->manager)->get(route('pointage.grid', ['quinzaine' => $q->id, 'mode' => 'equipe', 'equipe' => 'none']))
            ->assertInertia(fn ($page) => $page->where('employees', fn ($e) => collect($e)->pluck('id')->doesntContain($yahya->id)));

        // A first quinzaine doesn't pay them: no table, nothing added.
        $this->assertSame('Aucun pointage pour cette période', $this->sheet($premiere)->getCell('B5')->getValue());
        $this->actingAs($this->manager)->get(route('pointage.grid', $premiere->id))
            ->assertInertia(fn ($page) => $page->where('autresSites.0.paye', false));
    }

    public function test_a_period_with_only_a_worker_of_another_site_still_counts_their_invoice(): void
    {
        $division = $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $q = $this->quinzaine($division, '2026-10-16', '2026-10-31');
        $yahya = Employee::create(['farm_id' => $this->farm->id, 'enterprise_id' => $division->id, 'matricule' => '002', 'full_name' => 'AUTRE SITE',
            'base_rate' => 97.44, 'is_active' => true, 'salaire_mensuel' => 3500, 'site_separe' => 'ASSILAH', 'salaire_brut_mensuel' => 3422.72]);
        app(\App\Services\SalaireFixeService::class)->syncEmployee($yahya);

        $this->assertEqualsWithDelta(5946.28, $this->value($this->sheet($q), 'C3'), 0.01);
    }

    public function test_non_declared_fiche_has_no_rib_and_adds_the_4_percent_margin(): void
    {
        $division = $this->division(['name' => 'PERSEALAND NON DECLARE', 'mo_declaree' => false]);
        $q = $this->quinzaine($division);
        $worker = $this->worker($division, '001', 18.13);
        $this->work($worker, $q, '2026-10-01');
        $this->work($worker, $q, '2026-10-02', ['hours' => 4]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);

        $this->assertArrayNotHasKey('RIB', $col);
        $this->assertSame('CNSS', $ws->getCell('E5')->getValue());
        $this->assertSame('B1|D.M', $ws->getCell('F6')->getValue());
        $paid = (float) PointageRecord::sum('net');
        $this->assertEqualsWithDelta($paid, $this->value($ws, $col['TOTALNET'].'6'), 0.05);
        $this->assertEqualsWithDelta($this->footer($ws, 'A LA TACHE') * 1.04, $this->footer($ws, 'TOTAL  AVEC MARGE DE 4%'), 0.01);
        $this->assertEqualsWithDelta($this->footer($ws, 'TOTAL  AVEC MARGE DE 4%'), $this->value($ws, 'C3'), 0.01);
    }

    public function test_a_net_per_day_that_changed_during_the_period_still_totals_what_was_paid(): void
    {
        $division = $this->division();
        $q = $this->quinzaine($division);
        $worker = $this->worker($division, '001');
        $this->work($worker, $q, '2026-10-01');
        $this->work($worker, $q, '2026-10-02');
        PointageRecord::whereDate('date', '2026-10-01')->update(['net' => 100]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);

        $this->assertEqualsWithDelta((float) PointageRecord::sum('net'), $this->value($ws, $col['TOTAL NET'].'6'), 0.01);
    }

    public function test_a_fixed_monthly_salary_is_the_workers_total_net_even_without_days(): void
    {
        $division = $this->division(['name' => 'PERSEALAND NON DECLARE', 'mo_declaree' => false]);
        $q = $this->quinzaine($division, '2026-10-16', '2026-10-31');
        $pointeur = $this->worker($division, '001');
        $chef = $this->worker($division, '002');
        $this->work($pointeur, $q, '2026-10-16');
        $this->work($pointeur, $q, '2026-10-17', ['hours' => 2]);
        $pointeur->update(['salaire_mensuel' => 3500]);
        $chef->update(['salaire_mensuel' => 4000]);
        app(\App\Services\SalaireFixeService::class)->syncEmployee($pointeur);
        app(\App\Services\SalaireFixeService::class)->syncEmployee($chef);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);

        $this->assertSame('001', $ws->getCell('A6')->getValue());
        $this->assertEquals(2, $this->value($ws, $col['TOTAL'].'6'));
        $this->assertEqualsWithDelta(3500, $this->value($ws, $col['TOTALNET'].'6'), 0.01);
        $this->assertSame('002', $ws->getCell('A7')->getValue());
        $this->assertEqualsWithDelta(4000, $this->value($ws, $col['TOTALNET'].'7'), 0.01);
        $this->assertEqualsWithDelta(7500, $this->footer($ws, 'SALAIRES FIXES'), 0.01);
        $this->assertEqualsWithDelta(7500, $this->footer($ws, 'A LA TACHE'), 0.01);
        $this->assertEqualsWithDelta(7500 * 1.04, $this->value($ws, 'C3'), 0.01);
        $this->assertEqualsWithDelta(0, $this->footer($ws, 'ECART OPERATIONS'), 0.01);
    }

    public function test_a_salaried_worker_without_days_bills_nothing_on_the_invoiced_fiche(): void
    {
        // Was #DIV/0! in NET FACTUR J (it divides by TOTAL), spreading to the totals and LA SOMME.
        $division = $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $q = $this->quinzaine($division, '2026-10-16', '2026-10-31');
        $worker = $this->worker($division, '001', 19.13);
        $this->work($worker, $q, '2026-10-16');
        $chef = $this->worker($division, '002');
        $chef->update(['salaire_mensuel' => 4192.02]);
        app(\App\Services\SalaireFixeService::class)->syncEmployee($chef);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 4);
        $this->assertSame('002', $ws->getCell('A6')->getValue());
        $this->assertSame(0, $ws->getCell($col['NET FACTUR J'].'6')->getCalculatedValue());
        $this->assertSame(0, $ws->getCell($col['TOTAL TTC'].'6')->getCalculatedValue());
        $this->assertEqualsWithDelta(4192.02, $this->value($ws, $col['TOTAL NET'].'6'), 0.01);

        $expected = app(PayrollService::class)->invoicingForRecords('avec_contrat', PointageRecord::where('employee_id', $worker->id)->get(), 19.13, true, $q->start_date);
        $this->assertEqualsWithDelta($expected['total_ttc'], $ws->getCell('C3')->getCalculatedValue(), 0.05);
    }

    public function test_a_worker_who_moved_division_stays_on_the_fiche_and_grid_of_the_quinzaine_they_worked(): void
    {
        $division = $this->division();
        $other = $this->division(['name' => 'NON DECLARE', 'mo_declaree' => false]);
        $q = $this->quinzaine($division);
        $stays = $this->worker($division, '001');
        $moved = $this->worker($division, '002');
        $this->work($stays, $q, '2026-10-01');
        $this->work($moved, $q, '2026-10-01');
        $this->work($moved, $q, '2026-10-02');
        $moved->update(['enterprise_id' => $other->id]);

        $ws = $this->sheet($q);
        $col = $this->columns($ws, 5);
        $this->assertSame('002', $ws->getCell('A7')->getValue());
        $this->assertEquals(3, $this->value($ws, $col['TOTAL'].'8'));
        $this->assertEqualsWithDelta((float) PointageRecord::sum('net'), $this->value($ws, 'B3'), 0.05);

        // In the grid: listed with their days, read-only (a write needs the division).
        $this->actingAs($this->manager)->get(route('pointage.grid', $q->id))
            ->assertInertia(fn ($p) => $p->has('employees', 2)->has("existingRecords.{$moved->id}", 2)
                ->where('employees', fn ($list) => collect($list)->firstWhere('id', $moved->id)['quinzaine_closed'] === true));
    }

    public function test_all_divisions_export_has_one_fiche_per_division(): void
    {
        $persealand = $this->division();
        $this->division(['name' => 'P-AGRI INTERIM', 'invoiced_to_client' => true]);
        $q = $this->quinzaine($persealand);
        $this->work($this->worker($persealand, '001'), $q, '2026-10-01');

        $book = $this->load(new DivisionsPointageExport($q->fresh('enterprise')));

        $this->assertSame(['PERSEALAND', 'P-AGRI INTERIM'], array_slice($book->getSheetNames(), 0, 2));
        $this->assertSame('B1|D.M', $book->getSheet(0)->getCell('G6')->getValue());
        $this->assertSame('Aucun pointage pour cette période', $book->getSheet(1)->getCell('B5')->getValue());
    }

    public function test_the_export_routes_download_a_workbook(): void
    {
        $division = $this->division();
        $q = $this->quinzaine($division);
        $this->work($this->worker($division, '001'), $q, '2026-10-01');

        $this->actingAs($this->manager)->get(route('pointage.export', $q->id))->assertOk()->assertDownload('P-15102026 PERSEALAND.xlsx');
        $this->actingAs($this->manager)->get(route('pointage.exportAllDivisions', $q->id))->assertOk()->assertDownload();
    }

    public function test_a_division_name_a_file_cannot_hold_is_cleaned_from_the_file_name(): void
    {
        $q = $this->quinzaine($this->division(['name' => 'Mo/non: declare']));

        $this->actingAs($this->manager)->get(route('pointage.export', $q->id))->assertOk()->assertDownload('P-15102026 MO NON  DECLARE.xlsx');
    }
}
