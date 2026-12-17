# ملف .env على السيرفر — شو لازم يكون فيه

الملف: `backend/.env` على السيرفر (مش بالتطبيق، ومش على GitHub).
بعد أي تعديل: `php artisan config:clear` (أو `php artisan config:cache`).

## 1. أساسي (لازم)

```env
APP_ENV=production
APP_DEBUG=false          # إذا true: صفحات الأخطاء بتكشف أسرار السيرفر
APP_URL=https://no8.ae   # الدومين الحقيقي بـ https، منه بتنبني روابط الرجوع من الدفع
LOG_LEVEL=error
```

## 2. الدفع — Nomod

```env
PAYMENT_CURRENCY=AED
NOMOD_API_KEY=            # الـ API key من Nomod (نوع Hosted Checkout)
NOMOD_WEBHOOK_SECRET=     # الـ Signing secret للـ webhook، بيبلّش بـ whsec_
PAYMENT_RETURN_BASE_URL=  # اتركه فاضي (بياخد APP_URL)
```

من وين بتجيبهم: Nomod Dashboard > Settings > Tools & customisations > Apps & APIs
- **API key**: اختار نوع "Nomod Hosted Checkout". المفتاح بيبيّن مرة وحدة بس، فانسخه فوراً.
- **Webhook**: اعمل webhook من نوع **Nomod Hosted Checkout** على الرابط:
  `https://no8.ae/api/v1/payments/webhook/nomod`
  وانسخ الـ Signing secret منه.

> أول ما تحط `NOMOD_API_KEY` الدفع بيشتغل على Nomod فوراً، بدون أي إعداد تاني.
> بدون مفتاح: بوابة تجريبية (mock) على التطوير، ورسالة "الدفع غير مفعّل" على الإنتاج.
> الرجوع لـ Stripe بأي وقت: `PAYMENT_PROVIDER=stripe`.

## 3. الدخول والصلاحيات

```env
SERVER_OTP_ENABLED=false               # الـ OTP عن طريق Firebase بس
ADMIN_EMAILS=owner@example.com         # إيميلات الإدارة (مفصولة بفاصلة)
```

أو بدل `ADMIN_EMAILS`، نفّذ مرة وحدة على السيرفر:

```
php artisan staff:make-admin owner@example.com
```

> ⚠️ لحد ما تعطي حدا دور Super Admin أو تحط `ADMIN_EMAILS`، أي حساب موظف ما إله دور بيقدر يفوت على الإدارة (هيك ما بتنقفل برّا). أول ما تعيّن الأدمن، الباقي بينمنعوا.

## 4. Firebase (رسائل OTP)

ما في شي بالـ .env للـ OTP نفسه: الرسالة بتطلع من Firebase مباشرة للتطبيق، والسيرفر بيتحقق من التوكن بمفاتيح Google العامة.
اللي لازم تتأكد منه بـ Firebase Console:
1. Authentication > Sign-in method > **Phone** مفعّل.
2. Project settings > تطبيق Android: ضيف بصمات **SHA-1 و SHA-256** لمفتاح التوقيع (debug و release) — بدونها الـ OTP ما بيوصل على أندرويد.
3. Google Cloud Console > Credentials: قيّد مفتاح Firebase API على تطبيق `com.numbereight.coffee` وتطبيق iOS.
4. إذا بدك تحدد سقف للرسائل: Authentication > Settings > SMS region policy (مثلاً الإمارات بس) لتقليل الاحتيال.

## 5. أوامر بعد النشر

```
php artisan migrate --force
php artisan config:cache
php artisan route:cache
```

وتأكد إنه الـ cron شغّال (لمطابقة الدفعات كل 5 دقايق):

```
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```
