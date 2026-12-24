<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Tlač regálových etikiet lokácií s čiarovým kódom pre terminál */
Auth::require('warehouse.view');
$cid = Auth::companyId();

/* Etikety sa tlačia pre sklad zvolený v pätičke. */
$whId = require_context_wh(url('locations'));

$wh   = DB::one('SELECT code, name FROM warehouses WHERE id = :i', ['i' => $whId]);
$zone = get_str('zone');
$size = get_str('size', 'm');
if (!in_array($size, ['s', 'm', 'l'], true)) {
    $size = 'm';
}

$params = ['w' => $whId];
$sql = 'SELECT id, code, name, zone FROM locations WHERE warehouse_id = :w AND is_active = 1';
if ($zone !== '') {
    $sql .= ' AND zone = :z';
    $params['z'] = $zone;
}
$sql .= ' ORDER BY code';
$locs = DB::all($sql, $params);

$zones = DB::all('SELECT DISTINCT zone FROM locations WHERE warehouse_id = :w AND zone IS NOT NULL AND zone <> \'\' ORDER BY zone',
                 ['w' => $whId]);

/* ---------------------------------------------------------------------
 * Výstup pre termotlačiareň
 *
 * Regálové etikety sa lepia na regál a musia mať presný rozmer, inak
 * sa do držiaka nezmestia. Preto je tu výstup .zpl – prehliadač
 * rozmery nedodrží.
 * ------------------------------------------------------------------- */
if (get_str('out') === 'zpl') {
    $zplW   = max(10.0, (float)get_str('zw', '70'));
    $zplH   = max(10.0, (float)get_str('zh', '40'));
    $zplDpi = get_int('dpi') ?: 203;
    $zplCp  = max(1, min(99, get_int('copies') ?: 1));

    $zpl = '';
    foreach ($locs as $l) {
        $zpl .= Zpl::locationLabel([
            'code'           => (string)$l['code'],
            'zone'           => (string)($l['zone'] ?? ''),
            'warehouse_code' => (string)$wh['code'],
        ], ['w' => $zplW, 'h' => $zplH, 'dpi' => $zplDpi, 'copies' => $zplCp]);
    }
    if ($zpl === '') {
        flash('warning', 'V tomto sklade nie je ani jedna lokácia na tlač.');
        redirect(url('location_labels'));
    }
    Zpl::download($zpl, 'etikety-lokacie-' . preg_replace('/\W+/', '', (string)$wh['code'])
                      . '-' . date('Ymd-Hi'));
}

