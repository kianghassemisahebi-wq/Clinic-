<?php
/* ============================================================
 * sms.php — بات پیامکی
 * در پنل کاوه‌نگار، برای خط اختصاصی «آدرس دریافت پیامک» را این بگذارید:
 *   https://your-clinic-site.ir/server/sms.php?key=WEBHOOK_SECRET
 * هر پیامکی که مشتری به خط کلینیک بفرستد به اینجا می‌آید و بات جواب می‌دهد.
 * در پیامک دکمه نداریم، پس گزینه‌ها شماره‌دار فرستاده می‌شوند (۱، ۲، ۳ ...).
 *
 * نکته: نام فیلدهای ورودی را با مستندات «دریافت پیامک» پنل خودتان چک کنید؛
 * این کد چند نام رایج (from/sender و message/text) را پشتیبانی می‌کند.
 * ============================================================ */
require_once __DIR__ . '/engine.php';
checkSecret();

$from = normPhone($_REQUEST['from'] ?? $_REQUEST['sender'] ?? '');
$text = trim($_REQUEST['message'] ?? $_REQUEST['text'] ?? '');
if (!$from || $text === '') exit('ok');

$res = botHandle('sms', $from, $text, $from);

// همهٔ جواب‌ها در یک پیامک (ارزان‌تر)
$parts = [];
foreach ($res['replies'] as [$msg, $opts]) {
    if ($opts) {
        $i = 1;
        foreach ($opts as $o) {
            if ($o[1] === 'contact') continue;            // در پیامک شماره را داریم
            $label = preg_replace('/^[^\p{L}\p{N}]+/u', '', $o[0]);   // حذف ایموجی اول
            $msg .= "\n" . fa($i++) . '- ' . $label;
        }
    }
    $parts[] = $msg;
}
sendSms($from, implode("\n\n", $parts));

// خبر به منشی در بله/تلگرام
if ($b = $res['booked']) notifyAdmins("📅 نوبت جدید از پیامک\n\n" . bookingText($b), $b['id']);
if ($res['human']) notifyAdmins("🙋 درخواست صحبت با منشی از پیامک\n📱 " . fa($from));
echo 'ok';
