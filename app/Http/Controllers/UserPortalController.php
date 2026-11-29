<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Station;
use App\Models\Vehicle;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Reservation;
use App\Models\ChargingSession;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\Payment;
use App\Models\Review;
use App\Models\Report;
use App\Services\FCMService;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class UserPortalController extends Controller
{
    /**
     * عرض الصفحة الرئيسية لبوابة المستخدم مع جميع بياناته من قاعدة البيانات
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        $vehicles = Vehicle::where('user_id', $user->id)->get();
        $stations = Station::with('chargers')->where('status', 'Active')->get();
        $wallet = Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);

        $reservations = Reservation::with(['station', 'charger', 'vehicle'])
            ->where('user_id', $user->id)
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        // جلب آخر جلسة شحن جارية أو بانتظار الدفع للمستخدم
        $activeSession = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle'])
            ->whereHas('reservation', function ($q) use ($user) {
                $q->where('user_id', $user->id);
            })
            ->where(function ($q) {
                $q->where('charging_status', 'InProgress')
                  ->orWhereDoesntHave('payment', function ($pq) {
                      $pq->where('status', 'Paid');
                  });
            })
            ->latest()
            ->first();

        // إذا اختار المستخدم مركبة ومحطة لفلترة الشواحن المتوافقة
        $compatibleChargers = collect();
        $autoSelectedCharger = null;

        if ($request->filled(['vehicle_id', 'station_id'])) {
            $selectedVehicle = Vehicle::where('user_id', $user->id)->find($request->vehicle_id);
            if ($selectedVehicle) {
                $supportedConnectors = array_map('trim', explode(',', $selectedVehicle->connectors));

                $compatibleChargers = Charger::where('station_id', $request->station_id)
                    ->where('status', 'Available')
                    ->get()
                    ->filter(function ($charger) use ($selectedVehicle, $supportedConnectors) {
                        $maxP = $charger->type === 'AC' ? $selectedVehicle->ac_max : $selectedVehicle->dc_max;
                        if (!$maxP || $maxP <= 0) return false;

                        return Connector::where('charger_id', $charger->id)
                            ->whereIn('connector_type', $supportedConnectors)
                            ->where('status', 'Available')
                            ->exists();
                    })->values();

                $autoSelectedCharger = $compatibleChargers->first();
            }
        }

        return view('user.app', compact(
            'user',
            'vehicles',
            'stations',
            'wallet',
            'reservations',
            'activeSession',
            'compatibleChargers',
            'autoSelectedCharger'
        ));
    }

    /**
     * إضافة مركبة جديدة للمستخدم
     */
    public function storeVehicle(Request $request)
    {
        $request->validate([
            'manufacturer'     => 'required|string|max:255',
            'model'            => 'required|string|max:255',
            'year'             => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max'           => 'nullable|numeric|min:0',
            'dc_max'           => 'nullable|numeric|min:0',
            'connectors'       => 'required|string',
        ]);

        Vehicle::create([
            'user_id'          => auth()->id(),
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'year'             => $request->year ?? 2025,
            'battery_capacity' => $request->battery_capacity,
            'ac_max'           => $request->ac_max ?? 11,
            'dc_max'           => $request->dc_max ?? 100,
            'connectors'       => $request->connectors,
        ]);

        return back()->with('success', 'تمت إضافة المركبة إلى حسابك بنجاح.');
    }

    /**
     * إنشاء حجز جديد (Energy-Based Booking)
     */
    public function storeReservation(Request $request)
    {
        $user = auth()->user();

        if ($user->no_show_count >= 3) {
            return back()->with('error', 'تم إيقاف الحجز لحسابك لتجاوزك 3 حالات غياب أو إلغاء متأخر متتالية. يرجى مراجعة الإدارة.');
        }

        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
            'date'        => 'required|date',
            'start_time'  => 'required',
        ]);

        $vehicle = Vehicle::where('user_id', $user->id)->findOrFail($request->vehicle_id);
        $charger = Charger::with('station')->findOrFail($request->charger_id);

        if ($charger->status !== 'Available') {
            return back()->with('error', 'الشاحن المختار غير متاح حالياً.');
        }

        // فحص توافق المقبس
        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));
        $connector = Connector::where('charger_id', $charger->id)
            ->whereIn('connector_type', $supportedConnectors)
            ->first();

        if (!$connector) {
            return back()->with('error', 'مقبس هذا الشاحن غير مدعوم من سيارتك.');
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return back()->with('error', 'سيارتك لا تدعم نوع التيار لهذا الشاحن.');
        }

        // الحسابات التلقائية للطاقة والوقت
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $requiredEnergy = $vehicle->battery_capacity * ($request->target_soc - $request->current_soc) / 100;
        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = ceil($chargingTimeHours * 60);

        $startTime = Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        // فحص عدم التداخل الزمني
        $overlapping = Reservation::where('charger_id', $charger->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where(function ($query) use ($startTime, $estimatedEndTime) {
                $query->whereBetween('start_time', [$startTime->format('H:i:s'), $estimatedEndTime->format('H:i:s')])
                      ->orWhereBetween('estimated_end_time', [$startTime->format('H:i:s'), $estimatedEndTime->format('H:i:s')]);
            })->exists();

        if ($overlapping) {
            return back()->with('error', 'يوجد حجز متداخل على نفس الشاحن في هذا الموعد.');
        }

        Reservation::create([
            'user_id'                => $user->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $charger->station_id,
            'charger_id'             => $charger->id,
            'connector_id'           => $connector->id,
            'date'                   => $request->date,
            'start_time'             => $startTime->format('H:i:s'),
            'arrival_deadline'       => $arrivalDeadline->format('H:i:s'),
            'current_soc_at_booking' => $request->current_soc,
            'target_soc'             => $request->target_soc,
            'energy_required_kwh'    => round($requiredEnergy, 2),
            'estimated_duration_min' => $estimatedDurationMin,
            'estimated_end_time'     => $estimatedEndTime->format('H:i:s'),
            'status'                 => 'Confirmed',
        ]);

        $charger->update(['status' => 'Reserved']);

        FCMService::sendAndSave($user->id, 'تأكيد الحجز', 'تم تأكيد حجزك بنجاح.', 'ReservationConfirmed');

        return redirect()->route('user.portal')->with('success', "تم تأكيد الحجز! الطاقة المطلوبة: " . round($requiredEnergy, 2) . " kWh | المدة التقديرية: {$estimatedDurationMin} دقيقة.");
    }

    /**
     * إلغاء الحجز من قبل المستخدم
     */
    public function cancelReservation($id)
    {
        $user = auth()->user();
        $reservation = Reservation::where('user_id', $user->id)->findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'لا يمكن إلغاء هذا الحجز.');
        }

        $reservationDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $diffInMinutes = Carbon::now()->diffInMinutes($reservationDateTime, false);

        $reason = null;
        if ($diffInMinutes < 60) {
            $reason = 'LateCancellation';
            $user->increment('no_show_count');
        }

        $reservation->update([
            'status'              => 'Cancelled',
            'cancelled_by'        => 'User',
            'cancellation_reason' => $reason,
            'cancelled_at'        => Carbon::now(),
        ]);

        Charger::where('id', $reservation->charger_id)->update(['status' => 'Available']);

        $msg = $reason === 'LateCancellation'
            ? 'تم إلغاء الحجز (إلغاء متأخر ضمن آخر ساعة: تمت زيادة عداد الغياب +1).'
            : 'تم إلغاء الحجز بنجاح بدون عقوبة.';

        return back()->with('success', $msg);
    }

    /**
     * تحديث محاكاة جلسة الشحن
     */
    public function simulateSession($sessionId)
    {
        $session = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return back()->with('error', 'الجلسة ليست قيد الشحن حالياً.');
        }

        $vehicle = $session->reservation->vehicle;
        $charger = $session->reservation->charger;

        $elapsedSeconds = abs(Carbon::now()->diffInSeconds(Carbon::parse($session->actual_start_time)));
        $elapsedHours = $elapsedSeconds / 3600;

        // لتسريع العرض أثناء المناقشة: إذا كان الوقت الفعلي ثواني قليلة نضيف دفعة محاكاة (5 دقائق افتراضية في كل ضغطة)
        $simulatedHours = max($elapsedHours, ($session->energy_delivered_kwh / max($session->actual_power_kw, 1)) + (5 / 60));

        $maxRequiredEnergy = $vehicle->battery_capacity * ($session->target_soc - $session->reservation->current_soc_at_booking) / 100;
        $energyAdded = min($session->actual_power_kw * $simulatedHours, $maxRequiredEnergy);

        $socIncrease = ($energyAdded / $vehicle->battery_capacity) * 100;
        $newSoc = min($session->reservation->current_soc_at_booking + $socIncrease, $session->target_soc);

        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40;
        $currentCost = round($energyAdded * $pricePerKwh, 2);

        $session->update([
            'current_soc'          => round($newSoc, 2),
            'energy_delivered_kwh' => round($energyAdded, 2),
            'final_cost'           => $currentCost,
        ]);

        if ($newSoc >= $session->target_soc) {
            return back()->with('success', 'وصلت البطارية إلى Target SOC (' . $session->target_soc . '%)! تم إشعار مدير المحطة لإيقاف الشحن.');
        }

        return back()->with('success', 'تم تحديث المحاكاة: نسبة الشحن الحالية ' . round($newSoc, 1) . '%');
    }

    /**
     * دفع تكلفة الجلسة بعد المغادرة (Post-Paid)
     */
    public function paySession(Request $request, $sessionId)
    {
        $request->validate([
            'payment_method' => 'required|in:Wallet,Cash,Stripe'
        ]);

        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if ($session->charging_status !== 'Completed' || is_null($session->vacated_at)) {
            return back()->with('error', 'لا يمكن إتمام الدفع قبل إيقاف الشحن وتأكيد مغادرة المركبة من قبل مدير المحطة.');
        }

        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => auth()->id(),
                'energy_cost'  => round($session->final_cost - $session->overstay_fee_accrued, 2),
                'overstay_fee' => $session->overstay_fee_accrued,
                'total_amount' => $session->final_cost,
                'status'       => 'Pending'
            ]
        );

        if ($payment->status === 'Paid') {
            return back()->with('error', 'تم سداد هذه الجلسة مسبقاً.');
        }

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(['user_id' => auth()->id()], ['balance' => 0]);

                if ($wallet->balance < $payment->total_amount) {
                    DB::rollBack();
                    return back()->with('error', 'تعذر إتمام الدفع: رصيد المحفظة غير كافٍ. يرجى شحن المحفظة أو اختيار طريقة دفع أخرى.');
                }

                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Charging Payment',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'Session #' . $session->id,
                ]);
            }

            $payment->update([
                'payment_method' => $request->payment_method,
                'status'         => 'Paid',
                'paid_at'        => now(),
            ]);

            if ($session->reservation && $session->reservation->charger) {
                $session->reservation->charger->update(['status' => 'Available']);
            }

            DB::commit();
            return back()->with('success', 'تم سداد الفاتورة بنجاح عبر (' . $request->payment_method . ') وإغلاق الجلسة وتحرير الشاحن!');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'حدث خطأ أثناء معالجة الدفع.');
        }
    }

    /**
     * شحن رصيد المحفظة
     */
    public function depositWallet(Request $request)
    {
        $request->validate(['amount' => 'required|numeric|min:1']);

        $wallet = Wallet::firstOrCreate(['user_id' => auth()->id()], ['balance' => 0]);
        $wallet->balance += $request->amount;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $request->amount,
            'balance_after' => $wallet->balance,
            'reference'     => 'Web Portal Deposit',
        ]);

        return back()->with('success', 'تم إيداع ' . $request->amount . ' في محفظتك بنجاح.');
    }

    /**
     * تقييم المحطة وإرسال تذكرة دعم
     */
    public function storeReview(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:500',
        ]);

        $hasCompleted = ChargingSession::where('charging_status', 'Completed')
            ->whereHas('reservation', function ($q) use ($request) {
                $q->where('user_id', auth()->id())->where('station_id', $request->station_id);
            })->exists();

        if (!$hasCompleted) {
            return back()->with('error', 'لا يمكنك تقييم المحطة قبل إتمام جلسة شحن واحدة على الأقل فيها.');
        }

        Review::updateOrCreate(
            ['user_id' => auth()->id(), 'station_id' => $request->station_id],
            ['rating' => $request->rating, 'comment' => $request->comment]
        );

        return back()->with('success', 'تم حفظ تقييمك للمحطة بنجاح.');
    }

    public function storeTicket(Request $request)
    {
        $request->validate(['message' => 'required|string|max:1000']);

        Report::create([
            'user_id' => auth()->id(),
            'message' => $request->message,
            'status'  => 'pending',
        ]);

        return back()->with('success', 'تم إرسال تذكرة الدعم الفني بنجاح.');
    }

    // =========================================================================
    // نظام التسجيل والتحقق من ملكية البريد الإلكتروني (OTP) + رسالة التهنئة
    // =========================================================================

    public function showRegisterOtpForm()
    {
        return view('auth.register');
    }

    public function sendRegisterOtp(Request $request)
    {
        $request->validate([
            'full_name' => 'required|string|max:255',
            'email'     => 'required|email:rfc,dns|unique:users,email',
            'phone'     => 'nullable|string|unique:users,phone',
            'password'  => 'required|string|min:6|confirmed',
        ], [
            'email.email'        => 'يرجى إدخال عنوان بريد إلكتروني صالح وحقيقي.',
            'email.unique'       => 'هذا البريد الإلكتروني مسجل مسبقاً في المنصة.',
            'phone.unique'       => 'رقم الهاتف المدخل مسجل مسبقاً.',
            'password.min'       => 'يجب أن تتكون كلمة المرور من 6 محارف على الأقل.',
            'password.confirmed' => 'كلمة المرور وتأكيدها غير متطابقين.',
        ]);

        $otpCode = (string) random_int(100000, 999999);

        // حفظ بيانات التسجيل مؤقتاً لمدة 15 دقيقة لحين تأكيد ملكية البريد بالرمز
        $pendingUser = [
            'full_name' => $request->full_name,
            'email'     => $request->email,
            'phone'     => $request->phone,
            'password'  => Hash::make($request->password),
            'otp'       => $otpCode,
        ];

        Cache::put('reg_user_' . $request->email, $pendingUser, now()->addMinutes(15));

        // إرسال رمز التحقق إلى البريد الإلكتروني للتأكد من صلاحيته وملكيته
        try {
            $htmlContent = "<!DOCTYPE html>
            <html lang='ar' dir='rtl'>
            <head><meta charset='UTF-8'></head>
            <body style='margin:0; padding:20px; background-color:#f8fafc; font-family:Tahoma, Arial, sans-serif;'>
                <div dir='rtl' style='background:#0f172a; color:#f8fafc; padding:24px; border-radius:16px; max-width:520px; margin:auto; border:1px solid #1e293b;'>
                    <div style='border-bottom:1px solid #1e293b; padding-bottom:12px; margin-bottom:16px;'>
                        <span style='background:#0284c7; color:#ffffff; padding:4px 10px; border-radius:8px; font-weight:bold; font-size:12px;'>منصة ECar Syria</span>
                        <h2 style='color:#ffffff; margin:12px 0 4px 0; font-size:18px;'>🔐 التحقق من ملكية البريد الإلكتروني</h2>
                    </div>
                    <p style='color:#cbd5e1; font-size:14px; line-height:1.7;'>مرحباً <b>{$request->full_name}</b>،</p>
                    <p style='color:#cbd5e1; font-size:14px; line-height:1.7;'>تلقينا طلباً لإنشاء حساب جديد في منصة ECar باستخدام هذا البريد الإلكتروني. للتأكد من ملكيتك للحساب وإتمام التسجيل، يرجى إدخال رمز التحقق التالي:</p>
                    <div style='background:#020617; border:2px dashed #10b981; padding:16px; text-align:center; border-radius:12px; margin:20px 0;'>
                        <span style='font-size:28px; color:#34d399; font-weight:900; letter-spacing:6px;'>{$otpCode}</span>
                    </div>
                    <p style='color:#94a3b8; font-size:12px;'>هذا الرمز صالح لمدة 15 دقيقة. إذا لم تطلب إنشاء حساب، يمكنك تجاهل هذه الرسالة بأمان.</p>
                    <p style='color:#64748b; font-size:11px; margin-top:20px; text-align:center;'>
                        إشعار رسمي من نظام إدارة محطات الشحن ECar - التوقيت: " . now()->format('Y-m-d H:i') . "
                    </p>
                </div>
            </body>
            </html>";

            Mail::html($htmlContent, function ($message) use ($request) {
                $message->to($request->email, $request->full_name)
                        ->replyTo(config('mail.from.address'), config('mail.from.name'))
                        ->subject("منصة ECar - رمز التحقق لتأكيد ملكية الحساب");
            });

        } catch (\Throwable $e) {
            Log::error('Register OTP Email Error: ' . $e->getMessage());
            return back()->withInput()->with('error', 'تعذر إرسال رمز التحقق إلى هذا البريد الإلكتروني. يرجى التأكد من صحة البريد والمحاولة مجدداً.');
        }

        return back()->withInput()
                     ->with('pending_email', $request->email)
                     ->with('success', 'تم إرسال رمز التحقق المكون من 6 أرقام إلى بريدك الإلكتروني لتأكيد ملكية الحساب.');
    }

    public function verifyAndRegister(Request $request)
    {
        $this->ensureNotificationColumns();

        $request->validate([
            'email'    => 'required|email',
            'otp_code' => 'required|string|size:6',
        ], [
            'email.required' => 'يرجى طلب رمز التحقق لبريدك الإلكتروني أولاً.',
            'otp_code.size'  => 'رمز التحقق يجب أن يتكون من 6 أرقام.',
        ]);

        $cacheKey = 'reg_user_' . $request->email;
        $cachedData = Cache::get($cacheKey);

        if (!$cachedData || $cachedData['otp'] !== $request->otp_code) {
            return back()->withInput()
                         ->with('pending_email', $request->email)
                         ->with('error', 'رمز التحقق غير صحيح أو منتهي الصلاحية.');
        }

        // 1. إنشاء الحساب رسمياً في قاعدة البيانات بعد ثبوت ملكية البريد
        $user = User::create([
            'full_name' => $cachedData['full_name'],
            'email'     => $cachedData['email'],
            'phone'     => $cachedData['phone'],
            'password'  => $cachedData['password'],
            'status'    => 'active',
            'is_admin'  => 0,
        ]);

        // 2. إنشاء محفظة إلكترونية للسائق الجديد
        Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);

        // 3. مسح البيانات المؤقتة وتسجيل دخول المستخدم تلقائياً
        Cache::forget($cacheKey);
        auth()->login($user);

        // 4. إرسال إشعار ورسالة تهنئة عبر القنوات الثلاث (الويب + البريد الإلكتروني + الهاتف)
        FCMService::sendAndSave(
            $user->id,
            '🎉 تهانينا! تم تفعيل حسابك بنجاح في منصة ECar',
            "أهلاً بك يا <b>{$user->full_name}</b> في منصة ECar Syria لشحن المركبات الكهربائية!<br>تم التحقق من بريدك الإلكتروني وتفعيل حسابك ومحفظتك الإلكترونية بنجاح. يمكنك الآن تحديد أقرب محطة شحن إليك على الخريطة، إضافة مركبتك، وحجز جلسات الشحن بكل سهولة.",
            'SessionCompleted',
            true
        );

        return redirect()->route('user.portal')->with('success', 'تهانينا! تم التحقق من بريدك الإلكتروني وإنشاء حسابك بنجاح.');
    }
    private function isSuperAdminUser(): bool
    {
        $user = auth()->user();
        return $user && (
            ((int) $user->getRawOriginal('is_admin') === 2) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
        );
    }
}
