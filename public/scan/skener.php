<?php
declare(strict_types=1);
/* Webový skener – kostra stránky; obsah kreslí assets/skener.js. */
if (!function_exists('app_version')) {
    require __DIR__ . '/_boot.php';
}
$v = rawurlencode(app_version());
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#16324F">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="robots" content="noindex, nofollow">
<title><?= h(app_name()) ?> Skener</title>
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="assets/icon-192.png">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<link rel="stylesheet" href="assets/skener.css?v=<?= $v ?>">
</head>
<body>
<div id="app"></div>
<noscript><p style="padding:20px;font:18px sans-serif">Skener potrebuje zapnutý JavaScript.</p></noscript>
<script src="assets/skener.js?v=<?= $v ?>"></script>
</body>
</html>
