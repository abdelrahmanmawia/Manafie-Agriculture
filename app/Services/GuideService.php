<?php

namespace App\Services;

use App\Models\User;

/**
 * The in-app guide ("Aide", Aide/Index.jsx) and the first-login "Bienvenue" card, built from the
 * account's level on each domain (User::acces()): an account only gets the sections of the
 * domains it can open, and the steps that write only where it has saisie. A step's link is given
 * only when the account can open that page (farm-wide pages are not for a division-locked user).
 *
 * Any new feature an account uses day to day belongs here too.
 */
class GuideService
{
    /** The domains in the order the guide shows them. */
    public const DOMAINES = [
        'pointage' => 'Pointage',
        'stock' => 'Stock',
        'technique' => 'Technique',
        'irrigation' => 'Irrigation',
        'achats' => 'Achats',
    ];

    /** Who an account with saisie on a domain is, for the farm. */
    private const ROLES = [
        'pointage' => 'Pointeur',
        'stock' => 'Magasinier',
        'technique' => 'Technicien',
        'irrigation' => 'Irrigateur',
        'achats' => "Responsable d'achat",
    ];

    /** The account's level on each domain, for the "Votre compte" card. */
    public function niveaux(User $user): array
    {
        $out = [];
        foreach (self::DOMAINES as $domaine => $label) {
            $out[] = ['domaine' => $domaine, 'label' => $label, 'niveau' => $user->acces($domaine)];
        }

        return $out;
    }

    /** "Pointeur · Magasinier", "Administrateur", or "Consultation" for an account that only reads. */
    public function roleLabel(User $user): string
    {
        if ($user->role === 'super_admin') {
            return 'Administrateur';
        }
        if ($user->role === 'direction') {
            return 'Direction du groupe (consultation)';
        }
        $roles = [];
        foreach (self::ROLES as $domaine => $role) {
            if ($user->peutSaisir($domaine)) {
                $roles[] = $role;
            }
        }
        if ($roles) {
            return implode(' · ', $roles);
        }

        return $user->role === 'farm_manager' ? 'Responsable (consultation)' : 'Consultation';
    }

    /**
     * The guide's sections for this account. Each: id, titre, domaine, niveau, resume, peut[],
     * nePeutPas[], etapes[] (texte + optional lien {route, params, label}), regles[].
     */
    public function sections(User $user, ?int $farmId = null): array
    {
        $sections = [];
        $verrou = $user->enterprise_id !== null;

        if ($user->role === 'super_admin') {
            $sections[] = $this->admin($farmId);
        }
        if ($user->role === 'direction') {
            $sections[] = $this->direction();
        }
        if ($user->peutConsulter('pointage')) {
            $sections[] = $user->peutSaisir('pointage') ? $this->pointageSaisie($verrou) : $this->pointageConsultation($user, $verrou);
        }
        if ($user->peutConsulter('stock')) {
            $sections[] = $user->peutSaisir('stock') ? $this->stockSaisie($user) : $this->stockConsultation();
        }
        if ($user->peutConsulter('technique')) {
            $sections[] = $user->peutSaisir('technique') ? $this->techniqueSaisie() : $this->techniqueConsultation();
        }
        // The technicien's section already covers the irrigation sheets.
        if ($user->peutConsulter('irrigation') && ! $user->peutSaisir('technique')) {
            $sections[] = $user->peutSaisir('irrigation') ? $this->irrigationSaisie() : $this->irrigationConsultation();
        }
        if ($user->peutConsulter('achats') && ! $verrou) {
            $sections[] = $user->peutSaisir('achats') ? $this->achatsSaisie() : $this->achatsConsultation();
        }

        return $sections;
    }

