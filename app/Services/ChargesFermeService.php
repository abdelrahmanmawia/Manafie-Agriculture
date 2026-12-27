<?php

namespace App\Services;

use App\Exports\PointageExport;
use App\Models\Bloc;
use App\Models\Culture;
use App\Models\Facture;
use App\Models\FuelTransaction;
use App\Models\Harvest;
use App\Models\JournalIrrigationSecteur;
use App\Models\ManualStockEntry;
use App\Models\PointageRecord;
use App\Models\Quinzaine;
use App\Models\Sector;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What the farm spent over a period, every kind of charge together, and what each bloc cost: the
 * labour of the pointage (each day on the bloc it was worked on — the direct divisions' net, the
 * interim's TTC, the fixed salaries, the transport), the stock that went out (engrais, phyto,
 * other inputs, at the CUMP of the sortie), the fuel, and the bills (labour companies,
 * electricity, water…; never the interim's or transporter's: the pointage already counts them).
 *
 * A charge with no bloc (a bill, a fill-up or a sortie without one, a day "à préciser") is
 * "commune": spread over the blocs by the chosen key (area, trees, days worked) — electricity by
 * the m³ pumped when there are irrigation sheets — or left apart. Any charge can be left out
 * (`exclure`), and the figures follow. Nothing here is stored: it reads what each module recorded.
 */
class ChargesFermeService
{
    public const GROUPES = ['main_oeuvre' => "Main-d'œuvre", 'intrants' => 'Intrants', 'factures' => 'Factures', 'investissements' => 'Investissements'];

    /** Left out unless asked for: not an operating charge. */
    public const EXCLUS_PAR_DEFAUT = ['investissement'];

    public const COMPOSANTS = [
        'mo_directe' => ['groupe' => 'main_oeuvre', 'label' => "Main-d'œuvre directe", 'description' => 'Le net des jours pointés des divisions payées directement (+ 4 % pour une division non déclarée), sur le Bloc où le jour a été travaillé.'],
        'interim' => ['groupe' => 'main_oeuvre', 'label' => 'Intérim', 'description' => "Ce que la ferme paie à l'intérim (le TTC de la fiche AGRI INTERIM), réparti sur les jours comme leur net."],
        'salaires_fixes' => ['groupe' => 'main_oeuvre', 'label' => 'Salaires fixes', 'description' => 'Les salaires mensuels (pointeurs, chefs…), sur les Blocs de leurs jours de la période.'],
        'transport' => ['groupe' => 'main_oeuvre', 'label' => 'Transport du personnel', 'description' => 'Le transport calculé du pointage + 10 % du transporteur, sur les jours de présence de chaque Bloc.'],
        'mo_externe' => ['groupe' => 'main_oeuvre', 'label' => "Main-d'œuvre externe", 'description' => "Les factures de main-d'œuvre (gardiennage…), au prorata de leur période : charge commune."],
        'engrais' => ['groupe' => 'intrants', 'label' => 'Engrais', 'description' => 'Les sorties de stock des engrais, au CUMP de la sortie, sur son Bloc.'],
        'phyto' => ['groupe' => 'intrants', 'label' => 'Phytosanitaires', 'description' => 'Les sorties de stock des produits phytosanitaires (ordres de traitement compris), au CUMP, sur leur Bloc.'],
        'autres_intrants' => ['groupe' => 'intrants', 'label' => 'Autres intrants', 'description' => 'Les autres sorties de stock (pièces, emballages, pertes…), au CUMP, sur leur Bloc.'],
        'achats' => ['groupe' => 'intrants', 'label' => "Achats d'intrants", 'description' => "Les factures d'achat d'intrants et d'outils d'avant le stock suivi dans l'application (ensuite ce sont les sorties de stock) : charge commune."],
        'carburant' => ['groupe' => 'intrants', 'label' => 'Carburant', 'description' => "Les pleins des véhicules et engins (sur leur Bloc s'il est indiqué), et les factures de carburant d'avant le stock suivi : charge commune."],
        'electricite' => ['groupe' => 'factures', 'label' => 'Électricité', 'description' => "Les factures d'électricité au prorata de leur période, réparties par les m³ pompés (feuilles d'irrigation), sinon par la clé."],
        'eau' => ['groupe' => 'factures', 'label' => 'Eau', 'description' => "Les factures d'eau au prorata de leur période : charge commune."],
        'telephone' => ['groupe' => 'factures', 'label' => 'Téléphone & Internet', 'description' => 'Les factures de téléphone et Internet : charge commune.'],
        'entretien' => ['groupe' => 'factures', 'label' => 'Entretien & réparation', 'description' => "Les factures d'entretien et de réparation : charge commune."],
        'location' => ['groupe' => 'factures', 'label' => 'Location', 'description' => 'Les factures de location : charge commune.'],
        'assurance' => ['groupe' => 'factures', 'label' => 'Assurance', 'description' => "Les factures d'assurance : charge commune."],
        'autre' => ['groupe' => 'factures', 'label' => 'Autres factures', 'description' => 'Les autres factures : charge commune.'],
        'investissement' => ['groupe' => 'investissements', 'label' => 'Investissements', 'description' => "Les factures d'investissement (installations, plantations, matériel) : pas une charge d'exploitation, laissées de côté sauf si vous les ajoutez."],
    ];

