<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$id  = get_int('id');

$doc = DB::one(
    'SELECT d.*, w.code AS wh_code, w.name AS wh_name, w.street AS wh_street, w.city AS wh_city, w.zip AS wh_zip,
            tw.code AS target_wh_code, tw.name AS target_wh_name,
            pa.code AS partner_code, pa.name AS partner_name, pa.street AS partner_street,
            pa.city AS partner_city, pa.zip AS partner_zip, pa.country AS partner_country,
            pa.ico AS partner_ico, pa.dic AS partner_dic, pa.ic_dph AS partner_ic_dph,
            pa.contact_person AS partner_contact, pa.phone AS partner_phone,
            uc.full_name AS creator, up.full_name AS poster
     FROM documents d
     JOIN warehouses w ON w.id = d.warehouse_id
     LEFT JOIN warehouses tw ON tw.id = d.target_warehouse_id
     LEFT JOIN partners pa ON pa.id = d.partner_id
     JOIN users uc ON uc.id = d.created_by
     LEFT JOIN users up ON up.id = d.posted_by
     WHERE d.id = :id AND d.company_id = :c',
    ['id' => $id, 'c' => $cid]
);
if (!$doc || !Auth::canDoc((string)$doc['doc_type'], 'view')) {
    die('Doklad nebol nájdený alebo naň nemáte právo.');
}
Auth::requireWarehouse((int)$doc['warehouse_id']);


$co    = Auth::company();
$items = DB::all(
    'SELECT di.*, p.code AS product_code, p.name AS product_name, p.ean AS product_ean,
            u.code AS unit_code, l.code AS loc_code
     FROM document_items di
     JOIN products p ON p.id = di.product_id
     JOIN units u ON u.id = di.unit_id
     LEFT JOIN locations l ON l.id = di.location_id
     WHERE di.document_id = :d ORDER BY di.line_no, di.id',
    ['d' => $id]
);

/* rekapitulácia DPH podľa sadzieb */
$vatRecap  = [];
$baseTotal = 0.0;
$vatTotal  = 0.0;
foreach ($items as $it) {
    $rate = (float)$it['vat_rate'];
    $base = (float)$it['line_total'];
    $vat  = round($base * $rate / 100, 2);
    $key  = (string)$rate;
    if (!isset($vatRecap[$key])) {
        $vatRecap[$key] = ['rate' => $rate, 'base' => 0.0, 'vat' => 0.0];
    }
    $vatRecap[$key]['base'] += $base;
    $vatRecap[$key]['vat']  += $vat;
    $baseTotal += $base;
    $vatTotal  += $vat;
}
ksort($vatRecap);

$type     = (string)$doc['doc_type'];
$copies   = get_int('copies', 1) > 1 ? ['Originál', 'Kópia'] : ['Originál'];
/* dodací list pre vodiča a príjemcu – bez nákupných cien */
$showPrices = get_str('prices') !== '0';
$currency = (string)($co['currency'] ?? 'EUR');
$accent   = ['PR' => '#1f7a34', 'VY' => '#b3261e', 'PP' => '#12557f',
             'IP' => '#1f7a34', 'IM' => '#b3261e'][$type] ?? '#12557f';

$partnerLabel = match ($type) {
    'PR', 'VD' => 'Dodávateľ',
    'VY', 'VO' => 'Odberateľ',
    default    => 'Partner',
};
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title><?= h(doc_type_name($type)) ?> <?= h((string)$doc['number']) ?></title>
<style>
/* =====================================================================
   TLAČOVÁ ZOSTAVA DOKLADU – A4
   ===================================================================== */
@page { size: A4 portrait; margin: 12mm 11mm 14mm; }

*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{
  font-family:"Segoe UI","Helvetica Neue",Arial,sans-serif;
  font-size:9.5pt;line-height:1.38;color:#1a1a1a;background:#8a8f96;
  -webkit-print-color-adjust:exact;print-color-adjust:exact;
}
.sheet{
  width:210mm;min-height:297mm;margin:10mm auto;padding:12mm 11mm 14mm;
  background:#fff;box-shadow:0 3px 18px rgba(0,0,0,.35);position:relative;
}

