<?php
/* ============================================================
 * engine.php — «مغز» بات
 * این فایل نمی‌داند پیام از بله آمده یا تلگرام یا پیامک.
 * فقط متن می‌گیرد و جواب‌ها را برمی‌گرداند.
 * هر جواب = [متن، گزینه‌ها]   و هر گزینه = [برچسب، مقدار]
 * ============================================================ */
require_once __DIR__ . '/lib.php';

/* ---------- حافظهٔ گفتگو ---------- */
function loadState($platform, $chatId) {
    $q = db()->prepare('SELECT state FROM bot_sessions WHERE platform=? AND chat_id=?');
    $q->execute([$platform, $chatId]);
    $s = $q->fetchColumn();
    return $s ? json_decode($s, true) : freshState();
}
function saveState($platform, $chatId, $st) {
    db()->prepare('REPLACE INTO bot_sessions (platform, chat_id, state) VALUES (?,?,?)')
        ->execute([$platform, $chatId, json_encode($st, JSON_UNESCAPED_UNICODE)]);
}
function freshState() {
    return ['svc' => null, 'doc' => 'any', 'date' => null, 'time' => null, 'name' => null, 'phone' => null, 'step' => 'menu', 'opts' => []];
}

/* ---------- فهمیدن جملهٔ فارسی ---------- */
function normText($t) {
    $t = en($t);
    $t = str_replace(['ي', 'ك', "\u{200C}"], ['ی', 'ک', ' '], $t);
    return mb_strtolower(trim($t));
}

// مثال: «پنجشنبه ساعت ۵ عصر لیزر با دکتر رضایی» → svc=laser, doc=d2, date=..., time=17:00
function parseMessage($raw) {
    $t = normText($raw);
    $r = [];

    foreach (services() as $s) {
        if ($s['keywords'] && preg_match('/' . $s['keywords'] . '/u', $t)) { $r['svc'] = $s['id']; break; }
    }
    foreach (doctors() as $d) {
        if ($d['keyword'] && mb_strpos($t, $d['keyword']) !== false) { $r['doc'] = $d['id']; break; }
    }

    // روز
    $offset = null;
    if (preg_match('/پس ?فردا/u', $t)) $offset = 2;
    elseif (mb_strpos($t, 'فردا') !== false) $offset = 1;
    elseif (preg_match('/امروز|الان/u', $t)) $offset = 0;
    else {
        // ترتیب مهم است: «پنجشنبه» قبل از «شنبه» چک شود
        $days = ['پنجشنبه' => 4, 'پنج شنبه' => 4, 'چهارشنبه' => 3, 'سه شنبه' => 2, 'سهشنبه' => 2,
                 'دوشنبه' => 1, 'یکشنبه' => 0, 'جمعه' => 5, 'شنبه' => 6];
        foreach ($days as $w => $num) {
            if (mb_strpos($t, $w) !== false) { $offset = ($num - (int)date('w') + 7) % 7; break; }
        }
    }
    if ($offset !== null) $r['date'] = date('Y-m-d', strtotime("+$offset day"));

    // ساعت
    if (preg_match('/(\d{1,2})[:\.](\d{2})/u', $t, $m) ||
        preg_match('/ساعت\s*(\d{1,2})(\s*و\s*نیم)?/u', $t, $m) ||
        preg_match('/(\d{1,2})(\s*و\s*نیم)?\s*(?=عصر|صبح|بعد|شب|ظهر)/u', $t, $m)) {
        $h = (int)$m[1];
        $min = isset($m[2]) ? (str_contains($m[2], 'نیم') ? 30 : (int)$m[2]) : 0;
        if (preg_match('/عصر|بعد ?از ?ظهر|شب/u', $t) && $h < 12) $h += 12;
        elseif ($h <= 8 && !str_contains($t, 'صبح')) $h += 12;   // «ساعت ۵» یعنی ۱۷، ولی «۸ صبح» همان ۸
        if ($min >= 45) { $h++; $min = 0; } elseif ($min >= 15) $min = 30; else $min = 0;
        $r['time'] = sprintf('%02d:%02d', $h, $min);
    }

    if (preg_match('/09\d{9}/', $t, $m)) $r['phone'] = $m[0];
    return $r;
}

/* ---------- ورودی اصلی ---------- */
// $input: متن کاربر یا مقدار دکمه (برای دکمه‌ها با «btn:» شروع می‌شود)
// $knownPhone: در پیامک شمارهٔ فرستنده را از قبل داریم
function botHandle($platform, $chatId, $input, $knownPhone = null) {
    $st = loadState($platform, $chatId);
    if ($knownPhone && !$st['phone']) $st['phone'] = $knownPhone;
    $out = ['replies' => [], 'booked' => null, 'human' => false];

    $say = function ($text, $opts = []) use (&$out, &$st) {
        $out['replies'][] = [$text, $opts];
        $st['opts'] = $opts;
    };

    if (str_starts_with($input, 'btn:')) {
        choose(substr($input, 4), $st, $say, $out, $platform);
    } else {
        userText($input, $st, $say, $out, $platform);
    }

    saveState($platform, $chatId, $st);
    return $out;
}

