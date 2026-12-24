<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/* Tá istá tlačová zostava slúži obom typom objednávky – u dodávateľa
   aj od odberateľa. Líšia sa len nadpisom, farbou a tým, čia adresa je
   na doklade; rozloženie a prepočet DPH sú rovnaké. */
$cid    = Auth::companyId();
$id     = get_int('id');
$isSale = ($CURRENT_PAGE ?? '') === 'sales_print'
       || (string)DB::val('SELECT order_type FROM orders WHERE id = :i AND company_id = :c',
                          ['i' => $id, 'c' => $cid], 'PURCHASE') === 'SALES';
Auth::require($isSale ? 'sales.view' : 'order.view');

$ord = DB::one(
    'SELECT o.*, w.code AS wh_code, w.name AS wh_name, w.street AS wh_street, w.city AS wh_city, w.zip AS wh_zip,
            pa.name AS partner_name, pa.street AS partner_street, pa.city AS partner_city,
            pa.zip AS partner_zip, pa.country AS partner_country, pa.ico AS partner_ico,
            pa.dic AS partner_dic, pa.ic_dph AS partner_ic_dph, pa.contact_person AS partner_contact,
            pa.email AS partner_email, pa.phone AS partner_phone,
            us.full_name AS creator
     FROM orders o
     JOIN warehouses w ON w.id = o.warehouse_id
     LEFT JOIN partners pa ON pa.id = o.partner_id
     JOIN users us ON us.id = o.created_by
     WHERE o.id = :i AND o.company_id = :c',
    ['i' => $id, 'c' => $cid]
);
if (!$ord) {
    die('Objednávka nebola nájdená.');
}
$docLabel  = $isSale ? 'Objednávka odberateľa' : 'Objednávka';
$partyLabel = $isSale ? 'Odberateľ' : 'Dodávateľ';
$co = Auth::company();
$items = DB::all(
    'SELECT oi.*, p.code AS product_code, p.name AS product_name, p.ean, u.code AS unit_code
     FROM order_items oi
     JOIN products p ON p.id = oi.product_id
     JOIN units u ON u.id = oi.unit_id
     WHERE oi.order_id = :o ORDER BY oi.line_no, oi.id', ['o' => $id]
);

$vatRecap = [];
$baseTotal = 0.0;
$vatTotal = 0.0;
foreach ($items as $it) {
    $rate = (float)$it['vat_rate'];
    $base = (float)$it['line_total'];
    $vat  = round($base * $rate / 100, 2);
    $k = (string)$rate;
    if (!isset($vatRecap[$k])) {
        $vatRecap[$k] = ['rate' => $rate, 'base' => 0.0, 'vat' => 0.0];
    }
    $vatRecap[$k]['base'] += $base;
    $vatRecap[$k]['vat']  += $vat;
    $baseTotal += $base;
    $vatTotal  += $vat;
}
ksort($vatRecap);
$accent = $isSale ? '#1a6fa8' : '#6a3fa0';
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title><?= h($docLabel) ?> <?= h((string)$ord['number']) ?></title>
<style>
@page { size: A4 portrait; margin: 12mm 11mm 14mm; }
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{font-family:"Segoe UI","Helvetica Neue",Arial,sans-serif;font-size:9.5pt;line-height:1.38;
     color:#1a1a1a;background:#8a8f96;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.sheet{width:210mm;min-height:297mm;margin:10mm auto;padding:12mm 11mm 14mm;background:#fff;
       box-shadow:0 3px 18px rgba(0,0,0,.35);position:relative}
