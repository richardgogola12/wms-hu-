<?php
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Layout terminálu – hlavička obrazovky.
 * Premenné:
 *   $SC_TITLE  – názov obrazovky (v strede)
 *   $SC_INFO   – riadky pod názvom (pole reťazcov), napr. číslo dokladu a partner
 *   $SC_PAGER  – true = zobrazí lištu s listovaním nad tabuľkou
 *   $SC_PREV / $SC_NEXT – URL pre << a >>
 *   $SC_COUNT  – text ako "1/1 (50)"
 *   $SC_FILTER – URL tlačidla filtra vpravo
 */
$SC_TITLE  = $SC_TITLE  ?? 'Terminál';
$SC_INFO   = $SC_INFO   ?? [];
$SC_PAGER  = $SC_PAGER  ?? false;
$SC_PREV   = $SC_PREV   ?? null;
$SC_NEXT   = $SC_NEXT   ?? null;
$SC_COUNT  = $SC_COUNT  ?? '';
$SC_FILTER = $SC_FILTER ?? null;
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('../') ?>
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#f1f3f4">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<title><?= h($SC_TITLE) ?></title>
<link href="<?= scan_asset('scan.css') ?>" rel="stylesheet">
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<meta name="apple-mobile-web-app-title" content="Terminál">
</head>
<body class="<?= Scanners::isApp() ? 'sc-app' : '' ?>">

<div class="sc-net" id="scNet" hidden></div>

<header class="sc-head">
  <?php if ($SC_PAGER): ?>
    <div class="sc-pager">
      <?php if ($SC_PREV !== null): ?>
        <a class="sc-pg" href="<?= h($SC_PREV) ?>" aria-label="Predchádzajúce">&laquo;</a>
      <?php else: ?>
        <span class="sc-pg off">&laquo;</span>
      <?php endif; ?>
      <div class="sc-pgmid">
        <div class="t"><?= h($SC_TITLE) ?></div>
        <?php if ($SC_COUNT !== ''): ?><div class="c"><?= h($SC_COUNT) ?></div><?php endif; ?>
      </div>
      <?php if ($SC_FILTER !== null): ?>
        <a class="sc-pg act" href="<?= h($SC_FILTER) ?>" aria-label="Filter">F</a>
      <?php endif; ?>
      <?php if ($SC_NEXT !== null): ?>
        <a class="sc-pg" href="<?= h($SC_NEXT) ?>" aria-label="Ďalšie">&raquo;</a>
      <?php else: ?>
        <span class="sc-pg off">&raquo;</span>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="t"><?= h($SC_TITLE) ?></div>
    <?php foreach ($SC_INFO as $i => $line): ?>
      <div class="<?= $i === 0 ? 'i' : 's' ?>"><?= $line ?></div>
    <?php endforeach; ?>
  <?php endif; ?>
</header>

<main class="sc-main">
<?php
/* Chybu skladník v hale prehliadne, keď je to len úzky prúžok hore.
   Preto ju terminál – rovnako ako SD Client – ukáže cez celú obrazovku
   a nepustí ďalej, kým ju nepotvrdí. Ostatné hlásenia zostávajú prúžkom. */
$SC_ERR = [];
foreach (flash_take() as $f):
    $cls = ['success' => 'ok', 'danger' => 'err', 'warning' => 'warn', 'info' => 'info'][$f['type']] ?? 'info';
    if ($cls === 'err') {
        $SC_ERR[] = $f['msg'];
        continue;
    } ?>
  <div class="sc-flash sc-<?= $cls ?>" data-flash="<?= $cls ?>"><?= $f['msg'] ?></div>
<?php endforeach; ?>
<?php if ($SC_ERR): ?>
  <div class="sc-dlg" id="scErr" role="alertdialog" aria-modal="true" aria-labelledby="scErrT">
    <div class="box">
      <div class="hd"><span id="scErrT">Chyba</span><?= scan_icon('warn') ?></div>
      <div class="msg"><?php foreach ($SC_ERR as $m) {
          echo '<p>' . $m . '</p>';
      } ?></div>
      <div class="btns">
        <button type="button" class="sc-btn green" data-dlg-close autofocus>
          <?= scan_icon('ok') ?>OK</button>
      </div>
    </div>
  </div>
<?php endif; ?>
