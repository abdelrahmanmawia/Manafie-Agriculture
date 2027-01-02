<?php

namespace App\Observers;

use App\Models\Employee;
use App\Models\EmployeeChange;

/**
 * The history of a worker's file (employee_changes): who created, changed or removed it, when,
 * and what it was before and after — only the identity and pay fields (SUIVIS), so a worker
 * moved between équipes leaves no line. Query-builder updates bypass it, so a worker's file is
 * written through the model. Shown on the worker's page (EmployeeHistoriqueService).
 */
class EmployeeObserver
{
    public const SUIVIS = [
        'full_name', 'cin', 'cnss_number', 'dob', 'rib', 'bank_name', 'cin_photo_path', 'carte_statut',
        'enterprise_id', 'base_rate', 'complement', 'salaire_mensuel', 'is_active',
    ];

    public function created(Employee $employee): void
    {
        $this->trace($employee, 'created', null, array_filter($this->pick($employee->getAttributes()), fn ($v) => $v !== null && $v !== ''));
    }

    public function updated(Employee $employee): void
    {
        $apres = $this->pick($employee->getChanges());
        $avant = $this->pick(array_intersect_key($employee->getOriginal(), $apres));
        // A recalculated 100.00 against "100" isn't a change.
        $changes = array_keys(array_filter($apres, fn ($value, $champ) => $value !== ($avant[$champ] ?? null), ARRAY_FILTER_USE_BOTH));
        if ($changes) {
            $this->trace($employee, 'updated', array_intersect_key($avant, array_flip($changes)), array_intersect_key($apres, array_flip($changes)));
        }
    }

    public function deleted(Employee $employee): void
    {
        $this->trace($employee, 'deleted', $this->pick($employee->getOriginal()), null);
    }

    private function pick(array $attributes): array
    {
        $values = array_intersect_key($attributes, array_flip(self::SUIVIS));
        foreach ($values as $champ => $value) {
            $values[$champ] = match (true) {
                $value === null => null,
                $champ === 'is_active' => (bool) $value,
                $champ === 'enterprise_id' => (int) $value,
                in_array($champ, ['base_rate', 'complement', 'salaire_mensuel'], true) => round((float) $value, 2),
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                $champ === 'dob' => substr((string) $value, 0, 10),
                default => (string) $value,
            };
        }

        return $values;
    }

    private function trace(Employee $employee, string $action, ?array $avant, ?array $apres): void
    {
        EmployeeChange::create([
            'employee_id' => $employee->id,
            'farm_id' => $employee->farm_id,
            'action' => $action,
            'avant' => $avant,
            'apres' => $apres,
            'user_id' => auth()->id(),
        ]);
    }
}
