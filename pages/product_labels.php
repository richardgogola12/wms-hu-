<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Tlač etikiet na tovar s čiarovým kódom (EAN alebo kód karty) */
Auth::require('product.view');
$cid = Auth::companyId();

$catId  = get_int('cat');
$q      = get_str('q');
$size   = get_str('size', 'm');
$source = get_str('src', 'auto');   // auto | ean | code
if (!in_array($size, ['s', 'm', 'l'], true)) {
    $size = 'm';
}

$where  = ['p.company_id = :c', 'p.is_active = 1'];
$params = ['c' => $cid];
if ($catId > 0) {
    $where[] = 'p.category_id = :cat';
    $params['cat'] = $catId;
}
if ($q !== '') {
    $where[] = '(p.code LIKE :q1 OR p.name LIKE :q2 OR p.ean LIKE :q3)';
    $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
}
$rows = DB::all(
    'SELECT p.code, p.ean, p.name, u.code AS unit_code, p.sale_price
     FROM products p JOIN units u ON u.id = p.unit_id
     WHERE ' . implode(' AND ', $where) . ' ORDER BY p.code LIMIT 500',
    $params
);
$categories = DB::all('SELECT id, code, name FROM product_categories WHERE company_id = :c AND is_active = 1 ORDER BY code',
                      ['c' => $cid]);

/* ---------------------------------------------------------------------
 * Výstup pre termotlačiareň
 *
 * V sklade sa etikety tlačia na termotlačiareň pri páse, nie na
 * kancelársku tlačiareň z prehliadača. Súbor .zpl sa pošle na
 * tlačiareň priamo – rozmer etikety potom drží presne a snímač kód
 * prečíta. Tlač z prehliadača zostáva pre náhľad a kancelárske listy.
 * ------------------------------------------------------------------- */
if (get_str('out') === 'zpl') {
    $zplW   = max(10.0, (float)get_str('zw', '50'));
    $zplH   = max(10.0, (float)get_str('zh', '30'));
    $zplDpi = get_int('dpi') ?: 203;
    $zplCp  = max(1, min(99, get_int('copies') ?: 1));
    $zplPrice = get_int('zprice') === 1;

    $zpl = '';
    $n = 0;
    foreach ($rows as $r) {
        $zCode = match ($source) {
            'ean'  => (string)$r['ean'],
            'code' => (string)$r['code'],
            default => ((string)$r['ean'] !== '' ? (string)$r['ean'] : (string)$r['code']),
        };
        if ($zCode === '') {
            continue;   /* bez kódu nie je čo tlačiť */
        }
        $zpl .= Zpl::productLabel([
            'code'       => (string)$r['code'],
            'name'       => (string)$r['name'],
            'ean'        => $source === 'code' ? '' : (string)$r['ean'],
            'unit_code'  => (string)$r['unit_code'],
            'sale_price' => (float)$r['sale_price'],
        ], ['w' => $zplW, 'h' => $zplH, 'dpi' => $zplDpi,
            'copies' => $zplCp, 'price' => $zplPrice]);
        $n++;
    }
    if ($n === 0) {
        flash('warning', 'Vo výbere nie je ani jedna karta s kódom na tlač.');
        redirect(url('product_labels', ['q' => $q, 'cat' => $catId, 'src' => $source]));
    }
    Zpl::download($zpl, 'etikety-tovar-' . date('Ymd-Hi'));
}

