<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Station;
use App\Models\Charger;
use App\Models\Reservation;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Report;

class DashboardController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'general' => [
                    'total_users' => User::count(),
                    'total_stations' => Station::count(),
                    'total_chargers' => Charger::count(),
                ],
                'reservations' => [
                    'total' => Reservation::count(),
                    'confirmed' => Reservation::where('status', 'Confirmed')->count(),
                ],
                'charging_sessions' => [
                    'active_now' => ChargingSession::where('charging_status', 'InProgress')->count(),
                    'completed' => ChargingSession::where('charging_status', 'Completed')->count(),
                    'total_energy_kwh' => round(ChargingSession::sum('energy_delivered_kwh'), 2),
                ],
                'financials' => [
                    'total_revenue' => round(Payment::where('status', 'Paid')->sum('total_amount'), 2),
                ],
                'support' => [
                    'pending_reports' => Report::where('status', 'pending')->count(),
                ]
            ]
        ]);
    }
}