    /**
     * The app on a phone and its notifications (NotificationService): the same for every account,
     * with what this one receives.
     */
    public function application(User $user): array
    {
        $types = collect(NotificationService::typesPour($user));

        return [
            'etapes' => [
                ['texte' => 'Pour trouver vite un ouvrier (nom, CIN), une quinzaine (« décembre », « 15/12 »), un produit, un véhicule, un fournisseur, une facture (son numéro ou sa désignation), un ordre (« OT-12 ») ou une page : la loupe en haut, ou Ctrl+K sur un ordinateur. Elle ne montre que ce que votre compte peut ouvrir.'],
                ['texte' => 'Sur un ordinateur, la touche N ouvre le bouton « Nouveau » de la page (Nouvelle sortie, Nouvelle facture, Nouveau produit…, marqué d\'un petit N), « / » la recherche et Échap ferme une fenêtre.'],
                ['texte' => 'Dans l\'application installée sur le téléphone, tirez la page vers le bas depuis le haut pour l\'actualiser, ou touchez « Actualiser la page » en bas du menu.'],
                ['texte' => 'Installez l\'application : sur Android ou un ordinateur, « Installer l\'application » sur la page Notifications ; sur iPhone, dans Safari, Partager puis « Sur l\'écran d\'accueil ».', 'lien' => ['route' => 'notifications.index', 'params' => null, 'label' => 'Notifications']],
                ['texte' => 'Sur chaque téléphone, touchez « Activer les notifications » et acceptez : elles arrivent même application fermée. « Envoyer une notification de test » vérifie qu\'elles passent.'],
                ['texte' => 'La cloche en haut garde toutes vos notifications ; une notification ouvre la page qu\'elle concerne. Sur la page Notifications, décochez ce que vous ne voulez pas sur le téléphone.'],
            ],
            'recoit' => $types->map(fn ($t) => $t['label'].($t['heure'] ? ' (chaque jour à '.str_replace(':', 'h', $t['heure']).')' : ' (dès que ça arrive)'))->all(),
        ];
    }

    /**
     * The first-login card: who the account is, what it can open, and its first steps (those of
     * the first domain it writes in, else the first it reads). Null once the card was closed.
     */
    public function bienvenue(User $user, ?int $farmId = null): ?array
    {
        if ($user->guide_vu_at !== null) {
            return null;
        }
        $sections = $this->sections($user, $farmId);
        $principale = collect($sections)->firstWhere('niveau', 'saisie') ?? ($sections[0] ?? null);

        return [
            'role' => $this->roleLabel($user),
            'niveaux' => array_values(array_filter($this->niveaux($user), fn ($n) => $n['niveau'] !== 'aucun')),
            'section' => $principale ? $principale['titre'] : null,
            'etapes' => $principale ? array_slice($principale['etapes'], 0, 4) : [],
        ];
    }

    private function etape(string $texte, ?string $route = null, ?string $label = null, $params = null): array
    {
        return ['texte' => $texte, 'lien' => $route ? ['route' => $route, 'params' => $params, 'label' => $label ?? 'Ouvrir'] : null];
    }

    /** The group's management: its farms side by side, each opened read only. */
    private function direction(): array
    {
        return [
            'id' => 'groupe', 'titre' => 'Direction du groupe', 'domaine' => 'admin', 'niveau' => 'consultation',
            'resume' => 'Vous suivez les fermes du groupe qui vous sont ouvertes, sans rien y modifier.',
            'peut' => [
                "Comparer les fermes sur une période : présents du jour, charges et charges à l'hectare, récolte et ventes, stock, factures non payées.",
                'Ouvrir une ferme et y lire toutes ses pages, et en exporter les fichiers Excel et PDF.',
                'Passer d\'une ferme à l\'autre avec « Changer de ferme ».',
            ],
            'nePeutPas' => [
                'Saisir, modifier ou supprimer quoi que ce soit : chaque ferme est tenue par ses propres comptes.',
                "Ouvrir une ferme qui ne vous est pas ouverte (l'administrateur choisit vos fermes).",
            ],
            'etapes' => [
                $this->etape("Ouvrez « Vue groupe » : une ligne par ferme et le total du groupe, comparés à la période d'avant. Choisissez le mois, la quinzaine, la campagne ou deux dates.", 'groupe.index', 'Vue groupe'),
                $this->etape('Cliquez une ferme pour l\'ouvrir : son accueil, puis ses pages dans le menu, toutes en consultation.'),
                $this->etape('« Exporter en Excel » sur Vue groupe donne le même tableau à partager.', 'groupe.index', 'Vue groupe'),
            ],
            'regles' => [
                "Les charges sont celles de « Charges de la ferme », sans les investissements ; à l'hectare, elles comparent une grande ferme à une petite.",
                "Une ferme qui ne tient pas encore son stock ou ses factures dans l'application a ces colonnes vides : ce n'est pas zéro.",
            ],
        ];
    }

