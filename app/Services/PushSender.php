<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Phone notifications (Web Push) to the devices of some accounts. The service worker
 * (public/sw.js) shows them and opens `url` when tapped. A device the push service reports
 * as gone (notifications turned off, app removed) is deleted.
 */
class PushSender
{
    private const TEXTE_MAX = 180;

    /** Only the browsers' own push services: an endpoint is an address the server will call. */
    private const SERVICES = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', 'notify.windows.com'];

    public static function enabled(): bool
    {
        return filled(config('webpush.public_key')) && filled(config('webpush.private_key'));
    }

    public static function endpointAutorise(string $endpoint): bool
    {
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https' || ! is_string($host)) {
            return false;
        }

        return collect(self::SERVICES)->contains(fn ($s) => $host === $s || Str::endsWith($host, '.'.$s));
    }

    /**
     * @param  array<int>  $userIds
     * @return array{appareils: int, envoyes: int, expires: int}
     */
    public function send(array $userIds, string $titre, string $texte, ?string $url = null, ?string $tag = null): array
    {
        $resultat = ['appareils' => 0, 'envoyes' => 0, 'expires' => 0];
        if (! self::enabled()) {
            return $resultat;
        }
        $abonnements = PushSubscription::whereIn('user_id', $userIds)->get()->filter(fn ($s) => self::endpointAutorise($s->endpoint));
        if ($abonnements->isEmpty()) {
            return $resultat;
        }

        $webPush = new WebPush(['VAPID' => [
            'subject' => config('webpush.subject'),
            'publicKey' => config('webpush.public_key'),
            'privateKey' => config('webpush.private_key'),
        ]], ['TTL' => 86400, 'urgency' => 'normal'], 20);
        $payload = json_encode([
            'title' => $titre,
            'body' => Str::limit($texte, self::TEXTE_MAX),
            'url' => $url ?? '/notifications',
            'tag' => $tag,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($abonnements as $abonnement) {
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $abonnement->endpoint,
                'publicKey' => $abonnement->public_key,
                'authToken' => $abonnement->auth_token,
                'contentEncoding' => $abonnement->content_encoding,
            ]), $payload);
        }
        $resultat['appareils'] = $abonnements->count();

        try {
            foreach ($webPush->flush() as $rapport) {
                if ($rapport->isSuccess()) {
                    $resultat['envoyes']++;
                } elseif ($rapport->isSubscriptionExpired()) {
                    PushSubscription::where('endpoint', $rapport->getEndpoint())->delete();
                    $resultat['expires']++;
                } else {
                    Log::warning('Notification téléphone refusée', ['raison' => Str::limit((string) $rapport->getReason(), 200)]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Notifications téléphone non envoyées', ['erreur' => $e->getMessage()]);
        }

        return $resultat;
    }
}
