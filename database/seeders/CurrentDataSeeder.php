<?php

namespace Database\Seeders;

use App\Services\CultureService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Restores an exact snapshot of the farm's real data. Refreshed 2026-09-22: the 154 employees
 * of the September workbook (matricules 001-154, RIBs, CINs), the transport vehicles / regions /
 * rider assignments and the "2EME Qz septembre 2026" quinzaine; no pointage records yet and no
 * Stock data. (The original snapshot, 2026-08-31, followed a manual cleanup that removed the
 * June/July quinzaines and wiped all Stock/Magasin data.) users.json and the structural tables
 * (operations, blocs, sectors, parcelles) were left as they were. Replaces CsvDataSeeder's old hardcoded structural data
 * (which had drifted from reality — wrong enterprise names, 34 vs the real 43 operations,
 * missing a manually-created user) and PrsRealDataSeeder's Excel-based import (which would
 * recreate the June/July data this snapshot deliberately excludes).
 *
 * Fixture files live in database/seeders/data/*.json — each one is a raw dump of a table's
 * rows (via DB::table($table)->get()), inserted back with DB::table()->insert() so IDs are
 * preserved exactly (pointage_records.employee_id/quinzaine_id and similar FKs depend on
 * that) and no model events/casts run in between.
 */
class CurrentDataSeeder extends Seeder
{
    /**
     * Parent-to-child order, both for clearing (reverse) and inserting (forward).
     */
    private const TABLES = [
        'farms',
        'enterprises',
        'users',
        'operations',
        'blocs',
        'sectors',
        'parcelles',
        // Transport comes before employees: employees.residence_location_id points at these.
        'transport_companies',
        'transport_locations',
        'transport_vehicles',
        'employees',
        'quinzaines',
        'pointage_records',
        'quinzaine_summaries',
        'transport_snapshots',
    ];

    public function run(): void
    {
        DB::transaction(function () {
            DB::table('equipes')->delete();
            DB::table('plantations')->delete();
            DB::table('varietes')->delete();
            DB::table('cultures')->delete();
            foreach (array_reverse(self::TABLES) as $table) {
                DB::table($table)->delete();
            }

            $ridersByVehicle = [];
            $avocats = [];
            foreach (self::TABLES as $table) {
                $rows = json_decode(file_get_contents(__DIR__ . "/data/{$table}.json"), true);

                // The snapshot predates équipes (migration 000046): it still has each employee's
                // transport_vehicle_id, a column that no longer exists.
                if ($table === 'employees') {
                    foreach ($rows as &$row) {
                        if (! empty($row['transport_vehicle_id'])) {
                            $ridersByVehicle[$row['transport_vehicle_id']][] = $row['id'];
                        }
                        unset($row['transport_vehicle_id']);
                    }
                    unset($row);
                }

                // The snapshot predates cultures (migration 000067): its parcelles still carry their
                // avocado trees in four columns, which become plantations below.
                if ($table === 'parcelles') {
                    foreach ($rows as &$row) {
                        foreach (CultureService::COLONNES_AVOCAT as $colonne => $nom) {
                            $avocats[$row['id']][$nom] = (int) ($row[$colonne] ?? 0);
                            unset($row[$colonne]);
                        }
                    }
                    unset($row);
                }

                // One multi-row INSERT per chunk, not per table — pointage_records alone is
                // 650+ rows and SQLite caps the number of bound parameters per statement.
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }

            foreach (DB::table('farms')->pluck('id') as $farmId) {
                CultureService::planterAvocat($farmId, $avocats);
            }

            // Same as migration 000049: before it, a record without an operation was always an
            // unworked jour férié.
            DB::table('pointage_records')->whereNull('operation_id')->update(['present' => false]);

            // Same carry-over as migrations 000046/000047: one équipe per vehicle, named after it,
            // riding it, with its riders as members — and their pointage stamped with it.
            foreach (DB::table('transport_vehicles')->whereIn('id', array_keys($ridersByVehicle))->get(['id', 'farm_id', 'code']) as $vehicle) {
                $equipeId = DB::table('equipes')->insertGetId([
                    'farm_id' => $vehicle->farm_id,
                    'name' => $vehicle->code,
                    'transport_vehicle_id' => $vehicle->id,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('employees')->whereIn('id', $ridersByVehicle[$vehicle->id])->update(['equipe_id' => $equipeId]);
                DB::table('pointage_records')->whereIn('employee_id', $ridersByVehicle[$vehicle->id])->update(['transport_vehicle_id' => $vehicle->id]);
            }
        });
    }
}
