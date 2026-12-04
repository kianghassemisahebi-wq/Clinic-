<?php
/* ============================================================
 * reminders.php — پیامک‌های خودکار (روزی یک بار اجرا شود)
 *   ۱) یادآوری نوبت فردا
 *   ۲) نظرسنجی بعد از مراجعه (برای نوبت‌های «انجام شد» در سه روز گذشته)
 *   ۳) یادآوری تمدید درمان (مثلاً ۱۲۰ روز بعد از بوتاکس)
 *   ۴) پاک کردن نوبت‌هایی که پرداختشان انجام نشد
 * cPanel → Cron Jobs، هر روز ساعت ۱۸:
 *   php /home/USER/public_html/server/reminders.php
 * ============================================================ */
require_once __DIR__ . '/lib.php';
if (php_sapi_name() !== 'cli') checkSecret();
header('Content-Type: text/plain; charset=utf-8');

$today = date('Y-m-d');
$sent = ['tomorrow' => 0, 'survey' => 0, 'renew' => 0, 'expired' => 0];

/* ۱) یادآوری نوبت فردا */
$tomorrow = date('Y-m-d', strtotime('+1 day'));
foreach (rows("SELECT id FROM bookings WHERE date=? AND status IN ('new','ok') AND reminded=0", [$tomorrow]) as $r) {
    $b = booking($r['id']);
    sendSms($b['phone'], CLINIC_NAME . "\n{$b['name']} عزیز، یادآوری نوبت فردا:\n{$b['service_name']}، ساعت " . fa($b['time']) .
            "\n📍 " . CLINIC_ADDRESS . "\nبرای لغو یا جابه‌جایی: " . CLINIC_PHONE);
    q('UPDATE bookings SET reminded=1 WHERE id=?', [$b['id']]);
    $sent['tomorrow']++;
}

/* ۲) نظرسنجی بعد از مراجعه */
$from = date('Y-m-d', strtotime('-3 day'));
foreach (rows("SELECT id FROM bookings WHERE status='done' AND survey_sent=0 AND date>=? AND date<=?", [$from, $today]) as $r) {
    $b = booking($r['id']);
    $token = bin2hex(random_bytes(10));
    q('INSERT INTO reviews (booking_id, phone, name, service, token, created_at) VALUES (?,?,?,?,?,?)',
      [$b['id'], $b['phone'], $b['name'], $b['service_name'], $token, time()]);
    sendSms($b['phone'], CLINIC_NAME . "\n{$b['name']} عزیز، ممنون که به ما سر زدید 🌸\nنظرتان دربارهٔ {$b['service_name']} برای ما مهم است (۳۰ ثانیه):\n" . BASE_URL . "/review.php?t=$token");
    q('UPDATE bookings SET survey_sent=1 WHERE id=?', [$b['id']]);
    $sent['survey']++;
}

/* ۳) یادآوری تمدید درمان */
$cands = rows("SELECT b.id, b.phone, b.service_id, b.date, s.renew_days FROM bookings b JOIN services s ON s.id=b.service_id
               WHERE b.status='done' AND b.renew_sent=0 AND s.renew_days IS NOT NULL AND s.renew_days > 0 AND s.active=1");
foreach ($cands as $c) {
    $due = date('Y-m-d', strtotime($c['date'] . ' +' . (int)$c['renew_days'] . ' day'));
    if ($due > $today) continue;
    // اگر بعد از آن دوباره همین خدمت را گرفته یا رزرو کرده، یادآوری لازم نیست
    $again = val("SELECT COUNT(*) FROM bookings WHERE phone=? AND service_id=? AND date>? AND status NOT IN ('cancel','noshow')", [$c['phone'], $c['service_id'], $c['date']]);
    if (!$again && $due >= date('Y-m-d', strtotime('-14 day'))) {
        $b = booking($c['id']);
        $hasPkg = val('SELECT COALESCE(SUM(remaining),0) FROM client_packages WHERE phone=? AND service_id=? AND paid=1', [$c['phone'], $c['service_id']]);
        sendSms($b['phone'], CLINIC_NAME . "\n{$b['name']} عزیز، زمان جلسهٔ بعدی {$b['service_name']} رسیده است." .
                ($hasPkg ? "\n(" . fa($hasPkg) . ' جلسه از پکیج شما باقی مانده)' : '') . "\nرزرو آنلاین: " . siteLink('book-' . $b['service_id']));
        $sent['renew']++;
    }
    q('UPDATE bookings SET renew_sent=1 WHERE id=?', [$c['id']]);
}

/* ۴) نوبت‌هایی که منتظر پرداخت ماندند و پرداخت نشدند */
$sent['expired'] = q("UPDATE bookings SET status='cancel' WHERE status='pending' AND hold_until < ?", [time() - 3600])->rowCount();
q('DELETE FROM client_packages WHERE paid=0 AND created_at < ?', [time() - 86400]);
q('DELETE FROM otp_codes WHERE expires_at < ?', [time() - 3600]);
q('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);

echo "یادآوری فردا: {$sent['tomorrow']} | نظرسنجی: {$sent['survey']} | تمدید: {$sent['renew']} | منقضی: {$sent['expired']}\n";
