<?php

namespace App\Services;

use App\Models\FactureLigne;
use App\Models\FuelTransaction;
use App\Models\Product;
use App\Models\StockInventory;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Prices the stock from the bills. The magasinier records réceptions in quantities (MasquerPrix:
 * no price shown nor taken from him); the responsable d'achat enters the purchase bills' products
 * (facture_lignes). A réception is priced by a line of the same supplier and product: each line,
 * oldest bill first, takes the oldest réceptions not priced yet as long as they fit its quantity
 * (stock_movements.facture_ligne_id). A réception no line covers is "à valoriser": recorded by
 * someone who doesn't see prices (the magasinier), it is at the reference price (the product's
 * unit_cost: the latest bill line's price) until its bill comes; a price typed by someone who sees
 * them (the super admin) is kept.
 *
 * Once a réception's price changes, the CUMP is no longer what it was: rejouer() replays the
 * product's movements in the order they were written (as stockIn / annuler / the counts did),
 * re-pricing every sortie, fill-up and count at the CUMP of its time, and leaves the inventory's
 * average_cost where the replay ends. Quantities are never touched.
 */
class ValorisationStockService
{
    /** Tolerance on a line's quantity (quantities are kept to the centième). */
    private const MARGE = 0.01;

    /**
     * After a bill or a réception changed: re-matches each (product, supplier) given and replays
     * the products concerned. $paires = [[product_id, supplier_id], …]. Runs in a transaction.
     */
    public function revaloriser(array $paires): void
    {
        $paires = collect($paires)->filter(fn ($p) => $p[0] && $p[1])
            ->map(fn ($p) => [(int) $p[0], (int) $p[1]])->unique(fn ($p) => $p[0].'-'.$p[1])->values();
        if ($paires->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($paires) {
            $produits = $paires->pluck(0)->unique();
            // The reference first: a réception left unmatched takes it.
            foreach ($produits as $productId) {
                $this->prixDeReference($productId);
            }
            foreach ($paires as [$productId, $supplierId]) {
                $this->rapprocher($productId, $supplierId);
            }
            foreach ($produits as $productId) {
                $this->rejouer($productId);
            }
        });
    }

    /** Matches a supplier's réceptions of a product with its bill lines (see the class). */
    public function rapprocher(int $productId, int $supplierId): void
    {
        $receptions = StockMovement::with('performedBy')->where('product_id', $productId)->where('supplier_id', $supplierId)
            ->where('movement_type', 'in')->whereNull('reference_type')
            ->orderBy('date')->orderBy('id')->lockForUpdate()->get();

        $lignes = FactureLigne::query()->select('facture_lignes.*')
            ->join('factures', 'factures.id', '=', 'facture_lignes.facture_id')
            ->where('facture_lignes.product_id', $productId)->where('factures.supplier_id', $supplierId)
            ->whereIn('factures.type', FactureService::TYPES_LIGNES)
            ->orderBy('factures.date_ref')->orderBy('factures.id')->orderBy('facture_lignes.id')->get();

        // A cancelled réception isn't stock any more: it frees its line and keeps its price
        // (its annulation adjustment took it out at that price).
        $libres = $receptions->whereNull('annulation_id')->values();
        $affectation = [];
        $i = 0;
        foreach ($lignes as $ligne) {
            $reste = (float) $ligne->quantite;
            while ($i < $libres->count() && (float) $libres[$i]->quantity <= $reste + self::MARGE) {
                $affectation[$libres[$i]->id] = $ligne;
                $reste -= (float) $libres[$i]->quantity;
                $i++;
            }
        }

        $reference = (float) (Product::withTrashed()->find($productId)?->unit_cost ?? 0);
        foreach ($receptions as $reception) {
            $ligne = $affectation[$reception->id] ?? null;
            if ($ligne) {
                $prix = (float) $ligne->prix_unitaire;
            } elseif ($reception->annulation_id || ($this->prixSaisi($reception) && ! $reception->facture_ligne_id)) {
                // Cancelled, or priced by hand and by no bill: keeps its price.
                $prix = (float) $reception->unit_cost;
            } else {
                $prix = $reference;
            }
            $reception->facture_ligne_id = $ligne?->id;
            $reception->unit_cost = $prix;
            $reception->total_cost = round($prix * (float) $reception->quantity, 2);
            if ($reception->isDirty()) {
                $reception->save();
            }
        }
    }

    /** Whoever recorded it could type its price (MasquerPrix took it from the others). */
    private function prixSaisi(StockMovement $reception): bool
    {
        return (bool) $reception->performedBy?->voitPrix();
    }

    /** The product's reference price: its latest bill line's (latest bill, then latest line). */
    public function prixDeReference(int $productId): void
    {
        $prix = $this->dernierPrix($productId);
        if ($prix !== null) {
            Product::withTrashed()->whereKey($productId)->update(['unit_cost' => $prix]);
        }
    }

