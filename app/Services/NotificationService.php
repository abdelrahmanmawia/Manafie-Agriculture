<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The farm's notifications: each kind (TYPES) goes to the accounts whose level on its domain
 * allows it (User::acces()), on the bell (the `notifications` table) and, on the devices that
 * turned them on and unless the account turned that kind off, as a phone notification
 * (PushSender, after the response). A reminder carries a key (`cle`) so it reaches an account
 * once, however often its command runs.
 */
class NotificationService
{
    /**
     * Every kind: its label and what it says (the settings list them), the domain and level it
     * needs, and when a reminder is sent (Africa/Casablanca; null = when it happens).
     * `role` limits it to an account kind (the responsable's daily summary).
     */
    public const TYPES = [
        'pointage_equipes' => ['label' => 'Équipes pas encore pointées', 'description' => 'Les équipes dont personne n\'est pointé présent aujourd\'hui.', 'domaine' => 'pointage', 'niveau' => 'saisie', 'heure' => '10:00'],
        'pointage_a_preciser' => ['label' => 'Jours « à préciser »', 'description' => 'Les jours présents sans opération dans les périodes ouvertes.', 'domaine' => 'pointage', 'niveau' => 'saisie', 'heure' => '17:00'],
        'pointage_periode_a_cloturer' => ['label' => 'Période terminée à clôturer', 'description' => 'Une période finie qui n\'est pas encore clôturée.', 'domaine' => 'pointage', 'niveau' => 'saisie', 'heure' => '08:00'],
        'stock_ordre_a_servir' => ['label' => 'Ordre de traitement à servir', 'description' => 'Un nouvel ordre de traitement à exécuter.', 'domaine' => 'stock', 'niveau' => 'saisie', 'heure' => null],
        'stock_faible' => ['label' => 'Stock faible', 'description' => 'Un produit passe au minimum ou en dessous.', 'domaine' => 'stock', 'niveau' => 'saisie', 'heure' => null],
        'stock_carburant' => ['label' => 'Plein à vérifier', 'description' => 'Un plein de carburant dont le compteur ou la consommation est anormal.', 'domaine' => 'stock', 'niveau' => 'saisie', 'heure' => null],
        'technique_ordre_execute' => ['label' => 'Ordre exécuté', 'description' => 'Le magasinier a exécuté un ordre de traitement, ou annulé son exécution.', 'domaine' => 'technique', 'niveau' => 'saisie', 'heure' => null],
        'technique_dar' => ['label' => 'Récolte interdite (DAR)', 'description' => 'Une zone traitée qui ne peut pas être récoltée avant une date.', 'domaine' => 'technique', 'niveau' => 'saisie', 'heure' => '07:00'],
        'irrigation_feuille' => ['label' => 'Feuille d\'irrigation du jour', 'description' => 'La feuille d\'irrigation du jour n\'est pas encore remplie.', 'domaine' => 'irrigation', 'niveau' => 'saisie', 'heure' => '18:00'],
        'achats_a_saisir' => ['label' => 'Factures à saisir', 'description' => 'Des factures manquent dans l\'année, ou un contrat de main-d\'œuvre se termine bientôt.', 'domaine' => 'achats', 'niveau' => 'saisie', 'heure' => '09:00'],
        'securite_comptes' => ['label' => 'Sécurité des comptes', 'description' => 'Des échecs de connexion répétés sur un compte, ou un compte qui se connecte depuis un nouvel appareil.', 'domaine' => null, 'niveau' => null, 'heure' => null, 'role' => ['super_admin']],
        'resume_jour' => ['label' => 'Résumé de la journée', 'description' => 'Les présents du jour, les opérations et le coût des périodes ouvertes.', 'domaine' => 'pointage', 'niveau' => 'consultation', 'heure' => '12:00', 'role' => ['farm_manager', 'super_admin']],
    ];

    /** Whether this account receives this kind at all. */
    public static function recoit(User $user, string $type): bool
    {
        $def = self::TYPES[$type];
        if (isset($def['role']) && ! in_array($user->role, $def['role'], true)) {
            return false;
        }

        // A kind of no domain (the accounts' security) goes by its role alone.
        if ($def['domaine'] === null) {
            return true;
        }

        return $def['niveau'] === 'saisie' ? $user->peutSaisir($def['domaine']) : $user->peutConsulter($def['domaine']);
    }

    /** The kinds this account receives, for its settings. */
    public static function typesPour(User $user): array
    {
        return collect(self::TYPES)->filter(fn ($def, $type) => self::recoit($user, $type))
            ->map(fn ($def, $type) => ['type' => $type, 'label' => $def['label'], 'description' => $def['description'], 'heure' => $def['heure'],
                'push' => ! in_array($type, $user->notifications_push_off ?? [], true)])
            ->values()->all();
    }

    /**
     * The accounts of a farm that receive this kind: its own users and every super_admin.
     * `$sansDivision`: only accounts not locked to a division (farm-wide subjects, like équipes).
     */
    public static function destinataires(int $farmId, string $type, bool $sansDivision = false): Collection
    {
        return User::where(fn ($q) => $q->where('farm_id', $farmId)->orWhere('role', 'super_admin'))
            ->get()
            ->filter(fn (User $u) => self::recoit($u, $type) && (! $sansDivision || ! $u->enterprise_id))
            ->values();
    }

    /**
     * Puts the notification on each account's bell and queues it for their phones. With a key, an
     * account that already got it is skipped. Without a farm (the accounts' security) it shows
     * whatever farm is active. Returns how many accounts got it.
     *
     * @param  iterable<User>  $users
     */
    public static function envoyer(string $type, iterable $users, ?int $farmId, string $titre, string $texte, ?string $url = null, ?string $cle = null): int
    {
        $users = collect($users);
        if ($cle) {
            $deja = DatabaseNotification::where('cle', $cle)->where('notifiable_type', User::class)
                ->whereIn('notifiable_id', $users->pluck('id'))->pluck('notifiable_id')->flip();
            $users = $users->reject(fn (User $u) => $deja->has($u->id));
        }
        if ($users->isEmpty()) {
            return 0;
        }

        $data = ['type' => $type, 'titre' => $titre, 'texte' => $texte, 'url' => $url];
        foreach ($users as $user) {
            DatabaseNotification::create([
                'id' => (string) Str::uuid(),
                'type' => $type,
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'farm_id' => $farmId,
                'cle' => $cle,
                'data' => $data,
            ]);
        }

        $telephones = $users->filter(fn (User $u) => ! in_array($type, $u->notifications_push_off ?? [], true));
        if ($telephones->isNotEmpty() && PushSender::enabled()) {
            $ids = $telephones->pluck('id')->all();
            // After the commit (nothing is sent for a write rolled back) and when the request or
            // command ends (the page doesn't wait for the push services). Not dispatch(closure):
            // that serializes the closure, which ran out of memory and killed every send.
            DB::afterCommit(fn () => app()->terminating(fn () => app(PushSender::class)->send($ids, $titre, $texte, $url, $cle ?? $type)));
        }

        return $users->count();
    }

    /** envoyer() to everyone on the farm who receives this kind, but whoever did what it's about (`$sauf`). */
    public static function diffuser(string $type, int $farmId, string $titre, string $texte, ?string $url = null, ?string $cle = null, ?int $sauf = null): int
    {
        return self::envoyer($type, self::destinataires($farmId, $type)->reject(fn (User $u) => $u->id === $sauf), $farmId, $titre, $texte, $url, $cle);
    }
}
