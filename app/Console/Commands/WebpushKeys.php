<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * Generates the VAPID keys of phone notifications (config/webpush.php). Once per server:
 * new keys cut every device that turned notifications on. `--env-lines` prints only the two
 * lines to append to .env, so they can be piped there without being shown.
 */
class WebpushKeys extends Command
{
    protected $signature = 'webpush:keys {--env-lines : Seulement les deux lignes pour .env}';

    protected $description = 'Génère les clés VAPID des notifications téléphone';

    public function handle(): int
    {
        if (filled(config('webpush.public_key')) && ! $this->option('env-lines') && ! $this->confirm('Des clés existent déjà : les remplacer coupe les notifications de tous les appareils. Continuer ?')) {
            return self::FAILURE;
        }

        $keys = VAPID::createVapidKeys();
        $lignes = 'WEBPUSH_PUBLIC_KEY='.$keys['publicKey'].PHP_EOL.'WEBPUSH_PRIVATE_KEY='.$keys['privateKey'];
        if ($this->option('env-lines')) {
            $this->line($lignes);

            return self::SUCCESS;
        }

        $this->info('Ajoutez ces deux lignes au fichier .env, puis `php artisan config:cache` :');
        $this->line($lignes);

        return self::SUCCESS;
    }
}
