<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\Product;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The farm's bills, as the responsable d'achat enters them, added up by year, type, supplier and
 * month. A bill belongs to the year and month of its date_ref: its own date, or for a bill tied
 * to the pointage the end of the period it bills. Its type says what it does in Pointage
 * (TYPES_POINTAGE): a labour company's adds to the period's cost (ChargeExterneService), the
 * interim company's and the transporter's are checked against what the app computes
 * (ControleFactureService), the rest is only recorded. A recurring bill (electricity, water,
 * telephone) is expected every month once its supplier has sent two: a finished month no bill
 * covers (its period, else its date) is listed as "non saisi".
 */
class FactureService
{
    public const TYPES = [
        'electricite' => 'Électricité',
        'eau' => 'Eau',
        'telephone' => 'Téléphone & Internet',
        'main_oeuvre' => "Main-d'œuvre (prestation)",
        'interim' => 'Intérim',
        'transport_personnel' => 'Transport du personnel',
        // Purchases (intrants, tools, fuel): a charge until the stock is followed in the app,
        // after which its sorties and fill-ups are (ChargesFermeService).
        'achats' => 'Achats (intrants, outils)',
        'carburant' => 'Carburant',
        // Installations, plantations, equipment: not an operating charge.
        'investissement' => 'Investissement',
        'entretien' => 'Entretien & réparation',
        'location' => 'Location',
        'assurance' => 'Assurance',
        'autre' => 'Autre',
    ];

    /** The bills that come every month. */
    public const RECURRENTS = ['electricite', 'eau', 'telephone'];

    /**
     * The purchase bills that may list their products (facture_lignes): those lines price the
     * magasinier's réceptions and set each product's reference price (ValorisationStockService).
     */
    public const TYPES_LIGNES = ['achats', 'carburant'];

    /**
     * The bills tied to the pointage, and what they do there: 'ajoutee' adds to the period's cost
     * for the farm (people the farm doesn't point), 'controlee' is checked against the figure the
     * app computes from the pointage, which stays the cost (they'd be counted twice otherwise).
     */
    public const TYPES_POINTAGE = ['main_oeuvre' => 'ajoutee', 'interim' => 'controlee', 'transport_personnel' => 'controlee'];

    /** A labour bill bills a period: no more than this many days. */
    public const JOURS_MAX_MAIN_OEUVRE = 31;

    /** An interim or transport bill: a quinzaine or a month. */
    public const JOURS_MAX_CONTROLEE = 62;

    // Non reçue: a labour bill entered from the company's sheet before its invoice.
    public const STATUTS = ['non_recue' => 'Non reçue', 'a_payer' => 'À payer', 'payee' => 'Payée'];

    /** The status filter's "not paid yet, received or not". */
    public const IMPAYEES = 'impayees';

    private const MOIS_LONGS = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

    public static function pointage(string $type): ?string
    {
        return self::TYPES_POINTAGE[$type] ?? null;
    }

    /** "1QZ Octobre 2026", "2QZ…", "Octobre 2026", else the dates. */
    public static function libellePeriode(Carbon $debut, Carbon $fin): string
    {
        $mois = self::MOIS_LONGS[$debut->month].' '.$debut->year;
        if ($debut->month === $fin->month && $debut->year === $fin->year) {
            if ($debut->day === 1 && $fin->day === 15) {
                return "1QZ {$mois}";
            }
            if ($debut->day === 16 && $fin->isLastOfMonth()) {
                return "2QZ {$mois}";
            }
            if ($debut->day === 1 && $fin->isLastOfMonth()) {
                return $mois;
            }
        }

        return $debut->format('d/m/Y').' – '.$fin->format('d/m/Y');
    }

