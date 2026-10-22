<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>شاشة محاكاة الشاحن رقم 5</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body style="text-align: center; padding: 50px; font-family: tahoma;">
    <h2>🔌 الشاحن رقم 5 متصل وينتظر الأوامر...</h2>
    <div id="status" style="margin-top: 20px; color: green; font-weight: bold;">جاري الاستماع للقناة...</div>

    <script type="module">
        window.Echo.channel('charger.5')
            .listen('.RemoteStartTransaction', (event) => {
                console.log('تم استلام حدث:', event);

                document.getElementById('status').innerHTML = '⚡ جاري بدء الشحن الآن!';
                document.getElementById('status').style.color = 'blue';

                alert('استلم الشاحن أمر التشغيل بنجاح! البيانات: ' + JSON.stringify(event));
            });
    </script>
</body>
</html>
