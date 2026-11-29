@extends('layouts.panel')
@section('title', 'تعديل المحطة - ECar')
@section('header', '✏️ تعديل بيانات المحطة: ' . $station->name)

@section('content')
    <div class="max-w-2xl bg-slate-900 border border-slate-800 rounded-2xl p-6">
        <form method="POST" action="{{ route('admin.stations.update', $station->id) }}" class="space-y-4 text-xs">
            @csrf
            @method('PUT')

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">اسم المحطة</label>
                    <input type="text" name="name" value="{{ old('name', $station->name) }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">المدينة</label>
                    <input type="text" name="city" value="{{ old('city', $station->city) }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                </div>
            </div>

            <div>
                <label class="block text-slate-300 mb-1 font-semibold">العنوان التفصيلي</label>
                <input type="text" name="address" value="{{ old('address', $station->address) }}" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-cyan-400 mb-1 font-semibold">خط العرض (Latitude)</label>
                    <input type="number" step="any" name="latitude" value="{{ old('latitude', $station->latitude) }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-cyan-300 font-mono focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-cyan-400 mb-1 font-semibold">خط الطول (Longitude)</label>
                    <input type="number" step="any" name="longitude" value="{{ old('longitude', $station->longitude) }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-cyan-300 font-mono focus:border-emerald-500 outline-none">
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">ساعات العمل</label>
                    <input type="text" name="working_hours" value="{{ old('working_hours', $station->working_hours) }}"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">حالة المحطة</label>
                    <select name="status" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                        <option value="Active" {{ $station->status === 'Active' ? 'selected' : '' }}>نشطة (Active)</option>
                        <option value="Maintenance" {{ $station->status === 'Maintenance' ? 'selected' : '' }}>صيانة (Maintenance)</option>
                        <option value="Inactive" {{ $station->status === 'Inactive' ? 'selected' : '' }}>غير نشطة (Inactive)</option>
                    </select>
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">المرافق المتوفرة (Facilities)</label>
                    <input type="text" name="facilities" value="{{ old('facilities', $station->facilities) }}" placeholder="مثال: كافيه، واي فاي، استراحة"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">معلومات التواصل (Contact Info)</label>
                    <input type="text" name="contact_info" value="{{ old('contact_info', $station->contact_info) }}" placeholder="09xxxxxxxx"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">
                </div>
            </div>

            <div>
                <label class="block text-slate-300 mb-1 font-semibold">وصف إضافي (اختياري)</label>
                <textarea name="description" rows="3"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none">{{ old('description', $station->description) }}</textarea>
            </div>

            <div class="flex items-center gap-3 pt-2">
                <button type="submit" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black px-6 py-2.5 rounded-xl">
                    حفظ التعديلات
                </button>
                <a href="{{ route('stations.page') }}" class="bg-slate-800 hover:bg-slate-700 text-slate-300 px-5 py-2.5 rounded-xl">
                    إلغاء والعودة
                </a>
            </div>
        </form>
    </div>
@endsection
