<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The operations done for one crop only (Récolte banane, Jardin…): a day on one of them is that
     * culture's cost (ChargesFermeService::tableCultures()); the others are shared by area. The farm's
     * banana and garden operations are tagged here, their culture created when the farm has none.
     */
    private const TAGS = [
        'recolte banane' => 'Banane', 'controle serre bannanier' => 'Banane', 'controle serre' => 'Banane',
        'jardin' => 'Légumes',
        // The same operations under the Cahier Journal's names (renamed on 2026-12-27).
        'recolte bananier' => 'Banane', 'entretien culture bananier' => 'Banane',
        'culture et production des legumes' => 'Légumes',
    ];

    private const CULTURES = [
        'Banane' => ['comptage' => 'pieds', 'unite_recolte' => 'régime'],
        'Légumes' => ['comptage' => 'surface', 'unite_recolte' => 'kg', 'poids_unite_kg' => 1],
    ];

    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->foreignId('culture_id')->nullable()->after('farm_id')->constrained()->restrictOnDelete();
        });
        $this->tagger();
    }

    /** Each farm's banana and garden operations get their culture (created if the farm has none). */
    public function tagger(): void
    {
        $now = now();
        foreach (DB::table('operations')->whereNotNull('farm_id')->get(['id', 'farm_id', 'name']) as $op) {
            $nom = self::TAGS[Str::of($op->name)->ascii()->lower()->squish()->toString()] ?? null;
            if (! $nom) {
                continue;
            }
            $cultureId = DB::table('cultures')->where('farm_id', $op->farm_id)->where('name', $nom)->value('id')
                ?? DB::table('cultures')->insertGetId(['farm_id' => $op->farm_id, 'name' => $nom, 'is_active' => true,
                    'grades' => json_encode(['Generale', 'Catégorie 1', 'Catégorie 2', 'Écart de tri']),
                    'created_at' => $now, 'updated_at' => $now] + self::CULTURES[$nom]);
            DB::table('operations')->where('id', $op->id)->update(['culture_id' => $cultureId]);
        }
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('culture_id');
        });
    }
};
