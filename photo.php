<?php
/* photo.php — نمایش عکس پرونده، فقط برای کسی که وارد پنل شده است */
require_once __DIR__ . '/lib.php';
session_name('clinic_admin');
session_start();
if (empty($_SESSION['admin'])) { http_response_code(403); exit; }
$ph = row('SELECT * FROM photos WHERE id=?', [(int)($_GET['id'] ?? 0)]);
$file = $ph ? __DIR__ . '/uploads/' . basename($ph['file']) : '';
if (!$file || !is_file($file)) { http_response_code(404); exit; }
$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
