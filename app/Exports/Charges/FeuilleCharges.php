<?php

namespace App\Exports\Charges;

use App\Exports\Analyses\FeuilleAnalyses;

/** A sheet of the farm charges workbook: the Analyses workbook's look, its own subtitle. */
abstract class FeuilleCharges extends FeuilleAnalyses
{
    protected function sousTitre(): string
    {
        return collect($this->contexte)->map(fn ($v, $k) => "{$k} : {$v}")->push('Exporté le '.now()->format('d/m/Y à H:i'))->implode('   ·   ');
    }
}
