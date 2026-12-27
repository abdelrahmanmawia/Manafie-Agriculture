<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockAlert;

class StockAlertService
{
    /** The units as the app writes them (`UNIT_TYPE_LABELS` in stockLabels.js): the notification is read as is. */
    private const UNITES = ['kg' => 'kg', 'tonnes' => 'tonnes', 'liters' => 'litres', 'meters' => 'mètres', 'units' => 'unités', 'boxes' => 'boîtes', 'bags' => 'sacs', 'rolls' => 'rouleaux'];

    /**
     * Keep the low_stock alert for a product in sync with its current stock level.
     * Called after every write that changes quantity_on_hand, since alerts were previously
     * never generated automatically (seed data only) and stock could silently sit below
     * min_stock_level with no alert ever appearing.
     */
    public static function syncLowStock(Product $product): void
    {
        $currentStock = (float) $product->stockInventory()->sum('quantity_on_hand');
        $minStock = (float) ($product->min_stock_level ?? 0);

        $existing = StockAlert::where('product_id', $product->id)
            ->where('alert_type', 'low_stock')
            ->where('is_resolved', false)
            ->first();

        // No minimum set (0) means nothing to watch: no alert, and an old one is cleared.
        if ($minStock > 0 && $currentStock <= $minStock) {
            if ($existing) {
                $existing->update([
                    'threshold_value' => $minStock,
                    'current_value' => $currentStock,
                ]);
            } else {
                $alert = StockAlert::create([
                    'product_id' => $product->id,
                    'alert_type' => 'low_stock',
                    'threshold_value' => $minStock,
                    'current_value' => $currentStock,
                    'is_resolved' => false,
                ]);
                // Told once, when it goes under: the alert stays open until the stock is back up.
                if ($product->farm_id) {
                    $unite = self::UNITES[$product->unit_type] ?? (string) $product->unit_type;
                    NotificationService::diffuser('stock_faible', $product->farm_id, 'Stock faible : '.$product->name,
                        'Il reste '.rtrim(rtrim(number_format($currentStock, 2, ',', ' '), '0'), ',').' '.$unite.' (minimum '.rtrim(rtrim(number_format($minStock, 2, ',', ' '), '0'), ',').' '.$unite.').',
                        route('stock.inventory.index', ['low_stock' => 1], false), 'stock_faible:'.$alert->id);
                }
            }
        } elseif ($existing) {
            // Stock recovered above the threshold — the condition that raised this alert no
            // longer holds, so clear it automatically instead of leaving a stale alert around.
            $existing->resolve();
        }
    }
}