function menu() {
    return [['📅 رزرو نوبت', 'book'], ['💰 قیمت‌ها', 'price'], ['📍 آدرس و ساعت کاری', 'addr'], ['👩‍💼 صحبت با منشی', 'human']];
}

function userText($v, &$st, $say, &$out, $platform) {
    $t = normText($v);

    // در پیامک: عدد = انتخاب گزینه
    if (preg_match('/^\d{1,2}$/', $t) && isset($st['opts'][(int)$t - 1])) {
        return choose($st['opts'][(int)$t - 1][1], $st, $say, $out, $platform);
    }
    if ($t === '/start' || $t === 'شروع') { $st = freshState(); return $say("سلام! 👋 به " . CLINIC_NAME . " خوش آمدید.\nاز دکمه‌ها استفاده کنید یا بنویسید، مثلاً «فردا ساعت ۵ عصر بوتاکس».", menu()); }

    $p = parseMessage($v);

    if ($st['step'] === 'name' && empty($p['svc']) && empty($p['date']) && empty($p['time'])) {
        if (mb_strlen(trim($v)) < 3) return $say('لطفاً نام و نام خانوادگی کامل را بنویسید 🙏');
        $st['name'] = trim($v);
        return flow($st, $say, $out, $platform);
    }
    if ($st['step'] === 'phone') {
        if ($ph = normPhone($v)) { $st['phone'] = $ph; return flow($st, $say, $out, $platform); }
        return $say('شماره باید ۱۱ رقم و با ۰۹ شروع شود 🙏');
    }
    if (preg_match('/قیمت|هزینه|چقدر|تعرفه/u', $t)) {
        if (!empty($p['svc']) && empty($p['date']) && empty($p['time'])) {
            $s = service($p['svc']);
            return $say("💰 {$s['name']}: شروع از " . money($s['price']) . "\nبرای {$s['name']} نوبت می‌خواهید؟", [['📅 بله، رزرو کن', 'svc:' . $s['id']], ['🏠 منوی اصلی', 'menu']]);
        }
        return choose('price', $st, $say, $out, $platform);
    }
    if (preg_match('/آدرس|کجا|لوکیشن|ساعت کاری/u', $t)) return choose('addr', $st, $say, $out, $platform);
    if (preg_match('/منشی|اپراتور|انسان/u', $t))       return choose('human', $st, $say, $out, $platform);
    if (preg_match('/لغو|کنسل/u', $t))                  return $say('برای لغو، کد پیگیری نوبت را بفرستید یا با ' . CLINIC_PHONE . ' تماس بگیرید.');

    if ($p) { $st = array_merge($st, $p); return flow($st, $say, $out, $platform, true); }
    if (preg_match('/نوبت|رزرو|وقت/u', $t)) return choose('book', $st, $say, $out, $platform);
    if (preg_match('/^(سلام|درود)/u', $t)) return $say('سلام، خوش آمدید 🌸 چه کمکی از دستم برمی‌آید؟', menu());

    $say('متوجه نشدم 🙈 از گزینه‌ها استفاده کنید یا بنویسید مثلاً «شنبه ساعت ۱۱ پاکسازی».', menu());
}

function choose($v, &$st, $say, &$out, $platform) {
    [$k, $a] = array_pad(explode(':', $v, 2), 2, '');
    switch ($v) {
        case 'menu':  $st['step'] = 'menu'; return $say('چه کمکی از دستم برمی‌آید؟', menu());
        case 'book':  return flow($st, $say, $out, $platform);
        case 'price':
            $lines = array_map(fn($s) => "• {$s['name']}: " . money($s['price']), services());
            return $say("💰 تعرفه‌ها (شروع از):\n" . implode("\n", $lines), [['📅 رزرو نوبت', 'book'], ['🏠 منوی اصلی', 'menu']]);
        case 'addr':
            return $say("📍 " . CLINIC_ADDRESS . "\n🕙 شنبه تا پنجشنبه " . fa(WORK_START / 60) . " تا " . fa(WORK_END / 60) . "\n☎️ " . CLINIC_PHONE, [['📅 رزرو نوبت', 'book']]);
        case 'human':
            $out['human'] = true;
            return $say('پیام شما برای منشی ارسال شد ✅ در ساعات کاری جواب می‌دهند.', [['📅 رزرو نوبت', 'book']]);
        case 'confirm': return saveBooking($st, $say, $out, $platform);
        case 'contact': return $say('شماره را تایپ کنید یا دکمهٔ «ارسال شمارهٔ من» را بزنید.', [['📱 ارسال شمارهٔ من', 'contact']]);
        case 'edit':
            $st = array_merge($st, ['svc' => null, 'date' => null, 'time' => null, 'doc' => 'any']);
            return flow($st, $say, $out, $platform);
    }
    if ($k === 'svc')  { $st['svc'] = $a; return flow($st, $say, $out, $platform); }
    if ($k === 'date') { $st['date'] = $a ?: null; $st['time'] = null; return flow($st, $say, $out, $platform); }
    if ($k === 'time') { $st['time'] = $a; return flow($st, $say, $out, $platform); }
}

