<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Equipe;
use App\Models\Facture;
use App\Models\OrdreTraitement;
use App\Models\Product;
use App\Models\Quinzaine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The search box at the top of every page (Components/RechercheGlobale.jsx): what the account
 * can open, in the active farm, by what's typed. Each kind follows the domain level that opens
 * its page (User::peutConsulter) and the division lock, as the pages themselves do — the search
 * never lists what its link would refuse. The app's pages are matched in the browser, from the
 * sidebar.
 */
class RechercheService
{
    public const PAR_TYPE = 5;

    private const UNITES = ['kg' => 'kg', 'tonnes' => 'tonnes', 'liters' => 'litres', 'meters' => 'mètres', 'units' => 'unités', 'boxes' => 'boîtes', 'bags' => 'sacs', 'rolls' => 'rouleaux'];

    private const MOIS = [
        'janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6,
        'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12,
    ];

    /** @return array<int, array{type: string, titre: string, resultats: array}> */
    public function rechercher(User $user, ?int $farmId, string $texte): array
    {
        $texte = trim(preg_replace('/\s+/', ' ', $texte));
        if ($farmId === null || mb_strlen($texte) < 2) {
            return [];
        }
        $mots = array_values(array_filter(explode(' ', $texte), fn ($m) => $m !== ''));
        $division = $user->enterprise_id;

        $groupes = [];
        $ajouter = function (string $type, string $titre, array $resultats) use (&$groupes) {
            if ($resultats) {
                $groupes[] = ['type' => $type, 'titre' => $titre, 'resultats' => $resultats];
            }
        };

        if ($user->peutConsulter('pointage')) {
            $ajouter('employe', 'Ouvriers', $this->employes($farmId, $division, $mots));
            $ajouter('quinzaine', 'Quinzaines', $this->quinzaines($farmId, $division, $texte));
            $ajouter('equipe', 'Équipes', $this->equipes($farmId, $division, $mots));
        }
        if ($user->peutConsulter('stock')) {
            $ajouter('produit', 'Produits', $this->produits($farmId, $mots));
            $ajouter('vehicule', 'Véhicules & matériel', $this->vehicules($farmId, $mots));
        }
        if (! $division && ($user->peutConsulter('achats') || $user->peutConsulter('stock'))) {
            $ajouter('fournisseur', 'Fournisseurs', $this->fournisseurs($farmId, $mots));
        }
        if (! $division && $user->peutConsulter('achats')) {
            $ajouter('facture', 'Factures', $this->factures($farmId, $texte));
        }
        if ($user->peutConsulter('technique') || $user->peutConsulter('stock')) {
            $ajouter('ordre', 'Ordres de traitement', $this->ordres($farmId, $texte));
        }

        return $groupes;
    }

    /** Every typed word in one of the columns (a name typed "prénom nom" or "nom prénom"). */
    private function chaqueMot(Builder $query, array $mots, array $colonnes): Builder
    {
        foreach ($mots as $mot) {
            $like = '%'.addcslashes($mot, '%_\\').'%';
            $query->where(function ($q) use ($colonnes, $like) {
                foreach ($colonnes as $colonne) {
                    $q->orWhere($colonne, 'like', $like);
                }
            });
        }

        return $query;
    }

    private function employes(int $farmId, ?int $division, array $mots): array
    {
        $query = Employee::with('enterprise:id,name')
            ->where('farm_id', $farmId)
            ->when($division, fn ($q, $id) => $q->where('enterprise_id', $id));
        $this->chaqueMot($query, $mots, ['full_name', 'cin', 'phone', 'matricule', 'badge_uuid']);

        return $query->orderByDesc('is_active')->orderBy('full_name')->limit(self::PAR_TYPE)->get()
            ->map(fn (Employee $e) => [
                'titre' => $e->full_name,
                'detail' => collect([$e->cin, $e->enterprise?->name])->filter()->implode(' · '),
                'badge' => $e->is_active ? null : 'Inactif',
                'url' => route('employees.show', $e->id, false),
            ])->all();
    }

