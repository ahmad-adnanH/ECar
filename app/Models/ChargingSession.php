<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ChargingSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_id', 'actual_start_time', 'actual_end_time', 'current_soc',
        'target_soc', 'energy_delivered_kwh', 'actual_power_kw', 'price_per_kwh',
        'charging_status', 'session_end_reason', 'grace_period_end_time',
        'overstay_fee_accrued', 'vacated_at', 'final_cost',
    ];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class, 'session_id');
    }
}
