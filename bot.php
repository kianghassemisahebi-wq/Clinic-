<?php
/* ============================================================
 * bot.php — وبهوک بات بله و تلگرام (هر دو API یکسان دارند)
 * آدرس وبهوک:
 *   bot.php?platform=bale&key=WEBHOOK_SECRET
 *   bot.php?platform=telegram&key=WEBHOOK_SECRET
 * (set_webhook.php این‌ها را خودکار ثبت می‌کند)
 * ============================================================ */
require_once __DIR__ . '/engine.php';
checkSecret();

$platform = $_GET['platform'] ?? 'bale';
if (!in_array($platform, ['bale', 'telegram'])) exit;

$update = json_decode(file_get_contents('php://input'), true);
if (!$update) exit;

/* ---------- ارسال به بله/تلگرام ---------- */
function api($platform, $method, $data) { return botApi($platform, $method, $data); }

// گزینه‌ها را به دکمه تبدیل می‌کند
function sendReply($platform, $chatId, $text, $opts) {
    $data = ['chat_id' => $chatId, 'text' => $text];
    $values = array_column($opts, 1);

    if (in_array('contact', $values)) {
        // دکمهٔ «ارسال شماره» باید دکمهٔ کیبورد معمولی باشد
        $data['reply_markup'] = ['keyboard' => [[['text' => '📱 ارسال شمارهٔ من', 'request_contact' => true]]],
                                 'resize_keyboard' => true, 'one_time_keyboard' => true];
    } elseif ($opts) {
        // دو دکمه در هر ردیف
        $rows = array_chunk(array_map(fn($o) => ['text' => $o[0], 'callback_data' => 'btn:' . $o[1]], $opts), 2);
        $data['reply_markup'] = ['inline_keyboard' => $rows];
    } else {
        $data['reply_markup'] = ['remove_keyboard' => true];
    }
    api($platform, 'sendMessage', $data);
}

/* ---------- خواندن پیام ورودی ---------- */
$chatId = null; $input = null; $from = [];

if (isset($update['callback_query'])) {
    $cq = $update['callback_query'];
    $chatId = $cq['message']['chat']['id'];
    $input  = $cq['data'];
    $from   = $cq['from'];
    api($platform, 'answerCallbackQuery', ['callback_query_id' => $cq['id']]);

    // دکمه‌های منشی: تأیید یا لغو نوبت
    if (str_starts_with($input, 'adm:') && (string)$chatId === (string)(ADMIN_CHAT[$platform] ?? '')) {
        [, $action, $id] = explode(':', $input);
        if ($action === 'ok') q("UPDATE bookings SET status='ok' WHERE id=? AND status IN ('new','pending')", [(int)$id]);
        else cancelBooking((int)$id);
        $b = booking((int)$id);
        if (!$b) exit;
        $label = $action === 'ok' ? '✅ تأیید شد' : '❌ لغو شد';
        api($platform, 'editMessageText', ['chat_id' => $chatId, 'message_id' => $cq['message']['message_id'],
                                           'text' => "$label\n\n" . bookingText($b)]);
        sendSms($b['phone'], CLINIC_NAME . "\nنوبت شما " . ($action === 'ok' ? 'تأیید شد' : 'لغو شد') .
                "\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']) . "\nکد: {$b['code']}");
        exit;
    }
} elseif (isset($update['message'])) {
    $msg = $update['message'];
    $chatId = $msg['chat']['id'];
    $from = $msg['from'] ?? [];

    if (isset($msg['contact'])) {
        $input = normPhone($msg['contact']['phone_number']) ?? 'شمارهٔ نامعتبر';   // شمارهٔ خارجی → بات دوباره می‌پرسد
    } else {
        $input = $msg['text'] ?? '';
    }
    if ($input === '/myid') { api($platform, 'sendMessage', ['chat_id' => $chatId, 'text' => "chat_id شما: $chatId"]); exit; }
}
if (!$chatId || $input === '') exit;

/* ---------- جواب دادن ---------- */
$res = botHandle($platform, $chatId, $input);
foreach ($res['replies'] as [$text, $opts]) sendReply($platform, $chatId, $text, $opts);

$pname = $platform === 'bale' ? 'بله' : 'تلگرام';
if ($b = $res['booked']) {
    notifyAdmins("📅 نوبت جدید از $pname\n\n" . bookingText($b), $b['id']);
    sendSms($b['phone'], CLINIC_NAME . "\nنوبت شما ثبت شد: {$b['service_name']}\n" . faDate($b['date']) . ' ساعت ' . fa($b['time']) . "\nکد: {$b['code']}");
}
if ($res['human']) {
    $who = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) . (isset($from['username']) ? ' @' . $from['username'] : '');
    notifyAdmins("🙋 درخواست صحبت با منشی از $pname\n$who\nchat_id: $chatId");
}
