<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NUMBER EIGHT - دفع تجريبي</title>
    <style>
        body { font-family: Tahoma, sans-serif; background:#0E0E10; color:#fff; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px; margin:0; }
        .card { background:#18181C; border:1px solid rgba(255,255,255,.08); border-radius:24px; padding:32px 24px; max-width:420px; width:100%; text-align:center; }
        .brand { color:#C5A880; letter-spacing:2px; font-size:13px; font-weight:700; margin-bottom:8px; }
        .warn { background:rgba(234,179,8,.12); border:1px solid #eab308; color:#facc15; border-radius:12px; padding:10px; font-size:13px; margin:16px 0; }
        .amount { font-size:32px; font-weight:800; margin:12px 0 24px; }
        button { width:100%; padding:14px; border-radius:14px; border:0; font-size:16px; font-weight:700; margin-bottom:10px; cursor:pointer; }
        .pay { background:#C5A880; color:#0E0E10; } .fail { background:#3f1d1d; color:#fca5a5; } .cancel { background:#27272a; color:#d4d4d8; }
    </style>
</head>
<body>
<div class="card">
    <div class="brand">NUMBER EIGHT SPECIALTY COFFEE</div>
    <div class="warn">بوابة دفع تجريبية (Mock) لبيئة التطوير فقط — لا يتم خصم أي مبلغ<br>Test payment page — no money is charged</div>
    <div>{{ $data['reference_id'] }}</div>
    <div class="amount">{{ number_format($data['amount'], 2) }} {{ $data['currency'] }}</div>
    @foreach (['paid' => ['pay', 'محاكاة دفع ناجح / Simulate success'], 'failed' => ['fail', 'محاكاة فشل الدفع / Simulate failure'], 'cancelled' => ['cancel', 'إلغاء / Cancel']] as $result => [$cls, $label])
        <form method="POST" action="{{ url('/api/v1/payments/mock/' . $id) }}">
            <input type="hidden" name="result" value="{{ $result }}">
            <button class="{{ $cls }}" type="submit">{{ $label }}</button>
        </form>
    @endforeach
</div>
</body>
</html>
