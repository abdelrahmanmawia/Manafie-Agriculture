<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeChange;
use App\Models\Enterprise;

/**
 * A worker's file history (employee_changes, EmployeeObserver) as the worker's page shows it:
 * newest first, each change with who made it and its fields in French. A RIB only shows its last
 * 4 digits — enough to see that it changed, not a way to read back the old one.
 */
class EmployeeHistoriqueService
{
    public const LIBELLES = [
        'full_name' => 'Nom', 'cin' => 'CIN', 'cnss_number' => 'N° CNSS', 'dob' => 'Date de naissance',
        'rib' => 'RIB', 'bank_name' => 'Banque', 'cin_photo_path' => 'Photo de la CIN', 'carte_statut' => 'Carte nationale',
        'enterprise_id' => 'Division', 'base_rate' => 'Brut / jour', 'complement' => 'Complément',
        'salaire_mensuel' => 'Salaire mensuel', 'is_active' => 'Statut',
    ];

    public const ACTIONS = ['created' => 'Fiche créée', 'updated' => 'Modifiée', 'deleted' => 'Fiche supprimée'];

    public function pour(Employee $employee, int $limite = 50): array
    {
        $changes = EmployeeChange::with('user:id,name')->where('employee_id', $employee->id)
            ->orderByDesc('id')->limit($limite)->get();
        $divisions = Enterprise::whereIn('id', $changes->flatMap(fn ($c) => [$c->avant['enterprise_id'] ?? null, $c->apres['enterprise_id'] ?? null])->filter()->unique())
            ->pluck('name', 'id');

        return $changes->map(fn (EmployeeChange $c) => [
            'id' => $c->id,
            'date' => $c->created_at?->format('Y-m-d H:i'),
            'action' => self::ACTIONS[$c->action] ?? $c->action,
            'par' => $c->user?->name ?? 'Système',
            'lignes' => collect(array_keys(($c->apres ?? []) + ($c->avant ?? [])))
                ->filter(fn ($champ) => isset(self::LIBELLES[$champ]))
                ->map(fn ($champ) => $champ === 'cin_photo_path' && ($c->avant[$champ] ?? null) && ($c->apres[$champ] ?? null)
                    ? ['champ' => self::LIBELLES[$champ], 'avant' => 'ancienne photo', 'apres' => 'nouvelle photo']
                    : [
                        'champ' => self::LIBELLES[$champ],
                        'avant' => $this->valeur($champ, $c->avant[$champ] ?? null, $divisions),
                        'apres' => $this->valeur($champ, $c->apres[$champ] ?? null, $divisions),
                    ])->values()->all(),
        ])->all();
    }

    private function valeur(string $champ, mixed $valeur, $divisions): ?string
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }

        return match ($champ) {
            'rib' => '••••'.substr((string) $valeur, -4),
            'cin_photo_path' => 'oui',
            'carte_statut' => \App\Http\Controllers\EmployeeController::STATUTS_CARTE[$valeur] ?? (string) $valeur,
            'is_active' => $valeur ? 'Actif' : 'Inactif',
            'enterprise_id' => $divisions[$valeur] ?? "#{$valeur}",
            'base_rate', 'complement', 'salaire_mensuel' => number_format((float) $valeur, 2, ',', ' ').' DH',
            'dob' => \Carbon\Carbon::parse($valeur)->format('d/m/Y'),
            default => (string) $valeur,
        };
    }
}
