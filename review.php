<?php
/* ============================================================
 * review.php — صفحهٔ نظرسنجی (لینکش بعد از مراجعه پیامک می‌شود)
 * نظرها اول «منتظر بررسی» هستند؛ مدیر در پنل تصمیم می‌گیرد روی سایت برود یا نه.
 * ============================================================ */
require_once __DIR__ . '/lib.php';
header('X-Frame-Options: DENY');

$r = row('SELECT * FROM reviews WHERE token=?', [(string)($_GET['t'] ?? '')]);
$done = false;
if ($r && $_SERVER['REQUEST_METHOD'] === 'POST' && $r['status'] === 'waiting') {
    $rating = max(1, min(5, (int)($_POST['rating'] ?? 0)));
    $text = mb_substr(trim((string)($_POST['text'] ?? '')), 0, 1000);
    q("UPDATE reviews SET rating=?, text=?, status='pending' WHERE id=?", [$rating, $text, $r['id']]);
    $r = row('SELECT * FROM reviews WHERE id=?', [$r['id']]);
    if ($rating <= 3) notifyAdmins("⚠️ نظر کمتر از ۴ ستاره\n" . str_repeat('★', $rating) . "\n{$r['name']}، {$r['service']}\n📱 " . fa($r['phone']) . "\n«" . ($text ?: 'بدون متن') . "»\nبهتر است با مراجعه‌کننده تماس بگیرید.");
    $done = true;
}
$C = CLINIC;
$google = $C['links']['googleReview'] ?? '';
?><!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>نظر شما، <?= h(CLINIC_NAME) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Markazi+Text:wght@500&family=Vazirmatn:wght@300;400;500&display=swap" rel="stylesheet">
<style>
:root{--pine:<?= h($C['colors']['pine']) ?>;--brass:<?= h($C['colors']['brass']) ?>;--bg:<?= h($C['colors']['porcelain']) ?>}
*{box-sizing:border-box;margin:0;padding:0}body{font-family:Vazirmatn,Tahoma,sans-serif;font-weight:300;background:var(--bg);color:var(--pine);min-height:100vh;display:grid;place-items:center;padding:20px;line-height:1.9}
.card{background:#f7f8f4;border:1px solid #d3d8cf;border-radius:14px;padding:30px 26px;width:min(440px,100%);text-align:center}
h1{font-family:"Markazi Text",serif;font-weight:500;font-size:36px;line-height:1.3;margin-bottom:6px}p{color:#5d6862;font-size:15px}
.stars{display:flex;flex-direction:row-reverse;justify-content:center;gap:6px;margin:22px 0 14px}
.stars input{position:absolute;opacity:0;width:1px;height:1px}.stars label{font-size:42px;color:#d3d8cf;cursor:pointer;line-height:1;transition:color .15s,transform .15s}
.stars label:hover,.stars label:hover~label,.stars input:checked~label{color:var(--brass)}.stars label:hover{transform:scale(1.12)}
.stars input:focus-visible+label{outline:2px solid var(--brass);outline-offset:3px;border-radius:4px}
textarea{width:100%;min-height:100px;font-family:inherit;font-size:15px;padding:10px 12px;border:1px solid #d3d8cf;border-radius:8px;margin:6px 0 16px;color:var(--pine)}
button,.btn{display:inline-block;width:100%;font-family:inherit;font-size:16px;font-weight:500;background:var(--pine);color:#fff;border:none;border-radius:8px;padding:13px;cursor:pointer;text-decoration:none}
.btn-alt{background:transparent;color:var(--pine);border:1px solid var(--pine);margin-top:10px}
</style></head><body><main class="card">
<?php if (!$r): ?>
  <h1>لینک معتبر نیست</h1><p>این لینک منقضی شده یا اشتباه است.</p>
<?php elseif ($done || $r['status'] !== 'waiting'): ?>
  <h1>ممنون از شما</h1>
  <p><?= ($r['rating'] ?? 0) >= 4 ? 'خوشحالیم که راضی بودید.' : 'نظرتان را خواندیم و برای بهتر شدن از آن استفاده می‌کنیم.' ?></p>
  <?php if ($google && ($r['rating'] ?? 0) >= 4): ?>
    <p style="margin-top:14px">اگر دوست دارید، همین نظر را در گوگل هم بنویسید تا دیگران راحت‌تر ما را پیدا کنند:</p>
    <a class="btn btn-alt" href="<?= h($google) ?>">ثبت نظر در گوگل</a>
  <?php endif; ?>
<?php else: ?>
  <h1><?= h($r['name']) ?> عزیز</h1>
  <p>از <?= h($r['service']) ?> در <?= h(CLINIC_NAME) ?> چقدر راضی بودید؟</p>
  <form method="post">
    <div class="stars" role="radiogroup" aria-label="امتیاز">
      <?php for ($i = 5; $i >= 1; $i--): ?>
        <input type="radio" name="rating" id="s<?= $i ?>" value="<?= $i ?>" required><label for="s<?= $i ?>" aria-label="<?= fa($i) ?> ستاره">★</label>
      <?php endfor; ?>
    </div>
    <textarea name="text" placeholder="اگر دوست دارید، چند کلمه دربارهٔ تجربه‌تان بنویسید (اختیاری)"></textarea>
    <button>ثبت نظر</button>
  </form>
<?php endif; ?>
</main></body></html>
