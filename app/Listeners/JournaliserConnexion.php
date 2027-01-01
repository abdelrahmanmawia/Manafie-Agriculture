<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\JournalActiviteService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/** Logins, failed ones, lockouts and logouts in the activity log (JournalActiviteService::connexion()). */
class JournaliserConnexion
{
    public function __construct(private JournalActiviteService $journal) {}

    public function handle(Login|Logout|Failed|Lockout $event): void
    {
        $request = request();
        match (true) {
            $event instanceof Login => $this->journal->connexion($event->remember && ! $request->isMethod('POST') ? 'reconnexion' : 'login', $event->user, $request),
            $event instanceof Logout => $event->user ? $this->journal->connexion('logout', $event->user, $request) : null,
            $event instanceof Failed => $this->journal->connexion('echec', $event->user instanceof User ? $event->user : null, $request, $event->credentials['email'] ?? null),
            $event instanceof Lockout => $this->journal->connexion('verrouille', User::where('email', $event->request->input('email'))->first(), $request, $event->request->input('email')),
        };
    }
}
