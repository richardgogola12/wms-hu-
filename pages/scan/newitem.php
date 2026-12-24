<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Terminál – rýchle založenie skladovej karty (keď príde neznámy tovar) */
Auth::require('product.edit');
$cid = Auth::companyId();

$prefill = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* naskenovanie kódu, ktorý sa má stať EAN novej karty */
    if ($act === 'scan') {
        $code = post_str('code');
        $exist = scan_find_product($code);
        if ($exist) {
            flash('info', 'Tovar <b>' . h((string)$exist['code']) . '</b> už existuje.');
            header('Location: ' . surl('stock', ['pid' => (int)$exist['id']]));
            exit;
        }
        header('Location: ' . surl('newitem', ['ean' => $code]));
        exit;
    }

    if ($act === 'create') {
        $code = mb_strtoupper(post_str('code'));
        $name = post_str('name');
        $ean  = post_str('ean');
        $unit = post_int('unit_id');
        if ($code === '' || $name === '' || !$unit) {
            flash('danger', 'Vyplňte kód, názov aj mernú jednotku.');
            header('Location: ' . surl('newitem', ['ean' => $ean]));
            exit;
        }
        if ((int)DB::val('SELECT COUNT(*) FROM products WHERE company_id = :c AND code = :k',
                         ['c' => $cid, 'k' => $code]) > 0) {
            flash('danger', 'Kód <b>' . h($code) . '</b> už existuje.');
            header('Location: ' . surl('newitem', ['ean' => $ean]));
            exit;
        }
        $catId = DB::val('SELECT id FROM product_categories WHERE company_id = :c AND is_active = 1 ORDER BY code LIMIT 1',
                         ['c' => $cid]);
        $pid = DB::insert('products', [
            'company_id'     => $cid,
            'code'           => $code,
            'ean'            => $ean !== '' ? $ean : null,
            'name'           => $name,
            'category_id'    => $catId ? (int)$catId : null,
            'unit_id'        => $unit,
            'vat_rate'       => 23,
            'purchase_price' => post_num('purchase_price'),
            'sale_price'     => 0,
            'is_active'      => 1,
        ]);
        Audit::log('PRODUCT', $pid, 'CREATE', 'Terminál – rýchle založenie karty ' . $code);
        flash('success', 'Karta <b>' . h($code) . '</b> bola založená. Doplňte údaje v plnej verzii.');
        header('Location: ' . surl('stock', ['pid' => $pid]));
        exit;
    }
}

$prefill = get_str('ean');
$units = DB::all('SELECT id, code, name FROM units WHERE is_active = 1 ORDER BY code');

$SC_TITLE  = 'Nový tovar';
$SC_CAMERA = true;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label' => 'Naskenujte EAN nového tovaru',
    'hint'  => 'Ak tovar už existuje, zobrazí sa jeho stav',
]); ?>

<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="create">

  <div class="sc-label">EAN / čiarový kód</div>
  <input type="text" name="ean" class="sc-input" style="height:52px;font-size:19px"
         value="<?= h($prefill) ?>" autocomplete="off">

  <div class="sc-label">Kód tovaru</div>
  <input type="text" name="code" class="sc-input" style="height:52px;font-size:19px"
         required autocapitalize="characters" autocomplete="off"
         value="<?= h($prefill !== '' ? 'T' . substr($prefill, -8) : '') ?>">

  <div class="sc-label">Názov</div>
  <input type="text" name="name" class="sc-input" style="height:52px;font-size:17px;text-align:left"
         required autocomplete="off">

  <div class="sc-label">Merná jednotka</div>
  <select name="unit_id" class="sc-select" required>
    <?php foreach ($units as $u): ?>
      <option value="<?= (int)$u['id'] ?>" <?= $u['code'] === 'ks' ? 'selected' : '' ?>>
        <?= h((string)$u['code']) ?> – <?= h((string)$u['name']) ?></option>
    <?php endforeach; ?>
  </select>

  <div class="sc-row">
    <div>
      <div class="sc-label">Nákupná cena</div>
      <input type="text" inputmode="decimal" name="purchase_price" class="sc-input"
             style="height:52px;font-size:19px" value="0">
    </div>
  </div>

  <div style="height:10px"></div>
  <button class="sc-btn" style="min-height:62px;font-size:19px">&#10003; ZALOŽIŤ KARTU</button>
</form>

<div class="sc-card">
  <div class="sc-code" style="line-height:1.55">
    Založí sa základná karta. Ceny, kategóriu a ďalšie údaje doplňte
    v plnej verzii systému.
  </div>
</div>

<?php ?>
 <div class="sc-bar">
   <a class="sc-btn third" style="margin-left:auto" href="<?= surl('more') ?>">Späť</a>
 </div>
 <?php
 include __DIR__ . '/../../views/scan_footer.php'; ?>
