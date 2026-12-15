<?php

namespace App\Models\Sales;

use App\Models\Inventory\Item as InventoryItem;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SalesProformaItem extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'sales_proforma_id',
        'inventory_item_id',
        'item_name',
        'item_code',
        'quantity',
        'unit_price',
        'vat_type',
        'vat_rate',
        'vat_amount',
        'discount_type',
        'discount_rate',
        'discount_amount',
        'subtotal',
        'line_total'
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'discount_rate' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    protected $attributes = [
        'vat_type' => 'no_vat',
        'discount_type' => 'percentage'
    ];

    // Relationships
    public function salesProforma()
    {
        return $this->belongsTo(SalesProforma::class);
    }

    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }

    // Auto-calculate line total when saving
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($item) {
            $item->computeTotals();
        });
    }

    public function computeTotals(): void
    {
        $subtotal = ($this->quantity ?? 0) * ($this->unit_price ?? 0);
        $this->subtotal = $subtotal;

        $this->vat_type = match ($this->vat_type) {
            'vat_inclusive', 'inclusive' => 'inclusive',
            'vat_exclusive', 'exclusive' => 'exclusive',
            default => 'no_vat',
        };

        $discountType = strtolower((string) ($this->discount_type ?? 'percentage'));
        if (in_array($discountType, ['percentage', 'percent', '', 'undefined', 'null'], true)) {
            $this->discount_type = 'percentage';
            $this->discount_amount = $subtotal * (($this->discount_rate ?? 0) / 100);
        } else {
            $this->discount_type = 'fixed';
            $fixedAmount = (float) ($this->discount_amount ?? $this->discount_rate ?? 0);
            $this->discount_amount = min($fixedAmount, $subtotal);
            $this->discount_rate = $subtotal > 0 ? ($this->discount_amount / $subtotal) * 100 : 0;
        }

        $afterDiscount = $subtotal - $this->discount_amount;

        if ($this->vat_type === 'inclusive' && ($this->vat_rate ?? 0) > 0) {
            $this->vat_amount = $afterDiscount - ($afterDiscount / (1 + (($this->vat_rate ?? 0) / 100)));
            $this->line_total = $afterDiscount;
        } elseif ($this->vat_type === 'exclusive' && ($this->vat_rate ?? 0) > 0) {
            $this->vat_amount = $afterDiscount * (($this->vat_rate ?? 0) / 100);
            $this->line_total = $afterDiscount + $this->vat_amount;
        } else {
            $this->vat_amount = 0;
            $this->line_total = $afterDiscount;
        }

        $this->total = $this->line_total;
    }
}
