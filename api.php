<?php
/* ============================================================
 * api.php — ارتباط سایت (index.php) با سرور
 * همهٔ درخواست‌ها POST و JSON هستند و هدر X-Requested-With لازم است
 * (این هدر جلوی درخواست‌های جعلی از سایت‌های دیگر را می‌گیرد).
 * ============================================================ */
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($data, $code = 200) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail($msg, $code = 400, $errCode = null) { out(['error' => $msg] + ($errCode ? ['code' => $errCode] : []), $code); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') fail('درخواست نامعتبر.', 400);

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('clinic_s');
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 60, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_start();

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $_GET['action'] ?? '';

function me() {
    $p = $_SESSION['phone'] ?? null;
    if (!$p) return null;
    $c = client($p);
    return $c ? ['phone' => $c['phone'], 'name' => $c['name']] : null;
}
function needMe() { $m = me(); if (!$m) fail('لطفاً دوباره وارد شوید.', 401, 'auth'); return $m; }

try {
switch ($action) {

case 'bootstrap':
    $C = CLINIC;
    $C['services'] = array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'price' => (int)$s['price'], 'dur' => (int)$s['duration'],
        'renew' => $s['renew_days'] ? (int)$s['renew_days'] : null, 'keywords' => $s['keywords'], 'desc' => $s['description']], services());
    $C['doctors'] = array_map(fn($d) => ['id' => $d['id'], 'name' => $d['name'], 'role' => $d['role'], 'bio' => $d['bio'], 'photo' => $d['photo']], doctors());
    $C['packages'] = array_map(fn($p) => ['id' => (string)$p['id'], 'service' => $p['service_id'], 'name' => $p['name'], 'sessions' => (int)$p['sessions'], 'price' => (int)$p['price']],
        rows("SELECT p.* FROM package_types p JOIN services s ON s.id=p.service_id AND s.active=1 WHERE p.active=1 ORDER BY p.id"));
    $C['reviews'] = array_map(fn($r) => ['text' => $r['text'], 'name' => $r['name'], 'service' => $r['service']],
        rows("SELECT * FROM reviews WHERE status='approved' ORDER BY id DESC LIMIT 8"));
    unset($C['geo'], $C['description']);
    out(['clinic' => $C, 'user' => me()]);

case 'availability':
    $doc = (string)($in['doctor'] ?? 'any');
    if ($doc !== 'any' && !doctor($doc)) fail('پزشک پیدا نشد.');
    $days = [];
    for ($i = 0; $i < 14; $i++) { $d = date('Y-m-d', strtotime("+$i day")); $days[$d] = freeSlots($doc, $d); }
    out(['days' => $days]);

case 'otp_send':
    $phone = normPhone($in['phone'] ?? '');
    if (!$phone) fail('شمارهٔ موبایل باید ۱۱ رقم و با ۰۹ شروع شود.');
    if (!rateLimit('otp1:' . $phone, 1, 55)) fail('کمی صبر کنید؛ کد قبلی تازه ارسال شده است.', 429);
    if (!rateLimit('otph:' . $phone, 6, 3600) || !rateLimit('otpip:' . clientIp(), 20, 3600)) fail('تعداد درخواست‌ها زیاد است. یک ساعت دیگر دوباره تلاش کنید.', 429);
    $code = DEV_MODE ? '1234' : (string)random_int(1000, 9999);
    q('REPLACE INTO otp_codes (phone, code_hash, expires_at, attempts) VALUES (?,?,?,0)', [$phone, hash_hmac('sha256', $code, WEBHOOK_SECRET . $phone), time() + 300]);
    if (!sendOtpSms($phone, $code)) fail('ارسال پیامک ممکن نشد. چند دقیقهٔ دیگر دوباره تلاش کنید.', 502);
    out(['ok' => true, 'length' => 4]);

case 'otp_verify':
    $phone = normPhone($in['phone'] ?? '');
    $code = preg_replace('/\D/', '', en($in['code'] ?? ''));
    $r = $phone ? row('SELECT * FROM otp_codes WHERE phone=?', [$phone]) : null;
    if (!$r || $r['expires_at'] < time()) fail('کد منقضی شده است؛ دوباره کد بگیرید.');
    if ($r['attempts'] >= 5) fail('تعداد تلاش‌ها زیاد بود؛ دوباره کد بگیرید.');
    if (!hash_equals($r['code_hash'], hash_hmac('sha256', $code, WEBHOOK_SECRET . $phone))) {
        q('UPDATE otp_codes SET attempts=attempts+1 WHERE phone=?', [$phone]);
        fail('کد وارد‌شده درست نیست.');
    }
    q('DELETE FROM otp_codes WHERE phone=?', [$phone]);
    session_regenerate_id(true);
    $c = client($phone);
    if ($c && $c['name']) { $_SESSION['phone'] = $phone; out(['user' => me()]); }
    $_SESSION['verified'] = $phone;
    out(['needName' => true]);

case 'register':
    $phone = $_SESSION['verified'] ?? null;
    $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
    if (!$phone) fail('لطفاً دوباره کد تأیید بگیرید.', 401, 'auth');
    if (mb_strlen($name) < 3 || mb_strlen($name) > 60) fail('لطفاً نام کامل را وارد کنید.');
    if (client($phone)) q('UPDATE clients SET name=? WHERE phone=?', [$name, $phone]);
    else q('INSERT INTO clients (phone, name, created_at) VALUES (?,?,?)', [$phone, $name, time()]);
    unset($_SESSION['verified']);
    $_SESSION['phone'] = $phone;
    out(['user' => me()]);

case 'logout':
    $_SESSION = []; session_destroy();
    out(['ok' => true]);

case 'book':
    $me = needMe();
    if (!rateLimit('book:' . $me['phone'], 10, 3600)) fail('تعداد رزروها زیاد است. با کلینیک تماس بگیرید.', 429);
    $date = (string)($in['date'] ?? ''); $time = (string)($in['time'] ?? '');
    $pay = in_array($in['pay'] ?? '', ['deposit', 'full', 'clinic', 'package']) ? $in['pay'] : 'clinic';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) fail('زمان نامعتبر است.');
    if ($date > date('Y-m-d', strtotime('+30 day'))) fail('رزرو فقط تا یک ماه آینده ممکن است.');
    if ($pay === 'deposit' && CLINIC['deposit'] <= 0) $pay = 'clinic';
    $b = createBooking(['name' => $me['name'], 'phone' => $me['phone'], 'service_id' => (string)($in['service'] ?? ''),
                        'doctor_id' => (string)($in['doctor'] ?? 'any'), 'date' => $date, 'time' => $time, 'source' => 'site', 'pay_type' => $pay]);
    if ($b === 'taken') fail('این ساعت همین الان پر شد؛ لطفاً ساعت دیگری انتخاب کنید.', 409, 'taken');
    if (is_string($b)) fail($b);
    if ($pay === 'deposit' || $pay === 'full') out(['booking' => pubBooking($b), 'payUrl' => BASE_URL . '/pay.php?code=' . urlencode($b['code']) . '&type=' . $pay]);
    notifyAdmins("📅 نوبت جدید از سایت\n\n" . bookingText($b), $b['id']);
    sendSms($b['phone'], CLINIC_NAME . "\nنوبت شما ثبت شد: {$b['service_name']}\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']) . "\nکد: {$b['code']}");
    out(['booking' => pubBooking($b)]);

case 'booking':
    $me = needMe();
    $b = booking((string)($in['code'] ?? ''));
    if (!$b || $b['phone'] !== $me['phone']) fail('نوبت پیدا نشد.', 404);
    out(['booking' => pubBooking($b)]);

case 'pay_later':
    $me = needMe();
    $b = booking((string)($in['code'] ?? ''));
    if (!$b || $b['phone'] !== $me['phone']) fail('نوبت پیدا نشد.', 404);
    if ($b['status'] !== 'pending') fail('این نوبت در انتظار پرداخت نیست.');
    if ($b['hold_until'] < time() && !freeDoctor($b['doctor_id'], $b['date'], $b['time'])) fail('زمان نگه‌داری نوبت تمام شده و ساعت پر شده است. لطفاً دوباره رزرو کنید.');
    q("UPDATE bookings SET status='new', pay_type='clinic', hold_until=NULL, authority=NULL WHERE id=?", [$b['id']]);
    notifyAdmins("📅 نوبت جدید از سایت (پرداخت در کلینیک)\n\n" . bookingText($b), $b['id']);
    out(['ok' => true]);

case 'my':
    $me = needMe();
    $bs = array_map('pubBooking', rows("SELECT b.*, s.name service_name, s.price FROM bookings b LEFT JOIN services s ON s.id=b.service_id
                                         WHERE b.phone=? AND NOT (b.status='pending' AND b.hold_until < ?) ORDER BY b.date DESC, b.time DESC LIMIT 60", [$me['phone'], time()]));
    $ps = array_map(fn($p) => ['id' => (string)$p['id'], 'typeId' => (string)$p['type_id'], 'name' => $p['name'], 'service' => $p['service_id'],
                               'total' => (int)$p['total'], 'left' => (int)$p['remaining'], 'paid' => (bool)$p['paid']],
                    rows('SELECT * FROM client_packages WHERE phone=? AND paid=1 ORDER BY id DESC', [$me['phone']]));
    out(['bookings' => $bs, 'packages' => $ps]);

case 'cancel':
    $me = needMe();
    $b = booking((int)($in['id'] ?? 0));
    if (!$b || $b['phone'] !== $me['phone']) fail('نوبت پیدا نشد.', 404);
    if (!in_array($b['status'], ['pending', 'new', 'ok'])) fail('این نوبت قابل لغو نیست.');
    if (strtotime($b['date'] . ' ' . $b['time']) < time() + 24 * 3600 && $b['ref_id']) fail('نوبت‌های پرداخت‌شده را کمتر از ۲۴ ساعت مانده فقط با تماس تلفنی می‌توانید لغو کنید: ' . CLINIC_PHONE);
    cancelBooking($b['id']);
    notifyAdmins("❌ لغو نوبت توسط مراجعه‌کننده\n\n" . bookingText($b) . ($b['ref_id'] ? "\n💳 پرداخت آنلاین داشته؛ بازگشت وجه را بررسی کنید." : ''));
    out(['ok' => true]);

case 'buy_package':
    $me = needMe();
    $t = row('SELECT * FROM package_types WHERE id=? AND active=1', [(int)($in['id'] ?? 0)]);
    if (!$t) fail('پکیج پیدا نشد.', 404);
    q('INSERT INTO client_packages (phone, type_id, name, service_id, total, remaining, price, paid, created_at) VALUES (?,?,?,?,?,?,?,0,?)',
      [$me['phone'], $t['id'], $t['name'], $t['service_id'], $t['sessions'], $t['sessions'], $t['price'], time()]);
    out(['payUrl' => BASE_URL . '/pay.php?pkg=' . db()->lastInsertId()]);

default:
    fail('عملیات نامعتبر.', 404);
}
} catch (Throwable $e) {
    error_log('api error: ' . $e->getMessage());
    fail(DEV_MODE ? 'خطای سرور: ' . $e->getMessage() : 'خطای سرور. لطفاً دوباره تلاش کنید.', 500);
}
