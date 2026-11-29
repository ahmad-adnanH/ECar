# 📘 توثيق الواجهات البرمجية - ECar Syria RESTful API Documentation

## 1. معلومات عامة (Overview)
* **Base URL:** `http://127.0.0.1:8000/api`
* **نوع المصادقة (Authentication):** `Bearer Token (Laravel Sanctum)`
* **نوع البيانات (Content-Type):** `application/json`
* **الترويسة المطلوبة للمسارات المحمية (Headers):**
  * `Accept: application/json`
  * `Authorization: Bearer {YOUR_ACCESS_TOKEN}`

---

## 2. الهيكل الموحد للاستجابات (Unified API Response Structure)

جميع استجابات النظام تعيد كائن `JSON` موحداً مع رموز الحالة القياسية (`200`, `201`, `400`, `401`, `403`, `404`, `422`, `500`):

### 2.1 نموذج استجابة النجاح (Success Response - 200 / 201)

    {
        "success": true,
        "message": "تم تنفيذ العملية بنجاح",
        "data": {
            "id": 1,
            "status": "Active"
        }
    }

### 2.2 نموذج استجابة الخطأ (Error Response - 400 / 401 / 403 / 404 / 422)

    {
        "success": false,
        "message": "فشلت العملية، يرجى التحقق من المدخلات",
        "errors": {
            "field_name": [
                "رسالة تفصيلية توضح سبب الخطأ"
            ]
        }
    }

---

## 3. مسارات المصادقة والتحقق (Authentication APIs)

### 3.1 مصادقة السائقين (EV User Authentication)
| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة (Request Body) |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/auth/register` | عام | تسجيل حساب سائق جديد (`full_name`, `phone`, `email`, `password`, `password_confirmation`) |
| `POST` | `/api/v1/auth/verify-otp` | عام | تفعيل الحساب عبر رمز التحقق المكون من 6 أرقام (`email` أو `phone`, `otp_code`) |
| `POST` | `/api/v1/auth/resend-otp` | عام | إعادة إرسال رمز التحقق (`email` أو `phone`) |
| `POST` | `/api/v1/auth/login` | عام | تسجيل الدخول وإصدار التوكن (`phone` أو `email`, `password`) |
| `POST` | `/api/v1/auth/forgot-password` | عام | طلب رمز استعادة كلمة المرور (`email` أو `phone`) |
| `POST` | `/api/v1/auth/reset-password` | عام | تعيين كلمة مرور جديدة (`email`, `otp_code`, `password`, `password_confirmation`) |
| `POST` | `/api/v1/auth/logout` | `auth:sanctum` | تسجيل الخروج وإبطال التوكن الفعال |
| `GET` | `/api/v1/auth/me` | `auth:sanctum` | عرض بيانات السائق الحالي، رصيد المحفظة، وعداد الغياب (`no_show_count`) |
| `PUT` | `/api/profile` | `auth:sanctum` | تحديث الملف الشخصي (`full_name`, `phone`, `email`, `password`) |
| `DELETE` | `/api/profile` | `auth:sanctum` | طلب إغلاق/حذف الحساب الشخصي (`FR-008`) بشرط عدم وجود جلسة شحن جارية |

### 3.2 مصادقة الإدارة والدعم الفني (Admin & Support Authentication)
| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة (Request Body) |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/v1/admin/auth/login` | عام | تسجيل دخول الإدارة عبر البريد وكلمة المرور (`email`, `password`) |
| `POST` | `/api/v1/admin/auth/forgot-password` | عام | طلب استعادة كلمة المرور لحسابات الإدارة (`email`) |
| `POST` | `/api/v1/admin/auth/reset-password` | عام | تعيين كلمة مرور جديدة لحساب الإدارة |
| `POST` | `/api/v1/admin/auth/logout` | `Admin Token` | تسجيل خروج المشرف أو مدير المحطة |
| `GET` | `/api/v1/admin/auth/me` | `Admin Token` | جلب بيانات المشرف، الأدوار (`Roles`)، والمحطة المسندة (`station_id`) |