    private function admin(?int $farmId): array
    {
        return [
            'id' => 'admin', 'titre' => 'Administration', 'domaine' => 'admin', 'niveau' => 'saisie',
            'resume' => "Vous gérez les comptes et les fermes. Vous travaillez toujours dans une ferme à la fois : activez-la d'abord depuis l'accueil.",
            'peut' => [
                'Créer, modifier et désactiver les comptes, réinitialiser un mot de passe.',
                'Donner à chaque compte son niveau sur chaque domaine : aucun, consultation (voir et exporter) ou saisie (tout).',
                'Verrouiller un compte sur une division : il ne voit que ses quinzaines et ses ouvriers.',
                'Rouvrir une période clôturée.',
                "Voir dans le journal d'activité qui s'est connecté, ce qu'il a ouvert, modifié et téléchargé.",
            ],
            'nePeutPas' => [],
            'etapes' => array_values(array_filter([
                $this->etape('Activez la ferme sur laquelle vous voulez travailler (« Changer de Ferme » dans le menu de votre nom pour en changer).', 'dashboard', "Aller à l'accueil"),
                $this->etape("Une nouvelle ferme se crée depuis l'accueil (sans ferme active) en reprenant les réglages d'une autre : opérations, cultures, catégories et catalogue. Sa « Mise en route » dit ensuite ce qu'il lui manque, étape par étape.", 'dashboard', "Aller à l'accueil"),
                $this->etape('Créez un compte par personne : nom, e-mail, ferme, division si besoin, puis son niveau sur Pointage, Stock, Technique, Irrigation et Achats. Le pointeur a la saisie sur Pointage, le magasinier sur Stock, le responsable seulement la consultation.', 'users.index', 'Utilisateurs'),
                $this->etape('La direction du groupe a un compte « Direction » : toutes les fermes ou celles cochées, en consultation seulement. « Vue groupe » met les fermes côte à côte.', 'groupe.index', 'Vue groupe'),
                $this->etape('Donnez le mot de passe à la personne de vive voix et demandez-lui de le changer dans son profil.', 'profile.edit', 'Profil'),
                $this->etape("Le journal d'activité montre chaque connexion (appareil, IP), chaque page ouverte, chaque modification et chaque téléchargement, compte par compte. Les alertes sont en rouge : accès interdit, échecs de connexion répétés, nouvel appareil, téléchargement de nuit ; les deux premières arrivent aussi en notification.", 'journal.index', "Journal d'activité"),
                $farmId ? $this->etape('Structure de la ferme : blocs, secteurs, ce qui y est planté, cultures, opérations, divisions et début de campagne.', 'farms.settings', 'Paramètres Système', $farmId) : null,
            ])),
            'regles' => [
                "Un compte n'a que ce qu'il lui faut : la consultation suffit à qui suit la ferme sans la tenir.",
                'Une sauvegarde de la base est faite chaque jour ; faites-en une avant toute correction importante.',
            ],
        ];
    }

