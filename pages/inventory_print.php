<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Tlač inventúry – dva papiere:
 *
 *   t=count   Hárok na počítanie: zoradený podľa lokácií, aby sa sklad
 *             prešiel raz od začiatku do konca, s prázdnym políčkom na
 *             napočítaný stav. Pri slepej inventúre systémový stav chýba.
 *   t=result  Inventúrny súpis: systém, napočítané, rozdiel a jeho hodnota,
 *             súčty prebytku a manka a miesto na podpisy komisie.
 */
$cid = Auth::companyId();
$id  = get_int('id');
$t   = get_str('t') === 'result' ? 'result' : 'count';

$inv = DB::one(
    'SELECT i.*, w.code AS wh_code, w.name AS wh_name, uc.full_name AS creator, ux.full_name AS closer
     FROM inventories i
     JOIN warehouses w ON w.id = i.warehouse_id
     JOIN users uc ON uc.id = i.created_by
     LEFT JOIN users ux ON ux.id = i.closed_by
     WHERE i.id = :id AND i.company_id = :c',
    ['id' => $id, 'c' => $cid]
);
if (!$inv) {
    die('Inventúra nebola nájdená.');
}
Auth::requireWarehouse((int)$inv['warehouse_id']);

$f = get_str('f');   // na hárku: uncounted = len to, čo ešte nie je zapísané
$where = ['ii.inventory_id = :i'];
if ($t === 'count' && $f === 'uncounted') {
    $where[] = 'ii.is_counted = 0';
}
if ($t === 'result' && $f === 'diff') {
    $where[] = 'ii.is_counted = 1 AND ii.difference_quantity <> 0';
}
$order = $t === 'count'
    ? "(l.code IS NULL), l.code, p.code, ii.batch_no"
    : "p.code, l.code, ii.batch_no";
$items = DB::all(
    "SELECT ii.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code, l.code AS loc_code
     FROM inventory_items ii
     JOIN products p ON p.id = ii.product_id
     JOIN units u ON u.id = p.unit_id
     LEFT JOIN locations l ON l.id = ii.location_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY $order",
    ['i' => $id]
);