---

## 4. إدارة الأدوار والصلاحيات والمشرفين (RBAC - Spatie Permission APIs)

الأدوار الافتراضية المعتمدة في النظام: `super-admin`, `station-manager`, `support-staff`, `ev-user`.

| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/v1/admin/admins` | `super-admin` | عرض جميع حسابات الإدارة ومدراء المحطات وموظفي الدعم |
| `POST` | `/api/v1/admin/admins` | `super-admin` | إنشاء حساب مدير محطة أو دعم جديد (`full_name`, `email`, `password`, `role_type`, `station_id`) |
| `PATCH` | `/api/v1/admin/admins/{id}/roles` | `super-admin` | تعديل الأدوار أو المحطة المسندة لحساب إداري |
| `DELETE` | `/api/v1/admin/admins/{id}` | `super-admin` | تعطيل أو حذف حساب إداري |
| `GET` | `/api/v1/admin/permissions` | `super-admin` | عرض كافة الصلاحيات مجمعة حسب المورد (`users.*`, `stations.*`, `chargers.*`, `sessions.*`, إلخ) |
| `GET` | `/api/v1/admin/roles` | `super-admin` | عرض جميع الأدوار المسجلة في النظام مع صلاحياتها |
| `POST` | `/api/v1/admin/roles` | `super-admin` | إنشاء دور مخصص جديد (`name`, `permissions[]`) |
| `PATCH` | `/api/v1/admin/roles/{id}` | `super-admin` | تعديل اسم الدور أو قائمة الصلاحيات المرتبطة به |
| `DELETE` | `/api/v1/admin/roles/{id}` | `super-admin` | حذف دور مخصص بشرط عدم ارتباطه بأي مستخدم (`FR-012`) |

---

## 5. إدارة المركبات الكهربائية (Vehicles APIs)

| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/vehicles` | `ev-user` | عرض جميع المركبات المسجلة لحساب السائق الحالي |
| `POST` | `/api/vehicles` | `ev-user` | إضافة مركبة جديدة (`manufacturer`, `model`, `year`, `battery_capacity`, `ac_max`, `dc_max`, `connectors`) |
| `GET` | `/api/vehicles/{id}` | `ev-user` | عرض تفاصيل مركبة محددة |
| `PUT` | `/api/vehicles/{id}` | `ev-user` | تعديل بيانات المركبة (`FR-020`) |
| `POST` | `/api/vehicles/{id}/default` | `ev-user` | تعيين المركبة كمركبة افتراضية للحجز السريع (`FR-019`) |
| `DELETE` | `/api/vehicles/{id}` | `ev-user` | حذف مركبة من حساب السائق (`FR-021`) |

---

## 6. المحطات، الشواحن، المقابس، والبحث الجغرافي (Stations, Chargers & Maps APIs)

