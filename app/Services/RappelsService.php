<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Equipe;
use App\Models\Farm;
use App\Models\JournalIrrigation;
use App\Models\PointageRecord;
use App\Models\Quinzaine;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;

/**
 * The reminders of NotificationService::TYPES that have an hour: `php artisan notifications:rappels
 * <type>` runs one for every farm (the Kernel schedules each at its hour). Each says something
 * only when there is something to do, and its key keeps it to once per account (per day, period,
 * order… as the subject goes).
 */
class RappelsService
{
    public const RAPPELS = [
        'pointage_equipes' => 'equipes',
        'pointage_a_preciser' => 'aPreciser',
        'pointage_periode_a_cloturer' => 'periodesACloturer',
        'technique_dar' => 'dar',
        'irrigation_feuille' => 'irrigation',
        'achats_a_saisir' => 'achats',
        'resume_jour' => 'resumeJour',
    ];

    /** Runs one reminder for every farm; returns how many accounts got it. */
    public function lancer(string $type, ?Carbon $aujourdhui = null): int
    {
        $aujourdhui = ($aujourdhui ?? Carbon::today())->copy()->startOfDay();
        $methode = self::RAPPELS[$type];

        return Farm::all()->sum(fn (Farm $farm) => $this->{$methode}($farm, $aujourdhui));
    }