$blind = (int)$inv['is_blind'] === 1;
$co    = Auth::company();
$sum   = ['surplus' => 0.0, 'shortage' => 0.0, 'counted' => 0, 'diff' => 0];
foreach ($items as $it) {
    if ((int)$it['is_counted'] === 1) {
        $sum['counted']++;
        $dv = (float)$it['difference_value'];
        if ((float)$it['difference_quantity'] > 0) {
            $sum['surplus'] += $dv;
        } elseif ((float)$it['difference_quantity'] < 0) {
            $sum['shortage'] += $dv;
        }
        if ((float)$it['difference_quantity'] != 0) {
            $sum['diff']++;
        }
    }
}
$title = ($t === 'count' ? 'Hárok na počítanie' : 'Inventúrny súpis') . ' ' . $inv['number'];
$self  = static fn(array $q): string => url('inventory_print', ['id' => $id] + $q);
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title><?= h($title) ?></title>
<style>
@page { size: A4 <?= $t === 'result' ? 'landscape' : 'portrait' ?>; margin: 10mm 10mm 12mm; }
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{font-family:"Segoe UI",Arial,sans-serif;font-size:9.5pt;color:#14181c}
h1{font-size:16pt;margin:0 0 1mm}
.sub{font-size:9pt;color:#5a646e}
.head{display:flex;justify-content:space-between;align-items:flex-start;
      border-bottom:2.5pt solid #16324f;padding-bottom:2mm;margin-bottom:3mm}
.meta{text-align:right;font-size:9pt;line-height:1.5}
.meta b{font-size:10.5pt}
table{width:100%;border-collapse:collapse}
thead{display:table-header-group}
th{background:#e7ecf1;border:0.4pt solid #9fb0c0;padding:1.4mm 1.6mm;font-size:8pt;text-align:left;font-weight:600}
td{border:0.4pt solid #c3ccd4;padding:1.6mm;vertical-align:middle}
tr{page-break-inside:avoid}
.n{text-align:right;white-space:nowrap}
.c{text-align:center}
.loc{font-weight:700;font-size:10.5pt;white-space:nowrap}
.code{white-space:nowrap;font-size:8.5pt}
.write{width:24mm;height:9mm}
.note{width:28mm}
.muted{color:#7a848e}
.plus{color:#1d7a46;font-weight:700}
.minus{color:#b42318;font-weight:700}
tfoot td{font-weight:700;background:#f2f4f6}
.box{display:flex;gap:8mm;margin:0 0 3mm;font-size:9pt}
.box div{border:0.4pt solid #c3ccd4;padding:1.5mm 3mm;border-radius:1mm}
.sign{margin-top:12mm;display:flex;gap:12mm;font-size:9pt;page-break-inside:avoid}
.sign div{flex:1;border-top:0.5pt solid #46525e;padding-top:1.5mm}
.foot{margin-top:4mm;font-size:8pt;color:#5a646e;border-top:0.4pt solid #c3ccd4;padding-top:2mm}
.bar{margin-bottom:4mm;display:flex;gap:2mm;flex-wrap:wrap;align-items:center;font-size:10pt}
.bar a,.bar button{padding:1.6mm 4mm;border:1px solid #9fb0c0;background:#fff;border-radius:1.2mm;
      color:#16324f;text-decoration:none;font:inherit;cursor:pointer}
.bar .on{background:#16324f;color:#fff;border-color:#16324f}
@media screen{body{background:#eceff2;padding:8mm}
  .page{background:#fff;padding:10mm;max-width:<?= $t === 'result' ? '297mm' : '210mm' ?>;margin:0 auto;box-shadow:0 2px 12px rgba(0,0,0,.14)}}
@media print{.noprint{display:none}}
</style>
</head>
<body>
<div class="page">
  <div class="bar noprint">
    <button onclick="window.print()" class="on">Vytlačiť</button>
    <a href="<?= $self(['t' => 'count']) ?>" class="<?= $t === 'count' && $f === '' ? 'on' : '' ?>">Hárok – všetko</a>
    <a href="<?= $self(['t' => 'count', 'f' => 'uncounted']) ?>" class="<?= $t === 'count' && $f === 'uncounted' ? 'on' : '' ?>">Hárok – len nespočítané</a>
    <a href="<?= $self(['t' => 'result']) ?>" class="<?= $t === 'result' && $f === '' ? 'on' : '' ?>">Súpis – všetko</a>
    <a href="<?= $self(['t' => 'result', 'f' => 'diff']) ?>" class="<?= $t === 'result' && $f === 'diff' ? 'on' : '' ?>">Súpis – len rozdiely</a>
  </div>

  <div class="head">
    <div>
      <?= print_brand() ?>
      <h1><?= h($title) ?></h1>
      <div class="sub">
        <?= h((string)$co['name']) ?> · sklad <?= h((string)$inv['wh_code']) ?> – <?= h((string)$inv['wh_name']) ?><br>
        <?= h((string)$inv['name']) ?><?= $blind ? ' · <b>slepá inventúra</b>' : '' ?>
      </div>
    </div>
    <div class="meta">
      Dátum inventúry: <b><?= h(fmt_date((string)$inv['inventory_date'])) ?></b><br>
      Stav: <?= h(status_name((string)$inv['status'])) ?><br>
      <?= count($items) ?> položiek<br>
      Vytlačené <?= h(fmt_datetime(date('Y-m-d H:i:s'))) ?>
    </div>
  </div>

<?php if ($t === 'count'): ?>
  <table>
    <thead><tr>
      <th class="c" style="width:8mm">#</th>
      <th style="width:20mm">Lokácia</th>
      <th style="width:22mm">Kód</th>
      <th>Tovar</th>
      <th style="width:16mm">Šarža</th>
      <th style="width:10mm">MJ</th>
      <?php if (!$blind): ?><th class="n" style="width:16mm">Systém</th><?php endif; ?>
      <th class="write">Napočítané</th>
      <th class="note">Poznámka</th>
    </tr></thead>
    <tbody>
    <?php if (!$items): ?>
      <tr><td colspan="9" class="c muted" style="padding:8mm">Nič na počítanie.</td></tr>
    <?php endif; ?>
    <?php foreach ($items as $k => $it): ?>
      <tr>
        <td class="c muted"><?= $k + 1 ?></td>
        <td class="loc"><?= h((string)($it['loc_code'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
        <td class="code"><?= h((string)$it['product_code']) ?></td>
        <td><?= h((string)$it['product_name']) ?></td>
        <td class="code"><?= h((string)$it['batch_no']) ?></td>
        <td><?= h((string)$it['unit_code']) ?></td>
        <?php if (!$blind): ?><td class="n"><?= fmt_qty($it['system_quantity']) ?></td><?php endif; ?>
        <td class="write"></td>
        <td class="note"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <div class="sign">
    <div>Počítal (meno a podpis)</div>
    <div>Kontroloval (meno a podpis)</div>
    <div>Dátum a čas</div>
  </div>
  <div class="foot">
    Tovar, ktorý ste našli a v zozname nie je, dopíšte na koniec hárku (lokácia, kód, počet).
    Napočítané množstvá potom zapíšte do inventúry <?= h((string)$inv['number']) ?> v systéme alebo cez terminál.
  </div>

<?php else: ?>
  <div class="box">
    <div>Spočítaných: <b><?= $sum['counted'] ?></b> z <?= count($items) ?></div>
    <div>S rozdielom: <b><?= $sum['diff'] ?></b></div>
    <div>Prebytok: <b class="plus"><?= fmt_money($sum['surplus']) ?></b></div>
    <div>Manko: <b class="minus"><?= fmt_money($sum['shortage']) ?></b></div>
    <div>Rozdiel spolu: <b><?= fmt_money($sum['surplus'] + $sum['shortage']) ?></b></div>
  </div>
  <table>
    <thead><tr>
      <th class="c" style="width:8mm">#</th>
      <th style="width:26mm">Kód</th>
      <th>Tovar</th>
      <th style="width:22mm">Lokácia</th>
      <th style="width:18mm">Šarža</th>
      <th style="width:10mm">MJ</th>
      <th class="n" style="width:20mm">Systém</th>
      <th class="n" style="width:22mm">Napočítané</th>
      <th class="n" style="width:20mm">Rozdiel</th>
      <th class="n" style="width:20mm">Cena</th>
      <th class="n" style="width:24mm">Hodnota rozdielu</th>
      <th style="width:40mm">Poznámka</th>
    </tr></thead>
    <tbody>
    <?php if (!$items): ?>
      <tr><td colspan="12" class="c muted" style="padding:8mm">Žiadne položky.</td></tr>
    <?php endif; ?>
    <?php foreach ($items as $k => $it):
        $done = (int)$it['is_counted'] === 1;
        $d = (float)$it['difference_quantity']; ?>
      <tr>
        <td class="c muted"><?= $k + 1 ?></td>
        <td class="code"><?= h((string)$it['product_code']) ?></td>
        <td><?= h((string)$it['product_name']) ?></td>
        <td class="code"><?= h((string)($it['loc_code'] ?? '')) ?></td>
        <td class="code"><?= h((string)$it['batch_no']) ?></td>
        <td><?= h((string)$it['unit_code']) ?></td>
        <td class="n"><?= ($blind && !$done) ? '<span class="muted">skryté</span>' : fmt_qty($it['system_quantity']) ?></td>
        <td class="n"><?= $done ? fmt_qty($it['counted_quantity']) : '<span class="muted">nespočítané</span>' ?></td>
        <td class="n <?= $d > 0 ? 'plus' : ($d < 0 ? 'minus' : '') ?>"><?= $done ? ($d > 0 ? '+' : '') . fmt_qty($d) : '' ?></td>
        <td class="n"><?= fmt_money($it['unit_price'], 4) ?></td>
        <td class="n <?= $d > 0 ? 'plus' : ($d < 0 ? 'minus' : '') ?>"><?= $done ? fmt_money($it['difference_value']) : '' ?></td>
        <td><?= h((string)$it['note']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr>
      <td colspan="10" class="n">Rozdiel spolu (prebytok <?= fmt_money($sum['surplus']) ?>, manko <?= fmt_money($sum['shortage']) ?>)</td>
      <td class="n"><?= fmt_money($sum['surplus'] + $sum['shortage']) ?></td>
      <td></td>
    </tr></tfoot>
  </table>

  <div class="sign">
    <div>Predseda inventúrnej komisie</div>
    <div>Člen komisie</div>
    <div>Hmotne zodpovedná osoba</div>
    <div>Schválil</div>
  </div>
  <div class="foot">
    Inventúru založil <?= h((string)$inv['creator']) ?><?php if (!empty($inv['closed_at'])): ?>,
    uzavrel <?= h((string)($inv['closer'] ?? '')) ?> <?= h(fmt_datetime((string)$inv['closed_at'])) ?><?php endif; ?>.
    <?php if ($sum['counted'] < count($items)): ?>
      <b>Inventúra ešte nie je dopočítaná</b> – súpis je predbežný.
    <?php endif; ?>
  </div>
<?php endif; ?>
</div>
</body>
</html>
