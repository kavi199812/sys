<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class SerialNumberHistory extends Model
{
    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    public function serial_number_record()
    {
        return $this->belongsTo(\App\ProductSerialNumber::class, 'serial_number_id');
    }

    public function transaction()
    {
        return $this->belongsTo(\App\Transaction::class, 'transaction_id');
    }

    public function from_location()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'from_location_id');
    }

    public function to_location()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'to_location_id');
    }

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }
}