.hd{display:flex;justify-content:space-between;align-items:flex-start;gap:10mm}
.doc-kind{font-size:20pt;font-weight:800;letter-spacing:-.4px;color:<?= $accent ?>;text-transform:uppercase}
.doc-sub{font-size:8pt;color:#6d747c;letter-spacing:2.2px;text-transform:uppercase;margin-top:1mm}
.doc-no{display:inline-block;margin-top:3mm;padding:1.6mm 4mm;border:.5mm solid <?= $accent ?>;
        border-radius:1mm;font-size:14pt;font-weight:800;letter-spacing:.6px}
.hd-right{text-align:right;flex:0 0 78mm}
.co-name{font-size:12pt;font-weight:700}
.co-addr{font-size:8.6pt;color:#3d444b;margin-top:1mm}
.co-ids{font-size:8pt;color:#5c636a;margin-top:1.5mm}
.bc{margin-top:3mm}.bc svg{display:block;margin-left:auto}
.rule{height:1.1mm;background:<?= $accent ?>;margin:4mm 0 0;border-radius:.5mm}
.rule-thin{height:.25mm;background:#c8cdd3;margin:0 0 4mm}
.parties{display:flex;gap:4mm;margin:4mm 0}
.party{flex:1;border:.25mm solid #c8cdd3;border-radius:1.2mm;padding:3mm 3.5mm;background:#fbfcfd}
.party.main{border-color:<?= $accent ?>;border-left-width:1.2mm;background:#fff}
.party h3{margin:0 0 1.5mm;font-size:7.4pt;font-weight:700;letter-spacing:1.4px;
          text-transform:uppercase;color:<?= $accent ?>}
.party .nm{font-size:10.5pt;font-weight:700;line-height:1.25}
.party .ln{font-size:8.8pt;color:#3d444b}
.party .ids{margin-top:1.5mm;font-size:7.8pt;color:#5c636a}
.meta{display:flex;border:.25mm solid #c8cdd3;border-radius:1.2mm;overflow:hidden;margin-bottom:4mm}
.meta .cell{flex:1;padding:2.2mm 3mm;border-right:.25mm solid #dfe3e7;background:#f6f8fa}
.meta .cell:last-child{border-right:none}
.meta .k{font-size:6.9pt;letter-spacing:1.1px;text-transform:uppercase;color:#767d85}
.meta .v{font-size:9.6pt;font-weight:700;margin-top:.4mm}
table.items{width:100%;border-collapse:collapse;margin-top:1mm}
table.items thead th{background:<?= $accent ?>;color:#fff;font-size:7.6pt;font-weight:700;
  letter-spacing:.5px;text-transform:uppercase;padding:2mm;text-align:left;
  border-right:.25mm solid rgba(255,255,255,.28)}
table.items thead th:last-child{border-right:none}
table.items tbody td{padding:1.7mm 2mm;border-bottom:.25mm solid #e3e7eb;font-size:9pt;vertical-align:top}
table.items tbody tr:nth-child(even) td{background:#f7f9fb}
table.items tbody tr{page-break-inside:avoid}
.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.ctr{text-align:center}
.pmeta{font-size:7.4pt;color:#767d85;margin-top:.3mm}
.sums{display:flex;gap:4mm;margin-top:4mm;page-break-inside:avoid}
.recap{flex:1}
.recap table{width:100%;border-collapse:collapse;font-size:8.2pt}
.recap th{background:#eef1f4;text-align:left;padding:1.5mm 2mm;font-size:7pt;letter-spacing:.8px;
          text-transform:uppercase;color:#5c636a;border-bottom:.25mm solid #d5dae0}
.recap td{padding:1.4mm 2mm;border-bottom:.25mm solid #e8ebee}
.totals{flex:0 0 74mm}
.totals .row{display:flex;justify-content:space-between;padding:1.6mm 3mm;font-size:9.2pt}
.totals .row.alt{background:#f2f5f8}
.totals .grand{display:flex;justify-content:space-between;align-items:baseline;background:<?= $accent ?>;
  color:#fff;padding:2.6mm 3mm;border-radius:1.2mm;margin-top:1.5mm}
.totals .grand .lbl{font-size:8pt;letter-spacing:1.2px;text-transform:uppercase;opacity:.92}
.totals .grand .val{font-size:14pt;font-weight:800;font-variant-numeric:tabular-nums}
.note{margin-top:4mm;padding:2.5mm 3mm;border-left:1mm solid #d5dae0;background:#f7f9fb;font-size:8.6pt}
.note b{font-size:7.4pt;letter-spacing:1px;text-transform:uppercase;color:#5c636a;display:block;margin-bottom:.8mm}
.signs{display:flex;gap:8mm;margin-top:16mm}
.signs div{flex:1;text-align:center}
.signs .line{border-top:.4mm solid #4a5158;margin-bottom:1.2mm}
.signs .cap{font-size:7.6pt;color:#5c636a}
.ft{margin-top:8mm;padding-top:2mm;border-top:.25mm solid #d5dae0;display:flex;
    justify-content:space-between;font-size:7.2pt;color:#858c94}
.stamp{position:absolute;top:78mm;left:50%;transform:translateX(-50%) rotate(-16deg);
  border:2.4mm solid #c0392b;color:#c0392b;padding:4mm 12mm;border-radius:2mm;
  font-size:30pt;font-weight:800;letter-spacing:5px;opacity:.2}
.bar{position:sticky;top:0;z-index:10;background:#12557f;color:#fff;padding:7px 14px;
     display:flex;gap:8px;align-items:center;font-size:13px}
.bar b{margin-right:auto}
.bar button,.bar a{background:rgba(255,255,255,.14);color:#fff;border:1px solid rgba(255,255,255,.3);
  padding:5px 12px;border-radius:3px;font-size:12.5px;cursor:pointer;text-decoration:none}
.bar .primary{background:#fff;color:#12557f;font-weight:700}
@media print{body{background:#fff}.sheet{width:auto;min-height:0;margin:0;padding:0;box-shadow:none}
  .bar{display:none}thead{display:table-header-group}}
</style>
</head>
<body>
<div class="bar">
  <b>Objednávka <?= h((string)$ord['number']) ?></b>
  <a href="<?= url('order_view', ['id' => $id]) ?>">Späť</a>
  <button class="primary" onclick="window.print()">Tlačiť</button>
</div>

<div class="sheet">
  <?php if ((string)$ord['status'] === 'CANCELLED'): ?><div class="stamp">ZRUŠENÁ</div><?php endif; ?>

  <div class="hd">
    <div>
      <?= print_brand() ?>
      <div class="doc-kind"><?= h($docLabel) ?></div>
      <div class="doc-sub">u dodávateľa · <?= h(Orders::statusName((string)$ord['status'])) ?></div>
      <div class="doc-no"><?= h((string)$ord['number']) ?></div>
    </div>
    <div class="hd-right">
      <div class="co-name"><?= h((string)($co['name'] ?? '')) ?></div>
      <div class="co-addr"><?= h((string)($co['street'] ?? '')) ?><br>
        <?= h((string)($co['zip'] ?? '')) ?> <?= h((string)($co['city'] ?? '')) ?></div>
      <div class="co-ids">IČO: <b><?= h((string)($co['ico'] ?? '—')) ?></b> ·
        DIČ: <b><?= h((string)($co['dic'] ?? '—')) ?></b>
        <?php if (!empty($co['ic_dph'])): ?><br>IČ DPH: <b><?= h((string)$co['ic_dph']) ?></b><?php endif; ?></div>
      <div class="bc"><?= Barcode::code128Svg((string)$ord['number'], 11.0, 0.30) ?></div>
    </div>
  </div>
  <div class="rule"></div><div class="rule-thin"></div>

  <div class="parties">
    <div class="party main">
      <h3><?= h($partyLabel) ?></h3>
      <?php if ($ord['partner_name']): ?>
        <div class="nm"><?= h((string)$ord['partner_name']) ?></div>
        <div class="ln"><?= h((string)$ord['partner_street']) ?></div>
        <div class="ln"><?= h((string)$ord['partner_zip']) ?> <?= h((string)$ord['partner_city']) ?></div>
        <div class="ids">IČO: <?= h((string)$ord['partner_ico']) ?: '—' ?> ·
          DIČ: <?= h((string)$ord['partner_dic']) ?: '—' ?>
          <?php if ($ord['partner_contact']): ?><br>Kontakt: <?= h((string)$ord['partner_contact']) ?><?php endif; ?>
          <?php if ($ord['partner_email']): ?> · <?= h((string)$ord['partner_email']) ?><?php endif; ?>
        </div>
      <?php else: ?>
        <div class="nm">—</div>
      <?php endif; ?>
    </div>
    <div class="party">
      <h3>Dodať na adresu</h3>
      <div class="nm"><?= h((string)$ord['wh_code']) ?> – <?= h((string)$ord['wh_name']) ?></div>
      <div class="ln"><?= h((string)$ord['wh_street']) ?></div>
      <div class="ln"><?= h((string)$ord['wh_zip']) ?> <?= h((string)$ord['wh_city']) ?></div>
    </div>
  </div>

  <div class="meta">
    <div class="cell"><div class="k">Dátum objednávky</div><div class="v"><?= h(fmt_date($ord['order_date'])) ?></div></div>
    <div class="cell"><div class="k">Požadovaný termín</div>
      <div class="v"><?= $ord['expected_date'] ? h(fmt_date($ord['expected_date'])) : '—' ?></div></div>
    <div class="cell"><div class="k">Referencia</div><div class="v"><?= h((string)$ord['reference']) ?: '—' ?></div></div>
    <div class="cell"><div class="k">Položiek</div><div class="v"><?= (int)$ord['item_count'] ?></div></div>
  </div>

  <table class="items">
    <thead><tr>
      <th style="width:9mm" class="ctr">#</th>
      <th style="width:28mm">Kód</th>
      <th>Názov tovaru</th>
      <th style="width:12mm" class="ctr">MJ</th>
      <th style="width:22mm" class="num">Množstvo</th>
      <th style="width:24mm" class="num">Cena / MJ</th>
      <th style="width:13mm" class="num">DPH</th>
      <th style="width:26mm" class="num">Spolu bez DPH</th>
    </tr></thead>
    <tbody>
    <?php if (!$items): ?>
      <tr><td colspan="8" style="text-align:center;color:#858c94;padding:8mm">Objednávka neobsahuje položky.</td></tr>
    <?php endif; ?>
    <?php foreach ($items as $it): ?>
      <tr>
        <td class="ctr"><?= (int)$it['line_no'] ?></td>
        <td style="font-weight:700"><?= h((string)$it['product_code']) ?></td>
        <td><?= h((string)$it['product_name']) ?>
          <?php $m = [];
          if ($it['ean']) { $m[] = 'EAN ' . $it['ean']; }
          if ($it['note']) { $m[] = $it['note']; }
          if ($m): ?><div class="pmeta"><?= h(implode(' · ', $m)) ?></div><?php endif; ?></td>
        <td class="ctr"><?= h((string)$it['unit_code']) ?></td>
        <td class="num"><strong><?= fmt_qty($it['quantity']) ?></strong></td>
        <td class="num"><?= fmt_money($it['unit_price'], 4) ?></td>
        <td class="num"><?= fmt_money($it['vat_rate'], 0) ?> %</td>
        <td class="num"><strong><?= fmt_money($it['line_total']) ?></strong></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="sums">
    <div class="recap">
      <table>
        <thead><tr><th>Rekapitulácia DPH</th><th class="num">Základ</th>
          <th class="num">DPH</th><th class="num">Celkom</th></tr></thead>
        <tbody>
        <?php foreach ($vatRecap as $v): ?>
          <tr><td>sadzba <?= fmt_money($v['rate'], 0) ?> %</td>
            <td class="num"><?= fmt_money($v['base']) ?></td>
            <td class="num"><?= fmt_money($v['vat']) ?></td>
            <td class="num"><?= fmt_money($v['base'] + $v['vat']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$vatRecap): ?><tr><td colspan="4">—</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <div class="totals">
      <div class="row"><span>Základ bez DPH</span><span class="num"><?= fmt_money($baseTotal) ?></span></div>
      <div class="row alt"><span>DPH celkom</span><span class="num"><?= fmt_money($vatTotal) ?></span></div>
      <div class="grand"><span class="lbl">Celkom s DPH</span>
        <span class="val"><?= fmt_money($baseTotal + $vatTotal) ?> <?= h((string)($co['currency'] ?? 'EUR')) ?></span></div>
    </div>
  </div>

  <?php if ($ord['note']): ?>
    <div class="note"><b>Poznámka</b><?= nl2br(h((string)$ord['note'])) ?></div>
  <?php endif; ?>

  <div class="signs">
    <div><div class="line"></div><div class="cap">Objednal</div>
      <div style="font-size:8.4pt;font-weight:600"><?= h((string)$ord['creator']) ?></div></div>
    <div><div class="line"></div><div class="cap">Schválil</div><div style="height:4mm"></div></div>
  </div>

  <div class="ft">
    <span><?= h((string)($co['name'] ?? '')) ?> · Objednávka <?= h((string)$ord['number']) ?></span>
    <span>Vytlačené <?= h(date('d.m.Y H:i')) ?> · <?= h(app_name()) ?></span>
  </div>
</div>
</body>
</html>
