<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Vehicle;

class VehicleController extends Controller
{
    // عرض سيارات المستخدم الحالي
    public function index()
    {
        $vehicles = Vehicle::where('user_id', auth()->id())->get();
        return response()->json([
            'success' => true,
            'data' => $vehicles
        ]);
    }

    // إضافة سيارة جديدة للمستخدم
    public function store(Request $request)
    {
        $request->validate([
            'manufacturer' => 'required|string|max:255',
            'model' => 'required|string|max:255',
            'year' => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max' => 'nullable|numeric|min:0',
            'dc_max' => 'nullable|numeric|min:0',
            'connectors' => 'nullable|string',
        ]);

        $vehicle = Vehicle::create([
            'user_id' => auth()->id(),
            'manufacturer' => $request->manufacturer,
            'model' => $request->model,
            'year' => $request->year ?? 2024,
            'battery_capacity' => $request->battery_capacity,
            'ac_max' => $request->ac_max ?? 0,
            'dc_max' => $request->dc_max ?? 0,
            'connectors' => $request->connectors ?? 'CCS2, Type 2',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم إضافة السيارة بنجاح',
            'data' => $vehicle
        ], 201);
    }
}
