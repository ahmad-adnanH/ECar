<?php

use Illuminate\Support\Facades\Route;

// الصفحة الرئيسية الافتراضية
Route::get('/', function () {
    return view('welcome');
});

// مسار شاشة محاكاة الشاحن
Route::view('/charger', 'charger');
