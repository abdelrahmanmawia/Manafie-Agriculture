<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    /** The statuses shown as the app's own French page rather than the framework's English one. */
    private const PAGES_ERREUR = [403, 404, 500, 503];

    /**
     * A page the browser asked for (not an API call) gets a French error page with a way back,
     * and an expired session (419: the form sat open past the session's life) goes to the login
     * with a message, then back to the page it came from — instead of an English "Page Expired"
     * popup over the Grid.
     */
    public function render($request, Throwable $e): Response
    {
        if ($e instanceof TokenMismatchException && ! $request->expectsJson()) {
            return $this->sessionExpiree($request);
        }

        $response = parent::render($request, $e);
        $status = $response->getStatusCode();

        if ($request->expectsJson() || ! in_array($status, self::PAGES_ERREUR, true)
            || ($status >= 500 && config('app.debug'))) {
            return $response;
        }

        return Inertia::render('Error', [
            'status' => $status,
            // A refusal's own message (abort(403, '…')) is shown; the framework's English ones
            // ("The route … could not be found") and a server error's never are.
            'message' => $status === 403 && $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? $e->getMessage() : '',
        ])->toResponse($request)->setStatusCode($status);
    }

    private function sessionExpiree(Request $request): Response
    {
        $message = 'Votre session a expiré : ce que vous veniez de saisir n\'a pas été enregistré. Reconnectez-vous et recommencez.';
        // Back to the page the form was on — only one of this site's (never send anyone off-site).
        $referer = (string) $request->headers->get('referer');
        $hote = parse_url($referer, PHP_URL_HOST);
        $retour = $referer !== '' && ($hote === null || $hote === $request->getHost()) && str_starts_with(parse_url($referer, PHP_URL_PATH) ?? '', '/')
            ? $referer : route('dashboard');

        if (! $request->user()) {
            $request->session()->put('url.intended', $retour);

            return redirect()->route('login')->with('status', $message);
        }

        return redirect()->to($retour)->with('error', 'La page avait expiré : ce que vous veniez de saisir n\'a pas été enregistré. Recommencez.');
    }
}
