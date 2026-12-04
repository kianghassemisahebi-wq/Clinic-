<?php
/* ============================================================
 * index.php — صفحهٔ اصلی سایت روی هاست
 * همان index.html را نمایش می‌دهد، ولی:
 *   ۱) آن را به سرور وصل می‌کند (حالت واقعی به‌جای دمو)
 *   ۲) عنوان، توضیحات و اطلاعات ساختاریافته را برای گوگل اضافه می‌کند
 * ============================================================ */
require_once __DIR__ . '/server/lib.php';

$C = CLINIC;
$html = file_get_contents(__DIR__ . '/index.html');
$title = "{$C['tagline']} {$C['name']}، {$C['city']}";
$desc = $C['description'] ?: $C['heroText'];
$img = $C['photos']['hero'] ? SITE_URL . '/' . ltrim($C['photos']['hero'], '/') : '';

$svc = [];
try { $svc = services(); } catch (Throwable $e) {}

$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$open = array_values(array_filter($days, fn($d, $i) => !in_array($i, $C['hours']['closedDays']), ARRAY_FILTER_USE_BOTH));
$ld = [
    '@context' => 'https://schema.org',
    '@type' => ['MedicalClinic', 'HealthAndBeautyBusiness'],
    'name' => "{$C['tagline']} {$C['name']}",
    'url' => SITE_URL . '/',
    'telephone' => en($C['phone']),
    'description' => $desc,
    'address' => ['@type' => 'PostalAddress', 'streetAddress' => $C['address'], 'addressLocality' => $C['city'], 'addressCountry' => 'IR'],
    'openingHoursSpecification' => [['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $open, 'opens' => $C['hours']['open'], 'closes' => $C['hours']['close']]],
    'medicalSpecialty' => 'Dermatology',
    'hasOfferCatalog' => ['@type' => 'OfferCatalog', 'name' => 'خدمات',
        'itemListElement' => array_map(fn($s) => ['@type' => 'Offer', 'itemOffered' => ['@type' => 'Service', 'name' => $s['name']],
                                                   'price' => (int)$s['price'] * 10, 'priceCurrency' => 'IRR'], $svc)],
];
if ($img) $ld['image'] = $img;
if (!empty($C['geo']['lat'])) $ld['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $C['geo']['lat'], 'longitude' => $C['geo']['lng']];
if (!empty($C['instagram'])) $ld['sameAs'] = ['https://instagram.com/' . $C['instagram']];

$head = '<script>window.AVIN_API=' . json_encode(SITE_URL . '/server/api.php') . ';document.documentElement.classList.add("booting");setTimeout(function(){document.documentElement.classList.remove("booting")},4000)</script>'
      . '<style>html.booting body{opacity:0}body{transition:opacity .3s}</style>' . "\n"
      . '<meta name="description" content="' . h($desc) . '">' . "\n"
      . '<link rel="canonical" href="' . h(SITE_URL . '/') . '">' . "\n"
      . '<meta property="og:type" content="website"><meta property="og:locale" content="fa_IR">' . "\n"
      . '<meta property="og:title" content="' . h($title) . '"><meta property="og:description" content="' . h($desc) . '">' . "\n"
      . '<meta property="og:url" content="' . h(SITE_URL . '/') . '">' . ($img ? '<meta property="og:image" content="' . h($img) . '">' : '') . "\n"
      . '<meta name="theme-color" content="' . h($C['colors']['porcelain']) . '">' . "\n"
      . '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . "\n";

$html = preg_replace('~<title>.*?</title>~s', '<title>' . h($title) . '</title>', $html, 1);
$html = str_replace('</head>', $head . '</head>', $html);
header('Content-Type: text/html; charset=utf-8');
echo $html;