| Method | Endpoint | الصلاحية | الوصف والمعاملات (Query / Body Parameters) |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/stations` | `auth:sanctum` | عرض المحطات مع البحث والفلترة (`search_q`, `city`, `type`: `AC`/`DC`, `only_available`) |
| `GET` | `/api/stations/{id}` | `auth:sanctum` | تفاصيل المحطة، الإحداثيات (`latitude`, `longitude`)، متوسط التقييم، والشواحن المتاحة |
| `GET` | `/api/stations/{station}/chargers` | `auth:sanctum` | عرض قائمة شواحن المحطة وحالتها (`Available`, `Reserved`, `Busy`, `Charging Completed`, `OutOfService`) |
| `POST` | `/api/admin/stations` | `super-admin` | إنشاء محطة شحن جديدة (`name`, `city`, `address`, `latitude`, `longitude`, `working_hours`, `status`) |
| `PUT` | `/api/admin/stations/{id}` | `super-admin` | تحديث بيانات أو حالة المحطة (`Active`, `Maintenance`, `Inactive`) |
| `DELETE` | `/api/admin/stations/{id}` | `super-admin` | حذف أو تعطيل محطة شحن |
| `POST` | `/api/admin/chargers` | `Manager / Admin` | إضافة شاحن ومقبس للمحطة (`station_id`, `code`, `type`, `max_power_kw`, `connector_type`) |
| `PUT` | `/api/admin/chargers/{id}` | `Manager / Admin` | تحديث حالة الشاحن في محطة المدير (`Available`, `Maintenance`, `OutOfService`) |

---

## 7. نظام الحجوزات المعتمد على الطاقة (Energy-Based Reservations APIs)

### قواعد الحجز المطبقة في الـ Backend:
1. التحقق من أن عداد الغياب المتتالي للمستخدم أقل من 3 (`no_show_count < 3`).
2. التحقق من توافق مقبس المركبة مع الشاحن (`Type 2`, `CCS2`, `CHAdeMO`) وأن `Target SOC > Current SOC`.
3. حساب القدرة الفعلية: `Actual Power = MIN(Charger Power, Vehicle Max Power)`.
4. حساب الطاقة المطلوبة: `Required Energy = Battery Capacity × (Target SOC - Current SOC) / 100`.
5. حساب المدة التقديرية بالدقائق ومهلة الوصول (`arrival_deadline = start_time + 10 minutes`).

| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/reservations` | `auth:sanctum` | عرض سجل الحجوزات (للسائق: حجوزاته فقط، لمدير المحطة: حجوزات محطته فقط) |
| `POST` | `/api/reservations` | `ev-user` | إنشاء حجز جديد (`vehicle_id`, `charger_id`, `current_soc`, `target_soc`, `date`, `start_time`) |
| `GET` | `/api/reservations/{id}` | `auth:sanctum` | عرض تفاصيل حجز محدد |
| `DELETE` | `/api/reservations/{id}` | `ev-user` | إلغاء الحجز (قبل 60 دقيقة مجاني، وضمن آخر 60 دقيقة يسجل `LateCancellation` ويزيد عداد الغياب) |
| `POST` | `/api/admin/reservations/{id}/no-show` | `Manager / Admin` | تسجيل عدم حضور (`NoShow`) أو تأخر وصول أكثر من 10 دقائق (`LateArrival`) وتحرير الشاحن |
| `POST` | `/api/admin/users/{id}/reset-noshow` | `Manager / Admin` | تصفير عداد الغياب المتتالي للمستخدم وإعادة تفعيل حسابه للحجز |

---

## 8. محاكاة جلسات الشحن، فترة السماح، والمغادرة (Charging Sessions & Simulator APIs)

