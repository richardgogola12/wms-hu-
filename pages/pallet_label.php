<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Paletová etiketa GS1 (A5 na výšku).
 *
 * Hore je ľudsky čitateľná hlavička, dole SSCC v kóde 128 cez celú
 * šírku. Formát vychádza z odporúčania GS1: kód má byť čo najväčší,
 * lebo sa sníma z vozíka a často pod uhlom.
 */
Auth::require('pallet.edit');
$cid = Auth::companyId();
$id  = get_int('id');

$pal = DB::one(
    'SELECT pa.*, w.code AS wh_code, w.name AS wh_name, l.code AS loc_code,
            d.number AS doc_number, pt.name AS partner_name
       FROM pallets pa
       LEFT JOIN warehouses w ON w.id = pa.warehouse_id
       LEFT JOIN locations  l ON l.id = pa.location_id
       LEFT JOIN documents  d ON d.id = pa.document_id
       LEFT JOIN partners  pt ON pt.id = d.partner_id
      WHERE pa.id = :i AND pa.company_id = :c',
    ['i' => $id, 'c' => $cid]
);
if (!$pal) {
    die('Paleta nebola nájdená.');
}
$items = DB::all(
    'SELECT pi.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
       FROM pallet_items pi
       JOIN products p ON p.id = pi.product_id
       LEFT JOIN units u ON u.id = p.unit_id
      WHERE pi.pallet_id = :p ORDER BY pi.id',
    ['p' => $id]
);
$co = Auth::company();

/* ---------------------------------------------------------------------
 * Výstup pre termotlačiareň
 *
 * Paletová etiketa sa tlačí na 100×150 mm termotlačiareň – to je
 * rozmer, s ktorým počítajú prepravcovia aj odberatelia. SSCC je v
 * GS1-128 s identifikátorom (00), inak ho príjemca neprečíta ako SSCC.
 * ------------------------------------------------------------------- */
if (get_str('out') === 'zpl') {
    $zplW   = max(40.0, (float)get_str('zw', '100'));
    $zplH   = max(40.0, (float)get_str('zh', '150'));
    $zplDpi = get_int('dpi') ?: 203;

    $zpl = Zpl::palletLabel([
        'sscc'       => (string)$pal['sscc'],
        'sender'     => (string)($co['name'] ?? ''),
        'receiver'   => (string)($pal['partner_name'] ?? ''),
        'doc_number' => (string)($pal['doc_number'] ?? ''),
        'item_count' => (string)count($items),
        'weight'     => (float)($pal['weight_kg'] ?? 0) > 0
                        ? fmt_qty($pal['weight_kg']) . ' kg' : '',
    ], ['w' => $zplW, 'h' => $zplH, 'dpi' => $zplDpi,
        'copies' => max(1, min(9, get_int('copies') ?: 1))]);

    Zpl::download($zpl, 'paleta-' . preg_replace('/\D/', '', (string)$pal['sscc']));
}
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title>Paleta <?= h((string)$pal['sscc']) ?></title>
<style>
@page { size: A5 portrait; margin: 6mm; }
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{font-family:"Segoe UI",Arial,sans-serif;font-size:10pt;color:#000}
.lbl{border:1.2pt solid #000;padding:4mm;height:132mm;display:flex;flex-direction:column}
.top{display:flex;justify-content:space-between;border-bottom:1pt solid #000;padding-bottom:2mm}
.co{font-size:12pt;font-weight:700}
.co small{display:block;font-size:8pt;font-weight:400}
.wh{text-align:right;font-size:9pt}
.wh b{font-size:14pt;display:block}
.mid{flex:1;display:flex;flex-direction:column;justify-content:center;padding:3mm 0}
.items{width:100%;border-collapse:collapse;font-size:8.5pt}
.items th{border-bottom:0.6pt solid #000;text-align:left;padding:1mm 1.5mm;font-size:7.5pt;text-transform:uppercase}
.items td{border-bottom:0.3pt solid #999;padding:1.2mm 1.5mm}
.items td.q{text-align:right;font-weight:700}
.sscc{border-top:1.2pt solid #000;padding-top:3mm;text-align:center}
.sscc .human{font-size:15pt;font-weight:700;letter-spacing:1.2pt;margin-bottom:2mm}
.sscc svg{width:100%;height:24mm}
.meta{display:flex;justify-content:space-between;font-size:8pt;margin-top:2mm}
@media screen{body{background:#eceff2;padding:8mm}
  .page{background:#fff;padding:6mm;max-width:148mm;margin:0 auto;box-shadow:0 2px 12px rgba(0,0,0,.14)}}
@media print{.noprint{display:none}}
</style>
</head>
<body>
<div class="page">
  <div class="noprint" style="margin-bottom:4mm">
    <button onclick="window.print()" style="padding:2mm 5mm;font-size:10pt">Vytlačiť</button>
    <a href="<?= url('pallet_label', ['id' => $id, 'out' => 'zpl']) ?>"
       style="padding:2mm 5mm;font-size:10pt;border:1px solid #9aa1a8;border-radius:2px;
              text-decoration:none;color:#111"
       title="Stiahne súbor .zpl (100×150 mm) pre termotlačiareň">ZPL 100×150</a>
  </div>

  <div class="lbl">
    <div class="top">
      <div class="co">
        <?= print_brand() ?>
        <?= h((string)($co['name'] ?? '')) ?>
        <small><?= h((string)($co['street'] ?? '')) ?>,
               <?= h((string)($co['zip'] ?? '')) ?> <?= h((string)($co['city'] ?? '')) ?></small>
      </div>
      <div class="wh">
        sklad<b><?= h((string)($pal['wh_code'] ?? '—')) ?></b>
        <?= (string)($pal['loc_code'] ?? '') !== '' ? 'lokácia ' . h((string)$pal['loc_code']) : '' ?>
      </div>
    </div>

    <div class="mid">
      <?php if ($items): ?>
        <table class="items">
          <thead><tr>
            <th style="width:22mm">Kód</th><th>Tovar</th>
            <th style="width:20mm">Šarža</th><th style="width:18mm" class="q">Počet</th>
          </tr></thead>
          <tbody>
          <?php foreach (array_slice($items, 0, 12) as $it): ?>
            <tr>
              <td><?= h((string)$it['product_code']) ?></td>
              <td><?= h(mb_strimwidth((string)$it['product_name'], 0, 40, '…')) ?></td>
              <td><?= h((string)$it['batch_no']) ?: '—' ?></td>
              <td class="q"><?= fmt_qty($it['quantity']) ?> <?= h((string)($it['unit_code'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (count($items) > 12): ?>
          <div style="font-size:8pt;margin-top:1.5mm">… a ďalších <?= count($items) - 12 ?> položiek</div>
        <?php endif; ?>
      <?php else: ?>
        <div style="text-align:center;font-size:10pt;color:#555">Paleta bez evidovaného obsahu</div>
      <?php endif; ?>
    </div>

    <div class="sscc">
      <div class="human"><?= h(Barcode::ssccHuman((string)$pal['sscc'])) ?></div>
      <?= Barcode::code128Svg('00' . (string)$pal['sscc'], 24.0, 0.42) ?>
    </div>

    <div class="meta">
      <span>Hmotnosť: <b><?= fmt_qty($pal['weight_kg']) ?> kg</b></span>
      <span>Vytvorené: <?= h(fmt_date($pal['created_at'])) ?></span>
      <span>Položiek: <b><?= count($items) ?></b></span>
    </div>
  </div>
</div>
</body>
</html>
