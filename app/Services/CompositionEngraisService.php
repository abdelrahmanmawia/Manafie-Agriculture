<?php

namespace App\Services;

use App\Models\Product;

/**
 * A fertiliser's composition (products.composition: % by weight of each element) and what a
 * quantity of it brings: its weight in kg (kg, tonnes, or litres × products.densite), times each
 * element's %. A product whose weight can't be known (no composition, litres without a density,
 * sacs…) brings nothing and says why (manque()), so a report never reads a partial total as whole.
 */
class CompositionEngraisService
{
    /** The elements, in the order fertiliser labels give them: major, secondary, then trace. */
    public const ELEMENTS = [
        'N' => 'N', 'P2O5' => 'P₂O₅', 'K2O' => 'K₂O', 'CaO' => 'CaO', 'MgO' => 'MgO', 'SO3' => 'SO₃',
        'Fe' => 'Fe', 'Zn' => 'Zn', 'Mn' => 'Mn', 'B' => 'B', 'Cu' => 'Cu', 'Mo' => 'Mo',
    ];

    /** The form's values kept: known elements with a % above 0, rounded; null when none. */
    public static function normaliser(?array $saisie): ?array
    {
        $composition = [];
        foreach (self::ELEMENTS as $code => $label) {
            $valeur = $saisie[$code] ?? null;
            if ($valeur !== null && $valeur !== '' && (float) $valeur > 0) {
                $composition[$code] = round((float) $valeur, 3);
            }
        }

        return $composition ?: null;
    }

    /** "N 15,5 · CaO 26": the composition as a label reads it. */
    public static function libelle(?array $composition): string
    {
        return collect(self::ELEMENTS)
            ->filter(fn ($label, $code) => isset($composition[$code]))
            ->map(fn ($label, $code) => $label.' '.str_replace('.', ',', (string) (float) $composition[$code]))
            ->implode(' · ');
    }

    /** The weight of a quantity of the product, in kg; null when its unit doesn't tell it. */
    public static function poidsKg(Product $product, float $quantite): ?float
    {
        return match ($product->unit_type) {
            'kg' => $quantite,
            'tonnes' => $quantite * 1000,
            'liters' => $product->densite > 0 ? $quantite * (float) $product->densite : null,
            default => null,
        };
    }

    /** Why the product's sorties bring no units: null when they do. */
    public static function manque(Product $product): ?string
    {
        if (! self::normaliser($product->composition)) {
            return 'composition non renseignée';
        }
        if ($product->unit_type === 'liters' && ! ($product->densite > 0)) {
            return 'densité (kg/L) non renseignée';
        }
        if (! in_array($product->unit_type, ['kg', 'tonnes', 'liters'], true)) {
            return 'compté en '.$product->unit_type.' : poids inconnu';
        }

        return null;
    }

    /** kg of each element in a quantity of the product: [code => kg], [] when it brings none. */
    public static function unites(Product $product, float $quantite): array
    {
        $composition = self::normaliser($product->composition);
        $poids = self::poidsKg($product, $quantite);
        if (! $composition || $poids === null) {
            return [];
        }

        return array_map(fn ($pourcentage) => $poids * $pourcentage / 100, $composition);
    }
}
