<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'vehicle_id', 'station_id', 'charger_id', 'connector_id',
        'date', 'start_time', 'arrival_deadline', 'current_soc_at_booking',
        'target_soc', 'energy_required_kwh', 'estimated_duration_min',
        'estimated_end_time', 'status', 'reminder_sent_at',
        'cancelled_by', 'cancellation_reason', 'cancelled_at',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function station()
    {
        return $this->belongsTo(Station::class);
    }

    public function charger()
    {
        return $this->belongsTo(Charger::class);
    }

    public function connector()
    {
        return $this->belongsTo(Connector::class);
    }

    public function session()
    {
        return $this->hasOne(ChargingSession::class, 'reservation_id');
    }
}
