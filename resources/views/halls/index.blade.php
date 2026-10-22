@extends('layouts.app')

@section('title', 'قائمة القاعات المتاحة')

@section('content')
<div class="mb-6 flex justify-between items-center">
    <h2 class="text-2xl font-bold text-gray-800">القاعات والمباني المتاحة</h2>

    {{-- إظهار زر "إضافة قاعة جديدة" للأدمن فقط --}}
    @if(auth()->check() && auth()->user()->is_admin)
        <a href="{{ route('halls.create') }}"
           class="bg-green-600 hover:bg-green-700 text-white font-bold py-2.5 px-4 rounded-lg shadow transition duration-200 flex items-center gap-2">
            ➕ إضافة قاعة جديدة
        </a>
    @endif
</div>

<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
    @forelse($halls as $hall)
        <div class="bg-white rounded-lg shadow-md overflow-hidden border border-gray-200 flex flex-col justify-between">

            <!-- تفاصيل القاعة -->
            <div class="p-6">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="text-xl font-bold text-blue-900">{{ $hall->name }}</h3>
                    <span class="bg-blue-100 text-blue-800 text-xs font-semibold px-2.5 py-1 rounded">
                        {{ $hall->hall_number }}
                    </span>
                </div>

                <p class="text-gray-600 text-sm mb-2">
                    📍 <span class="font-bold text-gray-700">المبنى:</span> {{ $hall->building }} |
                    <span class="font-bold text-gray-700">الطابق:</span> {{ $hall->floor }}
                </p>

                <p class="text-gray-700 text-sm mb-4">
                    👥 <span class="font-bold">السعة:</span> {{ $hall->capacity }} مقعد
                </p>
            </div>

            <!-- أزرار الإجراءات (حجز + تعليق + تعديل/حذف للأدمن) -->
            <div class="bg-gray-50 px-6 py-4 border-t border-gray-100 flex flex-col gap-2">

                <!-- الصف الأول: الحجز والتعليق لجميع المستخدمين -->
                <div class="flex gap-2 w-full">
                    <!-- زر حجز القاعة -->
                    <a href="{{ route('bookings.create', ['hall_id' => $hall->id]) }}"
                       class="flex-1 text-center bg-blue-600 hover:bg-blue-700 text-white font-semibold py-2 px-3 rounded-lg text-sm transition duration-200 shadow-sm flex items-center justify-center gap-1">
                        ➕ حجز القاعة
                    </a>

                    <!-- زر إضافة تعليق / تقييم -->
                    <a href="{{ route('reviews.create', ['hall_id' => $hall->id]) }}"
                       class="text-center bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-3 rounded-lg text-sm transition duration-200 flex items-center justify-center gap-1">
                        💬 تعليق
                    </a>
                </div>

                {{-- الصف الثاني: أزرار التحكم للأدمن فقط (تعديل + حذف) --}}
                @if(auth()->check() && auth()->user()->is_admin)
                    <div class="flex gap-2 w-full pt-2 border-t border-gray-200">
                        <!-- زر التعديل -->
                        <a href="{{ route('halls.edit', $hall->id) }}"
                           class="flex-1 text-center bg-amber-500 hover:bg-amber-600 text-white font-semibold py-1.5 px-3 rounded-lg text-xs transition duration-200 flex items-center justify-center gap-1">
                            ✏️ تعديل
                        </a>

                        <!-- زر الحذف -->
                        <form action="{{ route('halls.destroy', $hall->id) }}" method="POST" class="flex-1" onsubmit="return confirm('هل أنت تأكد من رغبتك في حذف هذه القاعة؟');">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                    class="w-full text-center bg-red-600 hover:bg-red-700 text-white font-semibold py-1.5 px-3 rounded-lg text-xs transition duration-200 flex items-center justify-center gap-1">
                                🗑️ حذف
                            </button>
                        </form>
                    </div>
                @endif

            </div>
        </div>
    @empty
        <div class="col-span-3 text-center py-12 bg-white rounded-lg shadow">
            <p class="text-gray-500 text-lg">لا توجد قاعات متاحة حالياً.</p>
        </div>
    @endforelse
</div>
@endsection
