<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ItemDiscountTier extends Model
{
    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'min_qty' => 'float',
        'max_qty' => 'float',
        'discount_percentage' => 'float',
        'effective_from' => 'date',
        'effective_to' => 'date',
    ];

    public function product()
    {
        return $this->belongsTo(\App\Product::class, 'product_id');
    }

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function scopeForBusiness($query, int $businessId)
    {
        return $query->where('business_id', $businessId);
    }

    public function scopeForProduct($query, int $productId)
    {
        return $query->where('product_id', $productId);
    }

    public function scopeEffectiveForWindow($query, string $windowStart, string $windowEnd)
    {
        return $query->whereDate('effective_from', '<=', $windowEnd)
            ->where(function ($q) use ($windowStart) {
                $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $windowStart);
            });
    }
}
