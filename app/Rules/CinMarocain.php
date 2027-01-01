<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Moroccan CIN (carte nationale): one or two letters, then digits — "Z123456", "ZZ12345",
 * "ZZ123456". Saved in capitals without spaces (normaliser()). Anything else is refused; a number
 * of an unusual length (fewer than 7 characters in all, or more than 6 digits — usually a digit
 * typed short or twice) isn't, but the form asks to confirm it (avertissement(),
 * EmployeeController's `confirmer_cin`). Only a new value is checked: a CIN saved before this rule
 * ($actuel) doesn't block editing the rest of the form. resources/js/Components/CinHint.jsx runs
 * the same checks as it's typed.
 */
class CinMarocain implements ValidationRule
{
    public function __construct(private ?string $actuel = null) {}

    public static function normaliser(?string $cin): string
    {
        return preg_replace('/[\s.\-\/]+/u', '', mb_strtoupper(trim((string) $cin)));
    }

    /** Why this CIN can't be right, or null. */
    public static function erreur(?string $cin): ?string
    {
        $cin = self::normaliser($cin);
        if ($cin === '') {
            return null;
        }

        return preg_match('/^[A-Z]{1,2}[0-9]{1,8}$/', $cin)
            ? null
            : 'Le CIN commence par une ou deux lettres, suivies de chiffres seulement (ex. Z123456).';
    }

    /** Why this CIN looks unusual (to confirm, not refused), or null. */
    public static function avertissement(?string $cin): ?string
    {
        $cin = self::normaliser($cin);
        if ($cin === '' || self::erreur($cin)) {
            return null;
        }
        $chiffres = strlen(preg_replace('/^[A-Z]+/', '', $cin));
        if (strlen($cin) >= 7 && $chiffres <= 6) {
            return null;
        }

        return $chiffres > 6
            ? "Ce CIN a {$chiffres} chiffres après les lettres : une carte en a au plus 6. Vérifiez-le sur la carte."
            : 'Ce CIN est court ('.strlen($cin).' caractères) : une carte en a en général 7 ou 8 (1 ou 2 lettres puis 5 ou 6 chiffres). Vérifiez-le sur la carte.';
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::normaliser($value) === self::normaliser($this->actuel)) {
            return;
        }
        if ($erreur = self::erreur((string) $value)) {
            $fail($erreur);
        }
    }
}
