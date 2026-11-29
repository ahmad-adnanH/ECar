<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'assigned_to',
        'station_id',
        'session_id',
        'category',
        'subject',
        'message',
        'admin_reply',
        'status',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function station()
    {
        return $this->belongsTo(Station::class);
    }

    public function session()
    {
        return $this->belongsTo(ChargingSession::class, 'session_id');
    }
}