    private function pointageSaisie(bool $verrou): array
    {
        $etapes = [
            $this->etape("Chaque matin, ouvrez « Aujourd'hui » : chaque équipe avec son effectif, ses présents et ses jours « à préciser ». Cliquez une équipe pour ouvrir sa grille.", 'pointage.today', "Aujourd'hui"),
            $this->etape("Dans la grille de l'équipe, « ✓ Présents » sur la colonne du jour marque toute l'équipe présente ; retirez ensuite les absents (cliquez la case → « Marquer absent »)."),
            $this->etape("Donnez à chacun son opération et son bloc : case par case, ou « ≡ Répartir » sur le jour avec les effectifs par bloc et par opération. Une opération s'enregistre toujours avec son bloc. Sur le téléphone (Mode Terrain), tapez une partie de son nom ou de son abréviation pour la trouver."),
            $this->etape('Les heures supplémentaires se saisissent dans la case du jour ; un jour férié se marque depuis l\'en-tête du jour (toutes les divisions à la fois).'),
            $this->etape("En fin de quinzaine, sur « Quinzaines », vérifiez qu'il ne reste aucun jour « à préciser », puis clôturez la période.", 'pointage.quinzaines', 'Quinzaines'),
            $this->etape('Téléchargez les fichiers de la période : la fiche Excel de chaque division, « Paiement par équipe », « Fiche des jours »'.($verrou ? '.' : ' et « Excel transport ».'), 'pointage.quinzaines', 'Quinzaines'),
            $this->etape('Ouvrez la période suivante avec « + Ouvrir une Période » (plusieurs divisions à la fois).', 'pointage.quinzaines', 'Quinzaines'),
            $this->etape("Un nouvel ouvrier s'ajoute dans « Employés » (CIN, RIB de 24 chiffres, division) puis dans son équipe.", 'employees.index', 'Employés'),
            $this->etape("Sur la fiche d'un ouvrier, notez l'état de sa carte nationale (conforme, à refaire, pas de carte) : « Employés » liste les cartes à refaire et les ouvriers sans carte, et l'Accueil les rappelle.", 'employees.index', 'Employés'),
            $this->etape('Les équipes (chef, membres, véhicule de transport) se gèrent dans « Équipes ».', 'equipes.index', 'Équipes'),
            $this->etape("Les cultures de la ferme (avocat, banane, légumes…) et ce qui est planté dans chaque secteur se saisissent dans Paramètres (onglets Cultures et Structure). Une récolte choisit sa culture, sa variété, et si elle est vendue ou non. Une opération faite pour une seule culture (Récolte banane, Jardin…) porte cette culture dans l'onglet Opérations.", 'harvests.index', 'Récoltes'),
        ];
        if (! $verrou) {
            $etapes[] = $this->etape("Le transport se calcule seul depuis la présence. N'indiquez que les jours où un véhicule n'est pas venu, dans la grille transport.", 'transport.summary.index', 'Transport');
        }

        return [
            'id' => 'pointage', 'titre' => 'Pointage', 'domaine' => 'pointage', 'niveau' => 'saisie',
            'resume' => 'Vous tenez le pointage : la présence de chaque jour, les opérations, les périodes et les fichiers de paie.'.($verrou ? ' Votre compte ne voit que votre division.' : ''),
            'peut' => [
                'Pointer la présence et les opérations, les H.S et les jours fériés.',
                'Ouvrir, modifier et clôturer les périodes, exporter les fiches et les fichiers de paie.',
                'Gérer les ouvriers, les équipes, le transport et les badges.',
            ],
            'nePeutPas' => [
                'Modifier une période clôturée (seul un administrateur peut la rouvrir).',
            ],
            'etapes' => $etapes,
            'regles' => [
                "Un ouvrier n'est présent que dans une seule division par jour : l'application refuse le double.",
                'Une période ne se clôture pas tant qu\'il reste des jours « à préciser ».',
                'Une période clôturée ne bouge plus : vérifiez tout avant de clôturer.',
                'Chaque modification est gardée : la fenêtre du jour montre qui a changé quoi et quand.',
            ],
        ];
    }

    private function pointageConsultation(User $user, bool $verrou): array
    {
        return [
            'id' => 'pointage', 'titre' => 'Pointage', 'domaine' => 'pointage', 'niveau' => 'consultation',
            'resume' => 'Vous suivez le pointage sans le modifier : présence, périodes, coûts et paie.',
            'peut' => [
                'Voir la présence du jour, les grilles, les périodes et leur coût pour la ferme.',
                "Voir les analyses et l'historique de paie, et exporter les fichiers Excel.",
            ],
            'nePeutPas' => [
                'Modifier la présence, les opérations, les ouvriers ou les périodes : demandez au pointeur.',
            ],
            'etapes' => array_values(array_filter([
                $this->etape("L'accueil résume la journée et liste ce qui demande attention (« À surveiller ») : chaque ligne ouvre sa liste.", 'dashboard', 'Accueil'),
                $this->etape("« Aujourd'hui » montre chaque équipe : présents et jours encore « à préciser ».", 'pointage.today', "Aujourd'hui"),
                $this->etape('« Quinzaines » donne chaque période, division par division, et son coût pour la ferme.', 'pointage.quinzaines', 'Quinzaines'),
                $this->etape('« Analyses » compare les périodes, les opérations et les blocs.', 'analytics.index', 'Analyses'),
                $this->etape('« Historique de paie » donne le net de chaque ouvrier par période.', 'payroll.history', 'Historique de paie'),
                ! $verrou && $user->peutConsulter('stock') ? $this->etape('« Charges de la ferme » réunit toutes les charges, bloc par bloc et culture par culture.', 'analytics.charges', 'Charges de la ferme') : null,
            ])),
            'regles' => [
                "Un montant d'une période non clôturée peut encore changer.",
            ],
        ];
    }