    /**
     * By its label ("1ère quinzaine décembre"), a date it covers ("15/12", "15/12/2026"), or a
     * month ("décembre", "décembre 2026", "12/2026"): the periods starting in it.
     */
    private function quinzaines(int $farmId, ?int $division, string $texte): array
    {
        $query = Quinzaine::with('enterprise:id,name')
            ->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->when($division, fn ($q, $id) => $q->where('enterprise_id', $id));

        $normal = $this->sansAccents(mb_strtolower($texte));
        if (preg_match('#^(\d{1,2})[/.-](\d{4})$#', $normal, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            // A month: "12/2026".
            $query->whereYear('start_date', (int) $m[2])->whereMonth('start_date', (int) $m[1]);
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{2}|\d{4}))?$#', $normal, $m) && checkdate((int) $m[2], (int) $m[1], isset($m[3]) ? (int) (strlen($m[3]) === 2 ? '20'.$m[3] : $m[3]) : 2000)) {
            // A day: the periods covering it, this year's unless a year is given.
            $annee = isset($m[3]) ? (int) (strlen($m[3]) === 2 ? '20'.$m[3] : $m[3]) : (int) now()->year;
            $date = Carbon::create($annee, (int) $m[2], (int) $m[1])->toDateString();
            $query->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date);
        } elseif (($mois = $this->mois($normal)) !== null) {
            $query->whereMonth('start_date', $mois[0])->when($mois[1], fn ($q, $a) => $q->whereYear('start_date', $a));
        } else {
            $this->chaqueMot($query, explode(' ', $texte), ['label']);
        }

        return $query->orderByDesc('start_date')->orderBy('enterprise_id')->limit(8)->get()
            ->map(fn (Quinzaine $qz) => [
                'titre' => $qz->label ?: ($qz->start_date->format('d/m').' – '.$qz->end_date->format('d/m/Y')),
                'detail' => collect([$qz->enterprise?->name, $qz->start_date->format('d/m').' – '.$qz->end_date->format('d/m/Y')])->filter()->implode(' · '),
                'badge' => $qz->is_closed ? 'Clôturée' : null,
                'url' => route('pointage.grid', $qz->id, false),
            ])->all();
    }

    /** "décembre", "decembre 2026", "déc." → [12, 2026|null]; anything else null. */
    private function mois(string $normal): ?array
    {
        if (! preg_match('/^([a-z]+)\.?(?: (\d{4}))?$/', $normal, $m) || mb_strlen($m[1]) < 3) {
            return null;
        }
        foreach (self::MOIS as $nom => $numero) {
            if (str_starts_with($nom, $m[1])) {
                return [$numero, isset($m[2]) ? (int) $m[2] : null];
            }
        }

        return null;
    }

    private function sansAccents(string $texte): string
    {
        return strtr($texte, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'û' => 'u', 'ù' => 'u', 'ô' => 'o', 'î' => 'i', 'ï' => 'i', 'ç' => 'c']);
    }

    /** An équipe opens its Grid on today's open period when there is one, else the Équipes page. */
    private function equipes(int $farmId, ?int $division, array $mots): array
    {
        $query = Equipe::with('chef:id,full_name')->where('farm_id', $farmId);
        $this->chaqueMot($query, $mots, ['name']);
        $equipes = $query->orderByDesc('is_active')->orderBy('name')->limit(self::PAR_TYPE)->get();
        if ($equipes->isEmpty()) {
            return [];
        }

        $aujourdhui = now()->toDateString();
        $periode = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farmId))
            ->when($division, fn ($q, $id) => $q->where('enterprise_id', $id))
            ->where('is_closed', false)
            ->whereDate('start_date', '<=', $aujourdhui)->whereDate('end_date', '>=', $aujourdhui)
            ->orderBy('enterprise_id')->first();

        return $equipes->map(fn (Equipe $e) => [
            'titre' => $e->name,
            'detail' => $e->chef ? 'Chef : '.$e->chef->full_name : null,
            'badge' => $e->is_active ? null : 'Inactive',
            'url' => $periode
                ? route('pointage.grid', ['quinzaine' => $periode->id, 'mode' => 'equipe', 'equipe' => $e->id, 'jour' => $aujourdhui], false)
                : route('equipes.index', [], false),
        ])->all();
    }

    private function produits(int $farmId, array $mots): array
    {
        $query = Product::with('category:id,name')->withSum('stockInventory as stock', 'quantity_on_hand')->where('farm_id', $farmId);
        $this->chaqueMot($query, $mots, ['name', 'matiere_active']);

        return $query->orderByDesc('is_active')->orderBy('name')->limit(self::PAR_TYPE)->get()
            ->map(fn (Product $p) => [
                'titre' => $p->name,
                'detail' => collect([
                    $p->category?->name,
                    'Stock : '.$this->quantite((float) $p->stock).' '.(self::UNITES[$p->unit_type] ?? $p->unit_type),
                ])->filter()->implode(' · '),
                'badge' => $p->is_active ? null : 'Inactif',
                'url' => route('stock.products.show', $p->id, false),
            ])->all();
    }

    private function quantite(float $q): string
    {
        $texte = number_format($q, 2, ',', ' ');

        return str_ends_with($texte, ',00') ? substr($texte, 0, -3) : rtrim($texte, '0');
    }

    private function vehicules(int $farmId, array $mots): array
    {
        $query = Vehicle::where('farm_id', $farmId);
        $this->chaqueMot($query, $mots, ['name', 'plate_number', 'serial_number', 'model']);

        return $query->orderBy('name')->limit(self::PAR_TYPE)->get()
            ->map(fn (Vehicle $v) => [
                'titre' => $v->name,
                'detail' => collect([$v->plate_number, $v->model])->filter()->implode(' · '),
                'badge' => null,
                'url' => route('stock.vehicles.show', $v->id, false),
            ])->all();
    }

    private function fournisseurs(int $farmId, array $mots): array
    {
        $query = Supplier::where('farm_id', $farmId);
        $this->chaqueMot($query, $mots, ['name', 'service']);

        return $query->orderByDesc('is_active')->orderBy('name')->limit(self::PAR_TYPE)->get()
            ->map(fn (Supplier $s) => [
                'titre' => $s->name,
                'detail' => $s->service,
                'badge' => $s->is_active ? null : 'Inactif',
                'url' => route('achats.fournisseurs.show', $s->id, false),
            ])->all();
    }

    /** By its number, its designation or its supplier: opens the bills of its year, searched for that number. */
    private function factures(int $farmId, string $texte): array
    {
        $like = '%'.addcslashes($texte, '%_\\').'%';
        $factures = Facture::with('supplier:id,name')->where('farm_id', $farmId)
            ->where(fn ($q) => $q->where('numero', 'like', $like)
                ->orWhere('designation', 'like', $like)
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $like)))
            ->orderByDesc('date_ref')->orderByDesc('id')->limit(self::PAR_TYPE)->get();

        return $factures->map(fn (Facture $f) => [
            'titre' => 'N° '.$f->numero.' · '.($f->supplier?->name ?? '—'),
            'detail' => collect([
                $f->designation ? Str::limit(implode(', ', FactureService::decouper($f->designation)), 60) : null,
                $f->date_facture?->format('d/m/Y'),
                number_format((float) $f->montant_ttc, 2, ',', ' ').' DH',
                FactureService::TYPES[$f->type] ?? null,
            ])->filter()->implode(' · '),
            'badge' => FactureService::STATUTS[$f->statut] ?? null,
            'url' => route('achats.factures.index', array_filter([
                'annee' => $f->date_ref?->year,
                'q' => $f->numero,
            ]), false),
        ])->all();
    }

    /** By its number ("OT-000012", "OT-12", "12"), its cible or its bloc: opens the order's sheet (PDF). */
    private function ordres(int $farmId, string $texte): array
    {
        $numero = preg_match('/^\s*(?:ot[\s-]*)?0*(\d+)\s*$/i', $texte, $m) ? (int) $m[1] : null;
        $like = '%'.addcslashes($texte, '%_\\').'%';
        $ordres = OrdreTraitement::with('bloc:id,name')->where('farm_id', $farmId)
            ->where(function ($q) use ($like, $numero) {
                $q->where('cible', 'like', $like)
                    ->orWhereHas('bloc', fn ($b) => $b->where('name', 'like', $like));
                if ($numero !== null) {
                    $q->orWhere('numero', $numero);
                }
            })
            ->orderByDesc('numero')->limit(self::PAR_TYPE)->get();

        return $ordres->map(fn (OrdreTraitement $o) => [
            'titre' => OrdreTraitementService::numero($o).' · '.(OrdreTraitementService::TYPES[$o->type] ?? $o->type),
            'detail' => collect([$o->bloc?->name, $o->date_prevue?->format('d/m/Y'), $o->cible])->filter()->implode(' · '),
            'badge' => OrdreTraitementService::STATUTS[$o->statut] ?? null,
            'url' => route('technique.traitements.pdf', $o->id, false),
            'externe' => true,
        ])->all();
    }
}
