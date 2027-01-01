<?php

namespace App\Console\Commands;

use App\Services\JournalActiviteService;
use Illuminate\Console\Command;

class PurgerJournal extends Command
{
    protected $signature = 'journal:purger';

    protected $description = "Supprime les lignes anciennes du journal d'activité (pages vues après 6 mois, le reste après 24 mois).";

    public function handle(JournalActiviteService $journal): int
    {
        $this->info($journal->purger().' ligne(s) supprimée(s).');

        return self::SUCCESS;
    }
}
