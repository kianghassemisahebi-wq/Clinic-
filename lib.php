<?php
/* ============================================================
 * lib.php — توابع مشترک سایت، بات‌ها، پنل و پرداخت
 * همه از همین توابع نوبت ثبت می‌کنند، پس دو نفر یک ساعت را نمی‌گیرند.
 * ============================================================ */
require_once __DIR__ . '/config.php';

define('BASE_URL', SITE_URL . '/server');
define('ZP_BASE', ZP_SANDBOX ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com');
define('BALE_API', 'https://tapi.bale.ai/bot');
define('TELEGRAM_API', 'https://api.telegram.org/bot');
define('HOLD_MINUTES', 30);   // نوبتی که منتظر پرداخت آنلاین است، تا این مدت نگه داشته می‌شود

// مقادیر کوتاه برای کدهای قدیمی‌تر (بات‌ها)
define('CLINIC_NAME', 'کلینیک ' . CLINIC['name']);
define('CLINIC_ADDRESS', CLINIC['address']);
define('CLINIC_PHONE', fa(CLINIC['phone']));
define('DEPOSIT_PERCENT', (int)CLINIC['deposit']);
define('CLOSED_WEEKDAYS', CLINIC['hours']['closedDays']);
define('WORK_START', hm(CLINIC['hours']['open']));
define('WORK_END', hm(CLINIC['hours']['close']));
define('BREAK_START', CLINIC['hours']['breakStart'] ? hm(CLINIC['hours']['breakStart']) : 0);
define('BREAK_END', CLINIC['hours']['breakEnd'] ? hm(CLINIC['hours']['breakEnd']) : 0);
define('SLOT_MINUTES', (int)CLINIC['hours']['slot']);

function hm($t) { [$h, $m] = array_map('intval', explode(':', $t) + [0, 0]); return $h * 60 + $m; }

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $pdo = defined('DB_DSN')
            ? new PDO(DB_DSN, null, null, $opts)          // فقط برای تست
            : new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
    }
    return $pdo;
}
function isMysql() { return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; }
function q($sql, $args = []) { $s = db()->prepare($sql); $s->execute($args); return $s; }
function row($sql, $args = []) { return q($sql, $args)->fetch() ?: null; }
function rows($sql, $args = []) { return q($sql, $args)->fetchAll(); }
function val($sql, $args = []) { return q($sql, $args)->fetchColumn(); }

