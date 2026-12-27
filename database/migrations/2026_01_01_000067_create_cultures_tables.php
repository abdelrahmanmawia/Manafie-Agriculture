<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const AVOCAT = ['hass_trees' => 'Hass', 'fuerte_trees' => 'Fuerte', 'lambhass_trees' => 'Lambhass', 'zutano_trees' => 'Zutano'];

    private const GRADES = ['Generale', 'Catégorie 1', 'Catégorie 2', 'Écart de tri'];

    /**
     * Each farm's crops (CultureService): a culture (avocat, banane, légumes…) with its varieties,
     * and what is planted where — a secteur, or one of its parcelles. Until now the app knew only
     * the avocado: four fixed columns on the parcelles and the varieties written in the code. Those
     * columns become plantations of an "Avocat" culture, tree for tree, and are dropped; a harvest
     * gets its culture, variety and whether it was sold.
     */
    public function up(): void
    {
        Schema::create('cultures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // How it's counted where it grows: trees, plants (pieds), or only its area (vegetables).
            $table->string('comptage', 10)->default('arbres');
            // The unit a harvest is counted in, and its weight (the farm's old "poids par caisse").
            $table->string('unite_recolte', 30)->default('caisse');
            $table->decimal('poids_unite_kg', 8, 2)->nullable();
            $table->json('grades')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['farm_id', 'name']);
        });

        Schema::create('varietes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('culture_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['culture_id', 'name']);
        });

        Schema::create('plantations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sector_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parcelle_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('culture_id')->constrained()->restrictOnDelete();
            $table->foreignId('variete_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('nombre')->nullable();
            $table->decimal('surface_ha', 10, 4)->nullable();
            $table->unsignedSmallInteger('annee_plantation')->nullable();
            $table->timestamps();
        });

        Schema::table('harvests', function (Blueprint $table) {
            $table->foreignId('culture_id')->nullable()->after('parcelle_id')->constrained()->restrictOnDelete();
            $table->foreignId('variete_id')->nullable()->after('culture_id')->constrained()->restrictOnDelete();
            // Sold (its price makes revenue) or not (kept, eaten on the farm, given): no revenue.
            $table->string('destination', 10)->default('vendu')->after('grade');
        });

        $now = now();
        foreach (DB::table('farms')->get() as $farm) {
            $sectors = DB::table('sectors')->join('blocs', 'blocs.id', '=', 'sectors.bloc_id')
                ->where('blocs.farm_id', $farm->id)->select('sectors.*')->get();
            $parcelles = DB::table('parcelles')->whereIn('sector_id', $sectors->pluck('id'))->get();
            $harvests = DB::table('harvests')->where('farm_id', $farm->id)->count();
            if ($sectors->sum('total_trees') == 0 && $parcelles->sum('total_trees') == 0 && $harvests === 0) {
                continue;
            }

            $cultureId = DB::table('cultures')->insertGetId([
                'farm_id' => $farm->id, 'name' => 'Avocat', 'comptage' => 'arbres', 'unite_recolte' => 'caisse',
                'poids_unite_kg' => $farm->box_weight_kg ?? 50, 'grades' => json_encode(self::GRADES), 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $varietes = [];
            foreach (self::AVOCAT as $colonne => $nom) {
                $varietes[$colonne] = DB::table('varietes')->insertGetId(['culture_id' => $cultureId, 'name' => $nom, 'created_at' => $now, 'updated_at' => $now]);
            }

            $planter = fn ($sectorId, $parcelleId, $varieteId, $nombre) => DB::table('plantations')->insert([
                'sector_id' => $sectorId, 'parcelle_id' => $parcelleId, 'culture_id' => $cultureId, 'variete_id' => $varieteId,
                'nombre' => $nombre, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($sectors as $sector) {
                $plantes = 0;
                foreach ($parcelles->where('sector_id', $sector->id) as $p) {
                    $parVariete = 0;
                    foreach (self::AVOCAT as $colonne => $nom) {
                        if ((int) $p->{$colonne} > 0) {
                            $planter($sector->id, $p->id, $varietes[$colonne], (int) $p->{$colonne});
                            $parVariete += (int) $p->{$colonne};
                        }
                    }
                    // Trees counted on the parcelle without their variety.
                    if ((int) $p->total_trees > $parVariete) {
                        $planter($sector->id, $p->id, null, (int) $p->total_trees - $parVariete);
                        $parVariete = (int) $p->total_trees;
                    }
                    $plantes += $parVariete;
                }
                // Trees counted on the secteur and on none of its parcelles.
                if ((int) $sector->total_trees > $plantes) {
                    $planter($sector->id, null, null, (int) $sector->total_trees - $plantes);
                }
            }

            foreach (DB::table('harvests')->where('farm_id', $farm->id)->get(['id', 'variety']) as $h) {
                $colonne = array_search(mb_strtolower(trim((string) $h->variety)), array_map('mb_strtolower', self::AVOCAT), true);
                DB::table('harvests')->where('id', $h->id)->update(['culture_id' => $cultureId, 'variete_id' => $colonne ? $varietes[$colonne] : null]);
            }
        }

        Schema::table('parcelles', function (Blueprint $table) {
            $table->dropColumn(array_keys(self::AVOCAT));
        });
    }

    public function down(): void
    {
        Schema::table('parcelles', function (Blueprint $table) {
            foreach (array_keys(self::AVOCAT) as $colonne) {
                $table->integer($colonne)->default(0);
            }
        });
        $colonnes = array_flip(self::AVOCAT);
        $lignes = DB::table('plantations')->join('varietes', 'varietes.id', '=', 'plantations.variete_id')
            ->whereNotNull('plantations.parcelle_id')->get(['plantations.parcelle_id', 'plantations.nombre', 'varietes.name']);
        foreach ($lignes as $l) {
            if (isset($colonnes[$l->name])) {
                DB::table('parcelles')->where('id', $l->parcelle_id)->increment($colonnes[$l->name], (int) $l->nombre);
            }
        }

        Schema::table('harvests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variete_id');
            $table->dropConstrainedForeignId('culture_id');
            $table->dropColumn('destination');
        });
        Schema::dropIfExists('plantations');
        Schema::dropIfExists('varietes');
        Schema::dropIfExists('cultures');
    }
};