$cfg = ['s' => ['cols' => 4, 'bh' => 8.0,  'mod' => 0.24, 'name' => 7.0],
        'm' => ['cols' => 3, 'bh' => 11.0, 'mod' => 0.30, 'name' => 8.4],
        'l' => ['cols' => 2, 'bh' => 15.0, 'mod' => 0.38, 'name' => 10.0]][$size];
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<title>Etikety tovaru</title>
<style>
@page { size: A4 portrait; margin: 8mm; }
*{box-sizing:border-box}
body{margin:0;font-family:"Segoe UI",Arial,sans-serif;background:#8a8f96;color:#111}
.bar{position:sticky;top:0;z-index:5;background:#12557f;color:#fff;padding:9px 14px;
     display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:13px}
.bar b{margin-right:auto}
.bar select,.bar input,.bar a,.bar button{
  background:rgba(255,255,255,.14);color:#fff;border:1px solid rgba(255,255,255,.3);
  padding:5px 11px;border-radius:3px;font-size:12.5px;text-decoration:none;cursor:pointer}
.bar select option{color:#111}
.bar input::placeholder{color:rgba(255,255,255,.6)}
.bar .primary{background:#fff;color:#12557f;font-weight:700}
.sheet{width:210mm;margin:8mm auto;padding:8mm;background:#fff;box-shadow:0 3px 18px rgba(0,0,0,.35)}
.grid{display:grid;grid-template-columns:repeat(<?= (int)$cfg['cols'] ?>,1fr);gap:3mm}
.lbl{border:.4mm dashed #9aa1a8;border-radius:2mm;padding:2.5mm;text-align:center;
     page-break-inside:avoid;background:#fff}
.lbl .nm{font-size:<?= $cfg['name'] ?>pt;font-weight:700;line-height:1.2;
         min-height:<?= $cfg['name'] * 2.4 ?>pt;overflow:hidden}
.lbl .cd{font-size:7pt;color:#5c636a;margin:1mm 0}
.lbl svg{display:block;margin:0 auto}
.empty{padding:20mm;text-align:center;color:#858c94}
@media print{body{background:#fff}.sheet{width:auto;margin:0;padding:0;box-shadow:none}.bar{display:none}}
</style>
</head>
<body>

<div class="bar">
  <b>Etikety tovaru (<?= count($rows) ?>)</b>
  <form method="get" action="index.php" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="p" value="product_labels">
    <input type="text" name="q" value="<?= h($q) ?>" placeholder="Kód alebo názov…">
    <select name="cat" onchange="this.form.submit()" class="hx-sel">
      <option value="0">— všetky kategórie —</option>
      <?php foreach ($categories as $c): ?>
        <option value="<?= (int)$c['id'] ?>" <?= $catId === (int)$c['id'] ? 'selected' : '' ?>>
          <?= h((string)$c['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="src" onchange="this.form.submit()">
      <option value="auto" <?= $source === 'auto' ? 'selected' : '' ?>>kód: EAN, inak kód karty</option>
      <option value="ean"  <?= $source === 'ean' ? 'selected' : '' ?>>len EAN</option>
      <option value="code" <?= $source === 'code' ? 'selected' : '' ?>>len kód karty</option>
    </select>
    <select name="size" onchange="this.form.submit()">
      <option value="s" <?= $size === 's' ? 'selected' : '' ?>>malé (4 v rade)</option>
      <option value="m" <?= $size === 'm' ? 'selected' : '' ?>>stredné (3 v rade)</option>
      <option value="l" <?= $size === 'l' ? 'selected' : '' ?>>veľké (2 v rade)</option>
    </select>
    <button type="submit">Filtrovať</button>
  </form>
  <form method="get" action="index.php" style="display:flex;gap:6px;align-items:center">
    <input type="hidden" name="p" value="product_labels">
    <input type="hidden" name="q" value="<?= h($q) ?>">
    <input type="hidden" name="cat" value="<?= (int)$catId ?>">
    <input type="hidden" name="src" value="<?= h($source) ?>">
    <input type="hidden" name="out" value="zpl">
    <input type="number" name="zw" value="50" min="10" max="200" step="1" style="width:60px"
           title="Šírka etikety v mm">
    <span style="opacity:.7">×</span>
    <input type="number" name="zh" value="30" min="10" max="200" step="1" style="width:60px"
           title="Výška etikety v mm">
    <span style="opacity:.7">mm</span>
    <select name="dpi" title="Rozlíšenie tlačiarne">
      <?php foreach (Zpl::dpiOptions() as $dv => $dn): ?>
        <option value="<?= (int)$dv ?>"><?= h($dn) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="number" name="copies" value="1" min="1" max="99" style="width:55px"
           title="Koľko kusov z každej etikety">
    <label style="display:flex;gap:4px;align-items:center" title="Vytlačiť aj predajnú cenu">
      <input type="checkbox" name="zprice" value="1"> cena
    </label>
    <button type="submit" title="Stiahne súbor .zpl pre termotlačiareň">
      <i class="fa-solid fa-print"></i> ZPL
    </button>
  </form>
  <a href="<?= url('products') ?>">Späť</a>
  <button class="primary" onclick="window.print()">Tlačiť</button>
</div>

<div class="sheet">
  <?php
  $printed = 0;
  $labels = [];
  foreach ($rows as $r) {
      $code = match ($source) {
          'ean'  => (string)$r['ean'],
          'code' => (string)$r['code'],
          default => ((string)$r['ean'] !== '' ? (string)$r['ean'] : (string)$r['code']),
      };
      if ($code === '') {
          continue;
      }
      $labels[] = ['code' => $code, 'row' => $r];
  }
  ?>
  <?php if (!$labels): ?>
    <div class="empty">Pre zvolený filter nie je čo tlačiť.
      <?= $source === 'ean' ? 'Vybrané karty nemajú vyplnený EAN.' : '' ?></div>
  <?php else: ?>
    <div class="grid">
      <?php foreach ($labels as $l): $r = $l['row']; ?>
        <div class="lbl">
          <div class="nm"><?= h((string)$r['name']) ?></div>
          <div class="cd"><?= h((string)$r['code']) ?> · <?= h((string)$r['unit_code']) ?></div>
          <?= Barcode::code128Svg($l['code'], (float)$cfg['bh'], (float)$cfg['mod']) ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

</body>
</html>