    private function stockSaisie(User $user): array
    {
        return [
            'id' => 'stock', 'titre' => 'Stock', 'domaine' => 'stock', 'niveau' => 'saisie',
            'resume' => 'Vous tenez le magasin : ce qui arrive, ce qui sort, le carburant et les comptages.',
            'peut' => [
                'Enregistrer les réceptions, les sorties, les pleins de carburant et les comptages.',
                'Exécuter les ordres de traitement du technicien.',
                'Gérer les produits, les véhicules et le matériel.',
            ],
            'nePeutPas' => [
                "Modifier une réception : on l'annule (avec un motif) et on la ressaisit.",
            ],
            'etapes' => [
                $this->etape('Le tableau de bord montre le stock faible (« À commander »), les sorties du mois, les pleins à vérifier et le matériel en panne.', 'stock.dashboard', 'Tableau de bord'),
                $this->etape($user->voitPrix()
                    ? 'Une livraison arrive : « Mouvements » → « Nouvelle Réception » (produit, quantité, prix, fournisseur).'
                    : 'Une livraison arrive : « Mouvements » → « Nouvelle Réception » (produit, quantité, fournisseur, n° du bon de livraison). Le prix vient de la facture, saisie par le responsable d\'achat.', 'stock.movements.index', 'Mouvements'),
                $this->etape('Quelque chose sort du magasin : « Sorties de Stock », plusieurs produits à la fois, avec la personne et la destination (bloc).', 'stock.manual-entries.index', 'Sorties de Stock'),
                $this->etape("Le carburant sort comme le plein d'un véhicule : choisissez le véhicule et relevez son compteur à chaque plein.", 'stock.fuel-transactions.index', 'Carburant'),
                $this->etape('Un ordre de traitement est à servir : exécutez-le avec les quantités réellement utilisées.', 'technique.traitements.index', $user->peutConsulter('technique') ? 'Ordres de traitement' : 'Traitements à servir'),
                $this->etape('Pour un comptage, imprimez la feuille depuis « Inventaire » → « Comptage », comptez, puis saisissez les quantités à la date du comptage.', 'stock.inventory.comptage', 'Comptage'),
            ],
            'regles' => [
                "Une réception ne s'annule que tant que rien n'en est sorti.",
                "Les sorties d'un ordre de traitement ne se touchent que par « Annuler l'exécution ».",
                "Un produit n'est « faible » que s'il a un stock minimum : fixez-le sur la fiche produit.",
                "Un engrais compte dans les unités fertilisantes (N, P₂O₅, K₂O…) une fois sa composition saisie sur sa fiche (et sa densité s'il est en litres).",
                'Un plein sans relevé du compteur fausse la consommation du véhicule.',
            ],
        ];
    }

    private function stockConsultation(): array
    {
        return [
            'id' => 'stock', 'titre' => 'Stock', 'domaine' => 'stock', 'niveau' => 'consultation',
            'resume' => 'Vous suivez le magasin sans le modifier.',
            'peut' => ['Voir le stock, sa valeur, les mouvements, le carburant et les rapports, et les exporter.'],
            'nePeutPas' => ['Enregistrer une réception, une sortie ou un comptage : demandez au magasinier.'],
            'etapes' => [
                $this->etape('Le tableau de bord : stock faible, valeur du stock, sorties du mois.', 'stock.dashboard', 'Tableau de bord'),
                $this->etape('« Inventaire » donne chaque produit en stock et sa valeur.', 'stock.inventory.index', 'Inventaire'),
                $this->etape('« Rapports » : suivi des engrais (avec les unités fertilisantes par bloc et par hectare), coût par hectare et par véhicule, rotation du stock.', 'stock.reports.index', 'Rapports'),
            ],
            'regles' => [],
        ];
    }