    /** A bill's type → its charge; the interim's and transporter's aren't one (already in the pointage). */
    private const FACTURES = [
        'main_oeuvre' => 'mo_externe', 'electricite' => 'electricite', 'eau' => 'eau', 'telephone' => 'telephone',
        'entretien' => 'entretien', 'location' => 'location', 'assurance' => 'assurance', 'autre' => 'autre',
        'achats' => 'achats', 'carburant' => 'carburant', 'investissement' => 'investissement',
    ];

    /** The bills of purchases the stock and fill-ups replace once the stock is followed. */
    private const ACHATS = ['achats', 'carburant'];

    /** How the common charges are spread over the blocs. */
    public const CLES = ['surface' => 'la surface (ha)', 'arbres' => "le nombre d'arbres et de pieds", 'jours' => 'les jours de travail'];

    /** A bloc costing more than the farm's average per ha by this much is flagged. */
    public const SEUIL_ANOMALIE = 0.20;

    private const MOIS = ['Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public function __construct(private CoutFermeService $cout) {}

    /**
     * @param  array{exclure?: array<string>, bloc_id?: ?int, communs?: bool, cle?: string, precedente?: array{0: Carbon, 1: Carbon}}  $options
     */
    public function calculer(int $farmId, Carbon $from, Carbon $to, array $options = [], bool $comparer = true): array
    {
        $exclure = array_values(array_intersect($options['exclure'] ?? [], array_keys(self::COMPOSANTS)));
        $blocId = $options['bloc_id'] ?? null;
        $communs = $options['communs'] ?? true;
        $cle = array_key_exists($options['cle'] ?? '', self::CLES) ? $options['cle'] : 'surface';

        $blocs = $this->blocs($farmId);
        $lignes = $this->lignes($farmId, $from, $to)->reject(fn ($l) => in_array($l['composant'], $exclure, true))->values();
        $poids = $this->poids($farmId, $from, $to, $blocs, $cle);

        // The lines as each bloc carries them: its own, and its share of the common ones.
        $parBloc = $blocs->mapWithKeys(fn ($b) => [$b['id'] => $this->lignesDuBloc($lignes, $b['id'], $poids, $communs)]);
        $effectives = $blocId ? ($parBloc[$blocId] ?? collect()) : $lignes;
        $selection = $blocId ? $blocs->where('id', $blocId)->values() : $blocs;
        $surface = (float) $selection->sum('surface');
        $arbres = (int) $selection->sum('arbres');
        $recolte = $this->recolte($farmId, $from, $to, $blocId);
        $total = round((float) $effectives->sum('montant'), 2);

        $resultat = [
            'periode' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'options' => ['exclure' => $exclure, 'bloc_id' => $blocId, 'communs' => $communs, 'cle' => $cle],
            'total' => $total,
            'surface' => round($surface, 2),
            'arbres' => $arbres,
            'par_ha' => $surface > 0 ? round($total / $surface, 2) : null,
            'par_arbre' => $arbres > 0 ? round($total / $arbres, 2) : null,
            'recolte' => $recolte + [
                'cout_kg' => $recolte['kg'] > 0 ? round($total / $recolte['kg'], 2) : null,
                'marge' => $recolte['kg'] > 0 ? round($recolte['revenu'] - $total, 2) : null,
            ],
            'composants' => $this->composants($effectives, $total, $exclure),
            'communs' => $blocId ? round((float) $effectives->whereNull('bloc_id')->sum('montant'), 2)
                : round((float) $lignes->whereNull('bloc_id')->sum('montant'), 2),
            'mois' => $this->parMois($effectives),
        ];

        if (! $blocId) {
            $resultat['blocs'] = $this->tableBlocs($blocs, $parBloc, $farmId, $from, $to);
            // Left apart, the common charges are their own line under the blocs.
            $resultat['non_reparti'] = $communs ? 0.0 : round((float) $lignes->whereNull('bloc_id')->sum('montant'), 2);
            $resultat['anomalies'] = $this->anomalies($resultat['blocs'], $parBloc, $blocs);
        }

        if ($comparer) {
            $resultat['cultures'] = $this->tableCultures($farmId, $from, $to, $parBloc, $selection->pluck('id')->all());
            // The period before: given (the month, quinzaine or campaign before), else as long.
            [$avantDebut, $avantFin] = $options['precedente'] ?? [$from->copy()->subDays($from->diffInDays($to) + 1), $from->copy()->subDay()];
            $avant = $this->calculer($farmId, $avantDebut, $avantFin, $options, false);
            $resultat['precedente'] = [
                'from' => $avantDebut->toDateString(),
                'to' => $avantFin->toDateString(),
                'total' => $avant['total'],
                'par_ha' => $avant['par_ha'],
                'ecart' => $avant['total'] > 0 ? round(($total - $avant['total']) / $avant['total'] * 100, 1) : null,
            ];
            $resultat['fiabilite'] = $this->fiabilite($farmId, $from, $to, $lignes, $poids, $resultat['cultures']);
        }

        return $resultat;
    }

    /** The farm's blocs with their area and trees (the secteurs'), named naturally. */
    public function blocs(int $farmId): Collection
    {
        $arbres = Sector::selectRaw('bloc_id, SUM(total_trees) as arbres')->groupBy('bloc_id')->pluck('arbres', 'bloc_id');

        return Bloc::where('farm_id', $farmId)->get(['id', 'name', 'area_ha'])
            ->sortBy('name', SORT_NATURAL)->values()
            ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'surface' => (float) $b->area_ha, 'arbres' => (int) ($arbres[$b->id] ?? 0)]);
    }

    /**
     * Every charge of the period as a line: [composant, bloc_id (null: common), montant, date,
     * detail (what it is: an operation, a product, a supplier…)].
     */
    private function lignes(int $farmId, Carbon $from, Carbon $to): Collection
    {
        return $this->mainOeuvre($farmId, $from, $to)
            ->concat($this->sorties($farmId, $from, $to))
            ->concat($this->carburant($farmId, $from, $to))
            ->concat($this->factures($farmId, $from, $to));
    }

    /** @param  array{culture_id?: ?int, sector_id?: ?int}  $ou  the culture it's for, the secteur it went to */
    private function ligne(string $composant, $blocId, float $montant, $date, string $detail, array $ou = []): array
    {
        return ['composant' => $composant, 'bloc_id' => $blocId ? (int) $blocId : null, 'montant' => $montant,
            'date' => $date instanceof Carbon ? $date->toDateString() : (string) $date, 'detail' => $detail,
            'culture_id' => $ou['culture_id'] ?? null, 'sector_id' => $ou['sector_id'] ?? null];
    }

    /**
     * The pointage's labour: each day on its bloc — the direct divisions at their net (+ 4 % not
     * declared), the interim at the quinzaine's TTC shared over its days by their net — the fixed
     * salaries over their holders' days, and each pay period's transport (+ 10 %) over its days
     * of presence. Only the days inside the period count, each period's figure in proportion.
     */
    private function mainOeuvre(int $farmId, Carbon $from, Carbon $to): Collection
    {
        $quinzaines = Quinzaine::with('enterprise')->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->whereDate('start_date', '<=', $to->toDateString())->whereDate('end_date', '>=', $from->toDateString())->get();
        if ($quinzaines->isEmpty()) {
            return collect();
        }
        $couts = $this->cout->parQuinzaine($quinzaines);
        $records = PointageRecord::with('operation:id,name,culture_id')->whereIn('quinzaine_id', $quinzaines->pluck('id'))
            ->get(['id', 'employee_id', 'quinzaine_id', 'operation_id', 'bloc_id', 'date', 'present', 'nature', 'net'])
            ->groupBy('quinzaine_id');
        $dansPeriode = fn ($r) => $r->date->betweenIncluded($from, $to);
        $lignes = collect();

        foreach ($quinzaines as $q) {
            $recs = $records[$q->id] ?? collect();
            $fiche = PointageExport::ficheFor($q->enterprise);
            $facteur = $fiche === PointageExport::FICHE_FACTURE
                ? (($net = (float) $recs->sum('net')) > 0 ? $couts[$q->id]['ttc'] / $net : 0.0)
                : ($fiche === PointageExport::FICHE_NON_DECLAREE ? 1 + CoutFermeService::MARGE_NON_DECLAREE : 1.0);
            $composant = $fiche === PointageExport::FICHE_FACTURE ? 'interim' : 'mo_directe';

            foreach ($recs->filter($dansPeriode) as $r) {
                if ((float) $r->net == 0.0) {
                    continue;
                }
                if ($r->nature === PointageRecord::NATURE_SALAIRE) {
                    // A fixed salary goes on its holder's days of the quinzaine, bloc by bloc.
                    $jours = $recs->where('employee_id', $r->employee_id)->where('nature', PointageRecord::NATURE_JOUR)->where('present', true);
                    $montant = (float) $r->net * $facteur;
                    if ($jours->isEmpty()) {
                        $lignes->push($this->ligne($fiche === PointageExport::FICHE_FACTURE ? 'interim' : 'salaires_fixes', null, $montant, $r->date, 'Salaire fixe'));

                        continue;
                    }
                    foreach ($jours->groupBy(fn ($j) => (int) $j->bloc_id) as $bloc => $groupe) {
                        $lignes->push($this->ligne($fiche === PointageExport::FICHE_FACTURE ? 'interim' : 'salaires_fixes', $bloc ?: null,
                            $montant * $groupe->count() / $jours->count(), $r->date, 'Salaire fixe'));
                    }

                    continue;
                }
                $lignes->push($this->ligne($composant, $r->bloc_id, (float) $r->net * $facteur, $r->date, $r->operation?->name ?? ($r->present ? 'À préciser' : 'Jour férié non travaillé'),
                    ['culture_id' => $r->operation?->culture_id]));
            }
        }

        // Transport: each pay period's (all its divisions) over its days of presence.
        foreach ($quinzaines->groupBy(fn ($q) => $q->start_date->toDateString().'_'.$q->end_date->toDateString()) as $soeurs) {
            $transport = $this->cout->transport($soeurs, $farmId);
            $presents = $soeurs->flatMap(fn ($q) => ($records[$q->id] ?? collect())->where('nature', PointageRecord::NATURE_JOUR)->where('present', true));
            if ($transport <= 0 || $presents->isEmpty()) {
                continue;
            }
            foreach ($presents->filter($dansPeriode)->groupBy(fn ($r) => (int) $r->bloc_id.'|'.$r->date->toDateString()) as $groupe) {
                $lignes->push($this->ligne('transport', $groupe->first()->bloc_id, $transport * $groupe->count() / $presents->count(), $groupe->first()->date, 'Transport'));
            }
        }

        return $lignes;
    }

    /** The stock that went out, at the cost its movement recorded, by the product's category. */
    private function sorties(int $farmId, Carbon $from, Carbon $to): Collection
    {
        return ManualStockEntry::with(['stockMovement:id,reference_id,reference_type,total_cost', 'product:id,name,category_id', 'product.category:id,is_engrais,is_phyto'])
            ->where('farm_id', $farmId)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->get(['id', 'product_id', 'entry_type', 'bloc_id', 'sector_id', 'date'])
            ->map(function ($e) {
                $categorie = $e->product?->category;
                $composant = $categorie?->is_engrais ? 'engrais' : ($categorie?->is_phyto ? 'phyto' : 'autres_intrants');

                return $this->ligne($composant, $e->bloc_id, (float) ($e->stockMovement->total_cost ?? 0), $e->date, $e->product?->name ?? 'Produit', ['sector_id' => $e->sector_id]);
            })->filter(fn ($l) => $l['montant'] != 0.0);
    }

    private function carburant(int $farmId, Carbon $from, Carbon $to): Collection
    {
        return FuelTransaction::with('vehicle:id,name')->where('farm_id', $farmId)->where('transaction_type', 'fueling')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->get(['id', 'vehicle_id', 'bloc_id', 'total_cost', 'date'])
            ->map(fn ($f) => $this->ligne('carburant', $f->bloc_id, (float) $f->total_cost, $f->date, $f->vehicle?->name ?? 'Véhicule'))
            ->filter(fn ($l) => $l['montant'] != 0.0);
    }

    /**
     * The day the farm's stock started being followed in the app: its first stock movement or
     * fill-up. A purchase bill dated from then is left out — the sorties and fill-ups count it.
     */
    public function debutStock(int $farmId): ?Carbon
    {
        $mouvement = \App\Models\StockMovement::whereHas('product', fn ($q) => $q->withTrashed()->where('farm_id', $farmId))->min('date');
        $plein = FuelTransaction::where('farm_id', $farmId)->min('date');
        $premier = collect([$mouvement, $plein])->filter()->min();

        return $premier ? Carbon::parse($premier)->startOfDay() : null;
    }

    /**
     * The bills, each prorated on the days of its period inside this one (or whole by its date). A
     * bill with a period gives one line per month of it inside this one — that month's days —, so
     * Mois par mois puts its share in the months it covers, not in the month of its date.
     */
    private function factures(int $farmId, Carbon $from, Carbon $to): Collection
    {
        $debutStock = $this->debutStock($farmId);

        return Facture::with('supplier:id,name')->where('farm_id', $farmId)->whereIn('type', array_keys(self::FACTURES))
            ->where(fn ($q) => $q->where(fn ($p) => $p->whereNotNull('periode_debut')
                ->whereDate('periode_debut', '<=', $to->toDateString())->whereDate('periode_fin', '>=', $from->toDateString()))
                ->orWhere(fn ($d) => $d->whereNull('periode_debut')->whereDate('date_ref', '>=', $from->toDateString())->whereDate('date_ref', '<=', $to->toDateString())))
            ->get()
            ->reject(fn ($f) => in_array($f->type, self::ACHATS, true) && $debutStock && $f->date_ref->gte($debutStock))
            ->flatMap(function ($f) use ($from, $to) {
                $composant = self::FACTURES[$f->type];
                $detail = $f->supplier->name.($f->numero ? " · n° {$f->numero}" : '');
                if (! $f->periode_debut || ! $f->periode_fin) {
                    return [$this->ligne($composant, null, (float) $f->montant_ttc, $f->date_ref, $detail) + ['piece' => $f->id]];
                }

                $jours = $f->periode_debut->diffInDays($f->periode_fin) + 1;
                $debut = $f->periode_debut->copy()->max($from)->startOfDay();
                $fin = $f->periode_fin->copy()->min($to)->startOfDay();
                $lignes = [];
                for ($mois = $debut->copy(); $mois->lte($fin); $mois = $mois->copy()->addMonthNoOverflow()->startOfMonth()) {
                    $finMois = $mois->copy()->endOfMonth()->startOfDay()->min($fin);
                    $part = ($mois->diffInDays($finMois) + 1) / $jours;
                    $lignes[] = $this->ligne($composant, null, (float) $f->montant_ttc * $part, $mois, $detail) + ['piece' => $f->id];
                }

                return $lignes;
            })->filter(fn ($l) => $l['montant'] != 0.0)->values();
    }

    /**
     * Each bloc's weight in the common charges, per charge: the chosen key for all, electricity by
     * the m³ pumped on the bloc when the period has irrigation sheets. Weights add up to 1.
     */
    private function poids(int $farmId, Carbon $from, Carbon $to, Collection $blocs, string $cle): array
    {
        $valeurs = match ($cle) {
            'arbres' => $blocs->pluck('arbres', 'id'),
            'jours' => PointageRecord::whereHas('quinzaine.enterprise', fn ($q) => $q->where('farm_id', $farmId))
                ->where('nature', PointageRecord::NATURE_JOUR)->where('present', true)->whereNotNull('bloc_id')
                ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
                ->selectRaw('bloc_id, COUNT(*) as n')->groupBy('bloc_id')->pluck('n', 'bloc_id'),
            default => $blocs->pluck('surface', 'id'),
        };
        // A key with nothing in it (no trees typed, no day worked) falls back on the area.
        $defaut = $this->normaliser($blocs, $valeurs) ?? $this->normaliser($blocs, $blocs->pluck('surface', 'id')) ?? [];

        $m3 = JournalIrrigationSecteur::join('journaux_irrigation', 'journaux_irrigation.id', '=', 'journal_irrigation_secteurs.journal_irrigation_id')
            ->join('sectors', 'sectors.id', '=', 'journal_irrigation_secteurs.sector_id')
            ->where('journaux_irrigation.farm_id', $farmId)
            ->whereDate('journaux_irrigation.date', '>=', $from->toDateString())->whereDate('journaux_irrigation.date', '<=', $to->toDateString())
            ->selectRaw('sectors.bloc_id as bloc_id, SUM(journal_irrigation_secteurs.volume_m3) as m3')->groupBy('sectors.bloc_id')->pluck('m3', 'bloc_id');

        return ['defaut' => $defaut, 'electricite' => $this->normaliser($blocs, $m3) ?? $defaut, 'm3' => (float) $m3->sum()];
    }

    private function normaliser(Collection $blocs, $valeurs): ?array
    {
        $total = (float) $blocs->sum(fn ($b) => (float) ($valeurs[$b['id']] ?? 0));

        return $total > 0 ? $blocs->mapWithKeys(fn ($b) => [$b['id'] => (float) ($valeurs[$b['id']] ?? 0) / $total])->all() : null;
    }

    /** A bloc's own lines, and — with $communs — its share of each common one. */
    private function lignesDuBloc(Collection $lignes, int $blocId, array $poids, bool $communs): Collection
    {
        $propres = $lignes->where('bloc_id', $blocId)->values();
        if (! $communs) {
            return $propres;
        }

        return $propres->concat($lignes->whereNull('bloc_id')->map(function ($l) use ($blocId, $poids) {
            $p = ($l['composant'] === 'electricite' ? $poids['electricite'] : $poids['defaut'])[$blocId] ?? 0;

            return ['montant' => $l['montant'] * $p, 'commune' => true] + $l;
        }));
    }

    /** How many items: a bill split over several months counts once. */
    private function compte(Collection $lignes): int
    {
        return $lignes->whereNull('piece')->count() + $lignes->whereNotNull('piece')->pluck('piece')->unique()->count();
    }

    /** Per charge: amount, share, how many lines, what it is, and its biggest items. */
    private function composants(Collection $lignes, float $total, array $exclure): array
    {
        return collect(self::COMPOSANTS)->map(function ($c, $cle) use ($lignes, $total, $exclure) {
            $siennes = $lignes->where('composant', $cle);
            $montant = round((float) $siennes->sum('montant'), 2);

            return [
                'cle' => $cle,
                'groupe' => $c['groupe'],
                'label' => $c['label'],
                'description' => $c['description'],
                'exclu' => in_array($cle, $exclure, true),
                'montant' => $montant,
                'part' => $total > 0 ? round($montant / $total * 100, 1) : 0.0,
                'lignes' => $this->compte($siennes),
                'commun' => round((float) $siennes->filter(fn ($l) => $l['bloc_id'] === null || ($l['commune'] ?? false))->sum('montant'), 2),
                'details' => $siennes->groupBy('detail')->map(fn ($g, $d) => ['detail' => $d, 'montant' => round((float) $g->sum('montant'), 2), 'nombre' => $this->compte($g)])
                    ->sortByDesc('montant')->take(8)->values()->all(),
            ];
        })->values()->all();
    }

    private function parMois(Collection $lignes): array
    {
        return $lignes->groupBy(fn ($l) => substr($l['date'], 0, 7))->sortKeys()
            ->map(fn ($g, $mois) => [
                'mois' => $mois,
                'label' => self::MOIS[(int) substr($mois, 5, 2) - 1].' '.substr($mois, 0, 4),
                'groupes' => collect(self::GROUPES)->map(fn ($l, $groupe) => round((float) $g->filter(fn ($x) => self::COMPOSANTS[$x['composant']]['groupe'] === $groupe)->sum('montant'), 2))->all(),
                'total' => round((float) $g->sum('montant'), 2),
            ])->values()->all();
    }

    private function recolte(int $farmId, Carbon $from, Carbon $to, ?int $blocId): array
    {
        $r = Harvest::where('farm_id', $farmId)->when($blocId, fn ($q) => $q->where('bloc_id', $blocId))
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('COALESCE(SUM(quantity_kg), 0) as kg, COALESCE(SUM(total_revenue_dh), 0) as revenu, COUNT(*) as n')->first();

        return ['kg' => round((float) $r->kg, 2), 'revenu' => round((float) $r->revenu, 2), 'nombre' => (int) $r->n];
    }

    /** One line per bloc: its own charges, its share of the common ones, per ha, per tree, per kg. */
    private function tableBlocs(Collection $blocs, Collection $parBloc, int $farmId, Carbon $from, Carbon $to): array
    {
        return $blocs->map(function ($b) use ($parBloc, $farmId, $from, $to) {
            $lignes = $parBloc[$b['id']];
            $total = round((float) $lignes->sum('montant'), 2);
            $recolte = $this->recolte($farmId, $from, $to, $b['id']);

            return $b + [
                'propres' => round((float) $lignes->reject(fn ($l) => $l['commune'] ?? false)->sum('montant'), 2),
                'communs' => round((float) $lignes->filter(fn ($l) => $l['commune'] ?? false)->sum('montant'), 2),
                'total' => $total,
                'groupes' => collect(self::GROUPES)->map(fn ($l, $g) => round((float) $lignes->filter(fn ($x) => self::COMPOSANTS[$x['composant']]['groupe'] === $g)->sum('montant'), 2))->all(),
                'par_ha' => $b['surface'] > 0 ? round($total / $b['surface'], 2) : null,
                'par_arbre' => $b['arbres'] > 0 ? round($total / $b['arbres'], 2) : null,
                'kg' => $recolte['kg'],
                'revenu' => $recolte['revenu'],
                'cout_kg' => $recolte['kg'] > 0 ? round($total / $recolte['kg'], 2) : null,
                'marge' => $recolte['kg'] > 0 ? round($recolte['revenu'] - $total, 2) : null,
            ];
        })->values()->all();
    }

    /**
     * What each culture cost over the blocs shown (each bloc's lines as the bloc table has them,
     * common shares included): a day on an operation done for one culture is that culture's; any
     * other charge is shared among the cultures of its secteur (a sortie on one), else of its
     * bloc, by their planted area (CultureService::repartition()). A bloc with nothing planted
     * puts its charges under "Sans culture". With the harvest of each culture (revenue: sold only).
     */
    private function tableCultures(int $farmId, Carbon $from, Carbon $to, Collection $parBloc, array $blocIds): array
    {
        $cultures = Culture::where('farm_id', $farmId)->orderBy('name')->get(['id', 'name', 'comptage', 'unite_recolte']);
        if ($cultures->isEmpty()) {
            return [];
        }
        $rep = CultureService::repartition($farmId);
        $groupes = [];
        $composants = [];
        foreach ($blocIds as $blocId) {
            foreach ($parBloc[$blocId] ?? [] as $l) {
                $parts = $l['culture_id'] ? [$l['culture_id'] => 1.0]
                    : (($l['sector_id'] && ! ($l['commune'] ?? false) && ! empty($rep['secteurs'][$l['sector_id']])) ? $rep['secteurs'][$l['sector_id']]
                        : ($rep['blocs'][$blocId] ?? [0 => 1.0]));
                foreach ($parts as $cultureId => $poids) {
                    $groupe = self::COMPOSANTS[$l['composant']]['groupe'];
                    $groupes[$cultureId][$groupe] = ($groupes[$cultureId][$groupe] ?? 0) + $l['montant'] * $poids;
                    $composants[$cultureId][$l['composant']] = ($composants[$cultureId][$l['composant']] ?? 0) + $l['montant'] * $poids;
                }
            }
        }
        $recoltes = Harvest::where('farm_id', $farmId)->whereIn('bloc_id', $blocIds)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw("COALESCE(culture_id, 0) as culture_id, SUM(quantity_kg) as kg, SUM(total_revenue_dh) as revenu, SUM(CASE WHEN destination = 'non_vendu' THEN quantity_kg ELSE 0 END) as kg_non_vendu")
            ->groupByRaw('COALESCE(culture_id, 0)')->get()->keyBy('culture_id');
        $somme = fn (string $cle, $cultureId) => (float) collect($blocIds)->sum(fn ($b) => $rep[$cle][$b][$cultureId] ?? 0);

        $lignes = $cultures->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'comptage' => $c->comptage, 'surface' => $somme('surfaces', $c->id), 'plants' => (int) $somme('plants', $c->id)])
            ->push(['id' => null, 'name' => 'Sans culture', 'comptage' => null, 'surface' => 0.0, 'plants' => 0]);

        return $lignes->map(function ($c) use ($groupes, $composants, $recoltes) {
            $cle = $c['id'] ?? 0;
            $total = round(array_sum($groupes[$cle] ?? []), 2);
            $r = $recoltes[$cle] ?? null;
            $kg = round((float) ($r->kg ?? 0), 2);
            $revenu = round((float) ($r->revenu ?? 0), 2);
            $principal = collect($composants[$cle] ?? [])->sortDesc()->keys()->first();

            return $c + [
                'surface' => round($c['surface'], 2),
                'total' => $total,
                'groupes' => collect(self::GROUPES)->map(fn ($l, $g) => round((float) ($groupes[$cle][$g] ?? 0), 2))->all(),
                'principal' => $principal ? self::COMPOSANTS[$principal]['label'] : null,
                'par_ha' => $c['surface'] > 0 ? round($total / $c['surface'], 2) : null,
                'par_plant' => $c['plants'] > 0 ? round($total / $c['plants'], 2) : null,
                'kg' => $kg,
                'kg_non_vendu' => round((float) ($r->kg_non_vendu ?? 0), 2),
                'revenu' => $revenu,
                'cout_kg' => $kg > 0 ? round($total / $kg, 2) : null,
                'marge' => $kg > 0 ? round($revenu - $total, 2) : null,
            ];
        })->filter(fn ($c) => $c['id'] !== null ? ($c['surface'] > 0 || $c['plants'] > 0 || $c['total'] != 0 || $c['kg'] > 0) : ($c['total'] != 0 || $c['kg'] > 0))
            ->values()->all();
    }

    /**
     * The blocs costing over the farm's average per ha by more than SEUIL_ANOMALIE, each with the
     * charge that weighs most in the gap (its cost per ha against the farm's for that charge).
     */
    private function anomalies(array $table, Collection $parBloc, Collection $blocs): array
    {
        $surface = (float) $blocs->sum('surface');
        $total = array_sum(array_column($table, 'total'));
        if (count($table) < 2 || $surface <= 0 || $total <= 0) {
            return [];
        }
        $moyenne = $total / $surface;
        $toutes = $parBloc->flatten(1);

        return collect($table)->filter(fn ($b) => $b['par_ha'] !== null && $b['par_ha'] > $moyenne * (1 + self::SEUIL_ANOMALIE))
            ->map(function ($b) use ($moyenne, $parBloc, $toutes, $surface) {
                $cause = collect(self::COMPOSANTS)->keys()->map(fn ($c) => [
                    'cle' => $c,
                    'ecart' => (float) $parBloc[$b['id']]->where('composant', $c)->sum('montant') / $b['surface']
                        - (float) $toutes->where('composant', $c)->sum('montant') / $surface,
                ])->sortByDesc('ecart')->first();

                return [
                    'bloc_id' => $b['id'],
                    'bloc' => $b['name'],
                    'ecart' => round(($b['par_ha'] / $moyenne - 1) * 100, 1),
                    'cause' => self::COMPOSANTS[$cause['cle']]['label'],
                    'cause_cle' => $cause['cle'],
                ];
            })->values()->all();
    }

    /**
     * What makes the figures incomplete or provisional, each with where to fix it: sorties with no
     * bloc, days "à préciser", periods still open, bills missing, no irrigation sheet to spread the
     * electricity, no harvest for a cost per kg.
     */
    private function fiabilite(int $farmId, Carbon $from, Carbon $to, Collection $lignes, array $poids, array $cultures = []): array
    {
        $points = [];
        $sansCulture = collect($cultures)->firstWhere('id', null);
        if ($sansCulture && $sansCulture['total'] > 0) {
            $points[] = ['niveau' => 'info', 'texte' => number_format($sansCulture['total'], 2, ',', ' ').' DH sur des Blocs où rien n\'est planté dans Paramètres : comptés « Sans culture ».',
                'lien' => ['route' => 'farms.settings', 'params' => ['farm' => $farmId], 'domaine' => 'pointage']];
        }
        $sansBloc = $lignes->whereIn('composant', ['engrais', 'phyto', 'autres_intrants'])->whereNull('bloc_id');
        if ($sansBloc->isNotEmpty()) {
            $points[] = ['niveau' => 'info', 'texte' => "{$sansBloc->count()} sortie(s) de stock sans Bloc (".number_format($sansBloc->sum('montant'), 2, ',', ' ').' DH) : réparties comme charges communes.',
                'lien' => ['route' => 'stock.manual-entries.index', 'params' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'domaine' => 'stock']];
        }
        $aPreciser = $lignes->whereIn('composant', ['mo_directe', 'interim'])->where('detail', 'À préciser')->count();
        if ($aPreciser > 0) {
            $points[] = ['niveau' => 'alerte', 'texte' => "{$aPreciser} jour(s) « à préciser » sans Bloc : leur coût est réparti comme charge commune.",
                'lien' => ['route' => 'pointage.today', 'params' => [], 'domaine' => 'pointage']];
        }
        $ouvertes = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))->where('is_closed', false)
            ->whereDate('start_date', '<=', $to->toDateString())->whereDate('end_date', '>=', $from->toDateString())->count();
        if ($ouvertes > 0) {
            $points[] = ['niveau' => 'info', 'texte' => "{$ouvertes} quinzaine(s) non clôturée(s) dans la période : la main-d'œuvre est provisoire.",
                'lien' => ['route' => 'pointage.quinzaines', 'params' => [], 'domaine' => 'pointage']];
        }
        $manquantes = $this->facturesManquantes($farmId, $from, $to);
        if ($manquantes > 0) {
            $points[] = ['niveau' => 'alerte', 'texte' => "{$manquantes} facture(s) attendue(s) non saisie(s) sur la période : le total est incomplet.",
                'lien' => ['route' => 'achats.factures.index', 'params' => [], 'domaine' => 'achats']];
        }
        if ($lignes->where('composant', 'electricite')->isNotEmpty() && $poids['m3'] <= 0) {
            $points[] = ['niveau' => 'info', 'texte' => "Aucune feuille d'irrigation sur la période : l'électricité est répartie par la clé, pas par les m³.",
                'lien' => ['route' => 'technique.irrigation.index', 'params' => [], 'domaine' => 'technique']];
        }
        if (! Harvest::where('farm_id', $farmId)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())->exists()) {
            $points[] = ['niveau' => 'info', 'texte' => 'Aucune récolte sur la période : pas de coût par kg ni de marge.',
                'lien' => ['route' => 'harvests.index', 'params' => [], 'domaine' => 'pointage']];
        }

        return $points;
    }

    /** The bills expected in the period (monthly ones, labour under contract, interim, transport) not entered. */
    private function facturesManquantes(int $farmId, Carbon $from, Carbon $to): int
    {
        $n = 0;
        foreach (range($from->year, $to->year) as $annee) {
            foreach (app(FactureService::class)->manquantes($farmId, $annee) as $m) {
                $n += collect($m['mois'])->filter(fn ($x) => $x['mois'] >= $from->format('Y-m') && $x['mois'] <= $to->format('Y-m'))->count();
            }
            $pointage = app(FactureService::class)->aSaisir($farmId, $annee);
            $dans = fn ($cle) => ($dates = explode('_', $cle)) && $dates[0] <= $to->toDateString() && $dates[1] >= $from->toDateString();
            $n += collect($pointage['main_oeuvre'])->filter(fn ($m) => $dans($m['periode']))->count();
            $n += collect($pointage['controlees'])->filter(fn ($m) => $dans($m['periode']))->sum(fn ($m) => count($m['types']));
        }

        return $n;
    }
}