    private const MOIS = ['Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public function suivi(int $farmId, array $filtres): array
    {
        $annee = (int) ($filtres['annee'] ?? today()->year);
        $base = fn () => Facture::query()->where('farm_id', $farmId)
            ->when($filtres['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filtres['supplier_id'] ?? null, fn ($q, $s) => $q->where('supplier_id', $s))
            ->when($filtres['statut'] ?? null, fn ($q, $s) => $s === self::IMPAYEES ? $q->where('statut', '!=', 'payee') : $q->where('statut', $s))
            ->when(trim((string) ($filtres['q'] ?? '')), fn ($q, $texte) => $q->where(fn ($w) => $w->where('numero', 'like', "%{$texte}%")
                ->orWhere('designation', 'like', "%{$texte}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$texte}%"))));

        $factures = $base()->with(['supplier:id,name', 'lignes.product:id,name,unit_type'])->whereYear('date_ref', $annee)
            ->orderByDesc('date_ref')->orderByDesc('id')->get();

        // The year before over the same dates: a year still running against a whole one would read as a fall.
        $limite = $annee === today()->year ? today()->subYear() : Carbon::create($annee - 1, 12, 31);
        $avant = (float) $base()->whereYear('date_ref', $annee - 1)->whereDate('date_ref', '<=', $limite->toDateString())->sum('montant_ttc');

        $ttc = round((float) $factures->sum('montant_ttc'), 2);

        return [
            'annee' => $annee,
            'annees' => $this->annees($farmId),
            'lignes' => $factures->map(fn ($f) => $this->ligne($f))->values()->all(),
            'totaux' => [
                'nombre' => $factures->count(),
                'ttc' => $ttc,
                'ht' => round((float) $factures->sum(fn ($f) => $f->montant_ht ?? 0), 2),
                'tva' => round((float) $factures->sum(fn ($f) => $f->tva ?? 0), 2),
                'a_payer' => round((float) $factures->where('statut', '!=', 'payee')->sum('montant_ttc'), 2),
                'nombre_a_payer' => $factures->where('statut', '!=', 'payee')->count(),
            ],
            'precedente' => [
                'annee' => $annee - 1,
                'jusqu_au' => $limite->toDateString(),
                'ttc' => round($avant, 2),
                'ecart' => $avant > 0 ? round(($ttc - $avant) / $avant * 100, 1) : null,
            ],
            'mois' => $this->parMois($factures),
            'par_type' => $factures->groupBy('type')->map(fn ($g, $type) => [
                'type' => $type,
                'label' => self::TYPES[$type] ?? $type,
                'nombre' => $g->count(),
                'ttc' => round((float) $g->sum('montant_ttc'), 2),
                'mois' => array_column($this->parMois($g), 'ttc'),
            ])->sortByDesc('ttc')->values()->all(),
            'par_fournisseur' => $factures->groupBy('supplier_id')->map(fn ($g) => [
                'supplier_id' => $g->first()->supplier_id,
                'fournisseur' => $g->first()->supplier->name,
                'nombre' => $g->count(),
                'ttc' => round((float) $g->sum('montant_ttc'), 2),
                'a_payer' => round((float) $g->where('statut', '!=', 'payee')->sum('montant_ttc'), 2),
            ])->sortByDesc('ttc')->values()->all(),
            'manquantes' => $this->manquantes($farmId, $annee, $filtres),
        ];
    }

    /**
     * The bills tied to the pointage missing in a year, for the "À saisir" box and the Accueil: the
     * labour companies' under contract (ChargeExterneService) and the interim's and transporter's
     * (ControleFactureService). The monthly ones are suivi()'s own `manquantes`.
     */
    public function aSaisir(int $farmId, int $annee): array
    {
        return [
            'main_oeuvre' => app(ChargeExterneService::class)->suivi($farmId, ['annee' => $annee])['manquantes']->all(),
            'controlees' => app(ControleFactureService::class)->manquantesAnnee($farmId, $annee),
        ];
    }

    /** For the Accueil: what isn't paid yet, and how many bills are missing this year. */
    public function aSurveiller(int $farmId): array
    {
        $impayees = Facture::where('farm_id', $farmId)->where('statut', '!=', 'payee');
        $annee = today()->year;
        $pointage = $this->aSaisir($farmId, $annee);

        return [
            'impayees' => (clone $impayees)->count(),
            'impayees_ttc' => round((float) $impayees->sum('montant_ttc'), 2),
            'a_saisir' => collect($this->manquantes($farmId, $annee))->sum(fn ($m) => count($m['mois']))
                + count($pointage['main_oeuvre'])
                + collect($pointage['controlees'])->sum(fn ($p) => count($p['types'])),
        ];
    }

    /** What the bill form needs, on every page that opens it. */
    public function formulaire(int $farmId): array
    {
        return [
            'fournisseurs' => Supplier::where('farm_id', $farmId)->orderBy('name')
                ->get(['id', 'name', 'is_active', 'service', 'mode_facturation', 'prix_nuit', 'prix_jour', 'forfait', 'effectif_nuit', 'effectif_jour']),
            // Each supplier's last bill type, suggested when it's picked again.
            'derniersTypes' => Facture::where('farm_id', $farmId)->orderBy('date_ref')->orderBy('id')->pluck('type', 'supplier_id'),
            'types' => FactureService::TYPES,
            'typesPointage' => FactureService::TYPES_POINTAGE,
            'statuts' => FactureService::STATUTS,
            'periodes' => app(ChargeExterneService::class)->periodes($farmId),
            'typesLignes' => self::TYPES_LIGNES,
            // The catalog, for a purchase bill's lines.
            'produits' => Product::where('farm_id', $farmId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'unit_type']),
        ];
    }

    public function ligne(Facture $f): array
    {
        return [
            'id' => $f->id,
            'supplier_id' => $f->supplier_id,
            'fournisseur' => $f->supplier->name,
            'type' => $f->type,
            'type_label' => self::TYPES[$f->type] ?? $f->type,
            'pointage' => self::pointage($f->type),
            'numero' => $f->numero,
            'designation' => $f->designation,
            'articles' => self::articles($f),
            // The designation's own articles, for the form's list (articles() may be the product lines).
            'articles_designation' => self::decouper($f->designation),
            'date_facture' => $f->date_facture?->toDateString(),
            'date_ref' => $f->date_ref->toDateString(),
            'periode_debut' => $f->periode_debut?->toDateString(),
            'periode_fin' => $f->periode_fin?->toDateString(),
            'periode' => $f->periode_debut && $f->periode_fin ? self::libellePeriode($f->periode_debut, $f->periode_fin) : null,
            'jours_nuit' => $f->jours_nuit,
            'jours_jour' => $f->jours_jour,
            'montant_ht' => $f->montant_ht,
            'tva' => $f->tva,
            'montant_ttc' => $f->montant_ttc,
            'statut' => $f->statut,
            'date_paiement' => $f->date_paiement?->toDateString(),
            'notes' => $f->notes,
            'document_name' => $f->document_name,
            'lignes' => in_array($f->type, self::TYPES_LIGNES, true) ? $f->lignes->map(fn ($l) => [
                'product_id' => $l->product_id,
                'produit' => $l->product?->name,
                'unit_type' => $l->product?->unit_type,
                'quantite' => $l->quantite,
                'prix_unitaire' => $l->prix_unitaire,
            ])->all() : [],
        ];
    }

    /**
     * What the bill covers, one article a line: its product lines when it has some, else its
     * designation's lines (the form's list), or an older one cut at each ", " — not inside brackets ("5 véhicules (quads,
     * Skoda)" stays whole), not in a decimal ("2 662,12 L" has no space), and not in a titled one
     * ("Électricité — novembre 2025, 89 324 kWh"), which is one thing with its details.
     */
    public static function articles(Facture $f): array
    {
        if (in_array($f->type, self::TYPES_LIGNES, true) && $f->lignes->isNotEmpty()) {
            return $f->lignes->map(fn ($l) => trim(($l->product?->name ?? 'Produit').' '.($l->quantite !== null
                ? '('.rtrim(rtrim(number_format((float) $l->quantite, 3, ',', ' '), '0'), ',').($l->product?->unit_type ? ' '.$l->product->unit_type : '').')'
                : '')))->all();
        }

        return self::decouper($f->designation);
    }

    /** A designation cut into its articles (see articles()). */
    public static function decouper(?string $designation): array
    {
        $texte = trim((string) $designation);
        if ($texte === '') {
            return [];
        }
        // Written from the form's list (one article a line), or a titled one: its lines are its articles.
        if (preg_match('/\R/u', $texte) || str_contains($texte, ' — ')) {
            return array_values(array_filter(array_map('trim', preg_split('/\R/u', $texte)), fn ($a) => $a !== ''));
        }

        $articles = [];
        $courant = '';
        $profondeur = 0;
        $n = mb_strlen($texte);
        for ($i = 0; $i < $n; $i++) {
            $c = mb_substr($texte, $i, 1);
            $profondeur += match ($c) {
                '(', '[' => 1, ')', ']' => $profondeur > 0 ? -1 : 0, default => 0
            };
            $coupe = $profondeur === 0 && $c === ',' && preg_match('/\s/u', mb_substr($texte, $i + 1, 1));
            if ($coupe) {
                $articles[] = $courant;
                $courant = '';
            } else {
                $courant .= $c;
            }
        }
        $articles[] = $courant;

        return array_values(array_filter(array_map('trim', $articles), fn ($a) => $a !== ''));
    }

    /** The twelve months' totals of these bills. */
    private function parMois(Collection $factures): array
    {
        return collect(range(1, 12))->map(fn ($m) => [
            'mois' => $m,
            'label' => self::MOIS[$m - 1],
            'ttc' => round((float) $factures->filter(fn ($f) => $f->date_ref->month === $m)->sum('montant_ttc'), 2),
        ])->all();
    }

    /** The months ('Y-m') a bill covers: those of its period, else the one of its date. */
    public function moisCouverts(Facture $f): array
    {
        if (! $f->periode_debut || ! $f->periode_fin) {
            return [$f->date_ref->format('Y-m')];
        }
        $mois = [];
        for ($m = $f->periode_debut->copy()->startOfMonth(); $m->lte($f->periode_fin); $m->addMonth()) {
            $mois[] = $m->format('Y-m');
        }

        return $mois;
    }

    /**
     * Each active supplier's recurring bills (two at least, of one type) with a finished month of the
     * year that none covers, from the first month they cover.
     */
    public function manquantes(int $farmId, int $annee, array $filtres = []): array
    {
        $dernier = today()->startOfMonth()->subMonth();
        if ($annee > $dernier->year) {
            return [];
        }
        $finAnnee = Carbon::create($annee, 12, 1);
        $fin = $dernier->lt($finAnnee) ? $dernier : $finAnnee;

        $actifs = Supplier::where('farm_id', $farmId)->where('is_active', true)->pluck('name', 'id');
        $resultat = [];
        Facture::where('farm_id', $farmId)->whereIn('type', self::RECURRENTS)
            ->whereIn('supplier_id', $actifs->keys())
            ->when($filtres['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filtres['supplier_id'] ?? null, fn ($q, $s) => $q->where('supplier_id', $s))
            ->get()
            ->groupBy(fn ($f) => $f->supplier_id.'|'.$f->type)
            ->each(function ($groupe) use (&$resultat, $annee, $fin, $actifs) {
                if ($groupe->count() < 2) {
                    return;
                }
                $couverts = $groupe->flatMap(fn ($f) => $this->moisCouverts($f))->unique();
                $debut = Carbon::createFromFormat('Y-m-d', $couverts->min().'-01')->startOfMonth();
                if ($debut->year < $annee) {
                    $debut = Carbon::create($annee, 1, 1);
                }
                $manque = [];
                for ($m = $debut->copy(); $m->lte($fin); $m->addMonth()) {
                    if (! $couverts->contains($m->format('Y-m'))) {
                        $manque[] = ['mois' => $m->format('Y-m'), 'label' => self::MOIS[$m->month - 1].' '.$m->year];
                    }
                }
                if ($manque) {
                    $f = $groupe->first();
                    $resultat[] = ['supplier_id' => $f->supplier_id, 'fournisseur' => $actifs[$f->supplier_id], 'type' => $f->type, 'type_label' => self::TYPES[$f->type], 'mois' => $manque];
                }
            });

        return collect($resultat)->sortBy('fournisseur')->values()->all();
    }

    private function annees(int $farmId): array
    {
        return Facture::where('farm_id', $farmId)->pluck('date_ref')->map(fn ($d) => $d->year)
            ->push(today()->year)->unique()->sortDesc()->values()->all();
    }
}