    private function dernierPrix(int $productId, array $sauf = []): ?float
    {
        $prix = FactureLigne::query()->join('factures', 'factures.id', '=', 'facture_lignes.facture_id')
            ->where('facture_lignes.product_id', $productId)->whereIn('factures.type', FactureService::TYPES_LIGNES)
            ->when($sauf, fn ($q) => $q->whereNotIn('facture_lignes.id', $sauf))
            ->orderByDesc('factures.date_ref')->orderByDesc('factures.id')->orderByDesc('facture_lignes.id')
            ->value('facture_lignes.prix_unitaire');

        return $prix === null ? null : (float) $prix;
    }

    /**
     * Before bill lines are deleted (a bill removed, or its lines replaced): their réceptions go
     * back to the reference price without them — the foreign key alone would only unlink them,
     * leaving the old bill's price. revaloriser() then matches them again.
     */
    public function liberer(array $ligneIds): void
    {
        if (! $ligneIds) {
            return;
        }
        $receptions = StockMovement::whereIn('facture_ligne_id', $ligneIds)->lockForUpdate()->get();
        foreach ($receptions->groupBy('product_id') as $productId => $lot) {
            $prix = $this->dernierPrix((int) $productId, $ligneIds)
                ?? (float) (Product::withTrashed()->find($productId)?->unit_cost ?? 0);
            foreach ($lot as $reception) {
                $reception->update([
                    'facture_ligne_id' => null,
                    // A cancelled one keeps its price (see rapprocher()).
                    'unit_cost' => $reception->annulation_id ? $reception->unit_cost : $prix,
                    'total_cost' => $reception->annulation_id ? $reception->total_cost : round($prix * (float) $reception->quantity, 2),
                ]);
            }
        }
    }

    /**
     * Replays the product's movements in creation order (see the class) and returns the CUMP it
     * ends on; with $ecrire = false nothing is written (a check that the replay finds today's).
     */
    public function rejouer(int $productId, bool $ecrire = true): ?float
    {
        $mouvements = StockMovement::where('product_id', $productId)->orderBy('id')->get();
        // An annulation adjustment takes its réception back out at that réception's price.
        $annulees = $mouvements->whereNotNull('annulation_id')->keyBy('annulation_id');
        $reference = (float) (Product::withTrashed()->find($productId)?->unit_cost ?? 0);

        $qte = 0.0;
        $cump = null;
        foreach ($mouvements as $m) {
            $q = (float) $m->quantity;
            $cout = null;
            if ($m->movement_type === 'in') {
                $cout = (float) $m->unit_cost;
                $nouvelle = $qte + $q;
                $cump = round($nouvelle > 0 ? (($cump ?? 0) * $qte + $cout * $q) / $nouvelle : $cout, 2);
                $qte = $nouvelle;
            } elseif ($m->movement_type === 'adjustment' && $annulees->has($m->id)) {
                $cout = (float) $annulees[$m->id]->unit_cost;
                $reste = round($qte + $q, 2);
                if ($reste > 0) {
                    $cump = round(max(0, $qte * ($cump ?? 0) + $q * $cout) / $reste, 2);
                }
                $qte = $reste;
            } elseif ($m->movement_type === 'adjustment') {
                // A count: at the CUMP; on an empty stock its value becomes the CUMP.
                $cout = $cump ?? $reference;
                if ($q > 0 && ($qte <= 0 || $cump === null)) {
                    $cump = round($cout, 2);
                }
                $qte += $q;
            } else {
                $cout = $cump ?? $reference;
                $qte -= $q;
            }

            if ($ecrire && $m->movement_type !== 'in') {
                $total = round($cout * $q, 2);
                if (abs((float) $m->unit_cost - $cout) > 0.004 || abs((float) $m->total_cost - $total) > 0.004) {
                    $m->update(['unit_cost' => $cout, 'total_cost' => $total]);
                    if ($m->reference_type === 'fuel_transaction' && $m->reference_id) {
                        FuelTransaction::whereKey($m->reference_id)->update(['unit_price_per_liter' => $cout, 'total_cost' => $total]);
                    }
                }
            }
        }

        if ($ecrire && $cump !== null) {
            StockInventory::where('product_id', $productId)->update(['average_cost' => $cump]);
        }

        return $cump;
    }

    /** The farm's réceptions no bill line prices yet (not cancelled), for the responsable d'achat. */
    public static function aValoriser(int $farmId)
    {
        return StockMovement::query()->where('movement_type', 'in')->whereNull('reference_type')
            ->whereNull('annulation_id')->whereNull('facture_ligne_id')
            ->whereHas('product', fn ($q) => $q->where('farm_id', $farmId));
    }
}