    /** The quinzaines covering that day on the farm (one per division). */
    private function quinzainesDuJour(Farm $farm, Carbon $jour)
    {
        return Quinzaine::with('enterprise')->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farm->id))
            ->where('is_closed', false)
            ->whereDate('start_date', '<=', $jour->toDateString())->whereDate('end_date', '>=', $jour->toDateString())->get();
    }

    /** Active équipes with nobody present yet today (not on Sundays, nor outside a period). */
    public function equipes(Farm $farm, Carbon $jour): int
    {
        $quinzaines = $this->quinzainesDuJour($farm, $jour);
        if ($jour->isSunday() || $quinzaines->isEmpty()) {
            return 0;
        }
        $presents = PointageRecord::whereIn('quinzaine_id', $quinzaines->pluck('id'))->where('nature', PointageRecord::NATURE_JOUR)
            ->where('present', true)->whereDate('date', $jour->toDateString())->pluck('employee_id')->flip();
        $employes = Employee::where('farm_id', $farm->id)->where('is_active', true)->whereNull('site_separe')->get(['id', 'equipe_id']);
        $vides = Equipe::where('farm_id', $farm->id)->where('is_active', true)->orderBy('name')->get()
            ->filter(function ($equipe) use ($employes, $presents) {
                $membres = $employes->where('equipe_id', $equipe->id);

                return $membres->isNotEmpty() && $membres->every(fn ($e) => ! $presents->has($e->id));
            });
        if ($vides->isEmpty()) {
            return 0;
        }

        $noms = $vides->pluck('name');
        $texte = ($noms->count() === 1 ? 'Personne n\'est encore pointé dans l\'équipe ' : $noms->count().' équipes sans aucun présent : ')
            .$noms->take(6)->implode(', ').($noms->count() > 6 ? '…' : '').'.';

        return NotificationService::envoyer('pointage_equipes', NotificationService::destinataires($farm->id, 'pointage_equipes', true), $farm->id,
            'Pointage du '.$jour->format('d/m').' à faire', $texte, route('pointage.today', [], false), 'pointage_equipes:'.$farm->id.':'.$jour->toDateString());
    }

    /** Present days with no operation in the open periods, each account its divisions'. */
    public function aPreciser(Farm $farm, Carbon $jour): int
    {
        $parDivision = PointageRecord::join('quinzaines', 'quinzaines.id', '=', 'pointage_records.quinzaine_id')
            ->join('enterprises', 'enterprises.id', '=', 'quinzaines.enterprise_id')
            ->where('enterprises.farm_id', $farm->id)->where('quinzaines.is_closed', false)
            ->where('pointage_records.nature', PointageRecord::NATURE_JOUR)->where('pointage_records.present', true)
            ->whereNull('pointage_records.operation_id')
            ->selectRaw('quinzaines.enterprise_id as division, COUNT(*) as n')->groupBy('quinzaines.enterprise_id')->pluck('n', 'division');

        return NotificationService::destinataires($farm->id, 'pointage_a_preciser')->sum(function (User $user) use ($parDivision, $farm, $jour) {
            $n = $user->enterprise_id ? (int) ($parDivision[$user->enterprise_id] ?? 0) : (int) $parDivision->sum();
            if ($n === 0) {
                return 0;
            }

            return NotificationService::envoyer('pointage_a_preciser', [$user], $farm->id, $n.' jour(s) « à préciser »',
                $n.' jour(s) présents sans opération dans les périodes ouvertes : indiquez leur opération et leur bloc avant la clôture.',
                route('pointage.today', [], false), 'pointage_a_preciser:'.$farm->id.':'.$jour->toDateString());
        });
    }

    /** Periods over and not closed: once per period and account. */
    public function periodesACloturer(Farm $farm, Carbon $jour): int
    {
        $periodes = Quinzaine::with('enterprise')->whereHas('enterprise', fn ($q) => $q->where('farm_id', $farm->id))
            ->where('is_closed', false)->whereDate('end_date', '<', $jour->toDateString())->get()
            ->groupBy(fn ($q) => $q->start_date->toDateString().'_'.$q->end_date->toDateString());

        $total = 0;
        foreach ($periodes as $cle => $quinzaines) {
            $premiere = $quinzaines->first();
            foreach (NotificationService::destinataires($farm->id, 'pointage_periode_a_cloturer') as $user) {
                $siennes = $user->enterprise_id ? $quinzaines->where('enterprise_id', $user->enterprise_id) : $quinzaines;
                if ($siennes->isEmpty()) {
                    continue;
                }
                $total += NotificationService::envoyer('pointage_periode_a_cloturer', [$user], $farm->id,
                    'Période à clôturer : '.$premiere->label,
                    'La période du '.$premiere->start_date->format('d/m').' au '.$premiere->end_date->format('d/m').' est terminée. À clôturer : '
                        .$siennes->pluck('enterprise.name')->sort()->implode(', ').'.',
                    route('pointage.quinzaines', [], false), 'pointage_periode:'.$farm->id.':'.$cle);
            }
        }

        return $total;
    }

    /** Each treated zone that can't be harvested yet: once per order. */
    public function dar(Farm $farm, Carbon $jour): int
    {
        return OrdreTraitementService::darEnCours($farm->id, $jour)->sum(fn ($d) => NotificationService::diffuser('technique_dar', $farm->id,
            'Récolte interdite : '.OrdreTraitementService::zone($d['ordre']),
            'Traitement '.OrdreTraitementService::numero($d['ordre']).' : pas de récolte avant le '.$d['jusquau']->format('d/m/Y').'.',
            route('technique.traitements.index', [], false), 'technique_dar:'.$d['ordre']->id));
    }

    /** Today's irrigation sheet not written yet. */
    public function irrigation(Farm $farm, Carbon $jour): int
    {
        if (JournalIrrigation::where('farm_id', $farm->id)->whereDate('date', $jour->toDateString())->exists()) {
            return 0;
        }

        return NotificationService::diffuser('irrigation_feuille', $farm->id, 'Feuille d\'irrigation du '.$jour->format('d/m'),
            'La feuille d\'irrigation d\'aujourd\'hui n\'est pas encore remplie : compteur, pluie et secteurs arrosés.',
            route('technique.irrigation.index', [], false), 'irrigation_feuille:'.$farm->id.':'.$jour->toDateString());
    }

    /** Bills missing this year and labour contracts ending within 30 days: again only when that changes. */
    public function achats(Farm $farm, Carbon $jour): int
    {
        $aSaisir = app(FactureService::class)->aSurveiller($farm->id)['a_saisir'];
        $contrats = Supplier::where('farm_id', $farm->id)->where('is_active', true)->whereNotNull('mode_facturation')
            ->whereNotNull('contrat_fin')->whereDate('contrat_fin', '<=', $jour->copy()->addDays(30)->toDateString())
            ->orderBy('contrat_fin')->get(['id', 'name', 'contrat_fin']);
        if ($aSaisir === 0 && $contrats->isEmpty()) {
            return 0;
        }

        $parts = [];
        if ($aSaisir > 0) {
            $parts[] = $aSaisir.' facture(s) manquent cette année';
        }
        foreach ($contrats as $c) {
            $parts[] = 'contrat '.$c->name.($c->contrat_fin->lt($jour) ? ' terminé le ' : ' se termine le ').$c->contrat_fin->format('d/m/Y');
        }
        $empreinte = md5($aSaisir.'|'.$contrats->map(fn ($c) => $c->id.':'.$c->contrat_fin->toDateString())->implode(','));

        return NotificationService::diffuser('achats_a_saisir', $farm->id, 'Factures à suivre', ucfirst(implode(' · ', $parts)).'.',
            route('achats.factures.index', [], false), 'achats:'.$farm->id.':'.$empreinte);
    }

    /** The responsable's day: who came, on what, and what the open periods cost so far. */
    public function resumeJour(Farm $farm, Carbon $jour): int
    {
        if ($this->quinzainesDuJour($farm, $jour)->isEmpty()) {
            return 0;
        }
        $p = PointageDuJourService::pour($farm);
        $operations = collect($p['operations_jour'])->take(4)
            ->map(fn ($o) => ($o['abreviation'] ?: $o['operation']).' '.$o['effectif'])->implode(', ');
        $texte = $p['presents'].' présent(s)'
            .($p['a_preciser_jour'] > 0 ? ', dont '.$p['a_preciser_jour'].' « à préciser »' : '')
            .($operations !== '' ? '. Opérations : '.$operations : '')
            .'. Coût des périodes ouvertes : '.number_format($p['cout_periode']['total'], 0, ',', ' ').' DH.';

        return NotificationService::diffuser('resume_jour', $farm->id, 'Résumé du '.$jour->format('d/m'), $texte,
            route('dashboard', [], false), 'resume_jour:'.$farm->id.':'.$jour->toDateString());
    }
}
