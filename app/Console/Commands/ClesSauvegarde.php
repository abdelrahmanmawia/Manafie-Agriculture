<?php

namespace App\Console\Commands;

use App\Services\SauvegardeChiffree;
use Illuminate\Console\Command;

/**
 * Makes the key pair that encrypts the backups, once, on the office PC: the pair goes into a file
 * that stays there (and a copy on a USB key — lost, no backup can be read again), the public key is
 * printed for the server's .env (BACKUP_PUBLIC_KEY). Never run it on the server.
 */
class ClesSauvegarde extends Command
{
    protected $signature = 'db:cles-sauvegarde {fichier : where to write the private key (outside the project)}';

    protected $description = 'Make the key pair that encrypts the backups (run once, on the office PC)';

    public function handle(): int
    {
        $fichier = $this->argument('fichier');
        if (file_exists($fichier)) {
            $this->error("{$fichier} existe déjà : une nouvelle paire rendrait illisibles les sauvegardes chiffrées avec l'ancienne.");

            return self::FAILURE;
        }
        [$publique, $paire] = SauvegardeChiffree::genererCles();
        if (@file_put_contents($fichier, $paire.PHP_EOL) === false) {
            $this->error("Impossible d'écrire {$fichier}.");

            return self::FAILURE;
        }

        $this->info("Clé privée écrite dans {$fichier} : gardez-en une copie (clé USB). Sans elle, aucune sauvegarde chiffrée ne peut être lue.");
        $this->line('À mettre dans le .env du serveur :');
        $this->line('BACKUP_PUBLIC_KEY='.$publique);

        return self::SUCCESS;
    }
}
