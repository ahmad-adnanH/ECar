<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Station;

class StationController extends Controller
{
    // عرض قائمة المحطات
    public function index()
    {
        $stations = Station::with('chargers')->orderBy('created_at', 'desc')->get();
        return view('stations', compact('stations'));
    }

    // عرض واجهة الإضافة
    public function create()
    {
        return view('add-station');
    }

    // حفظ المحطة الجديدة
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'address' => 'required|string|max:255',
            'description' => 'nullable|string',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'working_hours' => 'nullable|string|max:255',
            'status' => 'required|in:Active,Maintenance,Inactive',
        ]);

        Station::create($request->all());

        return redirect('/admin/stations')->with('success', 'تم إضافة المحطة بنجاح');
    }

    // الدالة المفقودة: عرض واجهة التعديل
    public function edit($id)
    {
        $station = Station::findOrFail($id);
        return view('edit-station', compact('station'));
    }

    // حفظ التعديلات
    public function update(Request $request, $id)
    {
        $station = Station::findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'address' => 'required|string|max:255',
            'description' => 'nullable|string',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'working_hours' => 'nullable|string|max:255',
            'status' => 'required|in:Active,Maintenance,Inactive',
        ]);

        $station->update($request->all());

        return redirect('/admin/stations')->with('success', 'تم تعديل المحطة بنجاح');
    }

    // الدالة المفقودة: حذف المحطة
    public function destroy($id)
    {
        $station = Station::findOrFail($id);
        $station->delete();
        return redirect('/admin/stations')->with('success', 'تم حذف المحطة بنجاح');
    }
}
