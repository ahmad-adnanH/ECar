<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'full_name',
        'phone',
        'email',
        'password',
        'status',
        'device_token',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    // علاقة المستخدم بالسيارات
    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    // علاقة المستخدم بالحجوزات
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    // علاقة المستخدم بالمحفظة (كل مستخدم له محفظة واحدة)
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }
}
