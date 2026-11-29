<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class SystemNotification extends Model
{
    protected $table = 'notifications';
    protected $fillable = ['user_id', 'title', 'body', 'type', 'read_at'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
