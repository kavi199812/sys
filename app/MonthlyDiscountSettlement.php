<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class MonthlyDiscountSettlement extends Model
{
    public const STATUS_OPEN = 'OPEN';
    public const STATUS_SETTLED = 'SETTLED';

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
        'settled_at' => 'datetime',
        'summary_meta' => 'array',
    ];

    public function settled_by_user()
    {
        return $this->belongsTo(\App\User::class, 'settled_by');
    }

    public function scopeForBusiness($query, int $businessId)
    {
        return $query->where('business_id', $businessId);
    }
}
