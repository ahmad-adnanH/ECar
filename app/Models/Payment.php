<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'session_id', 'energy_cost', 'overstay_fee',
        'total_amount', 'payment_method', 'status',
        'transaction_reference', 'paid_at'
    ];

    public function session()
    {
        return $this->belongsTo(ChargingSession::class, 'session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
