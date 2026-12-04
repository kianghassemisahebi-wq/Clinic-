<?php
/* ============================================================
 * install.php — نصب و بررسی سلامت
 * ۱) نیازمندی‌های هاست و تنظیمات config.php را چک می‌کند
 * ۲) جدول‌های دیتابیس و اولین کاربر پنل را می‌سازد
 * ۳) همهٔ کلیدها (کاوه‌نگار، زرین‌پال، بله، تلگرام) را واقعاً تست می‌کند
 * ۴) وبهوک بات‌ها، robots.txt و sitemap.xml را تنظیم می‌کند
 * بعد از نصب فقط مدیر واردشده (یا با ?key=WEBHOOK_SECRET) به این صفحه دسترسی دارد.
 * ============================================================ */
require_once __DIR__ . '/config.php';
date_default_timezone_set('Asia/Tehran');
session_name('clinic_admin');
session_start();

$checks = [];
function ok($label, $good, $note = '') { global $checks; $checks[] = [$good === true ? 'ok' : ($good === null ? 'warn' : 'bad'), $label, $note]; return $good === true; }

// --- دسترسی ---
$dbOk = false; $pdo = null; $dbErr = '';
try {
    require_once __DIR__ . '/lib.php';
    $pdo = db(); $dbOk = true;
} catch (Throwable $e) { $dbErr = $e->getMessage(); }
$tablesOk = false; $hasAdmin = false;
if ($dbOk) {
    try { $pdo->query('SELECT 1 FROM admins LIMIT 1'); $tablesOk = true; $hasAdmin = (bool)val('SELECT COUNT(*) FROM admins'); } catch (Throwable $e) {}
}
$authorized = !$hasAdmin || !empty($_SESSION['admin']) || (WEBHOOK_SECRET && hash_equals(WEBHOOK_SECRET, (string)($_GET['key'] ?? '')));
if (!$authorized) { http_response_code(403); exit('نصب انجام شده است. برای دیدن این صفحه اول وارد پنل مدیریت (admin.php) شوید.'); }

$msg = '';
$act = $_POST['act'] ?? '';
$_SESSION['inst_csrf'] ??= bin2hex(random_bytes(16));
if ($act && !hash_equals($_SESSION['inst_csrf'], (string)($_POST['csrf'] ?? ''))) { $act = ''; $msg = 'نشست منقضی شد؛ دوباره تلاش کنید.'; }

