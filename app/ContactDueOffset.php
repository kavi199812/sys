<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ContactDueOffset extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
        'offset_date' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function created_by_user()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments()
    {
        return $this->hasMany(TransactionPayment::class, 'due_offset_id');
    }
}
