<?php

namespace App\Services;

use App\Models\JournalActivite;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The activity log the super admin reads (Administration → Journal d'activité): who logged in,
 * from which device, which pages they opened, what they did and what they downloaded.
 *
 * Written by JournaliserActivite (every page, action and download, once the response is sent)
 * and by the login listeners (JournaliserConnexion). It keeps what was opened or changed — the
 * page, the worker, the period, the bill — never what was typed: no password, RIB, CIN or search
 * text goes in. A line can't be edited or deleted from the app; purger() keeps page views
 * GARDE_PAGES_MOIS and the rest GARDE_MOIS.
 */
class JournalActiviteService
{
    public const TYPES = [
        'connexion' => 'Connexion',
        'page' => 'Page ouverte',
        'action' => 'Modification',
        'telechargement' => 'Téléchargement',
    ];

    public const RESULTATS = ['ok' => 'Fait', 'refuse' => 'Refusé', 'interdit' => 'Accès interdit', 'erreur' => 'Erreur'];

    /** Downloads outside these hours (the app's clock, the farm's) are flagged. */
    public const HEURE_DEBUT = 7;

    public const HEURE_FIN = 20;

    /** Failed logins on one e-mail within ECHECS_MINUTES that raise an alert. */
    public const ECHECS_ALERTE = 5;

    public const ECHECS_MINUTES = 15;

    public const GARDE_PAGES_MOIS = 6;

    public const GARDE_MOIS = 24;

    public const COOKIE_APPAREIL = 'ferme_appareil';

    /** Routes never logged: login/logout come from the auth events, the rest is background data. */
    public const IGNOREES = [
        'login', 'logout', 'password.request', 'password.email', 'password.reset', 'password.store', 'password.confirm',
        'verification.notice', 'verification.verify', 'verification.send',
        'notifications.recentes', 'notifications.lue', 'notifications.tout-lu', 'notifications.push.abonner', 'notifications.push.desabonner',
        'aide.vu', 'recherche', 'pointage.summary', 'pointage.history', 'pointage.scan-station.data',
        'stock.alerts.unresolved-count', 'stock.products.low-stock', 'stock.products.unit-types', 'technique.irrigation.compteur',
    ];

    /** What each route is, in French: a page, an action or a download. */
    public const LIBELLES = [
        // Accueil, administration
        'dashboard' => 'Accueil',
        'users.index' => 'Utilisateurs',
        'users.store' => "Création d'un compte",
        'users.update' => "Modification d'un compte",
        'users.destroy' => "Suppression d'un compte",
        'users.password.reset' => "Réinitialisation d'un mot de passe",
        'journal.index' => "Journal d'activité",
        'journal.export' => "Export du journal d'activité",
        'profile.edit' => 'Profil',
        'profile.update' => 'Modification de son profil',
        'profile.destroy' => 'Suppression de son compte',
        'password.update' => 'Changement de son mot de passe',
        'aide' => 'Aide',
        'notifications.index' => 'Notifications',
        'notifications.preferences' => 'Réglages des notifications',
        'notifications.test' => 'Notification de test',
        'groupe.index' => 'Vue groupe',
        'groupe.export' => 'Export de la vue groupe',
        'farms.store' => "Création d'une ferme",
        'farms.destroy' => "Suppression d'une ferme",
        'farms.activate' => 'Choix de la ferme',
        'farms.deactivate' => 'Changement de ferme',
        'farms.settings' => 'Paramètres de la ferme',
        'farms.updateSettings' => 'Modification des paramètres de la ferme',
        'farms.mise-en-route' => 'Mise en route',
        'farms.mise-en-route.masquer' => 'Mise en route masquée',
        'farms.mise-en-route.passer' => 'Étape de mise en route passée',
        'farms.blocs.store' => "Ajout d'un bloc",
        'farms.blocs.destroy' => "Suppression d'un bloc",
        'farms.sectors.store' => "Ajout d'un secteur",
        'farms.sectors.destroy' => "Suppression d'un secteur",
        'farms.parcelles.store' => "Ajout d'une parcelle",
        'farms.parcelles.destroy' => "Suppression d'une parcelle",
        'farms.operations.store' => "Ajout d'une opération",
        'farms.operations.update' => "Modification d'une opération",
        'farms.operations.destroy' => "Suppression d'une opération",
        'farms.cultures.store' => "Ajout d'une culture",
        'farms.cultures.update' => "Modification d'une culture",
        'farms.cultures.destroy' => "Suppression d'une culture",
        'farms.varietes.destroy' => "Suppression d'une variété",
        'farms.plantations.store' => "Ajout d'une plantation",
        'farms.plantations.update' => "Modification d'une plantation",
        'farms.plantations.destroy' => "Suppression d'une plantation",
        'enterprises.store' => "Création d'une division",
        'enterprises.update' => "Modification d'une division",
        'enterprises.destroy' => "Suppression d'une division",
        'settings.index' => 'Paramètres',
        'settings.bloc' => "Ajout d'un bloc",
        'settings.bloc.destroy' => "Suppression d'un bloc",
        'settings.operation' => "Ajout d'une opération",
        'settings.operation.destroy' => "Suppression d'une opération",
        'settings.quinzaine' => "Ouverture d'une période",
        'settings.quinzaine.update' => "Modification des dates d'une période",
        'settings.quinzaine.delete' => "Suppression d'une période",
        'settings.quinzaine.close' => "Clôture d'une période",
        'settings.quinzaine.close-periode' => "Clôture d'une période (toutes les divisions)",
        'settings.quinzaine.reopen' => "Réouverture d'une période",
        // Pointage
        'pointage.index' => 'Divisions',
        'pointage.today' => "Aujourd'hui",
        'pointage.quinzaines' => 'Quinzaines',
        'pointage.grid' => 'Grille de pointage',
        'pointage.cell' => "Pointage d'un jour",
        'pointage.cell.bulk' => 'Pointage de plusieurs jours',
        'pointage.presence' => 'Tous présents',
        'pointage.repartition' => 'Répartition des présents',
        'pointage.jour-ferie.store' => "Marquage d'un jour férié",
        'pointage.jour-ferie.destroy' => "Retrait d'un jour férié",
        'pointage.export' => 'Fiche de pointage Excel',
        'pointage.exportAllDivisions' => 'Fiches Excel de toutes les divisions',
        'pointage.exportTransport' => 'Excel transport',
        'pointage.paiementEquipes' => 'Paiement par équipe',
        'pointage.ficheJours' => 'Fiche des jours',
        'pointage.scan-station' => 'Station de scan',
        'pointage.scan-station.token' => "Jeton d'une station de scan",
        'pointage.scan-station.sync' => 'Synchronisation des scans',
        'employees.index' => 'Ouvriers',
        'employees.show' => "Fiche d'un ouvrier",
        'employees.store' => "Ajout d'un ouvrier",
        'employees.update' => "Modification d'un ouvrier",
        'employees.destroy' => "Suppression d'un ouvrier",
        'employees.toggle-active' => "Activation / désactivation d'un ouvrier",
        'employees.contract' => "Contrat d'un ouvrier",
        'employees.photo' => "Photo d'un ouvrier",
        'equipes.index' => 'Équipes',
        'equipes.store' => "Création d'une équipe",
        'equipes.update' => "Modification d'une équipe",
        'equipes.destroy' => "Suppression d'une équipe",
        'equipes.members' => "Membres d'une équipe",
        'badges.index' => 'Badges',
        'badges.print' => 'Impression des badges',
        'payroll.history' => 'Historique de paie',
        'payroll.history.export' => "Export de l'historique de paie",
        'payroll.payslip' => 'Bulletin de paie',
        'payroll.general-payslip' => 'État global de paie',
        'harvests.index' => 'Récoltes',
        'harvests.store' => "Saisie d'une récolte",
        'harvests.bulkWeigh' => 'Pesée des récoltes',
        'harvests.destroy' => "Suppression d'une récolte",
        'analytics.index' => 'Analyses',
        'analytics.export' => 'Export des analyses',
        'analytics.charges' => 'Charges de la ferme',
        'analytics.charges.export' => 'Export des charges de la ferme',
        'transport.grid' => 'Grille transport',
        'transport.absence.set' => "Absence d'un véhicule",
        'transport.summary.index' => 'Transport',
        'transport.companies.index' => 'Sociétés de transport',
        'transport.companies.store' => "Ajout d'une société de transport",
        'transport.companies.update' => "Modification d'une société de transport",
        'transport.companies.destroy' => "Suppression d'une société de transport",
        'transport.locations.index' => 'Lieux de résidence',
        'transport.locations.store' => "Ajout d'un lieu",
        'transport.locations.update' => "Modification d'un lieu",
        'transport.locations.destroy' => "Suppression d'un lieu",
        'transport.vehicles.index' => 'Véhicules de transport',
        'transport.vehicles.store' => "Ajout d'un véhicule de transport",
        'transport.vehicles.update' => "Modification d'un véhicule de transport",
        'transport.vehicles.destroy' => "Suppression d'un véhicule de transport",
        'transport.employees.residence' => "Résidence d'un ouvrier",
        // Stock
        'stock.dashboard' => 'Tableau de bord du stock',
        'stock.alerts.index' => 'Alertes de stock',
        'stock.alerts.resolve' => 'Alerte de stock résolue',
        'stock.categories.store' => "Ajout d'une catégorie",
        'stock.categories.update' => "Modification d'une catégorie",
        'stock.categories.destroy' => "Suppression d'une catégorie",
        'stock.equipment-types.store' => "Ajout d'un type de matériel",
        'stock.equipment-types.update' => "Modification d'un type de matériel",
        'stock.equipment-types.destroy' => "Suppression d'un type de matériel",
        'stock.exit-types.store' => "Ajout d'un type de sortie",
        'stock.exit-types.update' => "Modification d'un type de sortie",
        'stock.exit-types.destroy' => "Suppression d'un type de sortie",
        'stock.vehicle-types.store' => "Ajout d'un type de véhicule",
        'stock.vehicle-types.update' => "Modification d'un type de véhicule",
        'stock.vehicle-types.destroy' => "Suppression d'un type de véhicule",
        'stock.fuel-transactions.index' => 'Carburant',
        'stock.fuel-transactions.show' => "Détail d'un plein",
        'stock.fuel-transactions.destroy' => "Suppression d'un plein",
        'stock.inventory.index' => 'Inventaire',
        'stock.inventory.show' => "Stock d'un produit",
        'stock.inventory.comptage' => 'Comptage',
        'stock.inventory.comptage.store' => "Saisie d'un comptage",
        'stock.inventory.comptage.pdf' => 'Feuille de comptage PDF',
        'stock.inventory.count' => "Comptage d'un produit",
        'stock.inventory.export-excel' => "Export Excel de l'inventaire",
        'stock.inventory.export-pdf' => "Export PDF de l'inventaire",
        'stock.inventory.export-movements-excel' => "Export Excel des mouvements d'un produit",
        'stock.inventory.export-movements-pdf' => "Export PDF des mouvements d'un produit",
        'stock.manual-entries.index' => 'Sorties',
        'stock.manual-entries.show' => "Détail d'une sortie",
        'stock.manual-entries.edit' => "Modification d'une sortie (formulaire)",
        'stock.manual-entries.store' => "Saisie d'une sortie",
        'stock.manual-entries.update' => "Modification d'une sortie",
        'stock.manual-entries.destroy' => "Suppression d'une sortie",
        'stock.movements.index' => 'Mouvements',
        'stock.movements.in' => "Saisie d'une réception",
        'stock.movements.annuler' => "Annulation d'une réception",
        'stock.products.index' => 'Produits',
        'stock.products.show' => "Fiche d'un produit",
        'stock.products.store' => "Ajout d'un produit",
        'stock.products.update' => "Modification d'un produit",
        'stock.products.destroy' => "Suppression d'un produit",
        'stock.products.toggle-active' => "Activation / désactivation d'un produit",
        'stock.reports.index' => 'Rapports de stock',
        'stock.reports.consumption-by-operation' => 'Rapport : consommation par opération',
        'stock.reports.cost-per-hectare' => 'Rapport : coût par hectare',
        'stock.reports.cost-per-vehicle' => 'Rapport : coût par véhicule',
        'stock.reports.inventory-value' => "Rapport : valeur de l'inventaire",
        'stock.reports.movement-history' => 'Rapport : historique des mouvements',
        'stock.reports.stock-turnover' => 'Rapport : rotation du stock',
        'stock.reports.suivi-engrais' => 'Suivi des engrais',
        'stock.reports.suivi-engrais.export' => 'Export du suivi des engrais',
        'stock.vehicle-usage.index' => 'Utilisation du matériel',
        'stock.vehicle-usage.cell' => "Saisie de l'utilisation du matériel",
        'stock.vehicles.index' => 'Matériel',
        'stock.vehicles.show' => "Fiche d'un matériel",
        'stock.vehicles.store' => "Ajout d'un matériel",
        'stock.vehicles.update' => "Modification d'un matériel",
        'stock.vehicles.destroy' => "Suppression d'un matériel",
        'stock.vehicles.toggle-active' => "Activation / désactivation d'un matériel",
        'stock.vehicles.maintenance-logs.store' => "Ajout d'un entretien",
        'stock.vehicles.maintenance-logs.update' => "Modification d'un entretien",
        'stock.vehicles.maintenance-logs.destroy' => "Suppression d'un entretien",
        // Technique
        'technique.traitements.index' => 'Ordres de traitement',
        'technique.traitements.store' => "Création d'un ordre de traitement",
        'technique.traitements.update' => "Modification d'un ordre de traitement",
        'technique.traitements.annuler' => "Annulation d'un ordre de traitement",
        'technique.traitements.executer' => "Exécution d'un ordre de traitement",
        'technique.traitements.annuler-execution' => "Annulation de l'exécution d'un ordre",
        'technique.traitements.pdf' => "PDF d'un ordre de traitement",
        'technique.traitements.registre' => 'Registre des traitements',
        'technique.irrigation.index' => 'Irrigation',
        'technique.irrigation.store' => "Saisie d'une feuille d'irrigation",
        'technique.irrigation.update' => "Modification d'une feuille d'irrigation",
        'technique.irrigation.destroy' => "Suppression d'une feuille d'irrigation",
        'technique.irrigation.rapport' => "Rapport d'irrigation",
        'technique.irrigation.export' => "Export de l'irrigation",
        // Achats
        'achats.factures.index' => 'Factures',
        'achats.factures.store' => "Saisie d'une facture",
        'achats.factures.update' => "Modification d'une facture",
        'achats.factures.destroy' => "Suppression d'une facture",
        'achats.factures.statut' => "Statut d'une facture",
        'achats.factures.document' => "Document d'une facture",
        'achats.factures.export' => 'Export des factures',
        'achats.fournisseurs.index' => 'Fournisseurs',
        'achats.fournisseurs.show' => "Fiche d'un fournisseur",
        'achats.fournisseurs.store' => "Ajout d'un fournisseur",
        'achats.fournisseurs.update' => "Modification d'un fournisseur",
        'achats.fournisseurs.destroy' => "Suppression d'un fournisseur",
        'achats.main-oeuvre.index' => "Main-d'œuvre & pointage",
        'achats.main-oeuvre.export' => "Export de la main-d'œuvre",
        'achats.contrats.store' => "Ajout d'un contrat de main-d'œuvre",
        'achats.contrats.update' => "Modification d'un contrat de main-d'œuvre",
        'achats.contrats.destroy' => "Suppression d'un contrat de main-d'œuvre",
    ];

    /** A route parameter that is an id (not bound to a model) and the model it names. */
    private const PARAMETRES = [
        'quinzaine' => \App\Models\Quinzaine::class,
        'employee' => \App\Models\Employee::class,
        'farm' => \App\Models\Farm::class,
    ];

    /** Query keys that say what a page showed (never a search). */
    private const FILTRES = ['periode', 'mois', 'quinzaine', 'campagne', 'annee', 'from', 'to', 'du', 'au', 'date', 'jour', 'mode', 'equipe', 'enterprise_id', 'bloc_id', 'statut', 'type'];

    /** Called once the response is sent (JournaliserActivite::terminate). */
    public function requete(Request $request, Response $response): void
    {
        $user = $request->user();
        $route = $request->route();
        $nom = $route?->getName();
        if (! $user || ! $nom || in_array($nom, self::IGNOREES, true) || $response->getStatusCode() === 409) {
            return;
        }

        $statut = $response->getStatusCode();
        $telechargement = $this->estTelechargement($response);
        if ($request->isMethod('GET') && ! $telechargement) {
            // A page: a first load or an Inertia visit, not a partial reload, JSON or a redirect.
            $page = $statut === 200 && ($request->header('X-Inertia') ? ! $request->header('X-Inertia-Partial-Data') : str_contains((string) $response->headers->get('Content-Type'), 'text/html'));
            if (! $page && $statut !== 403) {
                return;
            }
        }

        $type = $telechargement ? 'telechargement' : ($request->isMethod('GET') ? 'page' : 'action');
        $resultat = $this->resultat($request, $statut);
        [$cibles, $cible] = $this->cibles($route->parameters());
        $details = $request->isMethod('GET') ? $this->filtres($request) : [];
        $libelle = collect([self::LIBELLES[$nom] ?? $nom, ...$cibles, ...$details])->filter()->implode(' · ');
        if ($nom === 'employees.photo') {
            $libelle = ($route->parameter('kind') === 'cin' ? 'Photo de la carte nationale' : 'Photo du badge').' · '.implode(' · ', $cibles);
        }

        $heure = (int) now()->format('G');
        $alerte = $resultat === 'interdit'
            || ($telechargement && ($heure < self::HEURE_DEBUT || $heure >= self::HEURE_FIN));

        $this->ecrire([
            'user_id' => $user->id,
            'farm_id' => $this->fermeDe($user),
            'type' => $type,
            'evenement' => $nom,
            'libelle' => Str::limit($libelle, 250),
            'cible_type' => $cible ? class_basename($cible) : null,
            'cible_id' => $cible?->getKey(),
            'methode' => $request->method(),
            'chemin' => Str::limit('/'.ltrim($request->path(), '/'), 250, ''),
            'statut' => $statut,
            'resultat' => $resultat,
            'alerte' => $alerte,
        ], $request);
    }

    /** A login, a failed one, a lockout or a logout (JournaliserConnexion). */
    public function connexion(string $evenement, ?User $user, Request $request, ?string $email = null): void
    {
        $libelles = [
            'login' => 'Connexion', 'reconnexion' => 'Reconnexion automatique (se souvenir de moi)',
            'logout' => 'Déconnexion', 'echec' => 'Échec de connexion', 'verrouille' => 'Compte bloqué : trop de tentatives',
        ];
        $appareil = $this->appareilId($request, $evenement === 'login' || $evenement === 'reconnexion');
        $alerte = $evenement === 'verrouille';
        $nouvelAppareil = false;
        if ($user && in_array($evenement, ['login', 'reconnexion'], true)) {
            // A first login since the log started isn't a "new device": every account would ring.
            $dejaVu = JournalActivite::where('user_id', $user->id)->where('type', 'connexion')->whereIn('evenement', ['login', 'reconnexion']);
            $nouvelAppareil = (clone $dejaVu)->exists() && ! (clone $dejaVu)->where('appareil_id', $appareil)->exists();
            $alerte = $nouvelAppareil;
        }

        $ligne = $this->ecrire([
            'user_id' => $user?->id,
            'farm_id' => $user ? $this->fermeDe($user) : null,
            'type' => 'connexion',
            'evenement' => $evenement,
            'libelle' => $libelles[$evenement].($nouvelAppareil ? ' · nouvel appareil' : ''),
            'email' => $email ? Str::limit(mb_strtolower($email), 190, '') : null,
            'methode' => $request->method(),
            'chemin' => '/'.ltrim($request->path(), '/'),
            'resultat' => in_array($evenement, ['echec', 'verrouille'], true) ? 'refuse' : 'ok',
            'alerte' => $alerte,
            'appareil_id' => $appareil,
        ], $request);

        if (! $ligne) {
            return;
        }
        if ($nouvelAppareil) {
            NotificationService::envoyer('securite_comptes', $this->superAdmins($user->id), null,
                "Connexion depuis un nouvel appareil : {$user->name}", "{$ligne->appareil} · {$ligne->ip}", route('journal.index', ['user_id' => $user->id], false),
                "appareil:{$user->id}:{$appareil}");
        }
        if ($evenement === 'echec' && $email) {
            $echecs = JournalActivite::where('evenement', 'echec')->where('email', mb_strtolower($email))
                ->where('created_at', '>=', now()->subMinutes(self::ECHECS_MINUTES))->count();
            if ($echecs >= self::ECHECS_ALERTE) {
                $ligne->update(['alerte' => true]);
                NotificationService::envoyer('securite_comptes', $this->superAdmins(), null,
                    "{$echecs} échecs de connexion en ".self::ECHECS_MINUTES.' min', mb_strtolower($email)." · {$ligne->ip}", route('journal.index', ['type' => 'connexion'], false),
                    'echecs:'.mb_strtolower($email).':'.now()->format('Y-m-d H'));
            }
        }
    }

    /** Page views kept GARDE_PAGES_MOIS months, everything else GARDE_MOIS. */
    public function purger(): int
    {
        return JournalActivite::where('type', 'page')->where('created_at', '<', now()->subMonths(self::GARDE_PAGES_MOIS))->delete()
            + JournalActivite::where('created_at', '<', now()->subMonths(self::GARDE_MOIS))->delete();
    }

    /** "Android · Chrome", "Windows · Edge"… from the browser's user agent. */
    public static function appareil(?string $agent): string
    {
        $agent = (string) $agent;
        $systeme = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone', str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android', str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'Mac', str_contains($agent, 'Linux') => 'Linux',
            default => 'Appareil inconnu',
        };
        $navigateur = match (true) {
            str_contains($agent, 'Edg/') => 'Edge', str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet', str_contains($agent, 'Firefox') || str_contains($agent, 'FxiOS') => 'Firefox',
            str_contains($agent, 'Chrome') || str_contains($agent, 'CriOS') => 'Chrome', str_contains($agent, 'Safari') => 'Safari',
            default => null,
        };

        return $navigateur ? "{$systeme} · {$navigateur}" : $systeme;
    }

    private function ecrire(array $ligne, Request $request): ?JournalActivite
    {
        try {
            return JournalActivite::create($ligne + [
                'ip' => $request->ip(),
                'appareil' => self::appareil($request->userAgent()),
                'appareil_id' => $ligne['appareil_id'] ?? $this->appareilId($request, false),
            ]);
        } catch (\Throwable $e) {
            // The log never breaks what the user was doing.
            report($e);

            return null;
        }
    }

    /**
     * The browser's own id, kept in a long-lived cookie set at login: how a "new device" is told
     * from a known one (a user agent alone reads the same on every Android phone).
     */
    private function appareilId(Request $request, bool $creer): ?string
    {
        $id = $request->cookie(self::COOKIE_APPAREIL);
        if (! $id && $creer) {
            $id = Str::random(32);
            Cookie::queue(Cookie::forever(self::COOKIE_APPAREIL, $id, null, null, null, true));
        }

        return $id ? substr(hash('sha256', $id), 0, 16) : null;
    }

    private function fermeDe(User $user): ?int
    {
        return $user->choisitSaFerme() ? (session('active_farm_id') ? (int) session('active_farm_id') : null) : $user->farm_id;
    }

    private function superAdmins(?int $sauf = null)
    {
        return User::where('role', 'super_admin')->when($sauf, fn ($q) => $q->where('id', '!=', $sauf))->get();
    }

    private function estTelechargement(Response $response): bool
    {
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return true;
        }
        $type = (string) $response->headers->get('Content-Type');

        return str_contains((string) $response->headers->get('Content-Disposition'), 'attachment')
            || str_contains($type, 'application/pdf') || str_contains($type, 'spreadsheet') || str_starts_with($type, 'image/');
    }

    private function resultat(Request $request, int $statut): string
    {
        if ($statut === 403) {
            return 'interdit';
        }
        if ($statut >= 500) {
            return 'erreur';
        }
        if ($statut === 422 || $statut === 419) {
            return 'refuse';
        }
        if ($request->hasSession()) {
            $erreur = $request->session()->get('error');
            if ($erreur && str_starts_with((string) $erreur, 'Accès')) {
                return 'interdit';
            }
            if ($erreur || ($request->session()->get('errors')?->any())) {
                return 'refuse';
            }
        }

        return 'ok';
    }

    /** The names of what the route is about ("BEJTIT ABDELLAH", "16–31/12/2026 · PERSEALAND"), and its first model. */
    private function cibles(array $parametres): array
    {
        $noms = [];
        $premier = null;
        foreach ($parametres as $cle => $valeur) {
            if (! $valeur instanceof Model && isset(self::PARAMETRES[$cle]) && ctype_digit((string) $valeur)) {
                $valeur = (self::PARAMETRES[$cle])::find((int) $valeur);
            }
            if ($valeur instanceof Model) {
                $premier ??= $valeur;
                $noms[] = $this->nommer($valeur);
            }
        }

        return [$noms, $premier];
    }

    private function nommer(Model $m): string
    {
        if ($m instanceof \App\Models\Quinzaine) {
            return trim(($m->label ?: $m->start_date?->format('d/m').' – '.$m->end_date?->format('d/m/Y')).' · '.($m->enterprise?->name ?? ''), ' ·');
        }
        if ($m instanceof \App\Models\Facture) {
            return 'facture '.$m->numero;
        }
        foreach (['full_name', 'numero', 'name', 'label', 'code', 'plate_number'] as $champ) {
            if (filled($m->getAttribute($champ))) {
                return (string) $m->getAttribute($champ);
            }
        }

        return class_basename($m).' #'.$m->getKey();
    }

    private function filtres(Request $request): array
    {
        $details = [];
        foreach (self::FILTRES as $cle) {
            $valeur = $request->query($cle);
            if (! is_string($valeur) || $valeur === '') {
                continue;
            }
            if ($cle === 'enterprise_id' && ctype_digit($valeur)) {
                $valeur = \App\Models\Enterprise::whereKey((int) $valeur)->value('name') ?? $valeur;
                $cle = 'division';
            }
            if ($cle === 'bloc_id' && ctype_digit($valeur)) {
                $valeur = \App\Models\Bloc::whereKey((int) $valeur)->value('name') ?? $valeur;
                $cle = 'bloc';
            }
            $details[] = $cle.' '.Str::limit($valeur, 30, '');
        }

        return $details;
    }
}
