# NUMBER EIGHT — نقل الدفع من Stripe إلى Nomod

الفرع: `feature/nomod-migration` · الحالة: جاهز للـ staging، **غير مفعّل على الإنتاج**

## 1. ملخص المعمارية

```
App (payment_screen.dart)
  └─ POST /api/v1/payments/checkout   (أو المسار القديم /stripe/create-checkout-session)
        PaymentController ─► PaymentManager ─► NomodGateway | MockGateway | StripeGateway
        (يحسب السعر على السيرفر، ينشئ طلب payment_pending، يرجع checkout_url)
  └─ يفتح صفحة الدفع المستضافة في المتصفح
  └─ يستعلم كل 3 ثواني POST /api/v1/payments/verify
Nomod ─► GET /api/v1/payments/return?ref&result&sig   (صفحة العودة، موقّعة)
Nomod ─► POST /api/v1/payments/webhook/nomod          (توقيع Svix + منع التكرار)
Scheduler ─► php artisan payments:reconcile (كل 5 دقائق)
        كلها ─► OrderPaymentService::reconcile()  ← المكان الوحيد اللي بيأكد الدفع
             يجيب الحالة من Nomod API، يطابق المبلغ والعملة، يقفل الصف،
             يحوّل الطلب لـ new/paid ويطلق OrderCreated مرة وحدة بس.
```

اختيار المزوّد بمتغير واحد: `PAYMENT_PROVIDER=nomod|mock|stripe`.

## 2. حالات الدفع (Nomod → داخلي)

| Nomod checkout.status | payment_status | حالة الطلب |
|---|---|---|
| created | pending | payment_pending (مخفي عن الباريستا) |
| paid (+ المبلغ والعملة مطابقين) | paid | new |
| paid (مبلغ/عملة غلط) | pending + `payment_error=amount_mismatch` | payment_pending |
| cancelled | cancelled | payment_pending |
| expired | expired | payment_pending |
| webhook charge.refunded / partially_refunded | `refund_status` | بدون تغيير |

## 3. إعدادات لازم يعملها مدير حساب التاجر (مش بالكود)

1. Nomod Dashboard > Settings > Tools & customisations > Apps & APIs: إنشاء مفتاح من نوع **Hosted Checkout**.
2. Webhooks: إنشاء webhook من نوع **Nomod Hosted Checkout** (النوع ما بيتغيّر بعدين) على الرابط
   `https://<domain>/api/v1/payments/webhook/nomod`، ونسخ الـ Signing secret (`whsec_...`).
3. إذا في جدار ناري: السماح لعناوين Nomod: 52.215.16.239, 54.216.8.72, 63.33.109.123, 2a05:d028:17:8000::/56.
4. تفعيل Apple Pay / Google Pay من حساب Nomod.
5. على السيرفر بملف `.env`:
   ```
   PAYMENT_PROVIDER=nomod
   PAYMENT_CURRENCY=AED
   NOMOD_API_KEY=...
   NOMOD_WEBHOOK_SECRET=whsec_...
   ```
6. `php artisan migrate && php artisan config:clear`
7. تأكد إنه الـ scheduler شغّال (cron: `* * * * * php artisan schedule:run`).

## 4. النشر

1. نسخة احتياطية من قاعدة البيانات.
2. نشر الكود + `composer install --no-dev` + `php artisan migrate` (Migration إضافية فقط).
3. أول شي `PAYMENT_PROVIDER=mock` على staging وتجربة الدفع الكامل.
4. بعدها `PAYMENT_PROVIDER=nomod` مع مبلغ صغير حقيقي يعمله المدير بنفسه ويسترجعه.
5. بناء نسخة جديدة من التطبيق (مسارات `/payments/*`). النسخ القديمة بتضل شغّالة لأن المسارات القديمة صارت تمرّ على نفس المنطق.

## 5. الرجوع (Rollback)

- فوري بدون نشر: `PAYMENT_PROVIDER=stripe` ثم `php artisan config:clear` (مفاتيح Stripe ما انلمست).
- كود: الرجوع للـ commit السابق على `main`. الأعمدة الجديدة nullable وما بتأثر على الكود القديم، فما في داعي لـ `migrate:rollback`.

## 6. قيود معروفة

- Nomod **ما عندو sandbox** موثّق؛ المفاتيح كلها live. لهيك في `MockGateway` للتطوير، وهو مرفوض تلقائياً إذا `APP_ENV=production`.
- إنشاء الـ checkout ما فيه idempotency موثّق؛ منعنا التكرار من عنا (إعادة استخدام الجلسة المفتوحة لنفس السلة خلال 10 دقائق).
- معاملات الـ query اللي Nomod بيضيفها لروابط العودة مش موثّقة، فما منعتمد عليها؛ منتحقق دايماً من الـ API.
- ربط الـ webhook بالطلب بيعتمد على `success_url` داخل الـ charge (موجود بمثال التوثيق) أو `metadata`؛ وإذا ما انربط، أمر `payments:reconcile` بيلقطه.
- الاسترجاع (Refund) من لوحة التحكم **ما انعمل** بهالمرحلة: بيتعمل من Nomod Dashboard، ووصول الـ webhook بيحدّث `refund_status` باللوحة.
- مسار Stripe القديم ما كان بيطبّق كوبونات ولا VAT (tax = 0)، وحافظنا على نفس السلوك بالزبط. الكوبون موجود بس كـ `validate` ومش داخل بالدفع.
- مسار `/checkout` (كاش/محفظة) صار دايماً `payment_status=pending`؛ قبل كان أي طريقة غير `cash` تنعلّم "مدفوعة" بدون تحقق.
- `/stripe/update-keys` صار معطّل (403) لأنه كان بيسمح لأي زبون يكتب على `.env`.
- لقطات شاشة iOS/Android ما انعملت من هون؛ لازم تجربة على الأجهزة.
