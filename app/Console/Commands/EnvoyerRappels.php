<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use App\Services\RappelsService;
use Illuminate\Console\Command;

/** One reminder of NotificationService::TYPES for every farm (scheduled at its hour by the Kernel). */
class EnvoyerRappels extends Command
{
    protected $signature = 'notifications:rappels {type : '.'pointage_equipes, pointage_a_preciser, pointage_periode_a_cloturer, technique_dar, irrigation_feuille, achats_a_saisir ou resume_jour}';

    protected $description = 'Envoie un rappel (cloche et téléphones) aux comptes concernés de chaque ferme';

    public function handle(RappelsService $rappels): int
    {
        $type = $this->argument('type');
        if (! isset(RappelsService::RAPPELS[$type])) {
            $this->error('Rappel inconnu. Rappels : '.implode(', ', array_keys(RappelsService::RAPPELS)));

            return self::FAILURE;
        }

        $n = $rappels->lancer($type);
        $this->info(NotificationService::TYPES[$type]['label'].' : envoyé à '.$n.' compte(s).');

        return self::SUCCESS;
    }
}
