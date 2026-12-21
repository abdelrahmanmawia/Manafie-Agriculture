<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PasswordResetLinkController extends Controller
{
    /** The same answer whether or not the address has an account, so the form can't be used to find them. */
    public const MESSAGE_ENVOYE = 'Si un compte correspond à cette adresse, un lien de réinitialisation vient de lui être envoyé par e-mail.';

    public const MESSAGE_SANS_EMAIL = "La réinitialisation par e-mail n'est pas disponible. Demandez à l'administrateur de réinitialiser votre mot de passe (page Utilisateurs).";

    /**
     * Whether the app can send e-mail at all: an SMTP mailer needs its host and account
     * (the server has none, and every attempt failed with "Authentication required").
     */
    public static function emailDisponible(): bool
    {
        $mailer = config('mail.default');
        if (config("mail.mailers.$mailer.transport") !== 'smtp') {
            return true;
        }

        return filled(config("mail.mailers.$mailer.host")) && filled(config("mail.mailers.$mailer.username"));
    }

    /**
     * Display the password reset link request view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
            'emailDisponible' => self::emailDisponible(),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|email',
        ], [
            'email.required' => "L'adresse e-mail est requise.",
            'email.email' => 'Veuillez saisir une adresse e-mail valide.',
        ]);

        if (! self::emailDisponible()) {
            throw ValidationException::withMessages(['email' => [self::MESSAGE_SANS_EMAIL]]);
        }

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        try {
            $status = Password::sendResetLink(
                $request->only('email')
            );
        } catch (TransportExceptionInterface $e) {
            // Misconfigured/unreachable SMTP would otherwise bubble up as a raw 500 — surface
            // it as a normal validation error instead, same as an unknown-email response.
            report($e);

            throw ValidationException::withMessages([
                'email' => ["Impossible d'envoyer l'e-mail pour le moment. Réessayez plus tard ou contactez un administrateur."],
            ]);
        }

        // Sent, unknown address or asked again too soon (which only happens for a real account):
        // one answer for all three, so nobody learns which addresses have an account.
        if (in_array($status, [Password::RESET_LINK_SENT, Password::INVALID_USER, Password::RESET_THROTTLED], true)) {
            return back()->with('status', self::MESSAGE_ENVOYE);
        }

        throw ValidationException::withMessages(['email' => [trans($status)]]);
    }
}
