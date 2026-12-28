<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prices are the responsable d'achat's business (User::voitPrix()): for an account that doesn't
 * see them — the magasinier, the technicien — the Stock, treatment-order and supplier pages get no
 * money at all. On the way in, a price it posts is dropped (the controllers then keep the stored
 * one, or take the product's reference price); on the way out, every money field is taken out of
 * the page's props, so hiding a column in a page is never what keeps a price secret. The reports
 * that are nothing but money are refused outright.
 */
class MasquerPrix
{
    /** Request fields an account without prices can't set. */
    public const ENTREES = ['unit_cost', 'cost', 'default_daily_rate'];

    /** Response keys holding money, wherever they sit in the props. */
    public const CLES = [
        'unit_cost', 'average_cost', 'total_cost', 'cost', 'cump', 'price', 'unit_price_per_liter',
        'daily_rate', 'default_daily_rate', 'maintenance_cost', 'parts_cost', 'fuel_cost',
        'total_value', 'valeur', 'sortiesMois', 'cost_per_hectare', 'cost_of_goods_sold', 'total_cost_sum',
        'cout', 'couts', 'cout_total', 'cout_ha', 'couts_ha',
        'montant_ttc', 'montant_ht', 'montant_tva', 'factures_sum_montant_ttc', 'ttc', 'a_payer',
        'prix_nuit', 'prix_jour', 'forfait', 'prix_unitaire',
    ];

    /** Pages that only show money. */
    public const RAPPORTS_PRIX = [
        'stock.reports.inventory-value', 'stock.reports.stock-turnover',
        'stock.reports.cost-per-hectare', 'stock.reports.cost-per-vehicle',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->voitPrix()) {
            return $next($request);
        }

        if (in_array($request->route()?->getName(), self::RAPPORTS_PRIX, true)) {
            abort(403, 'Les prix sont réservés aux achats.');
        }

        foreach (self::ENTREES as $cle) {
            $request->request->remove($cle);
            $request->query->remove($cle);
        }

        $response = $next($request);

        if ($response instanceof JsonResponse) {
            $response->setData(self::sansPrix($response->getData()));
        } elseif ($response instanceof \Illuminate\Http\Response && $response->getOriginalContent() instanceof \Illuminate\View\View
            && array_key_exists('page', $response->getOriginalContent()->getData())) {
            // A first visit: the page is rendered from the view's "page", its props scrubbed the
            // same way (through JSON, so they're what the browser would get).
            $vue = $response->getOriginalContent();
            // The root view reads $page['component']: an array on top, objects inside.
            // Rendered a second time: Ziggy's @routes prints its route table only once per request.
            \Tighten\Ziggy\BladeRouteGenerator::$generated = false;
            $response->setContent($vue->with('page', (array) self::sansPrix(json_decode(json_encode($vue->getData()['page'])))));
        }

        return $response;
    }

    /**
     * The data without its money keys, at any depth. Decoded as objects, not arrays, so an empty
     * object (`errors: {}`) stays one instead of coming back as a list.
     */
    public static function sansPrix(mixed $data): mixed
    {
        if (is_array($data)) {
            return array_map(fn ($v) => self::sansPrix($v), $data);
        }
        if (is_object($data)) {
            foreach (get_object_vars($data) as $cle => $valeur) {
                if (in_array($cle, self::CLES, true)) {
                    unset($data->{$cle});
                } else {
                    $data->{$cle} = self::sansPrix($valeur);
                }
            }
        }

        return $data;
    }

    /**
     * An array with its money set to 0 — for a workbook built from the same figures (an Excel
     * whose money cells are formatted to stay blank at 0), where taking the keys out would break it.
     */
    public static function prixAZero(array $data): array
    {
        foreach ($data as $cle => $valeur) {
            if (is_string($cle) && in_array($cle, self::CLES, true)) {
                $data[$cle] = is_array($valeur) ? array_map(fn () => 0, $valeur) : (is_numeric($valeur) || $valeur === null ? 0 : $valeur);
            } elseif (is_array($valeur)) {
                $data[$cle] = self::prixAZero($valeur);
            }
        }

        return $data;
    }
}