/* ------------------------- hlavička ------------------------- */
.hd{display:flex;justify-content:space-between;align-items:flex-start;gap:10mm}
.hd-left{flex:1;min-width:0}
.doc-kind{
  font-size:20pt;font-weight:800;letter-spacing:-.4px;line-height:1.05;
  color:<?= $accent ?>;text-transform:uppercase;
}
.doc-sub{font-size:8pt;color:#6d747c;letter-spacing:2.2px;text-transform:uppercase;margin-top:1mm}
.doc-no{
  display:inline-block;margin-top:3mm;padding:1.6mm 4mm;
  border:.5mm solid <?= $accent ?>;border-radius:1mm;
  font-size:14pt;font-weight:800;letter-spacing:.6px;color:#111;
}
.hd-right{text-align:right;flex:0 0 78mm}
.co-name{font-size:12pt;font-weight:700;line-height:1.2}
.co-addr{font-size:8.6pt;color:#3d444b;margin-top:1mm}
.co-ids{font-size:8pt;color:#5c636a;margin-top:1.5mm}
.co-ids b{color:#1a1a1a}
.bc{margin-top:3mm}
.bc svg{display:block;margin-left:auto}

.rule{height:1.1mm;background:<?= $accent ?>;margin:4mm 0 0;border-radius:.5mm}
.rule-thin{height:.25mm;background:#c8cdd3;margin:0 0 4mm}

/* ------------------------- adresné bloky ------------------------- */
.parties{display:flex;gap:4mm;margin:4mm 0}
.party{flex:1;border:.25mm solid #c8cdd3;border-radius:1.2mm;padding:3mm 3.5mm;background:#fbfcfd}
.party.main{border-color:<?= $accent ?>;border-left-width:1.2mm;background:#fff}
.party h3{
  margin:0 0 1.5mm;font-size:7.4pt;font-weight:700;letter-spacing:1.4px;
  text-transform:uppercase;color:<?= $accent ?>;
}
.party .nm{font-size:10.5pt;font-weight:700;line-height:1.25}
.party .ln{font-size:8.8pt;color:#3d444b}
.party .ids{margin-top:1.5mm;font-size:7.8pt;color:#5c636a}
.dash{color:#a5abb2}

/* ------------------------- pás údajov ------------------------- */
.meta{display:flex;border:.25mm solid #c8cdd3;border-radius:1.2mm;overflow:hidden;margin-bottom:4mm}
.meta .cell{flex:1;padding:2.2mm 3mm;border-right:.25mm solid #dfe3e7;background:#f6f8fa}
.meta .cell:last-child{border-right:none}
.meta .k{font-size:6.9pt;letter-spacing:1.1px;text-transform:uppercase;color:#767d85}
.meta .v{font-size:9.6pt;font-weight:700;margin-top:.4mm}

/* ------------------------- tabuľka položiek ------------------------- */
table.items{width:100%;border-collapse:collapse;margin-top:1mm}
table.items thead th{
  background:<?= $accent ?>;color:#fff;font-size:7.6pt;font-weight:700;
  letter-spacing:.5px;text-transform:uppercase;padding:2mm;text-align:left;
  border-right:.25mm solid rgba(255,255,255,.28);
}
table.items thead th:last-child{border-right:none}
table.items tbody td{padding:1.7mm 2mm;border-bottom:.25mm solid #e3e7eb;font-size:9pt;vertical-align:top}
table.items tbody tr:nth-child(even) td{background:#f7f9fb}
table.items tbody tr{page-break-inside:avoid}
.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.ctr{text-align:center}
.pcode{font-weight:700;white-space:nowrap}
.pname{line-height:1.25}
.pmeta{font-size:7.4pt;color:#767d85;margin-top:.3mm}

/* ------------------------- súčty ------------------------- */
.sums{display:flex;gap:4mm;margin-top:4mm;page-break-inside:avoid}
.recap{flex:1}
.recap table{width:100%;border-collapse:collapse;font-size:8.2pt}
.recap th{
  background:#eef1f4;text-align:left;padding:1.5mm 2mm;font-size:7pt;
  letter-spacing:.8px;text-transform:uppercase;color:#5c636a;border-bottom:.25mm solid #d5dae0;
}
.recap td{padding:1.4mm 2mm;border-bottom:.25mm solid #e8ebee}
.totals{flex:0 0 74mm}
.totals .row{display:flex;justify-content:space-between;padding:1.6mm 3mm;font-size:9.2pt}
.totals .row.alt{background:#f2f5f8}
.totals .grand{
  display:flex;justify-content:space-between;align-items:baseline;
  background:<?= $accent ?>;color:#fff;padding:2.6mm 3mm;border-radius:1.2mm;margin-top:1.5mm;
}
.totals .grand .lbl{font-size:8pt;letter-spacing:1.2px;text-transform:uppercase;opacity:.92}
.totals .grand .val{font-size:14pt;font-weight:800;font-variant-numeric:tabular-nums}

/* ------------------------- poznámka, podpisy ------------------------- */
.note{
  margin-top:4mm;padding:2.5mm 3mm;border-left:1mm solid #d5dae0;background:#f7f9fb;
  font-size:8.6pt;page-break-inside:avoid;
}
.note b{font-size:7.4pt;letter-spacing:1px;text-transform:uppercase;color:#5c636a;display:block;margin-bottom:.8mm}
.signs{display:flex;gap:8mm;margin-top:14mm;page-break-inside:avoid}
.signs div{flex:1;text-align:center}
.signs .line{border-top:.4mm solid #4a5158;margin-bottom:1.2mm}
.signs .cap{font-size:7.6pt;color:#5c636a;letter-spacing:.6px}
.signs .who{font-size:8.4pt;font-weight:600;margin-top:.6mm}

/* ------------------------- päta ------------------------- */
.ft{
  margin-top:8mm;padding-top:2mm;border-top:.25mm solid #d5dae0;
  display:flex;justify-content:space-between;font-size:7.2pt;color:#858c94;
}

/* ------------------------- pečiatka storno ------------------------- */
.stamp{
  position:absolute;top:78mm;left:50%;transform:translateX(-50%) rotate(-16deg);
  border:2.4mm solid #c0392b;color:#c0392b;padding:4mm 14mm;border-radius:2mm;
  font-size:34pt;font-weight:800;letter-spacing:6px;opacity:.22;pointer-events:none;
}
.copy-tag{
  position:absolute;top:12mm;right:11mm;font-size:7pt;letter-spacing:2px;
  text-transform:uppercase;color:#9aa1a8;
}

/* ------------------------- ovládanie (mimo tlače) ------------------------- */
.bar{
  position:sticky;top:0;z-index:10;background:#12557f;color:#fff;
  padding:7px 14px;display:flex;gap:8px;align-items:center;
  font-size:13px;box-shadow:0 2px 8px rgba(0,0,0,.3);
}
.bar b{margin-right:auto}
.bar button,.bar a{
  background:rgba(255,255,255,.14);color:#fff;border:1px solid rgba(255,255,255,.3);
  padding:5px 12px;border-radius:3px;font-size:12.5px;cursor:pointer;text-decoration:none;
}
.bar .primary{background:#fff;color:#12557f;font-weight:700;border-color:#fff}

@media print{
  body{background:#fff}
  .sheet{width:auto;min-height:0;margin:0;padding:0;box-shadow:none}
  .sheet + .sheet{page-break-before:always}
  .bar{display:none}
  thead{display:table-header-group}
}
</style>
</head>
<body>

<div class="bar">
  <b><?= h(doc_type_name($type)) ?> <?= h((string)$doc['number']) ?></b>
  <a href="<?= url('document_print', ['id' => $id, 'copies' => count($copies) > 1 ? 1 : 2, 'prices' => $showPrices ? 1 : 0]) ?>">
    <?= count($copies) > 1 ? 'Len originál' : 'Originál + kópia' ?></a>
  <a href="<?= url('document_print', ['id' => $id, 'copies' => count($copies), 'prices' => $showPrices ? 0 : 1]) ?>">
    <?= $showPrices ? 'Bez cien (dodací list)' : 'S cenami' ?></a>
  <a href="<?= url('document_view', ['id' => $id]) ?>">Späť na doklad</a>
  <button class="primary" onclick="window.print()">Tlačiť</button>
</div>

<?php foreach ($copies as $copyLabel): ?>
<div class="sheet">
  <?php if ($doc['status'] === 'CANCELLED'): ?><div class="stamp">STORNO</div><?php endif; ?>
  <?php if (count($copies) > 1): ?><div class="copy-tag"><?= h($copyLabel) ?></div><?php endif; ?>

  <!-- ============ HLAVIČKA ============ -->
  <div class="hd">
    <div class="hd-left">
      <?= print_brand() ?>
      <div class="doc-kind"><?= h(doc_type_name($type)) ?></div>
      <div class="doc-sub"><?= $showPrices ? 'skladový doklad' : 'dodací list' ?> · <?= h(status_name((string)$doc['status'])) ?></div>
      <div class="doc-no"><?= h((string)$doc['number']) ?></div>
    </div>
    <div class="hd-right">
      <div class="co-name"><?= h((string)($co['name'] ?? '')) ?></div>
      <div class="co-addr">
        <?= h((string)($co['street'] ?? '')) ?><br>
        <?= h((string)($co['zip'] ?? '')) ?> <?= h((string)($co['city'] ?? '')) ?><?= $co['country'] ? ', ' . h((string)$co['country']) : '' ?>
      </div>
      <div class="co-ids">
        IČO: <b><?= h((string)($co['ico'] ?? '—')) ?></b> &nbsp;·&nbsp; DIČ: <b><?= h((string)($co['dic'] ?? '—')) ?></b>
        <?php if (!empty($co['ic_dph'])): ?><br>IČ DPH: <b><?= h((string)$co['ic_dph']) ?></b><?php endif; ?>
      </div>
      <div class="bc"><?= Barcode::code128Svg((string)$doc['number'], 11.0, 0.30) ?></div>
    </div>
  </div>
  <div class="rule"></div>
  <div class="rule-thin"></div>

  <!-- ============ ADRESNÉ BLOKY ============ -->
  <div class="parties">
    <div class="party main">
      <h3><?= h($partnerLabel) ?></h3>
      <?php if ($doc['partner_name']): ?>
        <div class="nm"><?= h((string)$doc['partner_name']) ?></div>
        <div class="ln"><?= h((string)$doc['partner_street']) ?></div>
        <div class="ln"><?= h((string)$doc['partner_zip']) ?> <?= h((string)$doc['partner_city']) ?><?= $doc['partner_country'] ? ', ' . h((string)$doc['partner_country']) : '' ?></div>
        <div class="ids">
          IČO: <?= h((string)$doc['partner_ico']) ?: '—' ?> · DIČ: <?= h((string)$doc['partner_dic']) ?: '—' ?>
          <?php if ($doc['partner_ic_dph']): ?> · IČ DPH: <?= h((string)$doc['partner_ic_dph']) ?><?php endif; ?>
          <?php if ($doc['partner_contact']): ?><br>Kontakt: <?= h((string)$doc['partner_contact']) ?><?= $doc['partner_phone'] ? ', ' . h((string)$doc['partner_phone']) : '' ?><?php endif; ?>
        </div>
      <?php else: ?>
        <div class="nm dash">—</div>
        <div class="ids">bez uvedeného partnera</div>
      <?php endif; ?>
    </div>

    <div class="party">
      <h3><?= $type === 'PP' ? 'Presun medzi skladmi' : 'Sklad' ?></h3>
      <div class="nm"><?= h((string)$doc['wh_code']) ?> – <?= h((string)$doc['wh_name']) ?></div>
      <?php if ($doc['wh_street'] || $doc['wh_city']): ?>
        <div class="ln"><?= h((string)$doc['wh_street']) ?></div>
        <div class="ln"><?= h((string)$doc['wh_zip']) ?> <?= h((string)$doc['wh_city']) ?></div>
      <?php endif; ?>
      <?php if ($doc['target_wh_code']): ?>
        <div class="ids" style="margin-top:2mm">
          <span style="font-size:7.4pt;letter-spacing:1px;text-transform:uppercase;color:#767d85">Cieľový sklad</span><br>
          <span style="font-size:9.6pt;font-weight:700;color:#1a1a1a">
            &#8594; <?= h((string)$doc['target_wh_code']) ?> – <?= h((string)$doc['target_wh_name']) ?></span>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ============ PÁS ÚDAJOV ============ -->
  <div class="meta">
    <div class="cell"><div class="k">Dátum dokladu</div><div class="v"><?= h(fmt_date($doc['doc_date'])) ?></div></div>
    <div class="cell"><div class="k">Externé číslo</div><div class="v"><?= h((string)$doc['external_number']) ?: '—' ?></div></div>
    <div class="cell"><div class="k">Referencia</div><div class="v"><?= h((string)$doc['reference']) ?: '—' ?></div></div>
    <div class="cell"><div class="k">Počet položiek</div><div class="v"><?= (int)$doc['item_count'] ?></div></div>
    <?php if ($doc['posted_at']): ?>
      <div class="cell"><div class="k">Realizované</div><div class="v"><?= h(fmt_date($doc['posted_at'])) ?></div></div>
    <?php endif; ?>
  </div>

  <!-- ============ POLOŽKY ============ -->
  <table class="items">
    <thead>
      <tr>
        <th style="width:9mm" class="ctr">#</th>
        <th style="width:26mm">Kód</th>
        <th>Názov tovaru</th>
        <th style="width:17mm">Lokácia</th>
        <th style="width:11mm" class="ctr">MJ</th>
        <th style="width:21mm" class="num">Množstvo</th>
        <?php if ($showPrices): ?>
          <th style="width:23mm" class="num">Cena / MJ</th>
          <th style="width:12mm" class="num">DPH</th>
          <th style="width:25mm" class="num">Spolu bez DPH</th>
        <?php else: ?>
          <th style="width:40mm">Prevzal / poznámka</th>
        <?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php if (!$items): ?>
      <tr><td colspan="<?= $showPrices ? 9 : 7 ?>" style="text-align:center;color:#858c94;padding:8mm">Doklad neobsahuje položky.</td></tr>
    <?php endif; ?>
    <?php foreach ($items as $it): ?>
      <tr>
        <td class="ctr"><?= (int)$it['line_no'] ?></td>
        <td class="pcode"><?= h((string)$it['product_code']) ?></td>
        <td>
          <div class="pname"><?= h((string)$it['product_name']) ?></div>
          <?php
          $meta = [];
          if ($it['product_ean']) { $meta[] = 'EAN ' . $it['product_ean']; }
          if ($it['batch_no'])    { $meta[] = 'šarža ' . $it['batch_no']; }
          if ($it['expiry_date']) { $meta[] = 'exp. ' . fmt_date((string)$it['expiry_date']); }
          if ($it['serial_no'])   { $meta[] = 'v. č. ' . $it['serial_no']; }
          if ($it['note'])        { $meta[] = $it['note']; }
          if ($meta): ?><div class="pmeta"><?= h(implode(' · ', $meta)) ?></div><?php endif; ?>
        </td>
        <td><?= $it['loc_code'] ? h((string)$it['loc_code']) : '<span class="dash">—</span>' ?></td>
        <td class="ctr"><?= h((string)$it['unit_code']) ?></td>
        <td class="num"><strong><?= fmt_qty($it['quantity']) ?></strong></td>
        <?php if ($showPrices): ?>
          <td class="num"><?= fmt_money($it['unit_price'], 4) ?></td>
          <td class="num"><?= fmt_money($it['vat_rate'], 0) ?> %</td>
          <td class="num"><strong><?= fmt_money($it['line_total']) ?></strong></td>
        <?php else: ?>
          <td style="border-bottom:.25mm solid #b9c0c7"></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <!-- ============ SÚČTY ============ -->
  <?php if ($showPrices): ?>
  <div class="sums">
    <div class="recap">
      <table>
        <thead><tr>
          <th>Rekapitulácia DPH</th><th class="num">Základ</th><th class="num">DPH</th><th class="num">Celkom</th>
        </tr></thead>
        <tbody>
        <?php foreach ($vatRecap as $v): ?>
          <tr>
            <td>sadzba <?= fmt_money($v['rate'], 0) ?> %</td>
            <td class="num"><?= fmt_money($v['base']) ?></td>
            <td class="num"><?= fmt_money($v['vat']) ?></td>
            <td class="num"><?= fmt_money($v['base'] + $v['vat']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$vatRecap): ?><tr><td colspan="4" class="dash">—</td></tr><?php endif; ?>
        </tbody>
      </table>
      <div style="margin-top:2.5mm;font-size:7.6pt;color:#767d85">
        Celkové množstvo na doklade: <strong style="color:#1a1a1a"><?= fmt_qty($doc['total_quantity']) ?></strong> MJ
        &nbsp;·&nbsp; mena: <strong style="color:#1a1a1a"><?= h($currency) ?></strong>
      </div>
    </div>

    <div class="totals">
      <div class="row"><span>Základ bez DPH</span><span class="num"><?= fmt_money($baseTotal) ?></span></div>
      <div class="row alt"><span>DPH celkom</span><span class="num"><?= fmt_money($vatTotal) ?></span></div>
      <div class="grand">
        <span class="lbl">Celkom s DPH</span>
        <span class="val"><?= fmt_money($baseTotal + $vatTotal) ?> <?= h($currency) ?></span>
      </div>
    </div>
  </div>

  <?php endif; ?>
  <?php if (!$showPrices): ?>
    <div style="margin-top:4mm;font-size:8.6pt;color:#5c636a">
      Celkové množstvo na doklade: <strong style="color:#1a1a1a"><?= fmt_qty($doc['total_quantity']) ?></strong> MJ
      &nbsp;·&nbsp; počet položiek: <strong style="color:#1a1a1a"><?= (int)$doc['item_count'] ?></strong>
    </div>
  <?php endif; ?>

  <?php if ($doc['note']): ?>
    <div class="note"><b>Poznámka</b><?= nl2br(h((string)$doc['note'])) ?></div>
  <?php endif; ?>

  <!-- ============ PODPISY ============ -->
  <div class="signs">
    <div>
      <div class="line"></div>
      <div class="cap">Vystavil</div>
      <div class="who"><?= h((string)$doc['creator']) ?></div>
    </div>
    <div>
      <div class="line"></div>
      <div class="cap"><?= doc_type_dir($type) === 'in' ? 'Odovzdal' : 'Vydal zo skladu' ?></div>
      <div class="who">&nbsp;</div>
    </div>
    <div>
      <div class="line"></div>
      <div class="cap"><?= doc_type_dir($type) === 'in' ? 'Prevzal na sklad' : 'Prevzal' ?></div>
      <div class="who"><?= h((string)($doc['poster'] ?? '')) ?>&nbsp;</div>
    </div>
  </div>

  <div class="ft">
    <span><?= h((string)($co['name'] ?? '')) ?> · <?= h(doc_type_name($type)) ?> <?= h((string)$doc['number']) ?></span>
    <span>Vytlačené <?= h(date('d.m.Y H:i')) ?> · <?= h((string)($_SESSION['full_name'] ?? '')) ?> · <?= h(app_name()) ?></span>
  </div>
</div>
<?php endforeach; ?>

<script>
  if (new URLSearchParams(location.search).get('auto') === '1') { window.print(); }
</script>
</body>
</html>
