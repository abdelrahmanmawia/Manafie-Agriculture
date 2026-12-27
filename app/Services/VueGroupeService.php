<?php

namespace App\Services;

use App\Http\Controllers\StockController;
use App\Models\Farm;
use App\Models\Quinzaine;
use App\Models\User;
use Carbon\Carbon;

/**
 * The group's farms side by side over a period (the direction's page, Vue groupe): each farm's
 * present today, its charges by group (ChargesFermeService, investments left out like its own
 * page) against the period before, per hectare, its harvest, stock and unpaid bills, and what it
 * has to look at — plus the group's total. A column the reader can't consult stays null.
 */
class VueGroupeService
{
    public function __construct(private ChargesFermeService $charges, private FactureService $factures) {}

    /** Which column groups this account reads: pointage, stock, charges (both), bills. */
    public function domaines(User $user): array
    {
        return [
            'pointage' => $user->peutConsulter('pointage'),
            'stock' => $user->peutConsulter('stock'),
            'charges' => $user->peutConsulter('pointage') && $user->peutConsulter('stock'),
            'achats' => $user->peutConsulter('achats'),
        ];
    }

    public function tableau(User $user, Carbon $from, Carbon $to, array $precedente): array
    {
        $d = $this->domaines($user);
        $fermes = Farm::whereIn('id', $user->fermesLisiblesIds())->orderBy('name')->get();
        $options = ['exclure' => ChargesFermeService::EXCLUS_PAR_DEFAUT];

        $lignes = $fermes->map(function (Farm $farm) use ($d, $from, $to, $precedente, $options) {
            $ligne = ['id' => $farm->id, 'name' => $farm->name];

            if ($d['pointage']) {
                $jour = PointageDuJourService::pour($farm);
                $ligne['presents'] = $jour['presents'];
                $ligne['a_preciser'] = $jour['a_preciser_periode'] ?? 0;
                $ligne['a_cloturer'] = Quinzaine::whereHas('enterprise', fn ($q) => $q->where('farm_id', $farm->id))
                    ->where('is_closed', false)->whereDate('end_date', '<', today())->count();
            }

            if ($d['charges']) {
                $c = $this->charges->calculer($farm->id, $from, $to, $options, false);
                $avant = $this->charges->calculer($farm->id, $precedente[0], $precedente[1], $options, false)['total'];
                $groupes = array_fill_keys(array_keys(ChargesFermeService::GROUPES), 0.0);
                foreach ($c['composants'] as $comp) {
                    $groupes[$comp['groupe']] = round($groupes[$comp['groupe']] + $comp['montant'], 2);
                }
                $ligne += [
                    'surface' => $c['surface'],
                    'groupes' => $groupes,
                    'total' => $c['total'],
                    'par_ha' => $c['par_ha'],
                    'precedent' => $avant,
                    'ecart' => $avant > 0 ? round(($c['total'] - $avant) / $avant * 100, 1) : null,
                    'kg' => $c['recolte']['kg'],
                    'revenu' => $c['recolte']['revenu'],
                    'cout_kg' => $c['recolte']['cout_kg'],
                    'marge' => $c['recolte']['marge'],
                ];
            }

            if ($d['stock']) {
                $stock = StockController::summaryFor($farm->id)['stats'];
                $ligne['stock_valeur'] = $stock['valeur'];
                $ligne['stock_faible'] = $stock['lowStock'];
            }

            if ($d['achats']) {
                $f = $this->factures->aSurveiller($farm->id);
                $ligne['impayees'] = $f['impayees'];
                $ligne['impayees_ttc'] = $f['impayees_ttc'];
            }

            return $ligne;
        })->values();

        return ['fermes' => $lignes->all(), 'total' => $this->total($lignes->all(), $d)];
    }

    /** The group's line: sums, and per hectare / per kg / against the period before over the sums. */
    private function total(array $lignes, array $d): array
    {
        $somme = fn (string $k) => round(array_sum(array_map(fn ($l) => $l[$k] ?? 0, $lignes)), 2);
        $total = ['name' => 'Groupe'];
        if ($d['pointage']) {
            $total += ['presents' => (int) $somme('presents'), 'a_preciser' => (int) $somme('a_preciser'), 'a_cloturer' => (int) $somme('a_cloturer')];
        }
        if ($d['charges']) {
            $groupes = array_fill_keys(array_keys(ChargesFermeService::GROUPES), 0.0);
            foreach ($lignes as $l) {
                foreach ($l['groupes'] as $g => $v) {
                    $groupes[$g] = round($groupes[$g] + $v, 2);
                }
            }
            [$surface, $montant, $avant, $kg, $revenu] = [$somme('surface'), $somme('total'), $somme('precedent'), $somme('kg'), $somme('revenu')];
            $total += [
                'surface' => $surface, 'groupes' => $groupes, 'total' => $montant,
                'par_ha' => $surface > 0 ? round($montant / $surface, 2) : null,
                'precedent' => $avant, 'ecart' => $avant > 0 ? round(($montant - $avant) / $avant * 100, 1) : null,
                'kg' => $kg, 'revenu' => $revenu,
                'cout_kg' => $kg > 0 ? round($montant / $kg, 2) : null,
                'marge' => $kg > 0 ? round($revenu - $montant, 2) : null,
            ];
        }
        if ($d['stock']) {
            $total += ['stock_valeur' => $somme('stock_valeur'), 'stock_faible' => (int) $somme('stock_faible')];
        }
        if ($d['achats']) {
            $total += ['impayees' => (int) $somme('impayees'), 'impayees_ttc' => $somme('impayees_ttc')];
        }

        return $total;
    }
}