    private function techniqueSaisie(): array
    {
        return [
            'id' => 'technique', 'titre' => 'Technique', 'domaine' => 'technique', 'niveau' => 'saisie',
            'resume' => "Vous écrivez les ordres de traitement que le magasinier exécute, et vous suivez l'irrigation.",
            'peut' => [
                'Écrire, modifier et annuler un ordre de traitement tant qu\'il est prévu.',
                "Remplir et corriger les feuilles d'irrigation de n'importe quel jour, et les supprimer.",
            ],
            'nePeutPas' => ["Exécuter un ordre : c'est le magasinier qui sort les produits."],
            'etapes' => [
                $this->etape('« Ordres de traitement » → nouvel ordre : un bloc (ses secteurs ou tout le bloc), chaque produit avec sa dose (/ ha, / hl de bouillie ou au total). La quantité se calcule seule.', 'technique.traitements.index', 'Ordres de traitement'),
                $this->etape("Un ordre d'engrais affiche les unités prévues par hectare (N, P₂O₅, K₂O…), d'après la composition de chaque engrais."),
                $this->etape("Imprimez l'ordre en PDF pour le faire signer ; le magasinier l'exécute avec les quantités réelles."),
                $this->etape('Le registre des traitements (Excel) liste les ordres exécutés sur une période et la date de récolte possible.', 'technique.traitements.index', 'Ordres de traitement'),
                $this->etape("Chaque jour, la feuille d'irrigation : compteur début et fin, pluie, températures, irrigateurs, secteurs arrosés et leurs heures.", 'technique.irrigation.index', 'Irrigation'),
                $this->etape('Le rapport donne les heures, m³, m³/ha et mm par secteur et par bloc, mois par mois.', 'technique.irrigation.rapport', 'Rapport irrigation'),
            ],
            'regles' => [
                "Après un traitement phyto, la zone ne se récolte pas avant la fin du délai avant récolte (DAR) : l'application le signale.",
                'Un ordre exécuté ne se modifie plus.',
            ],
        ];
    }

    private function techniqueConsultation(): array
    {
        return [
            'id' => 'technique', 'titre' => 'Technique', 'domaine' => 'technique', 'niveau' => 'consultation',
            'resume' => "Vous suivez les traitements et l'irrigation sans les modifier.",
            'peut' => ["Voir les ordres de traitement, leur PDF, le registre et le rapport d'irrigation."],
            'nePeutPas' => ['Écrire ou modifier un ordre de traitement.'],
            'etapes' => [
                $this->etape('Les ordres de traitement et le registre.', 'technique.traitements.index', 'Ordres de traitement'),
                $this->etape("Le rapport d'irrigation par secteur et par bloc.", 'technique.irrigation.rapport', 'Rapport irrigation'),
            ],
            'regles' => [],
        ];
    }

    private function irrigationSaisie(): array
    {
        return [
            'id' => 'irrigation', 'titre' => 'Irrigation', 'domaine' => 'irrigation', 'niveau' => 'saisie',
            'resume' => "Vous remplissez la feuille d'irrigation de chaque jour.",
            'peut' => ["Remplir et corriger la feuille d'aujourd'hui et celle d'hier."],
            'nePeutPas' => ['Modifier une feuille plus ancienne ou en supprimer une : demandez au technicien.'],
            'etapes' => [
                $this->etape('Ouvrez « Irrigation » et créez la feuille du jour.', 'technique.irrigation.index', 'Irrigation'),
                $this->etape('Notez le compteur au début et à la fin (le début est proposé depuis la dernière feuille), la pluie et les températures.'),
                $this->etape('Cochez les irrigateurs du jour, puis ajoutez chaque secteur arrosé avec ses heures. Les m³ se répartissent seuls selon les heures et la surface.'),
                $this->etape('Un jour de pluie sans arrosage a aussi sa feuille (pluie seulement).'),
            ],
            'regles' => [
                'Une seule feuille par jour.',
                'Après hier, la feuille ne se modifie plus : vérifiez-la le jour même.',
            ],
        ];
    }

