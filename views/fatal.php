<?php
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Zrozumiteľná chybová stránka namiesto holej päťstovky.
 * Premenné: $FATAL_TITLE, $FATAL_LEAD, $FATAL_MIGRATIONS (pole), $FATAL_DETAIL
 */
$FATAL_TITLE = $FATAL_TITLE ?? 'Chyba aplikácie';
$FATAL_LEAD  = $FATAL_LEAD  ?? 'Požiadavku sa nepodarilo spracovať.';
$FATAL_MIGRATIONS = $FATAL_MIGRATIONS ?? [];
$FATAL_DETAIL = $FATAL_DETAIL ?? '';
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?php if (function_exists('favicon_tags')) { echo favicon_tags(); } ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($FATAL_TITLE, ENT_QUOTES, 'UTF-8') ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef1f4;font-family:"Segoe UI",Roboto,Arial,sans-serif;color:#1a1a1a;
     display:flex;align-items:flex-start;justify-content:center;min-height:100vh;padding:40px 16px}
.card{max-width:860px;width:100%;background:#fff;border-radius:10px;box-shadow:0 4px 24px rgba(0,0,0,.14);
      overflow:hidden}
.hd{background:#b3261e;color:#fff;padding:18px 26px}
.hd h1{margin:0;font-size:20px;font-weight:700}
.hd .sub{font-size:13px;opacity:.9;margin-top:4px}
.bd{padding:22px 26px}
.bd p{margin:0 0 14px;font-size:14.5px;line-height:1.6}
ol,ul{font-size:14px;line-height:1.7;margin:0 0 14px;padding-left:22px}
code,pre{background:#f2f5f8;border:1px solid #dde3e9;border-radius:4px;font-size:13px}
code{padding:1px 5px}
pre{padding:12px 14px;overflow:auto;margin:0 0 14px;white-space:pre-wrap}
.mig{background:#fff8e6;border:1px solid #e8c97a;border-radius:8px;padding:14px 18px;margin-bottom:16px}
.mig h2{margin:0 0 8px;font-size:15px;color:#7a5a00}
.mig li{font-size:13.5px}
.mig .what{color:#6d747c;font-size:12px}
.ft{background:#f6f8fa;border-top:1px solid #e3e7eb;padding:14px 26px;font-size:12.5px;color:#5c636a}
</style>
</head>
<body>
<div class="card">
  <div class="hd">
    <h1><?= htmlspecialchars($FATAL_TITLE, ENT_QUOTES, 'UTF-8') ?></h1>
    <div class="sub"><?= htmlspecialchars($FATAL_LEAD, ENT_QUOTES, 'UTF-8') ?></div>
  </div>
  <div class="bd">

    <?php if ($FATAL_MIGRATIONS): ?>
      <p><strong>Databáza nie je aktualizovaná na úroveň kódu.</strong>
         Chýba v nej toto:</p>

      <div class="mig">
        <h2>Čo v databáze chýba</h2>
        <ul>
        <?php foreach ($FATAL_MIGRATIONS as $file => $items): ?>
          <li><code><?= htmlspecialchars((string)$file, ENT_QUOTES, 'UTF-8') ?></code>
            <div class="what">chýba: <?= htmlspecialchars(implode(', ', array_slice($items, 0, 6)), ENT_QUOTES, 'UTF-8') ?><?= count($items) > 6 ? ' …' : '' ?></div>
          </li>
        <?php endforeach; ?>
        </ul>
      </div>

      <p>Z príkazového riadka na serveri:</p>
      <pre>mysql -u root -p &lt; install/wms.sql</pre>

      <p>Je to jediný súbor a dorovná všetko naraz – stĺpce, indexy, cudzie
         kľúče aj typy. Nič nemaže a nič neprepisuje, takže sa dá spustiť
         opakovane. Po dokončení stránku obnovte.</p>

      <p style="color:#7a2018"><strong>Pred migráciou si spravte zálohu:</strong>
         <code>php tools/backup.php</code></p>
    <?php else: ?>
      <p>Nastala neočakávaná chyba. Skúste stránku obnoviť.
         Ak sa chyba opakuje, pozrite si chybový záznam PHP na serveri.</p>
      <ul>
        <li>Chybový log servera – zvyčajne <code>/var/log/apache2/error.log</code>
            alebo <code>/var/log/nginx/error.log</code></li>
        <li>Podrobný výpis zapnete v <code>config.php</code>: <code>'debug' =&gt; true</code></li>
        <li>Konzistenciu dát overíte cez <code>php tools/check_integrity.php</code></li>
      </ul>
    <?php endif; ?>

    <?php if ($FATAL_DETAIL !== ''): ?>
      <p style="margin-top:18px"><strong>Podrobnosti (zobrazené, lebo je zapnutý režim ladenia):</strong></p>
      <pre><?= htmlspecialchars($FATAL_DETAIL, ENT_QUOTES, 'UTF-8') ?></pre>
    <?php endif; ?>
  </div>
  <div class="ft">
    <?= htmlspecialchars(function_exists('app_name') ? app_name() : 'RGA WMS', ENT_QUOTES, 'UTF-8') ?>
    · <?= htmlspecialchars(date('d.m.Y H:i'), ENT_QUOTES, 'UTF-8') ?>
  </div>
</div>
</body>
</html>
