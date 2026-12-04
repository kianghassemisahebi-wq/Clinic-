<?php
/* ============================================================
 * pay.php — رفتن به درگاه زرین‌پال
 *   pay.php?code=AV-123456&type=deposit|full   ← نوبت
 *   pay.php?pkg=12                              ← پکیج
 * ============================================================ */
require_once __DIR__ . '/lib.php';

function back($hash, $msg = '') {
    if ($msg) error_log("pay: $msg");
    header('Location: ' . siteLink($hash)); exit;
}

if (isset($_GET['pkg'])) {
    $p = row('SELECT * FROM client_packages WHERE id=?', [(int)$_GET['pkg']]);
    if (!$p || $p['paid']) back('account');
    $r = zpRequest((int)$p['price'], BASE_URL . '/callback.php?pkg=' . $p['id'], 'خرید ' . $p['name'], $p['phone']);
    if (isset($r['error'])) back('pkgfail-' . $p['id'], $r['error']);
    q('UPDATE client_packages SET authority=? WHERE id=?', [$r['authority'], $p['id']]);
    header('Location: ' . zpStartUrl($r['authority'])); exit;
}

$b = booking((string)($_GET['code'] ?? ''));
if (!$b) back('account');
if ($b['ref_id']) back('paid-' . $b['code']);
if (!in_array($b['status'], ['pending', 'new'])) back('account');

$type = ($_GET['type'] ?? '') === 'full' ? 'full' : 'deposit';
$amount = payAmount($b, $type);
if ($amount < 1000) back('account');

// اگر زمان نگه‌داری تمام شده، فقط وقتی ساعت هنوز خالی است دوباره نگه می‌داریم
if ($b['status'] === 'pending' && $b['hold_until'] < time()) {
    $ok = withLock(function () use ($b) {
        $other = val("SELECT COUNT(*) FROM bookings WHERE id<>? AND doctor_id=? AND date=? AND time=? AND status<>'cancel' AND NOT (status='pending' AND hold_until < ?)",
                     [$b['id'], $b['doctor_id'], $b['date'], $b['time'], time()]);
        if ($other) return false;
        q('UPDATE bookings SET hold_until=? WHERE id=?', [time() + HOLD_MINUTES * 60, $b['id']]);
        return true;
    });
    if (!$ok) back('payfail-' . $b['code'], 'slot taken after hold expired');
}

$r = zpRequest($amount, BASE_URL . '/callback.php?code=' . urlencode($b['code']), ($type === 'full' ? 'پرداخت ' : 'بیعانهٔ ') . $b['service_name'] . '، ' . $b['code'], $b['phone']);
if (isset($r['error'])) back('payfail-' . $b['code'], $r['error']);
q('UPDATE bookings SET authority=?, pay_type=?, paid_amount=? WHERE id=?', [$r['authority'], $type, $amount, $b['id']]);
if ($b['status'] === 'pending') q('UPDATE bookings SET hold_until=? WHERE id=?', [time() + HOLD_MINUTES * 60, $b['id']]);
header('Location: ' . zpStartUrl($r['authority']));
