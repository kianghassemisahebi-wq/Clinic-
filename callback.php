<?php
/* ============================================================
 * callback.php — برگشت از زرین‌پال و تأیید نهایی پرداخت (verify)
 * بعد از تأیید، مشتری به سایت برمی‌گردد و نتیجه را همان‌جا می‌بیند.
 * ============================================================ */
require_once __DIR__ . '/lib.php';

function back($hash) { header('Location: ' . siteLink($hash)); exit; }
$authority = (string)($_GET['Authority'] ?? '');
$ok = ($_GET['Status'] ?? '') === 'OK';

/* ---------- پکیج ---------- */
if (isset($_GET['pkg'])) {
    $p = row('SELECT * FROM client_packages WHERE id=?', [(int)$_GET['pkg']]);
    if (!$p) back('account');
    if ($p['paid']) back('pkgpaid-' . $p['id']);
    if (!$ok || $authority === '' || $authority !== $p['authority']) back('pkgfail-' . $p['id']);
    $ref = zpVerify((int)$p['price'], $authority);
    if (!$ref) back('pkgfail-' . $p['id']);
    q('UPDATE client_packages SET paid=1, ref_id=? WHERE id=?', [$ref, $p['id']]);
    sendSms($p['phone'], CLINIC_NAME . "\nپکیج «{$p['name']}» فعال شد ✅\nبرای رزرو جلسه‌ها: " . SITE_URL);
    notifyAdmins("🎁 خرید پکیج آنلاین\n{$p['name']}\n📱 " . fa($p['phone']) . "\n💳 " . money($p['price']) . "\nکد تراکنش: $ref");
    back('pkgpaid-' . $p['id']);
}

/* ---------- نوبت ---------- */
$b = booking((string)($_GET['code'] ?? ''));
if (!$b) back('account');
if ($b['ref_id']) back('paid-' . $b['code']);
if (!$ok || $authority === '' || $authority !== $b['authority']) back('payfail-' . $b['code']);

$ref = zpVerify((int)$b['paid_amount'], $authority);
if (!$ref) back('payfail-' . $b['code']);

q("UPDATE bookings SET status='ok', ref_id=?, hold_until=NULL WHERE id=?", [$ref, $b['id']]);
$b = booking($b['id']);
sendSms($b['phone'], CLINIC_NAME . "\nپرداخت موفق ✅ نوبت شما قطعی شد.\n{$b['service_name']}\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']) . "\nکد پیگیری: {$b['code']}");
notifyAdmins("💳 نوبت جدید با پرداخت آنلاین\n\n" . bookingText($b) . "\nمبلغ: " . money($b['paid_amount']) . "\nکد تراکنش: $ref");
back('paid-' . $b['code']);
