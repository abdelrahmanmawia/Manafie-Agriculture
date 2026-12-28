<?php

namespace App\Http\Middleware;

use App\Models\Farm;
use App\Services\GuideService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version: the build's manifest, so a page left open across a
     * deploy is reloaded on its next visit (Inertia answers 409) instead of asking for files the
     * new build no longer has. Not the parent's: `app.asset_url` is set ('/'), and the parent
     * then hashes that — the same for every build, so the version never changed.
     */
    public function version(Request $request): ?string
    {
        $manifest = public_path('build/manifest.json');

        return file_exists($manifest) ? md5_file($manifest) : parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $activeFarm = null;

        if ($user && $user->choisitSaFerme() && session('active_farm_id')
            && ($user->role === 'super_admin' || in_array((int) session('active_farm_id'), $user->fermesLisiblesIds(), true))) {
            $activeFarm = Farm::find(session('active_farm_id'));
        }

        return [
            ...parent::share($request),
            'auth' => [
                // voit_prix added to the array, not to the model: a later save would write it as a column.
                'user' => $user ? $user->load(['farm', 'enterprise'])->toArray() + ['voit_prix' => $user->voitPrix()] : null,
            ],
            'activeFarm' => $activeFarm,
            // First steps of a new account (GuideService), until it closes the card.
            'bienvenue' => fn () => $user && $user->guide_vu_at === null
                ? app(GuideService::class)->bienvenue($user, $user->choisitSaFerme() ? $activeFarm?->id : $user->farm_id)
                : null,
            // Every controller already does redirect()->back()->with('success'/'error', ...)
            // for non-validation notices (a delete succeeded, "select a farm first", etc.) —
            // nothing previously read this, so those messages silently never reached the
            // user. Sharing it here (read once by AuthenticatedLayout's toast) is what makes
            // those existing calls actually work, rather than rewriting ~20 call sites.
            // The bell's count; its list is fetched when it opens (NotificationController::recentes).
            'notificationsNonLues' => fn () => $user
                ? $user->unreadNotifications()->where(fn ($q) => $q->whereNull('farm_id')
                    ->when($user->choisitSaFerme() ? $activeFarm?->id : $user->farm_id, fn ($q, $id) => $q->orWhere('farm_id', $id)))->count()
                : 0,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // Per-division result of marking/unmarking a jour férié (PointageController),
                // shown by the Grid's summary modal.
                'jourFerie' => $request->session()->get('jourFerie'),
            ],
        ];
    }
}
