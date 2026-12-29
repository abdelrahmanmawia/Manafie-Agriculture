<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'farm_id',
        'name',
        'image',
        'category_id',
        'unit_type',
        'min_stock_level',
        'unit_cost',
        'matiere_active',
        'dar_jours',
        'composition',
        'densite',
        'is_active',
    ];

    protected $casts = [
        'min_stock_level' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'is_active' => 'boolean',
        'composition' => 'array',
        'densite' => 'float',
    ];

    protected $appends = ['image_url'];

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function stockInventory()
    {
        return $this->hasMany(StockInventory::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function stockAlerts()
    {
        return $this->hasMany(StockAlert::class);
    }

    public function fuelTransactions()
    {
        return $this->hasMany(FuelTransaction::class);
    }

    public function getCurrentStockAttribute()
    {
        return $this->stockInventory()->sum('quantity_on_hand');
    }

    public function getImageUrlAttribute()
    {
        return $this->image ? Storage::disk('public')->url($this->image) : null;
    }

    public function isLowStock()
    {
        // Low only against a minimum someone set: a product with none (0) is never "low", even
        // at 0 — the inventory shows it "Épuisé" / "Seuil non défini" instead.
        return (float) $this->min_stock_level > 0 && $this->current_stock <= $this->min_stock_level;
    }
}