/* ---------- اعداد و تاریخ فارسی ---------- */
function fa($s) { return strtr((string)$s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
function en($s) {
    return strtr((string)$s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                              '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}
function money($n) { return str_replace(',', '٬', fa(number_format((int)$n))) . ' تومان'; }
function faDate($ymd, $pattern = 'EEEE d MMMM') {
    if (class_exists('IntlDateFormatter')) {
        $f = new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::FULL, IntlDateFormatter::NONE,
                                   'Asia/Tehran', IntlDateFormatter::TRADITIONAL, $pattern);
        return $f->format(new DateTime($ymd));
    }
    return fa($ymd);
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function normPhone($p) {
    $p = preg_replace('/\D/', '', en((string)$p));
    if (str_starts_with($p, '0098')) $p = substr($p, 2);
    if (str_starts_with($p, '98')) $p = '0' . substr($p, 2);
    if (str_starts_with($p, '9') && strlen($p) == 10) $p = '0' . $p;
    return preg_match('/^09\d{9}$/', $p) ? $p : null;
}

/* ---------- خدمات، پزشکان، مشتری‌ها ---------- */
function services($all = false) { return rows('SELECT * FROM services' . ($all ? '' : ' WHERE active=1') . ' ORDER BY sort, name'); }
function doctors($all = false)  { return rows('SELECT * FROM doctors' . ($all ? '' : ' WHERE active=1') . ' ORDER BY sort, name'); }
function service($id) { return row('SELECT * FROM services WHERE id=?', [$id]); }
function doctor($id)  { return row('SELECT * FROM doctors WHERE id=?', [$id]); }
function client($phone) { return row('SELECT * FROM clients WHERE phone=?', [$phone]); }
function ensureClient($phone, $name) {
    $c = client($phone);
    if (!$c) q('INSERT INTO clients (phone, name, created_at) VALUES (?,?,?)', [$phone, $name, time()]);
    elseif ($name && $c['name'] !== $name && mb_strlen($name) >= 3 && !$c['name']) q('UPDATE clients SET name=? WHERE phone=?', [$name, $phone]);
}

/* ---------- ساعت‌ها ---------- */
function allSlots() {
    $out = [];
    for ($m = WORK_START; $m < WORK_END; $m += SLOT_MINUTES) {
        if (BREAK_START && $m >= BREAK_START && $m < BREAK_END) continue;
        $out[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }
    return $out;
}
function isClosedDay($date) { return in_array((int)date('w', strtotime($date)), CLOSED_WEEKDAYS); }

// نوبت‌هایی که جا را گرفته‌اند (لغو شده‌ها و پرداخت‌های منقضی‌شده حساب نمی‌شوند)
function takenSlots($date) {
    $r = rows("SELECT doctor_id, time FROM bookings WHERE date=? AND status NOT IN ('cancel') AND NOT (status='pending' AND hold_until < ?)", [$date, time()]);
    $out = [];
    foreach ($r as $x) $out[$x['doctor_id'] . '|' . $x['time']] = true;
    return $out;
}
function isFree($doctorId, $date, $time, $taken = null) {
    if (isClosedDay($date) || !in_array($time, allSlots())) return false;
    if (strtotime("$date $time") <= time() + 30 * 60) return false;
    $taken ??= takenSlots($date);
    return !isset($taken["$doctorId|$time"]);
}
function freeDoctor($doctorId, $date, $time, $taken = null) {
    $ids = $doctorId === 'any' ? array_column(doctors(), 'id') : [$doctorId];
    $taken ??= takenSlots($date);
    foreach ($ids as $id) if (isFree($id, $date, $time, $taken)) return $id;
    return null;
}
function freeSlots($doctorId, $date) {
    if (isClosedDay($date)) return [];
    $taken = takenSlots($date);
    return array_values(array_filter(allSlots(), fn($t) => freeDoctor($doctorId, $date, $t, $taken) !== null));
}

/* ---------- ثبت نوبت ---------- */
function withLock($fn) {
    $my = isMysql();
    if ($my) db()->query("SELECT GET_LOCK('clinic_booking', 10)");
    try { return $fn(); }
    finally { if ($my) db()->query("SELECT RELEASE_LOCK('clinic_booking')"); }
}

// $d: name, phone, service_id, doctor_id ('any' مجاز), date, time, source, pay_type
// خروجی: نوبت ثبت‌شده، یا رشتهٔ خطا
function createBooking($d) {
    return withLock(function () use ($d) {
        if (!service($d['service_id'])) return 'خدمت پیدا نشد.';
        $doc = freeDoctor($d['doctor_id'], $d['date'], $d['time']);
        if (!$doc) return 'taken';
        $pay = $d['pay_type'] ?? 'clinic';
        $packageId = null;
        $status = $d['status'] ?? 'new';
        if ($pay === 'package') {
            $p = row('SELECT * FROM client_packages WHERE phone=? AND service_id=? AND paid=1 AND remaining>0 ORDER BY id LIMIT 1', [$d['phone'], $d['service_id']]);
            if (!$p) return 'پکیج فعالی برای این خدمت ندارید.';
            q('UPDATE client_packages SET remaining=remaining-1 WHERE id=?', [$p['id']]);
            $packageId = $p['id'];
            $status = 'ok';
        }
        $hold = null;
        if ($pay === 'deposit' || $pay === 'full') { $status = 'pending'; $hold = time() + HOLD_MINUTES * 60; }
        ensureClient($d['phone'], $d['name']);
        do { $code = 'AV-' . random_int(100000, 999999); } while (val('SELECT COUNT(*) FROM bookings WHERE code=?', [$code]));
        q('INSERT INTO bookings (code,name,phone,service_id,doctor_id,date,time,status,source,pay_type,package_id,hold_until,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$code, $d['name'], $d['phone'], $d['service_id'], $doc, $d['date'], $d['time'], $status, $d['source'] ?? 'site', $pay, $packageId, $hold, time()]);
        return booking(db()->lastInsertId());
    });
}

function cancelBooking($id) {
    $b = booking($id);
    if (!$b || $b['status'] === 'cancel') return;
    q("UPDATE bookings SET status='cancel' WHERE id=?", [$b['id']]);
    if ($b['package_id']) q('UPDATE client_packages SET remaining=remaining+1 WHERE id=?', [$b['package_id']]);
}

function booking($idOrCode) {
    $col = is_numeric($idOrCode) ? 'b.id' : 'b.code';
    return row("SELECT b.*, s.name service_name, s.price, d.name doctor_name FROM bookings b
                LEFT JOIN services s ON s.id=b.service_id LEFT JOIN doctors d ON d.id=b.doctor_id WHERE $col=?", [$idOrCode]);
}

// شکل نوبت برای سایت
function pubBooking($b) {
    return ['id' => (string)$b['id'], 'code' => $b['code'], 'name' => $b['name'], 'phone' => $b['phone'],
            'service' => $b['service_id'], 'doctor' => $b['doctor_id'], 'date' => $b['date'], 'time' => $b['time'],
            'status' => ($b['status'] === 'pending' && $b['hold_until'] < time()) ? 'cancel' : $b['status'],
            'source' => $b['source'], 'packageId' => $b['package_id'],
            'pay' => ['type' => $b['pay_type'], 'amount' => (int)$b['paid_amount'], 'ref' => $b['ref_id']]];
}

function payAmount($b, $type) {
    $price = (int)($b['price'] ?? 0);
    return $type === 'full' ? (int)round($price * (100 - CLINIC['fullOff']) / 100) : (int)round($price * CLINIC['deposit'] / 100);
}

function bookingText($b) {
    return "💆 {$b['service_name']}\n👩‍⚕️ {$b['doctor_name']}\n📅 " . faDate($b['date']) . "\n🕐 ساعت " . fa($b['time']) .
           "\n👤 {$b['name']}، " . fa($b['phone']) . "\n🔖 کد پیگیری: {$b['code']}";
}

/* ---------- پیامک ---------- */
function smsLog($to, $text) {
    @mkdir(__DIR__ . '/logs', 0750);
    file_put_contents(__DIR__ . '/logs/sms.log', date('Y-m-d H:i:s') . " → $to\n$text\n\n", FILE_APPEND);
}
function sendSms($to, $text) {
    if (DEV_MODE || !KAVENEGAR_KEY) { smsLog($to, $text); return DEV_MODE; }
    $r = httpGet('https://api.kavenegar.com/v1/' . KAVENEGAR_KEY . '/sms/send.json?' . http_build_query([
        'receptor' => $to, 'sender' => SMS_SENDER, 'message' => $text]));
    return ($r['return']['status'] ?? 0) == 200;
}
// کد ورود: اگر قالب اعتبارسنجی تعریف شده باشد از آن استفاده می‌شود (سریع‌تر و بدون فیلتر مخابرات)
function sendOtpSms($to, $code) {
    if (DEV_MODE) { smsLog($to, "کد ورود: $code"); return true; }
    if (!KAVENEGAR_KEY) return false;
    if (KAVENEGAR_OTP_TEMPLATE) {
        $r = httpGet('https://api.kavenegar.com/v1/' . KAVENEGAR_KEY . '/verify/lookup.json?' . http_build_query([
            'receptor' => $to, 'token' => $code, 'template' => KAVENEGAR_OTP_TEMPLATE]));
        return ($r['return']['status'] ?? 0) == 200;
    }
    return sendSms($to, CLINIC_NAME . "\nکد ورود شما: $code\nاین کد را به کسی ندهید.");
}

/* ---------- خبر به منشی در بله/تلگرام ---------- */
function botApi($platform, $method, $data) {
    $token = $platform === 'bale' ? BALE_TOKEN : TELEGRAM_TOKEN;
    if (!$token) return null;
    return httpPostJson(($platform === 'bale' ? BALE_API : TELEGRAM_API) . $token . "/$method", $data);
}
function notifyAdmins($text, $bookingId = null) {
    foreach (ADMIN_CHAT as $p => $chat) {
        if (!$chat) continue;
        $data = ['chat_id' => $chat, 'text' => $text];
        if ($bookingId) $data['reply_markup'] = ['inline_keyboard' => [[
            ['text' => '✅ تأیید', 'callback_data' => "adm:ok:$bookingId"],
            ['text' => '❌ لغو', 'callback_data' => "adm:cancel:$bookingId"]]]];
        botApi($p, 'sendMessage', $data);
    }
    if (DEV_MODE) smsLog('ADMIN', $text);
}

/* ---------- زرین‌پال ---------- */
// خروجی: ['authority'=>...] یا ['error'=>...]
function zpRequest($toman, $callback, $desc, $mobile) {
    if (!ZP_MERCHANT) return ['error' => 'درگاه پرداخت هنوز تنظیم نشده است.'];
    $r = httpPostJson(ZP_BASE . '/pg/v4/payment/request.json', [
        'merchant_id' => ZP_MERCHANT, 'amount' => $toman * 10, 'callback_url' => $callback,
        'description' => $desc, 'metadata' => ['mobile' => $mobile]]);
    if (($r['data']['code'] ?? 0) == 100) return ['authority' => $r['data']['authority']];
    return ['error' => 'خطا در اتصال به درگاه (' . json_encode($r['errors'] ?? 'no response', JSON_UNESCAPED_UNICODE) . ')'];
}
function zpStartUrl($authority) { return ZP_BASE . '/pg/StartPay/' . $authority; }
// خروجی: ref_id در صورت موفقیت، وگرنه null
function zpVerify($toman, $authority) {
    $r = httpPostJson(ZP_BASE . '/pg/v4/payment/verify.json', ['merchant_id' => ZP_MERCHANT, 'amount' => $toman * 10, 'authority' => $authority]);
    $code = $r['data']['code'] ?? 0;
    return ($code == 100 || $code == 101) ? (string)$r['data']['ref_id'] : null;
}

/* ---------- محدودیت تعداد درخواست ---------- */
function rateLimit($key, $max, $seconds) {
    $now = time();
    $r = row('SELECT * FROM rate_limits WHERE k=?', [$key]);
    if (!$r || $r['window_start'] < $now - $seconds) { q('REPLACE INTO rate_limits (k, window_start, hits) VALUES (?,?,1)', [$key, $now]); return true; }
    if ($r['hits'] >= $max) return false;
    q('UPDATE rate_limits SET hits=hits+1 WHERE k=?', [$key]);
    return true;
}
function clientIp() { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

/* ---------- HTTP ---------- */
function httpPostJson($url, $data) {
    if (isset($GLOBALS['HTTP_MOCK'])) return ($GLOBALS['HTTP_MOCK'])('POST', $url, $data);   // فقط برای تست
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']]);
    $r = curl_exec($ch); curl_close($ch);
    return json_decode((string)$r, true);
}
function httpGet($url) {
    if (isset($GLOBALS['HTTP_MOCK'])) return ($GLOBALS['HTTP_MOCK'])('GET', $url, null);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $r = curl_exec($ch); curl_close($ch);
    return json_decode((string)$r, true);
}

function checkSecret() {
    if (!WEBHOOK_SECRET || !hash_equals(WEBHOOK_SECRET, (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('forbidden'); }
}
function siteLink($hash = '') { return SITE_URL . '/' . ($hash ? '#' . $hash : ''); }