| Method | Endpoint | الصلاحية | الوصف والآلية البرمجية |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/charging/start` | `Manager / Admin` | تأكيد وصول المركبة وبدء جلسة الشحن (`reservation_id`) وتحويل الشاحن إلى `Busy` وتصفير عداد الغياب |
| `POST` | `/api/charging/{id}/simulate` | `auth:sanctum` | تحديث محاكاة الشحن وحساب الطاقة المضافة ورفع `current_soc` حتى `target_soc` وحساب التكلفة بالليرة السورية |
| `POST` | `/api/charging/{id}/stop` | `Manager / User` | إيقاف الشحن (`TargetReached` أو `ManagerStop` أو `UserStop`) وتحويل الشاحن إلى `Charging Completed` وبدء مهلة سماح 10 دقائق |
| `POST` | `/api/charging/{id}/depart` | `Manager / Admin` | تأكيد مغادرة المركبة (`vacated_at`)، إيقاف احتساب غرامة التأخير (`5,000 ل.س` لكل 5 دقائق بعد مهلة السماح)، وإصدار الفاتورة بحالة `Pending` |
| `GET` | `/api/charging/active` | `ev-user` | جلب بيانات الجلسة النشطة الحالية أو الفاتورة الجاهزة للسداد |
| `GET` | `/api/charging/history` | `ev-user` | عرض سجل جلسات الشحن السابقة مع دعم الفلترة بالتاريخ (`from_date`, `to_date`) |

---

## 9. المدفوعات والمحفظة الإلكترونية والتسعير (Payments, Wallet & Pricing APIs)

| Method | Endpoint | الصلاحية | الوصف والبيانات المرسلة |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/payments` | `auth:sanctum` | عرض سجل الفواتير والمدفوعات (`Pending`, `Paid`) |
| `POST` | `/api/payments` | `ev-user` | سداد فاتورة جلسة الشحن (`session_id`, `payment_method`: `Wallet` أو `Cash`) وتحرير الشاحن إلى `Available` |
| `GET` | `/api/wallet` | `ev-user` | عرض الرصيد الحالي للمحفظة بالليرة السورية |
| `GET` | `/api/wallet/transactions` | `ev-user` | عرض سجل الحركات المالية للمحفظة (`Deposit`, `Charging Payment`) |
| `POST` | `/api/admin/wallet/topup/{userId}` | `Manager / Admin` | تعبئة رصيد محفظة السائق نقداً (`amount`)؛ يخصم المبلغ من عهدة مدير المحطة ويتحقق من عدم تجاوز رصيد عهدته المتاح |
| `POST` | `/api/admin/pricing` | `super-admin` | تحديث تسعيرة الكيلوواط الساعي (`ac_price_syp`, `dc_price_syp`) وغرامة التأخير (`overstay_fee_syp`) |

---

## 10. المفضلة، التقييمات، الإشعارات، والدعم الفني (Favorites, Reviews, FCM & Support APIs)

| Method | Endpoint | الصلاحية | الوصف والشروط البرمجية |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/favorites/{stationId}/toggle` | `ev-user` | إضافة أو إزالة محطة من قائمة المحطات المفضلة للسائق (`FR-094` / `FR-095`) |
| `POST` | `/api/reviews` | `ev-user` | تقييم المحطة (`station_id`, `rating`: `1..5`, `comment`) بشرط إتمام جلسة شحن مكتملة في المحطة مسبقاً (`BR-012`) |
| `POST` | `/api/notifications/token` | `auth:sanctum` | حفظ أو تحديث `fcm_token` الخاص بجهاز المستخدم لإرسال إشعارات `Firebase Cloud Messaging` |
| `GET` | `/api/notifications` | `auth:sanctum` | عرض قائمة الإشعارات والتنبيهات مع حالتها (`is_read`) |
| `PUT` | `/api/notifications/{id}/read` | `auth:sanctum` | تحديد الإشعار كمقروء |
| `GET` | `/api/tickets` | `auth:sanctum` | عرض تذاكر الدعم الفني والشكاوى |
| `POST` | `/api/tickets` | `ev-user` | إرسال شكوى أو تذكرة دعم جديدة (`category`: `Charger Problem` / `Payment Problem` / `Reservation Problem` / `Account Problem` / `Other`, `message`) |
| `POST` | `/api/tickets/{id}/reply` | `super-admin` | الرد على تذكرة الدعم (`admin_reply`) وإرسال إشعار فوري للمستخدم (`TicketUpdated`) |

---

## 11. التقارير والإحصائيات الإدارية (Reports & Dashboard Statistics APIs)

| Method | Endpoint | الصلاحية | الوصف والمعاملات المدعومة |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/admin/reports` | `Manager / Admin` | جلب التقارير الإدارية الثمانية (`ADM-038` إلى `ADM-045`: تقرير المستخدمين، المحطات، المحطات الأكثر شعبية، الجلسات، استهلاك الطاقة، الحجوزات، المدفوعات، والإيرادات) مع دعم التصفية (`from_date`, `to_date`, `station_id`, `sort_by`) |
