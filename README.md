# ⚡ ECar Syria — منصة إدارة محطات شحن المركبات الكهربائية

منصة متكاملة مبنية باستخدام **Laravel** و**MySQL** لإدارة محطات شحن المركبات الكهربائية (EV Charging Management System)، تجمع بين **لوحة تحكم ويب تفاعلية** (للمشرف العام، مديري المحطات، وموظفي الدعم الفني)، و**بوابة السائق الكهربائي (EV User Portal)**، و**واجهة برمجة تطبيقات كاملة (RESTful API v1 — 99 Endpoint)** لتطبيقات الهاتف المحمول.

---

## 🚀 أبرز المزايا وقواعد العمل (Key Features & Business Rules)

- **المصادقة والأمان (Authentication & RBAC):**
  - مصادقة السائقين عبر رقم الهاتف مع التحقق الإلزامي عبر رمز **OTP** (`phone_verified_at`)، ومصادقة الإدارة عبر البريد الإلكتروني باستخدام **Laravel Passport**.
  - نظام أدوار وصلاحيات ديناميكي عبر **Spatie Laravel Permission** (`super-admin`، `station-manager`، `support-staff`، `ev-user`) مع إمكانية إنشاء وتعديل الأدوار والصلاحيات المخصصة، وعزل صلاحيات مدير المحطة بمحطته فقط.
- **البحث الذكي عن المحطات:**
  - حساب المسافة الفعلية بالكيلومتر (معادلة Haversine)، توليد روابط Google Maps، والفلترة والترتيب حسب المسافة، السعر، التوفر، والتقييم مع دعم **Pagination**.
- **الحجوزات الذكية المعتمدة على الطاقة (Energy-Based Reservations):**
  - التحقق من توافق مقابس المركبة وقدرتها (`AC / DC`) مع الشاحن، وحساب الطاقة المطلوبة (`kWh`) والمدة التقديرية والتكلفة تلقائياً.
  - منع تداخل الحجوزات على نفس الشاحن أو لنفس المستخدم في نفس الفترة (**BR-002**).
  - حظر الحجز تلقائياً عند تجاوز **3 حالات غياب متتالية (`No-Show`)** مع إمكانية إعادة التفعيل إدارياً.
- **دورة الشحن والأتمتة التلقائية (`ecar:run-automation`):**
  - تثبيت سعر الكيلوواط الساعي (`price_per_kwh`) لحظة بدء الجلسة (**FR-075**).
  - مهمة مجدولة تعمل كل دقيقة لمزامنة الشحن بالزمن الفعلي، إرسال تنبيهات `Target SOC`، تحويل الحجوزات المتأخرة أكثر من 10 دقائق إلى `NoShow` تلقائياً، وإرسال تذكيرات قبل الموعد بـ 30 دقيقة.
  - إلغاء الحجوزات المؤكدة تلقائياً بسبب `ChargerUnavailable` دون معاقبة السائق عند وضع الشاحن في الصيانة أو خارج الخدمة.
- **الفوترة، مهلة السماح، والمحفظة الإلكترونية:**
  - مهلة سماح مجانية (10 دقائق) بعد إيقاف الشحن، تليها غرامة تأخير (`Overstay Fee`) لكل 5 دقائق.
  - دعم الدفع عبر **المحفظة الإلكترونية (Wallet)** أو **نقداً (Cash)**، نظام العهدة المالية لمدير المحطة، وسجل حركات المحفظة والاسترداد المالي (`Refund`).
- **التقييمات، تذاكر الدعم، الإشعارات، والتقارير:**
  - تقييد تقييم المحطات بالزيارة الفعلية المكتملة (**BR-012**).
  - نظام تذاكر دعم متكامل (`Open` / `In Progress` / `Resolved` / `Closed`) مع التوزيع على الموظفين.
  - إشعارات موحدة (قاعدة البيانات + **Firebase FCM** + البريد الإلكتروني) مع دعم البث الطارئ.
  - مخططات بيانية تفاعلية في لوحة التحكم باستخدام **Chart.js**.

---

## 🛠️ التقنيات المستخدمة (Tech Stack)

- **Backend:** PHP 8.2+, Laravel 11/12, Laravel Passport, Spatie Laravel Permission
- **Database:** MySQL (XAMPP / MariaDB)
- **Frontend (Web Panel):** Blade Templates, Tailwind CSS, Chart.js
- **Notifications:** Firebase Cloud Messaging (FCM) & Laravel Mail
- **Testing & API Docs:** PHPUnit (Feature Tests) & Postman Collection v2.1

---

## ⚙️ خطوات التثبيت والتشغيل المحلي (Installation)

### 1. تثبيت الحزم وإعداد البيئة
```bash
composer install
copy .env.example .env
php artisan key:generate
```

### 2. إعداد قاعدة البيانات والخدمات في ملف `.env`
تأكد من ضبط إعدادات MySQL والبريد الإلكتروني ومفتاح Firebase:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ecar_db
DB_USERNAME=root
DB_PASSWORD=

FCM_SERVER_KEY=your_firebase_server_key
```

### 3. تهيئة قاعدة البيانات ومفاتيح Passport
```bash
php artisan migrate --seed
php artisan passport:keys
php artisan optimize:clear
```

### 4. تشغيل الخادم والمهام المجدولة (Scheduler)
في النافذة الأولى (لتشغيل الموقع والـ API):
```bash
php artisan serve
```
في النافذة الثانية (لتشغيل الأتمتة الدورية كل دقيقة):
```bash
php artisan schedule:work
```

---

## 👥 الحسابات التجريبية الافتراضية (Seeded Accounts)

| الدور | البريد الإلكتروني / الهاتف | كلمة المرور |
|---|---|---|
| **Super Admin** | `admin@ecar.com` | `password` |
| **Station Manager (Site 1)** | `manager1@ecar.com` | `password` |
| **EV Driver** | `driver@ecar.com` / `0933112233` | `password` |

---

## 🧪 تشغيل الاختبارات الآلية (Feature Tests)

تم إعداد حزمة اختبارات تغطي المصادقة وOTP وRBAC ودورة الشحن الكاملة والأتمتة باستخدام قاعدة بيانات اختبار معزولة (`ecar_testing`) لحماية البيانات الأساسية:

1. إنشاء قاعدة بيانات الاختبار (مرة واحدة):
```powershell
C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE IF NOT EXISTS ecar_testing;"
```
2. تشغيل حزمة الاختبارات السبعة (**7 Passed / 74 Assertions**):
```powershell
php artisan test --filter="AuthAndRbacTest|ChargingLifecycleTest|ChargingAutomationTest"
```

---

## 📮 توثيق واجهة برمجة التطبيقات (Postman Collection)

يوجد ملف التوثيق الكامل لجميع المسارات الـ **99** باسم:
`ECar_Syria_API_v1.postman_collection.json`

1. افتح تطبيق **Postman** واختر **Import** ثم حدد الملف.
2. نفّذ طلب **Login EV User** أو **Admin Login** ليتم حفظ الـ `Bearer Token` تلقائياً في متغيرات المجموعة (`{{user_token}}` و`{{admin_token}}`).
3. ابدأ بتجربة جميع المسارات مباشرةً ضمن الـ 14 مجلداً المنظمة.