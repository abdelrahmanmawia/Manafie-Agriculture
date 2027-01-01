<?php

namespace App\Http\Controllers;

use App\Exports\JournalActiviteExport;
use App\Models\Farm;
use App\Models\JournalActivite;
use App\Models\User;
use App\Services\JournalActiviteService as Journal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Administration → Journal d'activité (super_admin only): today's figures, who is online, each
 * account's last login and day, then the log itself — by day and by account, filtered by
 * account, farm, type, dates, alerts or what was opened — and its Excel.
 */
class JournalActiviteController extends Controller
{
    public const ROLES = ['super_admin' => 'Super admin', 'farm_manager' => 'Responsable', 'data_entry' => 'Saisie', 'direction' => 'Direction'];

    /** Minutes of silence after which an account isn't "online" any more. */
    public const EN_LIGNE_MINUTES = 15;

    public function index(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $filtres = $this->filtres($request);

        $lignes = $this->requete($filtres)->with(['user:id,name,role', 'farm:id,name'])
            ->orderByDesc('id')->paginate(100)->withQueryString();
        $lignes->setCollection($lignes->getCollection()->map(fn ($l) => $this->ligne($l)));

        return Inertia::render('Admin/Journal', [
            'filtres' => $filtres,
            'periode' => $this->periode($filtres),
            'resume' => $this->resume(),
            'enLigne' => $this->enLigne(),
            'comptes' => $this->comptes(),
            'lignes' => $lignes,
            'options' => [
                'comptes' => User::orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name]),
                'fermes' => Farm::orderBy('name')->get(['id', 'name']),
                'types' => Journal::TYPES,
            ],
            'regles' => [
                'heures' => [Journal::HEURE_DEBUT, Journal::HEURE_FIN],
                'echecs' => [Journal::ECHECS_ALERTE, Journal::ECHECS_MINUTES],
                'garde' => [Journal::GARDE_PAGES_MOIS, Journal::GARDE_MOIS],
            ],
        ]);
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $filtres = $this->filtres($request);
        $lignes = $this->requete($filtres)->with(['user:id,name,role', 'farm:id,name'])
            ->orderByDesc('id')->limit(50000)->get()->map(fn ($l) => $this->ligne($l))->all();

        [$du, $au] = $this->periode($filtres);

        return Excel::download(new JournalActiviteExport($lignes), "Journal activite {$du} au {$au}.xlsx");
    }

    private function filtres(Request $request): array
    {
        $v = $request->validate([
            'user_id' => 'nullable|integer', 'farm_id' => 'nullable|integer',
            'type' => 'nullable|in:'.implode(',', array_keys(Journal::TYPES)),
            'du' => 'nullable|date', 'au' => 'nullable|date', 'alertes' => 'nullable|boolean', 'search' => 'nullable|string|max:100',
        ]);

        return [
            'user_id' => $v['user_id'] ?? null,
            'farm_id' => $v['farm_id'] ?? null,
            'type' => $v['type'] ?? null,
            // Left empty when not asked (the page's "Effacer les filtres" only shows for a real
            // filter); periode() gives the dates read: the last 7 days by default.
            'du' => isset($v['du']) ? substr($v['du'], 0, 10) : null,
            'au' => isset($v['au']) ? substr($v['au'], 0, 10) : null,
            'alertes' => (bool) ($v['alertes'] ?? false),
            'search' => trim((string) ($v['search'] ?? '')),
        ];
    }

    /** The dates read: those asked, else the last 7 days. */
    private function periode(array $f): array
    {
        return [$f['du'] ?? now()->subDays(6)->toDateString(), $f['au'] ?? now()->toDateString()];
    }

    private function requete(array $f): Builder
    {
        [$du, $au] = $this->periode($f);

        return JournalActivite::query()
            ->whereBetween('created_at', [$du.' 00:00:00', $au.' 23:59:59'])
            ->when($f['user_id'], fn ($q, $id) => $q->where('user_id', $id))
            ->when($f['farm_id'], fn ($q, $id) => $q->where('farm_id', $id))
            ->when($f['type'], fn ($q, $t) => $q->where('type', $t))
            ->when($f['alertes'], fn ($q) => $q->where(fn ($q) => $q->where('alerte', true)->orWhere('resultat', '!=', 'ok')))
            ->when($f['search'] !== '', fn ($q) => $q->where(fn ($q) => $q->where('libelle', 'like', '%'.$f['search'].'%')->orWhere('email', 'like', '%'.$f['search'].'%')->orWhere('ip', 'like', $f['search'].'%')));
    }

    private function ligne(JournalActivite $l): array
    {
        return [
            'id' => $l->id,
            'date' => $l->created_at->toDateString(),
            'heure' => $l->created_at->format('H:i:s'),
            'user_id' => $l->user_id,
            'compte' => $l->user?->name ?? ($l->email ? 'Inconnu' : 'Compte supprimé'),
            'role' => self::ROLES[$l->user?->role] ?? '',
            'ferme' => $l->farm?->name,
            'type' => $l->type,
            'type_label' => Journal::TYPES[$l->type] ?? $l->type,
            'evenement' => $l->evenement,
            'libelle' => $l->libelle,
            'resultat' => $l->resultat,
            'resultat_label' => Journal::RESULTATS[$l->resultat] ?? $l->resultat,
            'alerte' => $l->alerte,
            'appareil' => $l->appareil,
            'ip' => $l->ip,
            'email' => $l->email,
            'lien' => $this->lien($l),
        ];
    }

    /** Where a line's subject is, when it's a page (a worker, a period's grid). */
    private function lien(JournalActivite $l): ?string
    {
        if (! $l->cible_id || $l->type === 'telechargement' || in_array($l->evenement, ['employees.destroy', 'settings.quinzaine.delete'], true)) {
            return null;
        }

        return match ($l->cible_type) {
            'Employee' => route('employees.show', $l->cible_id, false),
            'Quinzaine' => route('pointage.grid', $l->cible_id, false),
            default => null,
        };
    }

    private function resume(): array
    {
        $jour = JournalActivite::where('created_at', '>=', now()->startOfDay());
        $parType = (clone $jour)->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');

        return [
            'connectes' => (clone $jour)->whereNotNull('user_id')->distinct()->count('user_id'),
            'pages' => (int) ($parType['page'] ?? 0),
            'actions' => (int) ($parType['action'] ?? 0),
            'telechargements' => (int) ($parType['telechargement'] ?? 0),
            'echecs' => (clone $jour)->where('evenement', 'echec')->count(),
            'alertes' => (clone $jour)->where('alerte', true)->count(),
        ];
    }

    private function enLigne(): array
    {
        $dernieres = JournalActivite::whereNotNull('user_id')->where('created_at', '>=', now()->subMinutes(self::EN_LIGNE_MINUTES))
            ->selectRaw('max(id) as id')->groupBy('user_id')->pluck('id');

        return JournalActivite::with('user:id,name,role', 'farm:id,name')->whereIn('id', $dernieres)->orderByDesc('id')->get()
            ->filter(fn ($l) => $l->user && $l->evenement !== 'logout')
            ->map(fn ($l) => [
                'user_id' => $l->user_id, 'compte' => $l->user->name, 'role' => self::ROLES[$l->user->role] ?? '',
                'libelle' => $l->libelle, 'heure' => $l->created_at->format('H:i'), 'appareil' => $l->appareil, 'ferme' => $l->farm?->name,
            ])->values()->all();
    }

    /** Every account: its last login and what it did today, the most recently active first. */
    private function comptes(): array
    {
        $connexions = JournalActivite::whereIn('id', JournalActivite::where('type', 'connexion')->whereIn('evenement', ['login', 'reconnexion'])
            ->whereNotNull('user_id')->selectRaw('max(id)')->groupBy('user_id'))->get()->keyBy('user_id');
        $derniere = JournalActivite::whereNotNull('user_id')->selectRaw('user_id, max(created_at) as a')->groupBy('user_id')->pluck('a', 'user_id');
        $aujourdhui = JournalActivite::where('created_at', '>=', now()->startOfDay())->whereNotNull('user_id')
            ->selectRaw('user_id, type, count(*) as n')->groupBy('user_id', 'type')->get()->groupBy('user_id');
        $echecs = JournalActivite::where('created_at', '>=', now()->startOfDay())->where('evenement', 'echec')->whereNotNull('user_id')
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        return User::with('farm:id,name')->orderBy('name')->get()->map(function (User $u) use ($connexions, $derniere, $aujourdhui, $echecs) {
            $c = $connexions[$u->id] ?? null;
            $jour = ($aujourdhui[$u->id] ?? collect())->pluck('n', 'type');

            return [
                'id' => $u->id, 'compte' => $u->name, 'role' => self::ROLES[$u->role] ?? $u->role, 'ferme' => $u->farm?->name,
                'connexion' => $c ? ['date' => $c->created_at->toDateString(), 'heure' => $c->created_at->format('H:i'), 'appareil' => $c->appareil, 'ip' => $c->ip] : null,
                'derniere' => $derniere[$u->id] ?? null,
                'jour' => ['page' => (int) ($jour['page'] ?? 0), 'action' => (int) ($jour['action'] ?? 0), 'telechargement' => (int) ($jour['telechargement'] ?? 0)],
                'echecs' => (int) ($echecs[$u->id] ?? 0),
            ];
        })->sortByDesc(fn ($c) => (string) $c['derniere'])->values()->all();
    }
}