    private function irrigationConsultation(): array
    {
        return [
            'id' => 'irrigation', 'titre' => 'Irrigation', 'domaine' => 'irrigation', 'niveau' => 'consultation',
            'resume' => "Vous suivez l'irrigation sans la modifier.",
            'peut' => ["Voir les feuilles d'irrigation et le rapport."],
            'nePeutPas' => ['Remplir ou corriger une feuille.'],
            'etapes' => [
                $this->etape('Les feuilles de chaque jour.', 'technique.irrigation.index', 'Irrigation'),
                $this->etape('Le rapport par secteur et par bloc.', 'technique.irrigation.rapport', 'Rapport irrigation'),
            ],
            'regles' => [],
        ];
    }

    private function achatsSaisie(): array
    {
        return [
            'id' => 'achats', 'titre' => 'Achats', 'domaine' => 'achats', 'niveau' => 'saisie',
            'resume' => 'Vous saisissez toutes les factures de la ferme et tenez la liste des fournisseurs.',
            'peut' => [
                'Saisir, modifier et marquer payées les factures, avec leur fichier.',
                'Tenir la liste des fournisseurs et les contrats de main-d\'œuvre.',
            ],
            'nePeutPas' => [],
            'etapes' => [
                $this->etape('Chaque facture reçue : « Factures » → nouvelle facture (fournisseur, type, numéro, date, sa désignation — ce qu\'elle couvre, en une ligne —, période facturée, HT / TVA / TTC, le fichier scanné).', 'achats.factures.index', 'Factures'),
                $this->etape("La case « À saisir » liste les factures attendues qui manquent (électricité, eau, téléphone, main-d'œuvre, intérim, transport) : cliquez « Saisir ».", 'achats.factures.index', 'Factures'),
                $this->etape("Une facture d'achats ou de carburant : ajoutez ses produits (quantité, prix unitaire HT). Ils valorisent les réceptions du magasinier chez ce fournisseur, et le dernier prix devient le prix de référence du produit.", 'achats.factures.index', 'Factures'),
                $this->etape('La case « Réceptions à valoriser » liste ce qui est arrivé au magasin sans facture saisie (compté au prix de référence en attendant) : « Saisir la facture » reprend ses produits et quantités.', 'achats.factures.index', 'Factures'),
                $this->etape('Changez le statut (non reçue / à payer / payée) directement dans la liste.', 'achats.factures.index', 'Factures'),
                $this->etape("L'onglet « Main-d'œuvre & pointage » compare les factures d'intérim et de transport au calcul du pointage, et suit les contrats.", 'achats.main-oeuvre.index', "Main-d'œuvre & pointage"),
                $this->etape('« Fournisseurs » : un fournisseur avec des factures ou des réceptions ne se supprime pas, il se désactive.', 'achats.fournisseurs.index', 'Fournisseurs'),
            ],
            'regles' => [
                'Le montant se prend sur la facture elle-même (le PDF fait foi).',
                'Le type compte : une facture de main-d\'œuvre s\'ajoute au coût de sa période ; l\'intérim et le transport du personnel sont seulement contrôlés (le pointage les calcule déjà).',
                "Le même numéro chez le même fournisseur est refusé : c'est un doublon.",
            ],
        ];
    }

    private function achatsConsultation(): array
    {
        return [
            'id' => 'achats', 'titre' => 'Achats', 'domaine' => 'achats', 'niveau' => 'consultation',
            'resume' => 'Vous suivez les factures sans les modifier.',
            'peut' => ['Voir les factures, ce qui reste à payer, les fournisseurs, et exporter.'],
            'nePeutPas' => ['Saisir ou modifier une facture.'],
            'etapes' => [
                $this->etape("Les factures de l'année, à payer et à saisir.", 'achats.factures.index', 'Factures'),
                $this->etape("L'intérim et le transport comparés au pointage.", 'achats.main-oeuvre.index', "Main-d'œuvre & pointage"),
            ],
            'regles' => [],
        ];
    }
}
