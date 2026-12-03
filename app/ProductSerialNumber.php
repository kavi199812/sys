<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ProductSerialNumber extends Model
{
    public const STATUS_IN_STOCK = 'in_stock';
    public const STATUS_SOLD = 'sold';
    public const STATUS_RETURNED_TO_SUPPLIER = 'returned_to_supplier';
    public const STATUS_ADJUSTED = 'adjusted';

    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_OPENING_STOCK = 'opening_stock';
    public const SOURCE_STOCK_TRANSFER = 'stock_transfer';
    public const SOURCE_SELL_RETURN = 'sell_return';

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
        'sold_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(\App\Product::class, 'product_id');
    }

    public function variation()
    {
        return $this->belongsTo(\App\Variation::class, 'variation_id');
    }

    public function location()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'location_id');
    }

    public function purchase_transaction()
    {
        return $this->belongsTo(\App\Transaction::class, 'purchase_transaction_id');
    }

    public function purchase_line()
    {
        return $this->belongsTo(\App\PurchaseLine::class, 'purchase_line_id');
    }

    public function sell_transaction()
    {
        return $this->belongsTo(\App\Transaction::class, 'sell_transaction_id');
    }

    public function sell_line()
    {
        return $this->belongsTo(\App\TransactionSellLine::class, 'sell_line_id');
    }

    public function return_transaction()
    {
        return $this->belongsTo(\App\Transaction::class, 'return_transaction_id');
    }

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function histories()
    {
        return $this->hasMany(\App\SerialNumberHistory::class, 'serial_number_id')->orderBy('id', 'desc');
    }

    public function scopeForBusiness($query, $business_id)
    {
        return $query->where('business_id', $business_id);
    }

    public function scopeInStock($query)
    {
        return $query->where('status', self::STATUS_IN_STOCK);
    }

    public function scopeAtLocation($query, $location_id)
    {
        return $query->where('location_id', $location_id);
    }
}
