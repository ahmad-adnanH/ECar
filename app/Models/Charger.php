<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Charger extends Model
{
    use HasFactory;

    protected $fillable = [
        'station_id', 'code', 'type', 'max_power_kw', 'status'
    ];

    public function station()
    {
        return $this->belongsTo(Station::class);
    }
}
