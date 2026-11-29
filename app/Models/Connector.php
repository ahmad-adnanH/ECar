<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Connector extends Model
{
    use HasFactory;

    protected $fillable = [
        'charger_id', 'connector_number', 'connector_type',
        'power_type', 'max_power_kw', 'status'
    ];

    public function charger()
    {
        return $this->belongsTo(Charger::class);
    }
}
