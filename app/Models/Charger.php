<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Charger extends Model
{
    use HasFactory;

    protected $fillable = [
        'station_id',
        'code',
        'manufacturer',
        'model',
        'serial_number',
        'firmware_version',
        'type',
        'max_power_kw',
        'status',
    ];

    public function station()
    {
        return $this->belongsTo(Station::class);
    }

    public function connectors()
    {
        return $this->hasMany(Connector::class);
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }
}
