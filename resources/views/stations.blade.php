@extends('layouts.panel')
@section('title', 'إدارة المحطات والخريطة - ECar')
@section('header', '🏢 إدارة محطات الشحن والخريطة التفاعلية')

@section('content')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

    <div class="grid lg:grid-cols-3 gap-6">
        <!-- نموذج إضافة محطة مع التقاط الموقع من الخريطة -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 h-fit shadow-xl">
            <h3 class="font-bold text-sm text-emerald-400 mb-3">➕ إضافة محطة شحن جديدة</h3>
            <p class="text-[11px] text-slate-400 mb-4">💡 انقر على الخريطة لتحديد موقع المحطة تلقائياً أو اضغط زر موقعي الحالي.</p>

            <form method="POST" action="{{ route('admin.stations.store') }}" class="space-y-3 text-xs">
                @csrf
                <div>
                    <label class="block text-slate-400 mb-1">اسم المحطة</label>
                    <input type="text" name="name" required placeholder="مثال: محطة المزة السريعة" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white focus:border-emerald-500 outline-none">
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-slate-400 mb-1">المدينة</label>
                        <input type="text" name="city" required placeholder="دمشق" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white focus:border-emerald-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">ساعات العمل</label>
                        <input type="text" name="working_hours" value="24/7" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white focus:border-emerald-500 outline-none">
                    </div>
                </div>
                <div>
                    <label class="block text-slate-400 mb-1">العنوان التفصيلي</label>
                    <input type="text" name="address" required placeholder="أوتوستراد المزة - جانب الحديقة" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white focus:border-emerald-500 outline-none">
                </div>

                <!-- إحداثيات الخريطة (تُملأ تلقائياً بالنقر على الخريطة) -->
                <div class="bg-slate-950 border border-slate-800 rounded-xl p-3 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-emerald-400">📍 إحداثيات الموقع (GPS)</span>
                        <button type="button" onclick="pickMyCurrentLocation()" class="text-[11px] bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-2 py-1 rounded-lg hover:bg-emerald-500/30">
                            تحديد موقعي الحالي
                        </button>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-slate-500 text-[10px] mb-0.5">خط العرض (Latitude)</label>
                            <input type="number" step="any" id="lat_input" name="latitude" value="33.5138" required class="w-full bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-cyan-300 font-mono text-xs">
                        </div>
                        <div>
                            <label class="block text-slate-500 text-[10px] mb-0.5">خط الطول (Longitude)</label>
                            <input type="number" step="any" id="lng_input" name="longitude" value="36.2765" required class="w-full bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-cyan-300 font-mono text-xs">
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-slate-400 mb-1">الحالة</label>
                    <select name="status" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white focus:border-emerald-500 outline-none">
                        <option value="Active">نشطة ومتاحة (Active)</option>
                        <option value="Maintenance">تحت الصيانة (Maintenance)</option>
                        <option value="Inactive">غير نشطة (Inactive)</option>
                    </select>
                </div>

                <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2.5 rounded-xl transition shadow-lg shadow-emerald-500/10">
                    حفظ المحطة وإضافتها للخريطة
                </button>
            </form>
        </div>

        <!-- الخريطة التفاعلية + قائمة المحطات -->
        <div class="lg:col-span-2 space-y-6">
            <!-- صندوق الخريطة -->
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-xl space-y-3">
                <div class="flex items-center justify-between">
                    <h3 class="font-bold text-sm text-white">🗺️ خريطة مواقع المحطات (انقر على أي نقطة لتحديد إحداثيات محطة جديدة)</h3>
                    <div class="flex items-center gap-2 text-[11px]">
                        <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300">🟢 متاحة</span>
                        <span class="px-2 py-0.5 rounded bg-amber-500/20 text-amber-300">🟡 صيانة</span>
                    </div>
                </div>
                <div id="adminStationsMap" class="w-full h-80 rounded-xl border border-slate-800 z-0"></div>
            </div>

            <!-- قائمة المحطات المسجلة -->
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-xl">
                <h3 class="font-bold text-sm text-white mb-4">قائمة المحطات المسجلة ({{ isset($stations) ? $stations->count() : 0 }})</h3>
                <div class="space-y-3">
                    @forelse($stations ?? [] as $st)
                        <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 flex items-center justify-between text-xs">
                            <div class="space-y-1">
                                <div class="font-bold text-sm text-white">
                                    {{ $st->name }}
                                    <span class="text-emerald-400 text-xs">({{ $st->city }})</span>
                                </div>
                                <div class="text-slate-400">العنوان: {{ $st->address }} | الدوام: {{ $st->working_hours }}</div>
                                <div class="text-slate-500">
                                    عدد الشواحن: <span class="text-cyan-400 font-bold">{{ $st->chargers->count() }}</span> |
                                    الإحداثيات: <span class="font-mono text-slate-400">{{ $st->latitude ?? '33.5138' }}, {{ $st->longitude ?? '36.2765' }}</span>
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="focusStation({{ $st->latitude ?? 33.5138 }}, {{ $st->longitude ?? 36.2765 }})" class="bg-cyan-500/20 hover:bg-cyan-500/30 text-cyan-300 px-3 py-1.5 rounded-lg font-bold">
                                    عرض بالخريطة
                                </button>
                                <a href="{{ route('stations.edit', $st->id) }}" class="bg-slate-800 hover:bg-slate-700 text-slate-200 px-3 py-1.5 rounded-lg font-bold">
                                    تعديل
                                </a>
                                <form method="POST" action="{{ route('admin.stations.destroy', $st->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="bg-rose-500/20 hover:bg-rose-500/30 text-rose-300 px-3 py-1.5 rounded-lg font-bold">
                                        حذف
                                    </button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <div class="p-8 text-center text-slate-500 text-sm">لا توجد محطات مسجلة حتى الآن.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    @php
        $mapStations = ($stations ?? collect())->map(function($s) {
            return [
                'id' => $s->id,
                'name' => $s->name,
                'city' => $s->city,
                'address' => $s->address,
                'status' => $s->status,
                'lat' => (float) ($s->latitude ?? 33.5138),
                'lng' => (float) ($s->longitude ?? 36.2765),
                'chargers_count' => $s->chargers->count(),
                'available_count' => $s->chargers->where('status', 'Available')->count(),
            ];
        })->values();
    @endphp

   <script>
        const stationsData = @json($mapStations);
        const DAMASCUS_LAT = 33.5138;
        const DAMASCUS_LNG = 36.2765;

        function isInsideSyria(lat, lng) {
            return (lat >= 32.0 && lat <= 37.6 && lng >= 35.0 && lng <= 42.5);
        }

        const defaultLat = (stationsData.length && isInsideSyria(stationsData[0].lat, stationsData[0].lng))
            ? stationsData[0].lat : DAMASCUS_LAT;
        const defaultLng = (stationsData.length && isInsideSyria(stationsData[0].lat, stationsData[0].lng))
            ? stationsData[0].lng : DAMASCUS_LNG;

        const map = L.map('adminStationsMap').setView([defaultLat, defaultLng], 13);

        L.tileLayer('https://{s}.google.com/vt/lyrs=m&hl=ar&x={x}&y={y}&z={z}', {
            maxZoom: 20,
            subdomains: ['mt0', 'mt1', 'mt2', 'mt3'],
            attribution: '© Google Maps - ECar Syria'
        }).addTo(map);

        let pickerMarker = L.marker([defaultLat, defaultLng], { draggable: true }).addTo(map);
        pickerMarker.bindPopup('<b>📍 موقع المحطة الجديدة (دمشق)</b><br>اسحب الدبوس أو انقر على الخريطة').openPopup();

        function updateInputs(lat, lng) {
            document.getElementById('lat_input').value = lat.toFixed(6);
            document.getElementById('lng_input').value = lng.toFixed(6);
        }

        updateInputs(defaultLat, defaultLng);

        map.on('click', function(e) {
            pickerMarker.setLatLng(e.latlng);
            updateInputs(e.latlng.lat, e.latlng.lng);
        });

        pickerMarker.on('dragend', function() {
            const pos = pickerMarker.getLatLng();
            updateInputs(pos.lat, pos.lng);
        });

        stationsData.forEach(st => {
            const lat = isInsideSyria(st.lat, st.lng) ? st.lat : DAMASCUS_LAT;
            const lng = isInsideSyria(st.lat, st.lng) ? st.lng : DAMASCUS_LNG;

            const color = st.status === 'Active' ? '#10b981' : '#f59e0b';
            const circle = L.circleMarker([lat, lng], {
                radius: 10,
                fillColor: color,
                color: '#0f172a',
                weight: 2,
                fillOpacity: 0.95
            }).addTo(map);

            circle.bindPopup(`
                <div style="text-align:right; font-family:Cairo,sans-serif; min-width:170px;">
                    <div style="font-weight:bold; font-size:13px;">⚡ ${st.name}</div>
                    <div style="font-size:11px; color:#475569;">${st.city} - ${st.address}</div>
                    <div style="font-size:11px; margin-top:4px; color:#059669; font-weight:bold;">
                        الشواحن المتاحة: ${st.available_count} من ${st.chargers_count}
                    </div>
                </div>
            `);
        });

        function focusStation(lat, lng) {
            if (!isInsideSyria(lat, lng)) {
                lat = DAMASCUS_LAT;
                lng = DAMASCUS_LNG;
            }
            map.setView([lat, lng], 16);
        }

        function pickMyCurrentLocation() {
            // التمركز مباشرة في وسط دمشق بدلاً من موقع الـ IP الخارجي
            map.setView([DAMASCUS_LAT, DAMASCUS_LNG], 15);
            pickerMarker.setLatLng([DAMASCUS_LAT, DAMASCUS_LNG]);
            updateInputs(DAMASCUS_LAT, DAMASCUS_LNG);
        }
    </script>
@endsection