/* rozmery etikiet: počet stĺpcov a výška čiar */
$cfg = ['s' => ['cols' => 3, 'bh' => 9.0,  'mod' => 0.26, 'code' => 15],
        'm' => ['cols' => 2, 'bh' => 13.0, 'mod' => 0.33, 'code' => 20],
        'l' => ['cols' => 1, 'bh' => 18.0, 'mod' => 0.42, 'code' => 30]][$size];
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title>Etikety lokácií – <?= h((string)$wh['code']) ?></title>
<style>
@page { size: A4 portrait; margin: 8mm; }
*{box-sizing:border-box}
body{margin:0;font-family:"Segoe UI",Arial,sans-serif;background:#8a8f96;color:#111}
.bar{
  position:sticky;top:0;z-index:5;background:#12557f;color:#fff;padding:9px 14px;
  display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:13px;
}
.bar b{margin-right:auto}
.bar select,.bar a,.bar button{
  background:rgba(255,255,255,.14);color:#fff;border:1px solid rgba(255,255,255,.3);
  padding:5px 11px;border-radius:3px;font-size:12.5px;text-decoration:none;cursor:pointer;
}
.bar select option{color:#111}
.bar .primary{background:#fff;color:#12557f;font-weight:700}
.sheet{width:210mm;margin:8mm auto;padding:8mm;background:#fff;box-shadow:0 3px 18px rgba(0,0,0,.35)}
.grid{display:grid;grid-template-columns:repeat(<?= (int)$cfg['cols'] ?>,1fr);gap:4mm}
.lbl{
  border:.4mm dashed #9aa1a8;border-radius:2mm;padding:3mm;text-align:center;
  page-break-inside:avoid;background:#fff;
}
.lbl .wh{font-size:7.5pt;letter-spacing:1.6px;text-transform:uppercase;color:#6d747c}
.lbl .code{font-size:<?= (int)$cfg['code'] ?>pt;font-weight:800;letter-spacing:1px;line-height:1.1;margin:1mm 0 2mm}
.lbl .nm{font-size:8pt;color:#4a5158;margin-bottom:2mm;min-height:4mm}
.lbl svg{display:block;margin:0 auto}
.empty{padding:20mm;text-align:center;color:#858c94}
@media print{
  body{background:#fff}
  .sheet{width:auto;margin:0;padding:0;box-shadow:none}
  .bar{display:none}
}
</style>
</head>
<body>

<div class="bar">
  <b>Etikety lokácií – <?= h((string)$wh['code']) ?> <?= h((string)$wh['name']) ?> (<?= count($locs) ?>)</b>
  <form method="get" action="index.php" style="display:flex;gap:8px;align-items:center">
    <input type="hidden" name="p" value="location_labels">
    <select name="zone" onchange="this.form.submit()">
      <option value="">— všetky zóny —</option>
      <?php foreach ($zones as $z): ?>
        <option value="<?= h((string)$z['zone']) ?>" <?= $zone === (string)$z['zone'] ? 'selected' : '' ?>>
          zóna <?= h((string)$z['zone']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="size" onchange="this.form.submit()">
      <option value="s" <?= $size === 's' ? 'selected' : '' ?>>malé (3 v rade)</option>
      <option value="m" <?= $size === 'm' ? 'selected' : '' ?>>stredné (2 v rade)</option>
      <option value="l" <?= $size === 'l' ? 'selected' : '' ?>>veľké (1 v rade)</option>
    </select>
  </form>
  <a href="<?= url('locations') ?>">Späť</a>
  <form method="get" action="index.php" style="display:flex;gap:6px;align-items:center">
    <input type="hidden" name="p" value="location_labels">
    <input type="hidden" name="zone" value="<?= h($zone) ?>">
    <input type="hidden" name="out" value="zpl">
    <input type="number" name="zw" value="70" min="10" max="200" style="width:60px"
           title="Šírka etikety v mm">
    <span style="opacity:.7">×</span>
    <input type="number" name="zh" value="40" min="10" max="200" style="width:60px"
           title="Výška etikety v mm">
    <span style="opacity:.7">mm</span>
    <select name="dpi" title="Rozlíšenie tlačiarne">
      <?php foreach (Zpl::dpiOptions() as $dv => $dn): ?>
        <option value="<?= (int)$dv ?>"><?= h($dn) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" title="Stiahne súbor .zpl pre termotlačiareň">ZPL</button>
  </form>
  <button class="primary" onclick="window.print()">Tlačiť</button>
</div>

<div class="sheet">
  <?php if (!$locs): ?>
    <div class="empty">Pre zvolený sklad a zónu nie sú definované žiadne lokácie.</div>
  <?php else: ?>
    <div class="grid">
      <?php foreach ($locs as $l): ?>
        <div class="lbl">
          <div class="wh"><?= h((string)$wh['code']) ?><?= $l['zone'] ? ' · zóna ' . h((string)$l['zone']) : '' ?></div>
          <div class="code"><?= h((string)$l['code']) ?></div>
          <div class="nm"><?= h((string)($l['name'] ?? '')) ?></div>
          <?= Barcode::code128Svg((string)$l['code'], (float)$cfg['bh'], (float)$cfg['mod']) ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

</body>
</html>
