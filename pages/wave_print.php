<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Vytlačená obchôdzka – papier, ktorý si obsluha zoberie do skladu.
 *
 * Zámerne jednoduchá: veľké písmo, lokácia vľavo a políčko na odškrtnutie,
 * aby sa dalo pracovať aj bez terminálu v ruke.
 */
Auth::require('wave.view');
$cid  = Auth::companyId();
$id   = get_int('id');
$wave = Waves::get($id);
if (!$wave || (int)$wave['company_id'] !== $cid) {
    die('Vlna nebola nájdená.');
}
$plan = Waves::plan($id);
$co   = Auth::company();
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title>Obchôdzka <?= h((string)$wave['number']) ?></title>
<style>
@page { size: A4 portrait; margin: 10mm 10mm 12mm; }
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{font-family:"Segoe UI",Arial,sans-serif;font-size:10pt;color:#14181c}
h1{font-size:16pt;margin:0 0 1mm}
.sub{font-size:9pt;color:#5a646e;margin-bottom:3mm}
.head{display:flex;justify-content:space-between;align-items:flex-start;
      border-bottom:2.5pt solid #0d6aa8;padding-bottom:2mm;margin-bottom:3mm}
.meta{text-align:right;font-size:9pt;line-height:1.5}
.meta b{font-size:11pt}
table{width:100%;border-collapse:collapse}
th{background:#e4edf4;border:0.4pt solid #9fb4c6;padding:1.6mm 2mm;
   font-size:8.5pt;text-transform:uppercase;letter-spacing:.3pt;text-align:left}
td{border:0.4pt solid #c3ccd4;padding:2mm;vertical-align:middle}
tr{page-break-inside:avoid}
.step{text-align:center;font-weight:700;width:9mm}
.loc{font-size:13pt;font-weight:700;width:26mm;letter-spacing:.4pt}
.qty{text-align:right;font-size:12pt;font-weight:700;width:20mm}
.unit{width:11mm;font-size:9pt}
.code{width:24mm;font-size:9pt}
.docs{width:34mm;font-size:8pt;color:#5a646e}
.tick{width:11mm;text-align:center}
.tick span{display:inline-block;width:6mm;height:6mm;border:0.8pt solid #46525e}
.miss{color:#b32d20;font-weight:700}
.foot{margin-top:5mm;font-size:8.5pt;color:#5a646e;
      display:flex;justify-content:space-between;border-top:0.4pt solid #c3ccd4;padding-top:2mm}
.sign{margin-top:9mm;display:flex;gap:16mm;font-size:9pt}
.sign div{flex:1;border-top:0.5pt solid #46525e;padding-top:1.5mm}
@media screen{body{background:#eceff2;padding:8mm}
  .page{background:#fff;padding:10mm;max-width:210mm;margin:0 auto;box-shadow:0 2px 12px rgba(0,0,0,.14)}}
@media print{.noprint{display:none}}
</style>
</head>
<body>
<div class="page">
  <div class="noprint" style="margin-bottom:4mm">
    <button onclick="window.print()" style="padding:2mm 5mm;font-size:10pt">Vytlačiť</button>
  </div>

  <div class="head">
    <div>
      <?= print_brand() ?>
      <h1>Obchôdzka <?= h((string)$wave['number']) ?></h1>
      <div class="sub">
        <?= h((string)$co['name']) ?> · sklad <?= h((string)$wave['wh_code']) ?>
        – <?= h((string)$wave['wh_name']) ?><br>
        <?= h(Waves::strategies()[(string)$wave['strategy']] ?? '') ?>
      </div>
    </div>
    <div class="meta">
      <b><?= count($plan) ?></b> krokov<br>
      <?= (int)$wave['doc_count'] ?> výdajok<br>
      Vychystáva: <b><?= h((string)($wave['assigned_name'] ?? '—')) ?></b><br>
      <?= h(fmt_datetime(date('Y-m-d H:i:s'))) ?>
    </div>
  </div>

  <table>
    <thead>
      <tr>
        <th class="step">#</th>
        <th class="loc">Lokácia</th>
        <th class="code">Kód</th>
        <th>Tovar</th>
        <th class="qty">Počet</th>
        <th class="unit">MJ</th>
        <th class="docs">Pre výdajku</th>
        <th class="tick">OK</th>
      </tr>
    </thead>
    <tbody>
    <?php if (!$plan): ?>
      <tr><td colspan="8" style="text-align:center;padding:8mm;color:#858c94">
        Vlna nemá čo vychystávať.</td></tr>
    <?php endif; ?>
    <?php foreach ($plan as $s): ?>
      <tr>
        <td class="step"><?= (int)$s['step'] ?></td>
        <td class="loc">
          <?= (string)$s['location_code'] !== ''
              ? h((string)$s['location_code'])
              : '<span class="miss">NIE JE</span>' ?>
        </td>
        <td class="code"><?= h((string)$s['product_code']) ?></td>
        <td>
          <?= h((string)$s['product_name']) ?>
          <?php if ((string)$s['batch_no'] !== ''): ?>
            <br><span style="font-size:8pt;color:#5a646e">šarža <?= h((string)$s['batch_no']) ?></span>
          <?php endif; ?>
        </td>
        <td class="qty"><?= fmt_qty($s['quantity']) ?></td>
        <td class="unit"><?= h((string)($s['unit_code'] ?? '')) ?></td>
        <td class="docs"><?= h(implode(', ', array_unique((array)$s['docs']))) ?></td>
        <td class="tick"><span></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="sign">
    <div>Vychystal (podpis)</div>
    <div>Skontroloval (podpis)</div>
    <div>Dátum a čas ukončenia</div>
  </div>

  <div class="foot">
    <span><?= h((string)$co['name']) ?> · obchôdzka <?= h((string)$wave['number']) ?></span>
    <span>Odškrtnutý riadok ešte neznamená odpísanú zásobu – tú odpíše až realizácia výdajky.</span>
  </div>
</div>
</body>
</html>
