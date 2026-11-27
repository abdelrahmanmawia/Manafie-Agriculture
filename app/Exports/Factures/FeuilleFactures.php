<?php

namespace App\Exports\Factures;

use App\Exports\Analyses\FeuilleAnalyses;

/** A sheet of the bills workbook: the Analyses workbook's look, its own subtitle. */
abstract class FeuilleFactures extends FeuilleAnalyses
{
    protected function sousTitre(): string
    {
        return collect($this->contexte)->map(fn ($v, $k) => "{$k} : {$v}")->push('Exporté le '.now()->format('d/m/Y à H:i'))->implode('   ·   ');
    }
}
