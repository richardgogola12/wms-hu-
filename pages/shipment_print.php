<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Baliaci list zásielky (A4 na výšku).
 *
 * Papier, ktorý ide do krabice a podľa ktorého odberateľ kontroluje, čo
 * dostal. Obsah je zoskupený po kartách zo všetkých výdajok zásielky –
 * balič skladá krabice, nie doklady.
 *
 * Ceny tu nie sú: baliaci list ide do krabice a cena do nej nepatrí.
 * Hodnotu zásielky má dodací list a faktúra.
 */
Auth::require('shipment.view');
$cid = Auth::companyId();
$id  = get_int('id');

$ship = Shipments::get($id);
if (!$ship || (int)$ship['company_id'] !== $cid) {
    die('Zásielka nebola nájdená.');
}
Auth::requireWarehouse((int)$ship['warehouse_id']);

$co    = Auth::company();
$items = Shipments::items($id);
$docs  = Shipments::documents($id);
$trk   = Shipments::trackingUrl($ship);

$totalWeight = (float)$ship['weight_kg'] > 0
    ? (float)$ship['weight_kg']
    : (float)$ship['calc_weight_kg'];
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title>Baliaci list <?= h((string)$ship['number']) ?></title>
<style>
@page { size: A4 portrait; margin: 12mm; }
* { box-sizing: border-box }
body { margin:0; font-family:"Segoe UI",Arial,sans-serif; font-size:10pt; color:#111 }
.noprint { margin-bottom:5mm }
.noprint button, .noprint a {
  padding:2mm 5mm; font-size:10pt; border:1px solid #9aa1a8; border-radius:2px;
  background:#fff; color:#111; text-decoration:none; cursor:pointer }
h1 { font-size:17pt; margin:0 0 1mm }
.sub { font-size:10pt; color:#555; margin-bottom:5mm }
.head { display:flex; gap:8mm; margin-bottom:6mm }
.box { flex:1; border:.3mm solid #c8ced4; border-radius:1.5mm; padding:3mm }
.box .cap { font-size:8pt; text-transform:uppercase; letter-spacing:.3px;
            color:#5c636a; margin-bottom:1.5mm }
.box b { font-size:11pt }
table { width:100%; border-collapse:collapse }
th, td { border:.25mm solid #c8ced4; padding:1.6mm 2mm; text-align:left; vertical-align:top }
th { background:#eef1f4; font-size:8.5pt; text-transform:uppercase; letter-spacing:.2px }
td.n, th.n { text-align:right }
tfoot td { font-weight:700; background:#f6f8fa }
.meta { margin-top:5mm; display:flex; gap:8mm; font-size:9pt }
.sign { margin-top:14mm; display:flex; gap:10mm }
.sign div { flex:1; border-top:.3mm solid #111; padding-top:1.5mm; font-size:8.5pt; color:#555 }
.note { margin-top:4mm; font-size:9pt; border-left:1mm solid #c8ced4; padding-left:3mm }
@media screen { body { background:#eceff2; padding:8mm }
  .page { background:#fff; padding:12mm; max-width:210mm; margin:0 auto;
          box-shadow:0 2px 12px rgba(0,0,0,.14) } }
@media print { .noprint { display:none } }
</style>
</head>
<body>
<div class="page">

<div class="noprint">
  <button onclick="window.print()">Vytlačiť</button>
  <a href="<?= url('shipment_view', ['id' => $id]) ?>">Späť na zásielku</a>
</div>

<?= print_brand() ?>
<h1>Baliaci list <?= h((string)$ship['number']) ?></h1>
<div class="sub">
  <?= h(Shipments::statusName((string)$ship['status'])) ?>
  <?php if ($ship['ship_date']): ?>
    · odvoz <?= h(fmt_date($ship['ship_date'])) ?>
  <?php endif; ?>
  <?php if ((int)$ship['package_count'] > 0): ?>
    · <?= (int)$ship['package_count'] ?> <?= h(zaznamy((int)$ship['package_count'])) ?>
  <?php endif; ?>
  <?php if ($totalWeight > 0): ?>
    · <?= fmt_qty($totalWeight) ?> kg
  <?php endif; ?>
</div>

<div class="head">
  <div class="box">
    <div class="cap">Odosielateľ</div>
    <b><?= h((string)($co['name'] ?? '')) ?></b><br>
    <?= h((string)($co['street'] ?? '')) ?><br>
    <?= h((string)($co['zip'] ?? '')) ?> <?= h((string)($co['city'] ?? '')) ?><br>
    sklad <?= h((string)($ship['warehouse_code'] ?? '')) ?>
    <?= h((string)($ship['warehouse_name'] ?? '')) ?>
  </div>
  <div class="box">
    <div class="cap">Príjemca</div>
    <b><?= h((string)($ship['partner_name'] ?? '')) ?></b><br>
    <?= h((string)($ship['partner_street'] ?? '')) ?><br>
    <?= h((string)($ship['partner_zip'] ?? '')) ?>
    <?= h((string)($ship['partner_city'] ?? '')) ?><br>
    <?= h((string)($ship['partner_country'] ?? '')) ?>
    <?php if ((string)($ship['partner_contact'] ?? '') !== ''): ?>
      <br><?= h((string)$ship['partner_contact']) ?>
    <?php endif; ?>
    <?php if ((string)($ship['partner_phone'] ?? '') !== ''): ?>
      · <?= h((string)$ship['partner_phone']) ?>
    <?php endif; ?>
  </div>
</div>

<table>
  <thead><tr>
    <th style="width:10mm">#</th>
    <th style="width:28mm">Kód</th>
    <th>Tovar</th>
    <th style="width:30mm">Šarža</th>
    <th class="n" style="width:24mm">Množstvo</th>
    <th style="width:14mm">MJ</th>
  </tr></thead>
  <tbody>
  <?php if (!$items): ?>
    <tr><td colspan="6" style="text-align:center;padding:8mm;color:#777">
      Zásielka neobsahuje žiadne položky.</td></tr>
  <?php endif; ?>
  <?php $i = 1; $sumQty = 0.0; foreach ($items as $it): $sumQty += (float)$it['quantity']; ?>
    <tr>
      <td><?= $i++ ?></td>
      <td><?= h((string)$it['product_code']) ?></td>
      <td><?= h((string)$it['product_name']) ?></td>
      <td><?= h((string)($it['batches'] ?? '')) ?></td>
      <td class="n"><?= fmt_qty($it['quantity']) ?></td>
      <td><?= h((string)($it['unit_code'] ?? '')) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
  <?php if ($items): ?>
  <tfoot><tr>
    <td colspan="4">SPOLU</td>
    <td class="n"><?= fmt_qty($sumQty) ?></td>
    <td></td>
  </tr></tfoot>
  <?php endif; ?>
</table>

<div class="meta">
  <div>
    <b>Doklady v zásielke:</b>
    <?= $docs
        ? h(implode(', ', array_map(static fn($d) => (string)$d['number'], $docs)))
        : '—' ?>
  </div>
  <?php if ((string)($ship['carrier_name'] ?? '') !== ''): ?>
    <div><b>Prepravca:</b> <?= h((string)$ship['carrier_name']) ?></div>
  <?php endif; ?>
  <?php if ((string)$ship['tracking_no'] !== ''): ?>
    <div><b>Číslo zásielky:</b> <?= h((string)$ship['tracking_no']) ?></div>
  <?php endif; ?>
</div>

<?php if ((string)$ship['note'] !== ''): ?>
  <div class="note"><?= nl2br(h((string)$ship['note'])) ?></div>
<?php endif; ?>

<div class="sign">
  <div>Zabalil</div>
  <div>Prevzal prepravca</div>
  <div>Prevzal príjemca</div>
</div>

</div>
</body>
</html>