// قلب بات: هر چیزی که کم است را می‌پرسد
function flow(&$st, $say, &$out, $platform, $fromText = false) {
    if (!$st['svc']) {
        $st['step'] = 'svc';
        return $say($fromText ? 'برای کدام خدمت؟' : 'کدام خدمت را می‌خواهید؟',
                    array_map(fn($s) => [$s['name'], 'svc:' . $s['id']], services()));
    }
    if ($st['date'] && isClosedDay($st['date'])) { $say('آن روز کلینیک تعطیل است 🙏'); $st['date'] = $st['time'] = null; }

    if (!$st['date']) {
        $st['step'] = 'date';
        $opts = [];
        for ($i = 0; count($opts) < 6 && $i < 14; $i++) {
            $d = date('Y-m-d', strtotime("+$i day"));
            if (!isClosedDay($d) && freeSlots($st['doc'], $d)) $opts[] = [($i == 0 ? 'امروز ' : '') . faDate($d), 'date:' . $d];
        }
        return $say(service($st['svc'])['name'] . " ✅\nچه روزی؟", $opts);
    }

    $free = freeSlots($st['doc'], $st['date']);
    $day = faDate($st['date']);
    if (!$free) { $say("متأسفانه $day پر است 😔"); $st['date'] = $st['time'] = null; return flow($st, $say, $out, $platform); }

    if ($st['time'] && !in_array($st['time'], allSlots())) { $say('ساعت ' . fa($st['time']) . ' خارج از ساعت کاری است.'); $st['time'] = null; }

    if ($st['time'] && !in_array($st['time'], $free)) {
        // نزدیک‌ترین ساعت‌های خالی به ساعتی که خواسته
        $want = strtotime($st['time']);
        usort($free, fn($a, $b) => abs(strtotime($a) - $want) <=> abs(strtotime($b) - $want));
        $near = array_slice($free, 0, 4);
        sort($near);
        $t0 = $st['time'];
        $st['time'] = null;
        $st['step'] = 'time';
        return $say("ساعت " . fa($t0) . " $day پر است 😔\nنزدیک‌ترین ساعت‌های خالی:",
                    array_merge(array_map(fn($t) => ['🕐 ' . fa($t), 'time:' . $t], $near), [['📆 روز دیگر', 'date:']]));
    }
    if (!$st['time']) {
        $st['step'] = 'time';
        return $say("$day\nساعت‌های خالی 👇", array_map(fn($t) => [fa($t), 'time:' . $t], array_slice($free, 0, 12)));
    }
    if (!$st['name']) { $st['step'] = 'name'; return $say("عالی! $day ساعت " . fa($st['time']) . "\nنام و نام خانوادگی؟"); }
    if (!$st['phone']) { $st['step'] = 'phone'; return $say('شمارهٔ موبایل برای پیامک تأیید؟', [['📱 ارسال شمارهٔ من', 'contact']]); }

    $st['step'] = 'confirm';
    $doc = $st['doc'] === 'any' ? 'اولین پزشک آزاد' : doctor($st['doc'])['name'];
    $say("📋 خلاصهٔ نوبت:\n👤 {$st['name']}\n💆 " . service($st['svc'])['name'] . "\n👩‍⚕️ $doc\n📅 $day\n🕐 ساعت " . fa($st['time']) .
         "\n📱 " . fa($st['phone']) . "\n\nتأیید می‌کنید؟", [['✅ تأیید و ثبت', 'confirm'], ['✏️ تغییر', 'edit']]);
}

function saveBooking(&$st, $say, &$out, $platform) {
    if ($st['step'] !== 'confirm') return flow($st, $say, $out, $platform);
    $b = createBooking([
        'name' => $st['name'], 'phone' => $st['phone'], 'service_id' => $st['svc'],
        'doctor_id' => $st['doc'], 'date' => $st['date'], 'time' => $st['time'], 'source' => $platform,
    ]);
    if ($b === 'taken') { $st['time'] = null; $say('همین الان یک نفر دیگر این ساعت را گرفت 😅'); return flow($st, $say, $out, $platform); }
    if (is_string($b)) { $st['step'] = 'menu'; return $say($b, menu()); }

    $payLine = '';
    if (DEPOSIT_PERCENT > 0 && ZP_MERCHANT) {
        $payLine = "\n\nبرای قطعی شدن، بیعانه (" . money(payAmount($b, 'deposit')) . ") را پرداخت کنید:\n🔗 " . BASE_URL . "/pay.php?code={$b['code']}&type=deposit";
    }
    $say("✅ نوبت شما ثبت شد!\n\n" . bookingText($b) . $payLine . "\n\nیک روز قبل پیامک یادآوری می‌گیرید 🌸",
         [['🏠 منوی اصلی', 'menu']]);
    $out['booked'] = $b;

    // برای نوبت بعدی، اسم و شماره را نگه می‌داریم
    $st = array_merge(freshState(), ['name' => $st['name'], 'phone' => $st['phone'], 'opts' => $st['opts']]);
}