/* ---------- کارها ---------- */
if ($act === 'tables' && $dbOk) {
    $sql = file_get_contents(__DIR__ . '/db.sql');
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $pdo->exec($stmt);
    $tablesOk = true;
    if (!val('SELECT COUNT(*) FROM services') && !empty($_POST['sample'])) seedSample();
    $msg = 'جدول‌ها ساخته شدند.';
}
if ($act === 'admin' && $tablesOk && !$hasAdmin) {
    $u = trim($_POST['username'] ?? ''); $p = (string)($_POST['password'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $u) || mb_strlen($p) < 8) $msg = 'نام کاربری انگلیسی (حداقل ۳ حرف) و رمز حداقل ۸ کاراکتر لازم است.';
    else { q('INSERT INTO admins (username, pass) VALUES (?,?)', [$u, password_hash($p, PASSWORD_DEFAULT)]); $hasAdmin = true; $_SESSION['admin'] = $u; $msg = 'کاربر مدیر ساخته شد و وارد شدید.'; }
}
if ($act === 'webhooks') {
    foreach (['bale' => BALE_TOKEN, 'telegram' => TELEGRAM_TOKEN] as $p => $tok) {
        if (!$tok) continue;
        $r = botApi($p, 'setWebhook', ['url' => BASE_URL . "/bot.php?platform=$p&key=" . urlencode(WEBHOOK_SECRET)]);
        $msg .= ($p === 'bale' ? 'بله' : 'تلگرام') . ': ' . (($r['ok'] ?? false) ? 'وبهوک ثبت شد. ' : 'خطا: ' . json_encode($r, JSON_UNESCAPED_UNICODE) . ' ');
    }
}
if ($act === 'seo') {
    $root = dirname(__DIR__);
    $a = @file_put_contents("$root/robots.txt", "User-agent: *\nDisallow: /server/\nSitemap: " . SITE_URL . "/sitemap.xml\n");
    $b = @file_put_contents("$root/sitemap.xml", '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . h(SITE_URL) . '/</loc><lastmod>' . date('Y-m-d') . '</lastmod><changefreq>weekly</changefreq><priority>1.0</priority></url></urlset>' . "\n");
    $msg = ($a && $b) ? 'robots.txt و sitemap.xml ساخته شدند.' : 'نوشتن فایل در پوشهٔ اصلی سایت ممکن نشد؛ دسترسی نوشتن را بررسی کنید.';
}

function seedSample() {
    $svc = [['botox', 'بوتاکس', 'رفع چین و چروک پیشانی، دور چشم و خط اخم با نتیجه‌ای طبیعی.', 'بوتاکس|بتاکس|botox', 4500000, 30, 120],
            ['filler', 'تزریق فیلر', 'حجم‌دهی لب، گونه و خط خنده با فیلرهای باکیفیت.', 'فیلر|ژل|حجم ?دهی|filler', 6000000, 45, 270],
            ['laser', 'لیزر موهای زائد', 'لیزر الکساندرایت و دایود برای انواع پوست، بدون درد.', 'لیزر|laser', 1200000, 30, 35],
            ['hydra', 'پاکسازی و هیدرافیشیال', 'پاکسازی عمقی، آبرسانی و شفاف‌سازی پوست صورت.', 'پاکسازی|هیدرا|فیشیال', 1800000, 60, 45],
            ['meso', 'مزوتراپی', 'جوانسازی پوست و تقویت مو با کوکتل ویتامین.', 'مزو', 2500000, 40, 30],
            ['prp', 'PRP پوست و مو', 'استفاده از پلاسمای خون خود فرد برای ترمیم و جوانسازی.', 'prp|پی ?ار ?پی', 3000000, 45, 30]];
    foreach ($svc as $i => $s) q('INSERT INTO services (id, name, description, keywords, price, duration, renew_days, sort) VALUES (?,?,?,?,?,?,?,?)', [...$s, $i]);
    q("INSERT INTO doctors (id, name, role, bio, keyword, sort) VALUES ('d1','دکتر سارا محمدی','متخصص پوست، مو و زیبایی','۱۲ سال سابقه، بورد تخصصی پوست','محمدی',0)");
    q("INSERT INTO doctors (id, name, role, bio, keyword, sort) VALUES ('d2','دکتر نیما رضایی','پزشک زیبایی','۸ سال سابقه، دورهٔ تخصصی تزریقات زیبایی','رضایی',1)");
    q("INSERT INTO package_types (name, service_id, sessions, price) VALUES ('لیزر موهای زائد، ۶ جلسه','laser',6,6100000)");
    q("INSERT INTO package_types (name, service_id, sessions, price) VALUES ('مزوتراپی، ۴ جلسه','meso',4,8500000)");
}

/* ---------- بررسی‌ها ---------- */
ok('نسخهٔ PHP (حداقل ۸٫۰)', PHP_VERSION_ID >= 80000, PHP_VERSION);
foreach (['pdo_mysql' => 'اتصال به MySQL', 'curl' => 'ارتباط با سرویس‌ها', 'intl' => 'تاریخ شمسی', 'mbstring' => 'متن فارسی'] as $ext => $why)
    ok("افزونهٔ $ext ($why)", extension_loaded($ext) ? true : ($ext === 'intl' ? null : false), extension_loaded($ext) ? '' : 'از پشتیبانی هاست بخواهید فعالش کند.');
foreach (['uploads', 'media', 'logs'] as $d) { @mkdir(__DIR__ . "/$d", 0750); ok("دسترسی نوشتن پوشهٔ server/$d", is_writable(__DIR__ . "/$d") ? true : false); }
ok('آدرس سایت (SITE_URL)', !str_contains(SITE_URL, 'your-clinic-site') ? true : false, SITE_URL);
ok('آدرس سایت با https', str_starts_with(SITE_URL, 'https://') ? true : null, 'بله، تلگرام و زرین‌پال به https نیاز دارند.');
$suggest = bin2hex(random_bytes(20));
ok('رمز وبهوک (WEBHOOK_SECRET)', strlen(WEBHOOK_SECRET) >= 20 ? true : false, strlen(WEBHOOK_SECRET) >= 20 ? '' : "این مقدار را در config.php بگذارید: $suggest");
ok('اتصال به دیتابیس', $dbOk, $dbOk ? DB_NAME : $dbErr);
ok('جدول‌های دیتابیس', $tablesOk ? true : false);
ok('کاربر پنل مدیریت', $hasAdmin ? true : false);
ok('حالت آزمایشی (DEV_MODE)', DEV_MODE ? null : true, DEV_MODE ? 'روشن است: پیامک واقعی نمی‌رود و کد ورود 1234 است. قبل از تحویل خاموش کنید.' : 'خاموش');

$live = ($_GET['test'] ?? '') === '1' && $dbOk;
if ($live) {
    // کاوه‌نگار
    if (KAVENEGAR_KEY) {
        $r = httpGet('https://api.kavenegar.com/v1/' . KAVENEGAR_KEY . '/account/info.json');
        $good = ($r['return']['status'] ?? 0) == 200;
        ok('کاوه‌نگار: کلید API', $good, $good ? 'اعتبار باقی‌مانده: ' . number_format($r['entries']['remaincredit'] ?? 0) . ' ریال' : 'کلید نامعتبر یا خطای ارتباط: ' . ($r['return']['message'] ?? 'بدون پاسخ'));
    } else ok('کاوه‌نگار: کلید API', false, 'KAVENEGAR_KEY خالی است؛ ورود با پیامک و یادآوری‌ها کار نمی‌کنند.');
    ok('کاوه‌نگار: خط اختصاصی', SMS_SENDER ? true : null, SMS_SENDER ?: 'بدون خط اختصاصی، بات پیامکی کار نمی‌کند.');
    ok('کاوه‌نگار: قالب کد ورود', KAVENEGAR_OTP_TEMPLATE ? true : null, KAVENEGAR_OTP_TEMPLATE ?: 'توصیه می‌شود در پنل کاوه‌نگار یک قالب «اعتبارسنجی» با %token بسازید.');
    // زرین‌پال
    if (ZP_MERCHANT) {
        $r = zpRequest(1000, BASE_URL . '/callback.php?test=1', 'تست اتصال', '');
        ok('زرین‌پال: مرچنت‌کد' . (ZP_SANDBOX ? ' (حالت تست)' : ''), isset($r['authority']), isset($r['authority']) ? 'درگاه پاسخ داد.' : $r['error']);
    } else ok('زرین‌پال: مرچنت‌کد', false, 'ZP_MERCHANT خالی است؛ پرداخت آنلاین غیرفعال است.');
    ok('زرین‌پال: حالت', ZP_SANDBOX ? null : true, ZP_SANDBOX ? 'حالت تست (sandbox) روشن است؛ بعد از تست ZP_SANDBOX را false کنید.' : 'واقعی');
    // بات‌ها
    foreach (['bale' => ['بله', BALE_TOKEN], 'telegram' => ['تلگرام', TELEGRAM_TOKEN]] as $p => [$fa, $tok]) {
        if (!$tok) { ok("بات $fa", null, 'توکن خالی است (اختیاری).'); continue; }
        $me = botApi($p, 'getMe', []);
        ok("بات $fa: توکن", ($me['ok'] ?? false) ? true : false, ($me['ok'] ?? false) ? '@' . ($me['result']['username'] ?? '') : 'توکن نامعتبر یا سرور به ' . $fa . ' دسترسی ندارد.');
        if ($me['ok'] ?? false) {
            $wh = botApi($p, 'getWebhookInfo', []);
            $set = str_contains($wh['result']['url'] ?? '', '/bot.php');
            ok("بات $fa: وبهوک", $set ? true : false, $set ? 'ثبت شده' : 'دکمهٔ «ثبت وبهوک بات‌ها» را بزنید.');
        }
        ok("بات $fa: chat_id منشی", !empty(ADMIN_CHAT[$p]) ? true : null, !empty(ADMIN_CHAT[$p]) ? ADMIN_CHAT[$p] : 'منشی به بات /myid بفرستد و عدد را در ADMIN_CHAT بگذارد.');
    }
}
$csrf = '<input type="hidden" name="csrf" value="' . $_SESSION['inst_csrf'] . '">';
$bad = count(array_filter($checks, fn($c) => $c[0] === 'bad'));
?><!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>نصب و بررسی</title>
<link href="https://fonts.googleapis.com/css2?family=Markazi+Text:wght@500&family=Vazirmatn:wght@300;400;500&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}body{font-family:Vazirmatn,Tahoma,sans-serif;font-weight:300;background:#EEF0EA;color:#17322C;line-height:1.9;padding:30px 18px}
main{max-width:860px;margin:0 auto}h1,h2{font-family:"Markazi Text",serif;font-weight:500;line-height:1.3}h1{font-size:44px}h2{font-size:30px;margin:28px 0 10px}
.card{background:#f7f8f4;border:1px solid #d3d8cf;border-radius:10px;padding:16px 20px;margin-bottom:12px}
ul.checks{list-style:none;background:#f7f8f4;border:1px solid #d3d8cf;border-radius:10px;overflow:hidden}
ul.checks li{display:grid;grid-template-columns:28px 1fr;gap:6px;padding:10px 16px;border-bottom:1px solid #d3d8cf}ul.checks li:last-child{border:none}
.ok::before{content:"✓";color:#2f6a4f;font-weight:500}.bad::before{content:"✕";color:#a3392b;font-weight:500}.warn::before{content:"!";color:#8a6a3b;font-weight:500}
small{display:block;color:#6f7872;font-size:13px;word-break:break-all}code{direction:ltr;display:block;text-align:left;background:#fff;border:1px solid #d3d8cf;border-radius:6px;padding:8px 10px;font-size:13px;margin:6px 0;word-break:break-all}
button,.btn{font-family:inherit;font-size:14px;background:#17322C;color:#fff;border:none;border-radius:6px;padding:9px 18px;cursor:pointer;text-decoration:none;display:inline-block}
input{font-family:inherit;font-size:14px;padding:8px 10px;border:1px solid #d3d8cf;border-radius:6px;width:100%;margin:4px 0 10px}label{font-size:13px;color:#6f7872}
.msg{background:#eef5f0;border:1px solid #a9c9b6;border-radius:8px;padding:10px 14px;margin-bottom:14px}.sum{font-size:18px;margin:6px 0 16px}
</style></head><body><main>
<h1>نصب و بررسی سامانه</h1>
<p class="sum"><?= $bad ? 'هنوز ' . fa($bad) . ' مورد قرمز مانده است.' : 'همهٔ موارد ضروری آماده است.' ?></p>
<?php if ($msg): ?><div class="msg" role="status"><?= h($msg) ?></div><?php endif; ?>

<ul class="checks">
<?php foreach ($checks as [$c, $l, $n]): ?><li class="<?= $c ?>"><div><?= h($l) ?><?= $n ? '<small>' . h($n) . '</small>' : '' ?></div></li><?php endforeach; ?>
</ul>
<p style="margin-top:12px"><a class="btn" href="?test=1<?= isset($_GET['key']) ? '&key=' . h(urlencode($_GET['key'])) : '' ?>">تست اتصال کلیدها (کاوه‌نگار، زرین‌پال، بات‌ها)</a></p>

<?php if ($dbOk && !$tablesOk): ?>
<h2>۱) ساخت جدول‌ها</h2>
<form method="post" class="card"><?= $csrf ?><input type="hidden" name="act" value="tables">
<label><input type="checkbox" name="sample" value="1" checked style="width:auto;display:inline"> خدمات، پزشکان و پکیج‌های نمونه هم اضافه شوند (بعداً از پنل ویرایش کنید)</label><br>
<button>ساخت جدول‌ها</button></form>
<?php endif; ?>

<?php if ($tablesOk && !$hasAdmin): ?>
<h2>۲) ساخت کاربر مدیر</h2>
<form method="post" class="card"><?= $csrf ?><input type="hidden" name="act" value="admin">
<label>نام کاربری (انگلیسی)<input name="username" required dir="ltr" autocomplete="username"></label>
<label>رمز عبور (حداقل ۸ کاراکتر)<input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
<button>ساخت کاربر</button></form>
<?php endif; ?>

<?php if ($hasAdmin): ?>
<h2>اتصال‌ها</h2>
<div class="card">
  <form method="post" style="display:inline"><?= $csrf ?><input type="hidden" name="act" value="webhooks"><button>ثبت وبهوک بات‌ها</button></form>
  <form method="post" style="display:inline"><?= $csrf ?><input type="hidden" name="act" value="seo"><button>ساخت robots.txt و sitemap.xml</button></form>
  <a class="btn" href="admin.php" style="background:#A8844F">رفتن به پنل مدیریت</a>
</div>
<div class="card">
  <b>آدرس دریافت پیامک</b> (در پنل کاوه‌نگار ← خط اختصاصی ← آدرس دریافت):
  <code><?= h(BASE_URL . '/sms.php?key=' . WEBHOOK_SECRET) ?></code>
  <b>کار زمان‌بندی‌شده</b> (cPanel ← Cron Jobs ← هر روز ساعت ۱۸):
  <code>php <?= h(__DIR__) ?>/reminders.php</code>
  <small>اگر هاست Cron ندارد، می‌توانید از سرویس‌های cron آنلاین این آدرس را روزی یک بار صدا بزنید:</small>
  <code><?= h(BASE_URL . '/reminders.php?key=' . WEBHOOK_SECRET) ?></code>
</div>
<?php endif; ?>
</main></body></html>
