@extends('layouts.app')

@section('content')
<div class="container my-5">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">إضافة قاعة جديدة</h5>
                    <a href="{{ route('halls.index') }}" class="btn btn-sm btn-light">العودة للستة</a>
                </div>
                <div class="card-body">

                    {{-- عرض الأخطاء --}}
                    @if ($errors->any())
                        <div class="alert alert-danger mb-4">
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form action="{{ route('halls.store') }}" method="POST">
                        @csrf

                        <!-- اسم القاعة -->
                        <div class="mb-3">
                            <label for="name" class="form-label">اسم القاعة</label>
                            <input type="text" name="name" id="name" class="form-control" value="{{ old('name') }}" placeholder="مثال: قاعة الخوارزمي" required>
                        </div>

                        <!-- رقم القاعة -->
                        <div class="mb-3">
                            <label for="hall_number" class="form-label">رقم القاعة</label>
                            <input type="text" name="hall_number" id="hall_number" class="form-control" value="{{ old('hall_number') }}" placeholder="مثال: A-101" required>
                        </div>

                        <!-- المبنى -->
                        <div class="mb-3">
                            <label for="building" class="form-label">المبنى</label>
                            <input type="text" name="building" id="building" class="form-control" value="{{ old('building') }}" placeholder="مثال: مبنى الهندسة" required>
                        </div>

                        <!-- الطابق -->
                        <div class="mb-3">
                            <label for="floor" class="form-label">الطابق</label>
                            <input type="text" name="floor" id="floor" class="form-control" value="{{ old('floor') }}" placeholder="مثال: الطابق الأول" required>
                        </div>

                        <!-- السعة -->
                        <div class="mb-3">
                            <label for="capacity" class="form-label">السعة (عدد الأشخاص)</label>
                            <input type="number" name="capacity" id="capacity" class="form-control" value="{{ old('capacity') }}" min="1" placeholder="مثال: 150" required>
                        </div>

                        <!-- أزرار الإرسال -->
                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="{{ route('halls.index') }}" class="btn btn-secondary">إلغاء</a>
                            <button type="submit" class="btn btn-primary">حفظ القاعة</button>
                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>
</div>
@endsection
