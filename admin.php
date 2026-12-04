<?php
/* ============================================================
 * admin.php — پنل مدیریت کلینیک (منشی و مدیر)
 * بخش‌ها: نوبت‌ها، مراجعه‌کننده‌ها (پرونده و عکس)، خدمات، پزشکان،
 *         پکیج‌ها، نظرها، تنظیمات
 * ============================================================ */
require_once __DIR__ . '/lib.php';

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('clinic_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
function csrf() { return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">'; }
function flash($m, $type = 'ok') { $_SESSION['flash'] = [$m, $type]; }
function go($url) { header('Location: ' . $url); exit; }
function url($p, $extra = []) { return 'admin.php?' . http_build_query(['p' => $p] + $extra); }
function post($k, $d = '') { return trim((string)($_POST[$k] ?? $d)); }

const STATUS_FA = ['pending' => 'در انتظار پرداخت', 'new' => 'در انتظار تأیید', 'ok' => 'تأیید شده', 'done' => 'انجام شد', 'noshow' => 'غیبت', 'cancel' => 'لغو شده'];
const SOURCE_FA = ['site' => 'سایت', 'bale' => 'بله', 'telegram' => 'تلگرام', 'sms' => 'پیامک', 'admin' => 'پذیرش'];
const PAY_FA = ['clinic' => 'در کلینیک', 'deposit' => 'بیعانه', 'full' => 'کامل', 'package' => 'پکیج'];

/* ---------- ورود ---------- */
if (($_GET['p'] ?? '') === 'logout') { $_SESSION = []; session_destroy(); go('admin.php'); }
if (empty($_SESSION['admin'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!rateLimit('adminlogin:' . clientIp(), 8, 900)) $err = 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقهٔ دیگر دوباره امتحان کنید.';
        else {
            $a = row('SELECT * FROM admins WHERE username=?', [post('username')]);
            if ($a && password_verify(post('password'), $a['pass'])) {
                session_regenerate_id(true);
                $_SESSION['admin'] = $a['username'];
                $_SESSION['csrf'] = bin2hex(random_bytes(16));
                go('admin.php');
            }
            $err = 'نام کاربری یا رمز عبور درست نیست.';
        }
    }
    layoutHead('ورود');
    echo '<main class="login"><form method="post" class="card"><h1>پنل ' . h(CLINIC_NAME) . '</h1>'
       . ($err ? '<p class="msg bad">' . h($err) . '</p>' : '')
       . '<label>نام کاربری<input name="username" autocomplete="username" required autofocus></label>'
       . '<label>رمز عبور<input name="password" type="password" autocomplete="current-password" required></label>'
       . '<button class="btn">ورود</button></form></main>';
    layoutFoot(); exit;
}

/* ---------- کارهای فرم‌ها (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], post('csrf'))) { flash('نشست منقضی شده بود؛ دوباره تلاش کنید.', 'bad'); go($_SERVER['HTTP_REFERER'] ?? 'admin.php'); }
    $back = $_SERVER['HTTP_REFERER'] ?? 'admin.php';
    switch (post('do')) {

    case 'status':
        $b = booking((int)post('id'));
        $s = post('status');
        if ($b && isset(STATUS_FA[$s])) {
            if ($s === 'cancel') cancelBooking($b['id']);
            else q('UPDATE bookings SET status=? WHERE id=?', [$s, $b['id']]);
            if ($s === 'ok' && $b['status'] === 'new') sendSms($b['phone'], CLINIC_NAME . "\nنوبت شما تأیید شد ✅\n{$b['service_name']}\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']));
            if ($s === 'cancel') sendSms($b['phone'], CLINIC_NAME . "\nنوبت شما در " . faDate($b['date']) . ' ساعت ' . fa($b['time']) . " لغو شد.\nبرای هماهنگی: " . CLINIC_PHONE);
            flash('وضعیت نوبت به «' . STATUS_FA[$s] . '» تغییر کرد.');
        }
        go($back);

    case 'add_booking':
        $phone = normPhone(post('phone'));
        $name = post('name');
        if (!$phone || mb_strlen($name) < 2) { flash('شماره یا نام درست نیست.', 'bad'); go($back); }
        $b = createBooking(['name' => $name, 'phone' => $phone, 'service_id' => post('service'), 'doctor_id' => post('doctor', 'any'),
                            'date' => post('date'), 'time' => post('time'), 'source' => 'admin',
                            'pay_type' => post('pay') === 'package' ? 'package' : 'clinic', 'status' => 'ok']);
        if ($b === 'taken') flash('این ساعت پر است یا خارج از ساعت کاری است.', 'bad');
        elseif (is_string($b)) flash($b, 'bad');
        else {
            if (post('sms') === '1') sendSms($phone, CLINIC_NAME . "\nنوبت شما ثبت شد: {$b['service_name']}\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']) . "\nکد: {$b['code']}\n📍 " . CLINIC_ADDRESS);
            flash('نوبت ' . $b['code'] . ' ثبت شد.');
        }
        go($back);

    case 'booking_note':
        q('UPDATE bookings SET notes=? WHERE id=?', [post('notes'), (int)post('id')]);
        flash('یادداشت ذخیره شد.'); go($back);

    case 'client_save':
        $phone = normPhone(post('phone'));
        if ($phone) { ensureClient($phone, post('name')); q('UPDATE clients SET name=?, notes=? WHERE phone=?', [post('name'), post('notes'), $phone]); flash('پرونده ذخیره شد.'); }
        go($back);

    case 'photo_upload':
        $phone = normPhone(post('phone'));
        $f = $_FILES['photo'] ?? null;
        if (!$phone || !$f || $f['error'] !== UPLOAD_ERR_OK) { flash('فایلی انتخاب نشده یا آپلود ناموفق بود.', 'bad'); go($back); }
        $info = @getimagesize($f['tmp_name']);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if (!$ext || $f['size'] > 10 * 1024 * 1024) { flash('فقط عکس JPG، PNG یا WEBP تا ۱۰ مگابایت.', 'bad'); go($back); }
        @mkdir(__DIR__ . '/uploads', 0750);
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        move_uploaded_file($f['tmp_name'], __DIR__ . '/uploads/' . $name);
        $kind = in_array(post('kind'), ['before', 'after']) ? post('kind') : 'other';
        q('INSERT INTO photos (phone, booking_id, kind, file, created_at) VALUES (?,?,?,?,?)', [$phone, (int)post('booking_id') ?: null, $kind, $name, time()]);
        flash('عکس اضافه شد.'); go($back);

    case 'photo_delete':
        $ph = row('SELECT * FROM photos WHERE id=?', [(int)post('id')]);
        if ($ph) { @unlink(__DIR__ . '/uploads/' . basename($ph['file'])); q('DELETE FROM photos WHERE id=?', [$ph['id']]); flash('عکس حذف شد.'); }
        go($back);

    case 'sell_package':
        $phone = normPhone(post('phone'));
        $t = row('SELECT * FROM package_types WHERE id=?', [(int)post('type_id')]);
        if ($phone && $t) {
            q("INSERT INTO client_packages (phone, type_id, name, service_id, total, remaining, price, paid, method, created_at) VALUES (?,?,?,?,?,?,?,1,'clinic',?)",
              [$phone, $t['id'], $t['name'], $t['service_id'], $t['sessions'], $t['sessions'], $t['price'], time()]);
            flash('پکیج «' . $t['name'] . '» برای این مراجعه‌کننده فعال شد.');
        }
        go($back);

    case 'package_adjust':
        $k = row('SELECT * FROM client_packages WHERE id=?', [(int)post('id')]);
        if ($k) q('UPDATE client_packages SET remaining=? WHERE id=?', [max(0, min((int)$k['total'], (int)$k['remaining'] + (int)post('delta'))), $k['id']]);
        go($back);

    case 'service_save':
        $id = preg_replace('/[^a-z0-9_-]/', '', strtolower(post('id')));
        if (!$id || post('name') === '') { flash('شناسه (حروف انگلیسی) و نام لازم است.', 'bad'); go($back); }
        $vals = [post('name'), post('description'), post('keywords') ?: post('name'), (int)en(post('price')), (int)en(post('duration', '30')),
                 post('renew_days') === '' ? null : (int)en(post('renew_days')), (int)en(post('sort', '0')), post('active') === '1' ? 1 : 0];
        if (service($id)) q('UPDATE services SET name=?, description=?, keywords=?, price=?, duration=?, renew_days=?, sort=?, active=? WHERE id=?', [...$vals, $id]);
        else q('INSERT INTO services (name, description, keywords, price, duration, renew_days, sort, active, id) VALUES (?,?,?,?,?,?,?,?,?)', [...$vals, $id]);
        flash('خدمت ذخیره شد.'); go($back);

    case 'doctor_save':
        $id = preg_replace('/[^a-z0-9_-]/', '', strtolower(post('id')));
        if (!$id || post('name') === '') { flash('شناسه (حروف انگلیسی) و نام لازم است.', 'bad'); go($back); }
        $photo = doctor($id)['photo'] ?? '';
        $f = $_FILES['photo'] ?? null;
        if ($f && $f['error'] === UPLOAD_ERR_OK) {
            $info = @getimagesize($f['tmp_name']);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
            if ($ext && $f['size'] <= 5 * 1024 * 1024) {
                @mkdir(__DIR__ . '/media', 0755);
                $fn = 'doc-' . $id . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
                move_uploaded_file($f['tmp_name'], __DIR__ . '/media/' . $fn);
                $photo = 'server/media/' . $fn;
            }
        }
        $parts = preg_split('/\s+/u', post('name'));
        $kw = post('keyword') ?: end($parts);
        $vals = [post('name'), post('role'), post('bio'), $kw, $photo, (int)en(post('sort', '0')), post('active') === '1' ? 1 : 0];
        if (doctor($id)) q('UPDATE doctors SET name=?, role=?, bio=?, keyword=?, photo=?, sort=?, active=? WHERE id=?', [...$vals, $id]);
        else q('INSERT INTO doctors (name, role, bio, keyword, photo, sort, active, id) VALUES (?,?,?,?,?,?,?,?)', [...$vals, $id]);
        flash('پزشک ذخیره شد.'); go($back);

    case 'ptype_save':
        $vals = [post('name'), post('service'), max(1, (int)en(post('sessions'))), (int)en(post('price')), post('active') === '1' ? 1 : 0];
        if (!post('name') || !service(post('service'))) { flash('نام و خدمت پکیج لازم است.', 'bad'); go($back); }
        if ((int)post('id')) q('UPDATE package_types SET name=?, service_id=?, sessions=?, price=?, active=? WHERE id=?', [...$vals, (int)post('id')]);
        else q('INSERT INTO package_types (name, service_id, sessions, price, active) VALUES (?,?,?,?,?)', $vals);
        flash('پکیج ذخیره شد.'); go($back);

    case 'review_status':
        if (in_array(post('status'), ['approved', 'hidden', 'pending'])) q('UPDATE reviews SET status=? WHERE id=?', [post('status'), (int)post('id')]);
        flash('وضعیت نظر به‌روز شد.'); go($back);

    case 'password':
        $a = row('SELECT * FROM admins WHERE username=?', [$_SESSION['admin']]);
        if (!password_verify(post('old'), $a['pass'])) flash('رمز فعلی درست نیست.', 'bad');
        elseif (mb_strlen(post('new')) < 8) flash('رمز جدید باید حداقل ۸ کاراکتر باشد.', 'bad');
        else { q('UPDATE admins SET pass=? WHERE id=?', [password_hash(post('new'), PASSWORD_DEFAULT), $a['id']]); flash('رمز عبور عوض شد.'); }
        go($back);

    case 'add_admin':
        if (mb_strlen(post('new')) < 8 || !preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', post('username'))) { flash('نام کاربری انگلیسی و رمز حداقل ۸ کاراکتر لازم است.', 'bad'); go($back); }
        if (row('SELECT id FROM admins WHERE username=?', [post('username')])) { flash('این نام کاربری وجود دارد.', 'bad'); go($back); }
        q('INSERT INTO admins (username, pass) VALUES (?,?)', [post('username'), password_hash(post('new'), PASSWORD_DEFAULT)]);
        flash('کاربر جدید ساخته شد.'); go($back);
    }
    go($back);
}

/* ---------- قالب صفحه ---------- */
function layoutHead($title) {
    $c = CLINIC['colors'];
    echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
       . '<title>' . h($title) . ' | پنل ' . h(CLINIC_NAME) . '</title>'
       . '<link href="https://fonts.googleapis.com/css2?family=Markazi+Text:wght@500&family=Vazirmatn:wght@300;400;500&display=swap" rel="stylesheet">'
       . '<style>:root{--pine:' . h($c['pine']) . ';--brass:' . h($c['brass']) . ';--bg:' . h($c['porcelain']) . ';--line:#d3d8cf;--stone:#6f7872}
*{box-sizing:border-box;margin:0;padding:0}body{font-family:Vazirmatn,Tahoma,sans-serif;font-weight:300;background:var(--bg);color:var(--pine);font-size:15px;line-height:1.8}
a{color:inherit}h1,h2,h3{font-family:"Markazi Text",serif;font-weight:500;line-height:1.3}h1{font-size:40px}h2{font-size:30px;margin:26px 0 10px}h3{font-size:24px}
header{background:var(--pine);color:#f3f1ea}header .in{max-width:1240px;margin:0 auto;padding:12px 20px;display:flex;gap:18px;align-items:center;flex-wrap:wrap}
header b{font-family:"Markazi Text",serif;font-size:26px;font-weight:500;margin-left:12px}header nav{display:flex;gap:4px;flex-wrap:wrap;flex:1}
header nav a{text-decoration:none;padding:4px 12px;border-radius:5px;font-size:14px;color:#cfd8d2}header nav a.on,header nav a:hover{background:rgba(255,255,255,.12);color:#fff}
main{max-width:1240px;margin:0 auto;padding:24px 20px 60px}.card{background:#f7f8f4;border:1px solid var(--line);border-radius:10px;padding:18px 20px;margin-bottom:16px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-bottom:18px}.stat{background:#f7f8f4;border:1px solid var(--line);border-radius:10px;padding:14px 18px}
.stat span{font-size:13px;color:var(--stone)}.stat b{display:block;font-family:"Markazi Text",serif;font-size:34px;font-weight:500;line-height:1.3}
table{width:100%;border-collapse:collapse;background:#f7f8f4;border:1px solid var(--line);border-radius:10px;overflow:hidden;font-size:14px}
th{font-weight:400;color:var(--stone);text-align:right;padding:10px 12px;border-bottom:1px solid var(--line);white-space:nowrap;font-size:13px}
td{padding:9px 12px;border-bottom:1px solid var(--line);vertical-align:middle}tr:last-child td{border-bottom:none}tr:hover td{background:#fff}.scroll{overflow-x:auto}
.badge{display:inline-block;padding:0 9px;border-radius:4px;font-size:12px;border:1px solid var(--line);white-space:nowrap}
.s-pending,.s-new{color:#8a6a3b;border-color:#d9c6a5;background:#f7f1e6}.s-ok{color:#2f6a4f;border-color:#a9c9b6;background:#eef5f0}.s-done{color:var(--pine);border-color:var(--pine)}.s-noshow{color:#a3392b;border-color:#e2b4ab}.s-cancel{color:#9aa19c}
form.inline{display:inline}button,.btn{font-family:inherit;font-size:13px;border:1px solid var(--line);background:#fff;border-radius:5px;padding:3px 10px;cursor:pointer;color:var(--pine);text-decoration:none;display:inline-block}
button:hover,.btn:hover{border-color:var(--pine)}.btn-main,button.btn-main{background:var(--pine);color:#fff;border-color:var(--pine);padding:8px 18px;font-size:14px}
label{display:block;font-size:13px;color:var(--stone);margin-bottom:8px}input,select,textarea{display:block;width:100%;font-family:inherit;font-size:14px;padding:7px 10px;border:1px solid var(--line);border-radius:5px;background:#fff;color:var(--pine);margin-top:3px}
textarea{min-height:80px}.row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end}
.msg{padding:10px 14px;border-radius:6px;margin-bottom:14px;border:1px solid}.msg.ok{background:#eef5f0;border-color:#a9c9b6}.msg.bad{background:#fbeeee;border-color:#e2b4ab;color:#7a2a20}
.tabs{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:14px}.tabs a{text-decoration:none;font-size:14px;padding:4px 12px;border:1px solid var(--line);border-radius:5px;background:#fff}.tabs a.on{background:var(--pine);color:#fff;border-color:var(--pine)}
details.card summary{cursor:pointer;font-weight:500}details.card[open] summary{margin-bottom:12px}.muted{color:var(--stone);font-size:13px}
.photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}.photos figure{background:#fff;border:1px solid var(--line);border-radius:8px;overflow:hidden}
.photos img{width:100%;aspect-ratio:3/4;object-fit:cover;display:block}.photos figcaption{padding:6px 8px;font-size:12px;display:flex;justify-content:space-between;align-items:center}
.login{display:grid;place-items:center;min-height:100vh}.login .card{width:min(360px,92vw);padding:28px}.login h1{margin-bottom:16px;font-size:34px}.login button{width:100%;margin-top:8px}
.stars{color:var(--brass);letter-spacing:2px}@media(max-width:700px){h1{font-size:32px}td,th{padding:8px}}
:focus-visible{outline:2px solid var(--brass);outline-offset:2px}</style></head><body>';
}
function layoutFoot() { echo '</body></html>'; }
function nav($p) {
    $items = ['bookings' => 'نوبت‌ها', 'clients' => 'مراجعه‌کننده‌ها', 'services' => 'خدمات', 'doctors' => 'پزشکان', 'packages' => 'پکیج‌ها', 'reviews' => 'نظرها', 'settings' => 'تنظیمات'];
    $pend = (int)val("SELECT COUNT(*) FROM reviews WHERE status='pending'");
    echo '<header><div class="in"><b>' . h(CLINIC_NAME) . '</b><nav>';
    foreach ($items as $k => $v) echo '<a href="' . url($k) . '" class="' . ($p === $k ? 'on' : '') . '">' . $v . ($k === 'reviews' && $pend ? ' (' . fa($pend) . ')' : '') . '</a>';
    echo '</nav><a href="' . h(SITE_URL) . '/" target="_blank" style="color:#cfd8d2;font-size:13px">دیدن سایت</a><a href="' . url('logout') . '" style="color:#cfd8d2;font-size:13px">خروج</a></div></header><main>';
    if (!empty($_SESSION['flash'])) { [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="msg ' . $t . '" role="status">' . h($m) . '</div>'; }
}
function statusBtn($id, $status, $label) {
    return '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="do" value="status"><input type="hidden" name="id" value="' . (int)$id . '"><input type="hidden" name="status" value="' . $status . '"><button' . ($status === 'cancel' ? ' onclick="return confirm(\'نوبت لغو شود؟\')"' : '') . '>' . $label . '</button></form> ';
}
function payCell($b) {
    $t = PAY_FA[$b['pay_type']] ?? $b['pay_type'];
    if (in_array($b['pay_type'], ['deposit', 'full'])) $t .= $b['ref_id'] ? '، ' . money($b['paid_amount']) : '، پرداخت نشده';
    return h($t);
}
function dayOptions($selected = '') {
    $o = '';
    for ($i = 0; $i < 45; $i++) {
        $d = date('Y-m-d', strtotime("+$i day"));
        if (isClosedDay($d)) continue;
        $o .= '<option value="' . $d . '"' . ($d === $selected ? ' selected' : '') . '>' . ($i === 0 ? 'امروز، ' : ($i === 1 ? 'فردا، ' : '')) . h(faDate($d)) . '</option>';
    }
    return $o;
}
function bookingForm($phone = '', $name = '') {
    $svcOpts = implode('', array_map(fn($s) => '<option value="' . h($s['id']) . '">' . h($s['name']) . '</option>', services()));
    $docOpts = '<option value="any">هر پزشکی که آزاد است</option>' . implode('', array_map(fn($d) => '<option value="' . h($d['id']) . '">' . h($d['name']) . '</option>', doctors()));
    $timeOpts = implode('', array_map(fn($t) => '<option value="' . $t . '">' . fa($t) . '</option>', allSlots()));
    return '<details class="card"><summary>+ ثبت نوبت تلفنی یا حضوری</summary><form method="post">' . csrf() . '<input type="hidden" name="do" value="add_booking"><div class="row">'
        . '<label>موبایل<input name="phone" value="' . h($phone) . '" inputmode="numeric" dir="ltr" required></label>'
        . '<label>نام<input name="name" value="' . h($name) . '" required></label>'
        . '<label>خدمت<select name="service">' . $svcOpts . '</select></label>'
        . '<label>پزشک<select name="doctor">' . $docOpts . '</select></label>'
        . '<label>روز<select name="date">' . dayOptions() . '</select></label>'
        . '<label>ساعت<select name="time">' . $timeOpts . '</select></label>'
        . '<label>پرداخت<select name="pay"><option value="clinic">در کلینیک</option><option value="package">از پکیج مراجعه‌کننده</option></select></label>'
        . '<label><span><input type="checkbox" name="sms" value="1" checked style="display:inline;width:auto"> پیامک تأیید برود</span></label>'
        . '</div><button class="btn-main">ثبت نوبت</button></form></details>';
}

/* ---------- صفحه‌ها ---------- */
$p = $_GET['p'] ?? 'bookings';
layoutHead(['bookings' => 'نوبت‌ها', 'clients' => 'مراجعه‌کننده‌ها', 'client' => 'پرونده', 'services' => 'خدمات', 'doctors' => 'پزشکان', 'packages' => 'پکیج‌ها', 'reviews' => 'نظرها', 'settings' => 'تنظیمات'][$p] ?? 'پنل');
nav($p === 'client' ? 'clients' : $p);

if ($p === 'bookings') {
    $today = date('Y-m-d');
    $view = $_GET['v'] ?? 'today';
    $s = trim((string)($_GET['q'] ?? ''));
    $act = "status NOT IN ('cancel') AND NOT (status='pending' AND hold_until < " . time() . ")";
    $st = [
        ['نوبت‌های امروز', val("SELECT COUNT(*) FROM bookings WHERE date=? AND $act", [$today])],
        ['در انتظار تأیید', val("SELECT COUNT(*) FROM bookings WHERE status='new' AND date>=?", [$today])],
        ['نوبت‌های هفت روز آینده', val("SELECT COUNT(*) FROM bookings WHERE date>=? AND date<=? AND $act", [$today, date('Y-m-d', strtotime('+7 day'))])],
        ['پرداخت آنلاین این ماه', money(val("SELECT COALESCE(SUM(paid_amount),0) FROM bookings WHERE ref_id IS NOT NULL AND created_at>=?", [strtotime(date('Y-m-01'))])
                                         + val("SELECT COALESCE(SUM(price),0) FROM client_packages WHERE paid=1 AND method='online' AND created_at>=?", [strtotime(date('Y-m-01'))]))],
    ];
    echo '<h1>نوبت‌ها</h1><div class="grid">';
    foreach ($st as [$a, $b]) echo '<div class="stat"><span>' . $a . '</span><b>' . (is_numeric($b) ? fa($b) : $b) . '</b></div>';
    echo '</div>' . bookingForm();
    $views = ['today' => 'امروز', 'tomorrow' => 'فردا', 'week' => 'هفت روز آینده', 'upcoming' => 'همهٔ آینده', 'new' => 'در انتظار تأیید', 'past' => 'گذشته'];
    echo '<div class="tabs">';
    foreach ($views as $k => $v) echo '<a href="' . url('bookings', ['v' => $k]) . '" class="' . ($view === $k && !$s ? 'on' : '') . '">' . $v . '</a>';
    echo '<form style="margin-right:auto;display:flex;gap:6px"><input type="hidden" name="p" value="bookings"><input name="q" value="' . h($s) . '" placeholder="جستجوی نام، موبایل یا کد" style="margin:0;width:220px"><button>جستجو</button></form></div>';
    $where = ['today' => ["date=? AND $act", [$today]], 'tomorrow' => ["date=? AND $act", [date('Y-m-d', strtotime('+1 day'))]],
              'week' => ["date>=? AND date<=? AND $act", [$today, date('Y-m-d', strtotime('+7 day'))]], 'upcoming' => ["date>=? AND $act", [$today]],
              'new' => ["status='new' AND date>=?", [$today]], 'past' => ['date<?', [$today]]][$view] ?? ["date=? AND $act", [$today]];
    if ($s !== '') { $like = '%' . en($s) . '%'; $where = ['(b.name LIKE ? OR b.phone LIKE ? OR b.code LIKE ?)', [$like, $like, $like]]; }
    $order = $view === 'past' ? 'b.date DESC, b.time DESC' : 'b.date, b.time';
    $list = rows("SELECT b.*, s.name service_name, d.name doctor_name FROM bookings b LEFT JOIN services s ON s.id=b.service_id LEFT JOIN doctors d ON d.id=b.doctor_id WHERE {$where[0]} ORDER BY $order LIMIT 300", $where[1]);
    echo '<div class="scroll"><table><thead><tr><th>روز</th><th>ساعت</th><th>مراجعه‌کننده</th><th>خدمت</th><th>پزشک</th><th>منبع</th><th>پرداخت</th><th>وضعیت</th><th></th></tr></thead><tbody>';
    if (!$list) echo '<tr><td colspan="9" class="muted" style="text-align:center;padding:30px">نوبتی برای نمایش نیست.</td></tr>';
    foreach ($list as $b) {
        $stt = ($b['status'] === 'pending' && $b['hold_until'] < time()) ? 'cancel' : $b['status'];
        echo '<tr><td>' . h(faDate($b['date'], 'EEEE d MMM')) . '</td><td>' . fa($b['time']) . '</td>'
           . '<td><a href="' . url('client', ['phone' => $b['phone']]) . '">' . h($b['name']) . '</a><div class="muted" dir="ltr" style="text-align:right">' . fa($b['phone']) . '</div></td>'
           . '<td>' . h($b['service_name']) . ($b['notes'] ? '<div class="muted">📝 ' . h(mb_strimwidth($b['notes'], 0, 40, '…')) . '</div>' : '') . '</td><td>' . h($b['doctor_name']) . '</td>'
           . '<td>' . h(SOURCE_FA[$b['source']] ?? $b['source']) . '</td><td>' . payCell($b) . '</td>'
           . '<td><span class="badge s-' . $stt . '">' . STATUS_FA[$stt] . '</span><div class="muted">' . h($b['code']) . '</div></td><td style="white-space:nowrap">';
        if ($stt === 'new') echo statusBtn($b['id'], 'ok', 'تأیید');
        if (in_array($stt, ['ok', 'new'])) echo statusBtn($b['id'], 'done', 'انجام شد') . statusBtn($b['id'], 'noshow', 'غیبت');
        if (in_array($stt, ['ok', 'new', 'pending'])) echo statusBtn($b['id'], 'cancel', 'لغو');
        echo '</td></tr>';
    }
    echo '</tbody></table></div><p class="muted" style="margin-top:10px">«انجام شد» را بعد از مراجعه بزنید؛ پیامک نظرسنجی و یادآوری تمدید از روی همین وضعیت فرستاده می‌شود.</p>';
}

elseif ($p === 'clients') {
    $s = trim((string)($_GET['q'] ?? ''));
    echo '<h1>مراجعه‌کننده‌ها</h1><form class="tabs"><input type="hidden" name="p" value="clients"><input name="q" value="' . h($s) . '" placeholder="نام یا موبایل" style="margin:0;width:260px"><button>جستجو</button></form>';
    $args = [];
    $w = '';
    if ($s !== '') { $w = 'WHERE c.name LIKE ? OR c.phone LIKE ?'; $args = ['%' . en($s) . '%', '%' . en($s) . '%']; }
    $list = rows("SELECT c.*, (SELECT COUNT(*) FROM bookings b WHERE b.phone=c.phone AND b.status='done') visits,
                         (SELECT MAX(date) FROM bookings b WHERE b.phone=c.phone AND b.status='done') last_visit,
                         (SELECT COALESCE(SUM(remaining),0) FROM client_packages k WHERE k.phone=c.phone AND k.paid=1) pk
                  FROM clients c $w ORDER BY c.created_at DESC LIMIT 300", $args);
    echo '<div class="scroll"><table><thead><tr><th>نام</th><th>موبایل</th><th>مراجعه‌ها</th><th>آخرین مراجعه</th><th>جلسه‌های پکیج</th><th></th></tr></thead><tbody>';
    if (!$list) echo '<tr><td colspan="6" class="muted" style="text-align:center;padding:30px">کسی پیدا نشد.</td></tr>';
    foreach ($list as $c) echo '<tr><td>' . h($c['name']) . '</td><td dir="ltr" style="text-align:right">' . fa($c['phone']) . '</td><td>' . fa($c['visits']) . '</td><td>' . ($c['last_visit'] ? h(faDate($c['last_visit'], 'd MMMM y')) : '—') . '</td><td>' . ($c['pk'] ? fa($c['pk']) : '—') . '</td><td><a class="btn" href="' . url('client', ['phone' => $c['phone']]) . '">پرونده</a></td></tr>';
    echo '</tbody></table></div>';
}

elseif ($p === 'client') {
    $phone = normPhone($_GET['phone'] ?? '');
    $c = $phone ? client($phone) : null;
    if (!$c) { echo '<p class="msg bad">پرونده پیدا نشد.</p>'; layoutFoot(); exit; }
    $bs = rows('SELECT b.*, s.name service_name, d.name doctor_name FROM bookings b LEFT JOIN services s ON s.id=b.service_id LEFT JOIN doctors d ON d.id=b.doctor_id WHERE b.phone=? ORDER BY b.date DESC, b.time DESC', [$phone]);
    $pks = rows('SELECT * FROM client_packages WHERE phone=? AND paid=1 ORDER BY id DESC', [$phone]);
    $phs = rows('SELECT * FROM photos WHERE phone=? ORDER BY id DESC', [$phone]);
    echo '<h1>' . h($c['name']) . '</h1><p class="muted" dir="ltr" style="text-align:right">' . fa($phone) . '</p>';
    echo '<form method="post" class="card">' . csrf() . '<input type="hidden" name="do" value="client_save"><input type="hidden" name="phone" value="' . h($phone) . '"><div class="row"><label>نام<input name="name" value="' . h($c['name']) . '"></label></div>'
       . '<label>یادداشت پرونده (حساسیت‌ها، سابقهٔ درمان، توضیحات پزشک)<textarea name="notes">' . h($c['notes']) . '</textarea></label><button class="btn-main">ذخیره</button></form>';
    echo bookingForm($phone, $c['name']);
    echo '<h2>سابقهٔ نوبت‌ها</h2><div class="scroll"><table><thead><tr><th>روز</th><th>خدمت</th><th>پزشک</th><th>پرداخت</th><th>وضعیت</th><th>یادداشت جلسه</th></tr></thead><tbody>';
    if (!$bs) echo '<tr><td colspan="6" class="muted">هنوز نوبتی ندارد.</td></tr>';
    foreach ($bs as $b) echo '<tr><td>' . h(faDate($b['date'], 'd MMMM y')) . ' ' . fa($b['time']) . '</td><td>' . h($b['service_name']) . '</td><td>' . h($b['doctor_name']) . '</td><td>' . payCell($b) . '</td><td><span class="badge s-' . $b['status'] . '">' . STATUS_FA[$b['status']] . '</span></td>'
        . '<td><form method="post" style="display:flex;gap:4px">' . csrf() . '<input type="hidden" name="do" value="booking_note"><input type="hidden" name="id" value="' . $b['id'] . '"><input name="notes" value="' . h($b['notes']) . '" style="margin:0;min-width:160px"><button>ذخیره</button></form></td></tr>';
    echo '</tbody></table></div>';
    echo '<h2>پکیج‌ها</h2>';
    foreach ($pks as $k) echo '<div class="card" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><div><b>' . h($k['name']) . '</b><div class="muted">' . fa($k['remaining']) . ' از ' . fa($k['total']) . ' جلسه باقی مانده، ' . ($k['method'] === 'online' ? 'خرید آنلاین' : 'فروش در کلینیک') . '</div></div><div>'
        . '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="do" value="package_adjust"><input type="hidden" name="id" value="' . $k['id'] . '"><input type="hidden" name="delta" value="-1"><button>یک جلسه کم کن</button></form> '
        . '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="do" value="package_adjust"><input type="hidden" name="id" value="' . $k['id'] . '"><input type="hidden" name="delta" value="1"><button>یک جلسه اضافه کن</button></form></div></div>';
    $types = rows('SELECT * FROM package_types WHERE active=1');
    if ($types) echo '<form method="post" class="card row">' . csrf() . '<input type="hidden" name="do" value="sell_package"><input type="hidden" name="phone" value="' . h($phone) . '"><label>فروش پکیج در کلینیک (پرداخت حضوری)<select name="type_id">'
        . implode('', array_map(fn($t) => '<option value="' . $t['id'] . '">' . h($t['name']) . '، ' . money($t['price']) . '</option>', $types)) . '</select></label><div><button class="btn-main">فعال کردن پکیج</button></div></form>';
    echo '<h2>عکس‌های پرونده</h2><p class="muted">این عکس‌ها فقط در پنل دیده می‌شوند و روی سایت نمی‌روند.</p>';
    echo '<form method="post" enctype="multipart/form-data" class="card row">' . csrf() . '<input type="hidden" name="do" value="photo_upload"><input type="hidden" name="phone" value="' . h($phone) . '">'
       . '<label>عکس<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><label>نوع<select name="kind"><option value="before">قبل از درمان</option><option value="after">بعد از درمان</option><option value="other">سایر</option></select></label>'
       . '<label>مربوط به نوبت<select name="booking_id"><option value="">—</option>' . implode('', array_map(fn($b) => '<option value="' . $b['id'] . '">' . h(faDate($b['date'], 'd MMMM')) . '، ' . h($b['service_name']) . '</option>', $bs)) . '</select></label><div><button class="btn-main">آپلود</button></div></form>';
    echo '<div class="photos">';
    foreach ($phs as $ph) echo '<figure><a href="photo.php?id=' . $ph['id'] . '" target="_blank"><img src="photo.php?id=' . $ph['id'] . '" alt="" loading="lazy"></a><figcaption>' . ['before' => 'قبل', 'after' => 'بعد', 'other' => 'سایر'][$ph['kind']] . '، ' . h(faDate(date('Y-m-d', $ph['created_at']), 'd MMM y'))
        . '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="do" value="photo_delete"><input type="hidden" name="id" value="' . $ph['id'] . '"><button onclick="return confirm(\'عکس حذف شود؟\')">حذف</button></form></figcaption></figure>';
    echo '</div>';
}

elseif ($p === 'services') {
    echo '<h1>خدمات و تعرفه‌ها</h1><p class="muted" style="margin-bottom:12px">«تمدید (روز)»: چند روز بعد از انجام خدمت، پیامک یادآوری تمدید برود (مثلاً بوتاکس ۱۲۰). خالی = یادآوری نرود. «کلمات بات»: کلمه‌هایی که بات با آن این خدمت را می‌فهمد، با | جدا.</p>';
    $form = function ($s) {
        $new = !$s; $s = $s ?: ['id' => '', 'name' => '', 'description' => '', 'keywords' => '', 'price' => '', 'duration' => 30, 'renew_days' => '', 'sort' => 0, 'active' => 1];
        return '<form method="post" class="card">' . csrf() . '<input type="hidden" name="do" value="service_save"><div class="row">'
            . '<label>شناسه (انگلیسی)<input name="id" value="' . h($s['id']) . '" ' . ($new ? 'required pattern="[a-z0-9_-]+"' : 'readonly') . ' dir="ltr"></label>'
            . '<label>نام<input name="name" value="' . h($s['name']) . '" required></label><label>قیمت (تومان)<input name="price" value="' . h($s['price']) . '" inputmode="numeric" required></label>'
            . '<label>مدت (دقیقه)<input name="duration" value="' . h($s['duration']) . '" inputmode="numeric"></label><label>تمدید (روز)<input name="renew_days" value="' . h($s['renew_days']) . '" inputmode="numeric"></label>'
            . '<label>ترتیب<input name="sort" value="' . h($s['sort']) . '" inputmode="numeric"></label><label>نمایش<select name="active"><option value="1"' . ($s['active'] ? ' selected' : '') . '>فعال</option><option value="0"' . (!$s['active'] ? ' selected' : '') . '>مخفی</option></select></label></div>'
            . '<div class="row"><label>توضیح کوتاه<input name="description" value="' . h($s['description']) . '"></label><label>کلمات بات<input name="keywords" value="' . h($s['keywords']) . '"></label></div>'
            . '<button class="btn-main">' . ($new ? 'افزودن خدمت' : 'ذخیره') . '</button></form>';
    };
    foreach (services(true) as $s) echo $form($s);
    echo '<h2>خدمت جدید</h2>' . $form(null);
}

elseif ($p === 'doctors') {
    echo '<h1>پزشکان</h1>';
    $form = function ($d) {
        $new = !$d; $d = $d ?: ['id' => '', 'name' => '', 'role' => '', 'bio' => '', 'keyword' => '', 'photo' => '', 'sort' => 0, 'active' => 1];
        return '<form method="post" enctype="multipart/form-data" class="card">' . csrf() . '<input type="hidden" name="do" value="doctor_save"><div class="row">'
            . '<label>شناسه (انگلیسی)<input name="id" value="' . h($d['id']) . '" ' . ($new ? 'required pattern="[a-z0-9_-]+"' : 'readonly') . ' dir="ltr"></label>'
            . '<label>نام<input name="name" value="' . h($d['name']) . '" required></label><label>تخصص<input name="role" value="' . h($d['role']) . '"></label>'
            . '<label>کلمهٔ بات (مثلاً فامیلی)<input name="keyword" value="' . h($d['keyword']) . '"></label><label>ترتیب<input name="sort" value="' . h($d['sort']) . '"></label>'
            . '<label>نمایش<select name="active"><option value="1"' . ($d['active'] ? ' selected' : '') . '>فعال</option><option value="0"' . (!$d['active'] ? ' selected' : '') . '>غیرفعال</option></select></label></div>'
            . '<div class="row"><label>معرفی کوتاه<input name="bio" value="' . h($d['bio']) . '"></label><label>عکس (اختیاری)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label></div>'
            . ($d['photo'] ? '<img src="' . h(SITE_URL . '/' . $d['photo']) . '" alt="" style="width:70px;height:90px;object-fit:cover;border-radius:35px 35px 3px 3px;margin-bottom:8px">' : '')
            . '<div><button class="btn-main">' . ($new ? 'افزودن پزشک' : 'ذخیره') . '</button></div></form>';
    };
    foreach (doctors(true) as $d) echo $form($d);
    echo '<h2>پزشک جدید</h2>' . $form(null);
}

elseif ($p === 'packages') {
    echo '<h1>پکیج‌ها</h1><p class="muted" style="margin-bottom:12px">پکیج‌های فعال روی سایت نمایش داده می‌شوند و آنلاین خریدنی‌اند. هر بار که مراجعه‌کننده با پکیج وقت بگیرد، یک جلسه کم می‌شود و اگر لغو کند برمی‌گردد.</p>';
    $svc = services(true);
    $form = function ($t) use ($svc) {
        $new = !$t; $t = $t ?: ['id' => 0, 'name' => '', 'service_id' => '', 'sessions' => 6, 'price' => '', 'active' => 1];
        return '<form method="post" class="card">' . csrf() . '<input type="hidden" name="do" value="ptype_save"><input type="hidden" name="id" value="' . (int)$t['id'] . '"><div class="row">'
            . '<label>نام پکیج<input name="name" value="' . h($t['name']) . '" required></label><label>خدمت<select name="service">' . implode('', array_map(fn($s) => '<option value="' . h($s['id']) . '"' . ($s['id'] === $t['service_id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>', $svc)) . '</select></label>'
            . '<label>تعداد جلسه<input name="sessions" value="' . h($t['sessions']) . '" inputmode="numeric"></label><label>قیمت کل (تومان)<input name="price" value="' . h($t['price']) . '" inputmode="numeric" required></label>'
            . '<label>نمایش<select name="active"><option value="1"' . ($t['active'] ? ' selected' : '') . '>فعال</option><option value="0"' . (!$t['active'] ? ' selected' : '') . '>مخفی</option></select></label>'
            . '<div><button class="btn-main">' . ($new ? 'افزودن' : 'ذخیره') . '</button></div></div></form>';
    };
    foreach (rows('SELECT * FROM package_types ORDER BY id') as $t) echo $form($t);
    echo '<h2>پکیج جدید</h2>' . $form(null);
}

elseif ($p === 'reviews') {
    $v = $_GET['v'] ?? 'pending';
    echo '<h1>نظرهای مراجعه‌کننده‌ها</h1><p class="muted" style="margin-bottom:12px">بعد از «انجام شد»، یک پیامک نظرسنجی برای مراجعه‌کننده می‌رود. نظرهایی که «نمایش روی سایت» بزنید، در صفحهٔ اصلی می‌آیند.</p><div class="tabs">';
    foreach (['pending' => 'منتظر بررسی', 'approved' => 'روی سایت', 'hidden' => 'مخفی'] as $k => $l) echo '<a href="' . url('reviews', ['v' => $k]) . '" class="' . ($v === $k ? 'on' : '') . '">' . $l . '</a>';
    echo '</div>';
    $list = rows('SELECT * FROM reviews WHERE status=? ORDER BY id DESC LIMIT 200', [$v]);
    if (!$list) echo '<p class="muted">موردی نیست.</p>';
    foreach ($list as $r) {
        echo '<div class="card"><div class="stars">' . str_repeat('★', (int)$r['rating']) . '<span style="color:#ccc">' . str_repeat('★', 5 - (int)$r['rating']) . '</span></div><p>' . nl2br(h($r['text'] ?: '(بدون متن)')) . '</p><p class="muted">' . h($r['name']) . '، ' . h($r['service']) . '، <a href="' . url('client', ['phone' => $r['phone']]) . '">پرونده</a></p><div style="margin-top:8px">';
        foreach (['approved' => 'نمایش روی سایت', 'hidden' => 'مخفی', 'pending' => 'برگرداندن به بررسی'] as $k => $l) if ($k !== $v)
            echo '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="do" value="review_status"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="status" value="' . $k . '"><button>' . $l . '</button></form> ';
        echo '</div></div>';
    }
}

elseif ($p === 'settings') {
    echo '<h1>تنظیمات</h1>';
    echo '<div class="card"><h3>اطلاعات کلینیک</h3><p class="muted">نام، آدرس، ساعت کاری، رنگ‌ها و متن‌های سایت در فایل <code>server/config.php</code> هستند. برای بررسی کلیدها و اتصال سرویس‌ها: <a href="install.php">صفحهٔ بررسی نصب</a></p></div>';
    echo '<form method="post" class="card">' . csrf() . '<input type="hidden" name="do" value="password"><h3>تغییر رمز عبور</h3><div class="row"><label>رمز فعلی<input type="password" name="old" required autocomplete="current-password"></label><label>رمز جدید<input type="password" name="new" required minlength="8" autocomplete="new-password"></label><div><button class="btn-main">تغییر رمز</button></div></div></form>';
    echo '<form method="post" class="card">' . csrf() . '<input type="hidden" name="do" value="add_admin"><h3>کاربر جدید (مثلاً برای منشی)</h3><div class="row"><label>نام کاربری (انگلیسی)<input name="username" required dir="ltr"></label><label>رمز عبور<input type="password" name="new" required minlength="8" autocomplete="new-password"></label><div><button class="btn-main">ساخت کاربر</button></div></div></form>';
}
echo '</main>';
layoutFoot();
