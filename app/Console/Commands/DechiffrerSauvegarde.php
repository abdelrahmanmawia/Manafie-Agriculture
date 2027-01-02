<?php

namespace App\Console\Commands;

use App\Services\SauvegardeChiffree;
use Illuminate\Console\Command;

/** Gives back the .sql.gz of an encrypted backup, with the private key kept on the office PC. */
class DechiffrerSauvegarde extends Command
{
    protected $signature = 'db:dechiffrer {fichier : the .sql.gz.enc backup} {--cle= : the private key file} {--sortie= : where to write the .sql.gz (default: next to it)}';

    protected $description = 'Decrypt a backup encrypted by db:backup';

    public function handle(): int
    {
        $fichier = $this->argument('fichier');
        $cle = $this->option('cle');
        if (! $cle || ! is_readable($cle)) {
            $this->error('Donnez le fichier de la clé privée : --cle=<chemin>.');

            return self::FAILURE;
        }
        $sortie = $this->option('sortie') ?: preg_replace('/\.enc$/', '', $fichier);
        if ($sortie === $fichier || file_exists($sortie)) {
            $this->error("{$sortie} existe déjà (ou est le fichier chiffré lui-même) : choisissez --sortie.");

            return self::FAILURE;
        }

        try {
            SauvegardeChiffree::dechiffrer($fichier, $sortie, (string) file_get_contents($cle));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Déchiffrée : {$sortie}");

        return self::SUCCESS;
    }
}
