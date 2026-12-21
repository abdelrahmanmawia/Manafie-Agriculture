<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\NotificationService;
use App\Services\PushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The bell and the notifications page (NotificationService), each account its own: the active
 * farm's for a super_admin. Phone notifications: the devices (Web Push subscriptions) and the
 * kinds turned off.
 */
class NotificationController extends Controller
{
    /** The account's notifications, on its farm (or about none). */
    private function query(Request $request)
    {
        $farmId = $request->user()->role === 'super_admin' ? session('active_farm_id') : $request->user()->farm_id;

        return $request->user()->notifications()->where(fn ($q) => $q->whereNull('farm_id')->when($farmId, fn ($q) => $q->orWhere('farm_id', $farmId)));
    }

    private function ligne($n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'titre' => $n->data['titre'] ?? '',
            'texte' => $n->data['texte'] ?? '',
            'url' => $n->data['url'] ?? null,
            'lue' => $n->read_at !== null,
            'date' => $n->created_at->toIso8601String(),
        ];
    }

    public function index(Request $request)
    {
        $notifications = $this->query($request)->paginate(30)->withQueryString();
        $notifications->getCollection()->transform(fn ($n) => $this->ligne($n));

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'types' => NotificationService::typesPour($request->user()),
            'push' => [
                'cle_publique' => PushSender::enabled() ? config('webpush.public_key') : null,
                'appareils' => PushSubscription::where('user_id', $request->user()->id)->count(),
            ],
        ]);
    }

    /** The bell's list (plain fetch). */
    public function recentes(Request $request): JsonResponse
    {
        return response()->json([
            'notifications' => $this->query($request)->limit(8)->get()->map(fn ($n) => $this->ligne($n)),
            'non_lues' => $this->query($request)->whereNull('read_at')->count(),
        ]);
    }

    /** One read (fetch, when it's opened from the bell or the page). */
    public function lue(Request $request, string $id): JsonResponse
    {
        $this->query($request)->whereKey($id)->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function toutLu(Request $request)
    {
        $this->query($request)->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->back();
    }

    /** The kinds this account doesn't want on its phone (the bell keeps them all). */
    public function preferences(Request $request)
    {
        $recus = collect(NotificationService::typesPour($request->user()))->pluck('type')->all();
        $validated = $request->validate([
            'push_off' => 'present|array',
            'push_off.*' => ['string', Rule::in($recus)],
        ]);
        $request->user()->forceFill(['notifications_push_off' => array_values(array_unique($validated['push_off']))])->save();

        return redirect()->back()->with('success', 'Préférences enregistrées.');
    }

    /** This device accepts phone notifications (fetch, from the service worker's subscription). */
    public function abonner(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => 'required|url|max:500',
            'keys.p256dh' => 'required|string|max:255',
            'keys.auth' => 'required|string|max:255',
            'contentEncoding' => 'nullable|in:aesgcm,aes128gcm',
        ]);
        abort_unless(PushSender::endpointAutorise($validated['endpoint']), 422, 'Service de notification inconnu.');

        PushSubscription::updateOrCreate(['endpoint' => $validated['endpoint']], [
            'user_id' => $request->user()->id,
            'public_key' => $validated['keys']['p256dh'],
            'auth_token' => $validated['keys']['auth'],
            'content_encoding' => $validated['contentEncoding'] ?? 'aes128gcm',
            'appareil' => mb_substr((string) $request->userAgent(), 0, 250),
        ]);

        return response()->json(['ok' => true]);
    }

    public function desabonner(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => 'required|string|max:500']);
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint', $request->input('endpoint'))->delete();

        return response()->json(['ok' => true]);
    }

    /** A test on this account's devices, to see it arrive. */
    public function test(Request $request)
    {
        if (! PushSender::enabled()) {
            return redirect()->back()->with('error', 'Les notifications téléphone ne sont pas configurées sur ce serveur.');
        }
        $r = app(PushSender::class)->send([$request->user()->id], 'Manafie Agriculture', 'Les notifications arrivent bien sur cet appareil.', route('notifications.index', [], false), 'test');

        return redirect()->back()->with($r['envoyes'] > 0 ? 'success' : 'error', $r['envoyes'] > 0
            ? 'Notification de test envoyée à '.$r['envoyes'].' appareil(s).'
            : 'Aucun appareil n\'a reçu la notification : activez-les d\'abord sur ce téléphone.');
    }
}
