<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$a   = get_str('a', 'list');

/* ------------------------------ ULOŽENIE ------------------------------
   Hromadná zmena chodí na tú istú adresu, ale má vlastnú obsluhu nižšie;
   sem nesmie spadnúť, inak by ju systém pochopil ako uloženie karty. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('bulk') !== '1') {
    csrf_verify();
    Auth::require('product.edit');
    $id   = post_int('id');
    $code = strtoupper(post_str('code'));
    $name = post_str('name');

    $data = [
        'code'                => $code,
        'ean'                 => post_str('ean') ?: null,
        'name'                => $name,
        'description'         => post_str('description') ?: null,
        'category_id'         => post_int('category_id') ?: null,
        'unit_id'             => post_int('unit_id'),
        'vat_rate'            => post_num('vat_rate', 23),
        'sale_price'          => post_num('sale_price'),
        'min_stock'           => post_num('min_stock'),
        'max_stock'           => post_num('max_stock'),
        'pack_size'           => post_num('pack_size'),
        'default_supplier_id' => post_int('default_supplier_id') ?: null,
        'weight_kg'           => post_num('weight_kg'),
        'volume_m3'           => post_num('volume_m3'),
        'batch_tracked'       => post_int('batch_tracked') ? 1 : 0,
        'serial_tracked'      => post_int('serial_tracked') ? 1 : 0,
        'allow_negative'      => post_int('allow_negative') ? 1 : 0,
        'default_location_id' => post_int('default_location_id') ?: null,
        'is_active'           => post_int('is_active') ? 1 : 0,
    ];
    /* Odkazy len na záznamy vlastnej spoločnosti – podvrhnuté ID (aj bez
       JavaScriptu, priamym odoslaním) sa zahodí. */
    if ($data['category_id'] && !(int)DB::val('SELECT COUNT(*) FROM product_categories WHERE id = :i AND company_id = :c',
                                             ['i' => $data['category_id'], 'c' => $cid], 0)) {
        $data['category_id'] = null;
    }
    if ($data['default_supplier_id'] && !(int)DB::val('SELECT COUNT(*) FROM partners WHERE id = :i AND company_id = :c',
                                                     ['i' => $data['default_supplier_id'], 'c' => $cid], 0)) {
        $data['default_supplier_id'] = null;
    }
    if ($data['default_location_id'] && !(int)DB::val('SELECT COUNT(*) FROM locations l JOIN warehouses w ON w.id = l.warehouse_id
                                                       WHERE l.id = :i AND w.company_id = :c',
                                                     ['i' => $data['default_location_id'], 'c' => $cid], 0)) {
        $data['default_location_id'] = null;
    }
    /* Nákupnú cenu zapisuje len ten, kto ju smie vidieť – inak by sa
       uložením karty prepísala na nulu, pretože políčko vo formulári
       vôbec nebolo. */
    if (can_cost()) {
        $data['purchase_price'] = post_num('purchase_price');
    }

    $err = '';
    if ($code === '' || $name === '') {
        $err = 'Kód a názov sú povinné.';
    } elseif (!$data['unit_id']) {
        $err = 'Vyberte mernú jednotku.';
    } else {
        $dup = (int)DB::val(
            'SELECT COUNT(*) FROM products WHERE company_id = :c AND code = :k AND id <> :i',
            ['c' => $cid, 'k' => $code, 'i' => $id]
        );
        if ($dup > 0) {
            $err = 'Skladová karta s kódom ' . h($code) . ' už existuje.';
        }
    }

    if ($err !== '') {
        flash('danger', $err);
        redirect(url('products', ['a' => $id ? 'edit' : 'new', 'id' => $id]));
    }

    if ($id > 0) {
        DB::update('products', $data + ['updated_at' => date('Y-m-d H:i:s')], 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
        Audit::log('PRODUCT', $id, 'UPDATE', 'Úprava karty ' . $code . ' – ' . $name);
        flash('success', 'Skladová karta bola uložená.');
    } else {
        $id = DB::insert('products', $data + ['company_id' => $cid]);
        Audit::log('PRODUCT', $id, 'CREATE', 'Vytvorenie karty ' . $code . ' – ' . $name);
        flash('success', 'Skladová karta bola vytvorená.');
    }
    redirect(url('product_card', ['id' => $id]));
}

/* --------------------------- HROMADNÉ ZMENY ---------------------------
   Zmení naraz len tie polia, ktoré má obsluha zaškrtnuté. Prázdne
   políčko nezmaže hodnotu – bez zaškrtnutia sa pole vôbec netýka. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('bulk') === '1') {
    csrf_verify();
    Auth::require('product.bulk');

    $ids = array_values(array_filter(array_map('intval', (array)($_POST['pick'] ?? []))));
    if (!$ids) {
        flash('warning', 'Nebola označená žiadna karta.');
        redirect(url('products'));
    }

    $set  = [];
    $what = [];
    if (post_int('ch_category')) {
        $set['category_id'] = post_int('category_id') ?: null;
        $what[] = 'kategória';
    }
    if (post_int('ch_vat')) {
        $set['vat_rate'] = post_num('vat_rate');
        $what[] = 'DPH';
    }
    if (post_int('ch_min')) {
        $set['min_stock'] = post_num('min_stock');
        $what[] = 'minimálna zásoba';
    }
    if (post_int('ch_max')) {
        $set['max_stock'] = post_num('max_stock');
        $what[] = 'maximálna zásoba';
    }
    if (post_int('ch_supplier')) {
        $set['default_supplier_id'] = post_int('default_supplier_id') ?: null;
        $what[] = 'hlavný dodávateľ';
    }
    if (post_int('ch_active')) {
        $set['is_active'] = post_int('is_active') ? 1 : 0;
        $what[] = 'stav';
    }
    if (post_int('ch_batch')) {
        $set['batch_tracked'] = post_int('batch_tracked') ? 1 : 0;
        $what[] = 'sledovanie šarží';
    }
    if (post_int('ch_negative')) {
        $set['allow_negative'] = post_int('allow_negative') ? 1 : 0;
        $what[] = 'výdaj do mínusu';
    }

    /* percentuálna zmena cien – mení sa z existujúcej hodnoty, preto
       nejde cez jeden UPDATE, ale kartu po karte */
    $pricePct = post_int('ch_price') ? post_num('price_pct') : null;
    $priceCol = post_str('price_col');

    if (!$set && $pricePct === null) {
        flash('warning', 'Nebolo označené, čo sa má zmeniť.');
        redirect(url('products'));
    }

    DB::begin();
    try {
    $n = 0;
    foreach ($ids as $pid) {
        $cur = DB::one('SELECT id, code, purchase_price, sale_price FROM products
                         WHERE id = :i AND company_id = :c', ['i' => $pid, 'c' => $cid]);
        if (!$cur) {
            continue;
        }
        $row = $set;
        if ($pricePct !== null && $priceCol === 'purchase_price' && !can_cost()) {
            continue;   /* bez práva na nákupné ceny sa hromadne nemenia */
        }
        if ($pricePct !== null && in_array($priceCol, ['purchase_price', 'sale_price'], true)) {
            $row[$priceCol] = round((float)$cur[$priceCol] * (1 + $pricePct / 100), 4);
        }
        if ($row) {
            DB::update('products', $row + ['updated_at' => date('Y-m-d H:i:s')],
                       'id = :id AND company_id = :c', ['id' => $pid, 'c' => $cid]);
            $n++;
        }
    }
    DB::commit();
    } catch (Throwable $e) {
        /* Bez rollbacku zostala transakcia otvorená a zápis chyby do
           app_errors sa odrolovat spolu s ňou – chyba sa nikde neobjavila. */
        DB::rollback();
        flash('danger', 'Hromadná zmena sa nepodarila: ' . h($e->getMessage()));
        redirect(url('products'));
    }

    if ($pricePct !== null) {
        $what[] = ($priceCol === 'sale_price' ? 'predajná' : 'nákupná') . ' cena o '
                . rtrim(rtrim(number_format($pricePct, 2, ',', ''), '0'), ',') . ' %';
    }
    Audit::log('PRODUCT', 0, 'BULK', 'Hromadná zmena ' . $n . ' kariet: ' . implode(', ', $what));
    flash('success', 'Zmenených ' . $n . ' ' . zaznamy($n) . ' – ' . h(implode(', ', $what)) . '.');
    redirect(url('products'));
}

/* ------------------------------- KÓPIA -------------------------------
   Nová karta predvyplnená podľa existujúcej. Kód sa nekopíruje – ten
   musí byť jedinečný a obsluha si ho musí vedome zadať. */
if ($a === 'copy') {
    Auth::require('product.edit');
    $src = DB::one('SELECT * FROM products WHERE id = :i AND company_id = :c',
                   ['i' => get_int('id'), 'c' => $cid]);
    if (!$src) {
        flash('danger', 'Karta na skopírovanie nebola nájdená.');
        redirect(url('products'));
    }
    $_SESSION['product_copy'] = $src;
    flash('info', 'Karta <b>' . h((string)$src['code']) . '</b> je predvyplnená. '
        . 'Zadajte nový kód a uložte.');
    redirect(url('products', ['a' => 'new', 'from' => (int)$src['id']]));
}

/* ------------------------------ MAZANIE ------------------------------ */
if ($a === 'delete') {
    Auth::require('product.delete');
    /* Mazanie len formulárom s tokenom – obyčajný odkaz by sa dal
       podstrčiť (obrázok v e-maile a karta je preč). */
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect(url('products'));
    }
    csrf_verify();
    $id  = post_int('id');
    if (!(int)DB::val('SELECT COUNT(*) FROM products WHERE id = :p AND company_id = :c', ['p' => $id, 'c' => $cid], 0)) {
        flash('danger', 'Karta neexistuje.');
        redirect(url('products'));
    }
    /* Karta sa skutočne zmaže, len keď na ňu nič neukazuje – inak sa
       iba zneaktívni (história, objednávky, sady, cenníky zostanú). */
    $used = (int)DB::val(
        'SELECT (SELECT COUNT(*) FROM document_items WHERE product_id = :p1)
              + (SELECT COUNT(*) FROM order_items WHERE product_id = :p2)
              + (SELECT COUNT(*) FROM stock_items WHERE product_id = :p3 AND quantity <> 0)
              + (SELECT COUNT(*) FROM product_components WHERE parent_product_id = :p4 OR component_product_id = :p5)',
        ['p1' => $id, 'p2' => $id, 'p3' => $id, 'p4' => $id, 'p5' => $id], 0);
    $mov  = (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $id]);
    if ($used > 0 || $mov > 0) {
        DB::q('UPDATE products SET is_active = 0 WHERE id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
        Audit::log('PRODUCT', $id, 'DEACTIVATE', 'Karta má väzby – deaktivovaná');
        flash('warning', 'Karta je použitá v dokladoch, preto bola iba deaktivovaná.');
    } else {
        DB::q('DELETE FROM stock_items WHERE product_id = :p AND company_id = :c', ['p' => $id, 'c' => $cid]);
        DB::q('DELETE FROM products WHERE id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
        Audit::log('PRODUCT', $id, 'DELETE', 'Zmazanie skladovej karty');
        flash('success', 'Skladová karta bola zmazaná.');
    }
    redirect(url('products'));
}

$units      = DB::all('SELECT id, code, name FROM units WHERE is_active = 1 ORDER BY code');
$categories = DB::all('SELECT id, code, name FROM product_categories WHERE company_id = :c AND is_active = 1 ORDER BY code', ['c' => $cid]);

/* ------------------------------ FORMULÁR ------------------------------ */
if ($a === 'new' || $a === 'edit') {
    Auth::require('product.edit');
    $id = get_int('id');
    $p  = $id ? DB::one('SELECT * FROM products WHERE id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]) : null;
    if ($id && !$p) {
        flash('danger', 'Skladová karta nebola nájdená.');
        redirect(url('products'));
    }
    /* kópia: formulár sa predvyplní podľa zdroja, kód zostane prázdny */
    if (!$p && get_int('from') && !empty($_SESSION['product_copy'])) {
        $src = $_SESSION['product_copy'];
        unset($_SESSION['product_copy']);
        if ((int)($src['company_id'] ?? 0) === $cid) {
            $p = $src;
            $p['id']   = 0;
            $p['code'] = '';
            $p['ean']  = '';
            $p['name'] = $src['name'] . ' (kópia)';
        }
    }
    if (!$p) {
        $p = ['id' => 0, 'code' => '', 'ean' => '', 'name' => '', 'description' => '', 'category_id' => null,
              'unit_id' => (int)($units[0]['id'] ?? 0), 'vat_rate' => 23, 'purchase_price' => 0, 'sale_price' => 0,
              'min_stock' => 0, 'max_stock' => 0, 'pack_size' => 0, 'default_supplier_id' => null, 'weight_kg' => 0, 'volume_m3' => 0, 'batch_tracked' => 0,
              'serial_tracked' => 0, 'allow_negative' => 0, 'default_location_id' => null, 'is_active' => 1];
    }
    $locations = DB::all(
        'SELECT l.id, l.code, w.code AS wh_code FROM locations l
         JOIN warehouses w ON w.id = l.warehouse_id
         WHERE w.company_id = :c AND l.is_active = 1 ORDER BY w.code, l.code',
        ['c' => $cid]
    );

    $PAGE_TITLE = $id ? 'Skladová karta – editácia' : 'Nová skladová karta';
    $PAGE_ICON  = 'box';
    $RIBBON['actions'] = [['Karta', array_values(array_filter([
        ['floppy-disk', 'Uložiť', '#', 'big', null, 'submit' => 'prForm'],
        $id ? ['rectangle-list', "Detail\nkarty", url('product_card', ['id' => $id]), 'big', null] : null,
        ['arrow-left', 'Späť na zoznam', url('products'), 'small', null],
    ]))]];
    include __DIR__ . '/../views/header.php';
    ?>
    <form method="post" class="hx-form" action="<?= url('products') ?>" id="prForm" data-main>
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">

      <div class="hx-sheet" data-sheet="product">
        <?= sheet_tabs([
            'basic'  => ['Základné údaje', 'circle-info'],
            'price'  => ['Ceny a DPH',     'tags'],
            'stock'  => ['Sklad',          'warehouse'],
            'props'  => ['Vlastnosti',     'sliders'],
        ]) ?>

        <div class="hx-sheet-body">

          <!-- ====================== ZÁKLADNÉ ====================== -->
          <div class="hx-sheet-page active" data-sheet-page="basic">
            <div class="row">
              <div class="col-md-3 mb-r"><label class="hx-req">Kód / katalógové číslo</label>
                <input name="code" class="form-control" required maxlength="40"
                       value="<?= h((string)$p['code']) ?>" style="text-transform:uppercase"></div>
              <div class="col-md-4 mb-r"><label>EAN / čiarový kód</label>
                <div class="input-group">
                  <input name="ean" id="eanBox" class="form-control" maxlength="20"
                         value="<?= h((string)$p['ean']) ?>">
                  <button class="btn btn-outline-secondary" type="button" id="genEan"
                          title="Vygenerovať vlastný EAN-13 z firemného prefixu">
                    <i class="fa-solid fa-wand-magic-sparkles"></i></button>
                </div>
                <small class="text-muted">Tovar bez kódu od výrobcu – kód si vygenerujte tlačidlom.</small></div>
              <div class="col-md-5 mb-r"><label class="hx-req">Názov</label>
                <input name="name" class="form-control" required maxlength="200"
                       value="<?= h((string)$p['name']) ?>"></div>

              <div class="col-md-5 mb-r"><label>Kategória</label>
                <select name="category_id" class="hx-sel form-select">
                  <option value="">— nezaradené —</option>
                  <?php foreach ($categories as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= (int)$p['category_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                      <?= h($c['code']) ?> – <?= h($c['name']) ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="col-md-4 mb-r"><label class="hx-req">Merná jednotka</label>
                <select name="unit_id" class="hx-sel form-select" required>
                  <?php foreach ($units as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= (int)$p['unit_id'] === (int)$u['id'] ? 'selected' : '' ?>>
                      <?= h($u['code']) ?> – <?= h($u['name']) ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="col-md-3 mb-r"><label>Stav karty</label>
                <div class="form-check" style="padding-top:5px">
                  <input class="form-check-input" type="checkbox" name="is_active" value="1" id="ia"
                         <?= (int)$p['is_active'] ? 'checked' : '' ?>>
                  <label class="form-check-label" for="ia">Aktívna karta</label>
                </div></div>

              <div class="col-12 mb-r"><label>Popis</label>
                <textarea name="description" class="form-control" rows="3"><?= h((string)$p['description']) ?></textarea></div>
            </div>
          </div>

          <!-- ======================= CENY ========================= -->
          <div class="hx-sheet-page" data-sheet-page="price">
            <div class="row">
              <div class="col-md-3 mb-r"><label>Nákupná cena</label>
                <?php if (can_cost()): ?>
                  <input name="purchase_price" type="number" step="0.0001"
                         class="form-control text-end" value="<?= h((string)$p['purchase_price']) ?>">
                <?php else: ?>
                  <input class="form-control text-end" value="•••" disabled
                         title="Na nákupné ceny nemáte oprávnenie">
                <?php endif; ?></div>
              <div class="col-md-3 mb-r"><label>Predajná cena</label>
                <input name="sale_price" type="number" step="0.0001"
                       class="form-control text-end" value="<?= h((string)$p['sale_price']) ?>"></div>
              <div class="col-md-3 mb-r"><label>DPH %</label>
                <input name="vat_rate" type="number" step="0.01"
                       class="form-control text-end" value="<?= h((string)$p['vat_rate']) ?>"></div>
            </div>
            <div class="hx-note">
              Toto sú ceny na karte. Cenníky podľa odberateľa a množstva sa vedú
              zvlášť v <em>Číselníky → Cenové úrovne</em> a majú pred touto cenou prednosť.
            </div>
          </div>

          <!-- ======================= SKLAD ======================== -->
          <div class="hx-sheet-page" data-sheet-page="stock">
            <div class="row">
              <div class="col-md-3 mb-r"><label>Minimálna zásoba</label>
                <input name="min_stock" type="number" step="0.001"
                       class="form-control text-end" value="<?= h((string)$p['min_stock']) ?>"></div>
              <div class="col-md-3 mb-r"><label>Maximálna zásoba</label>
                <input name="max_stock" type="number" step="0.001"
                       class="form-control text-end" value="<?= h((string)$p['max_stock']) ?>"></div>
              <div class="col-md-6 mb-r"><label>Hlavný dodávateľ</label>
                <select name="default_supplier_id" class="hx-sel form-select">
                  <option value="0">— nezadaný —</option>
                  <?php foreach (DB::all("SELECT id, code, name FROM partners WHERE company_id = :c
                         AND is_active = 1 AND partner_type IN ('SUPPLIER','BOTH') ORDER BY name",
                         ['c' => $cid]) as $sup): ?>
                    <option value="<?= (int)$sup['id'] ?>"
                      <?= (int)$p['default_supplier_id'] === (int)$sup['id'] ? 'selected' : '' ?>>
                      <?= h((string)$sup['code']) ?> – <?= h((string)$sup['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="text-muted" style="font-size:11px">Podľa neho sa delí návrh objednávky</div></div>

              <div class="col-md-6 mb-r"><label>Predvolená lokácia</label>
                <select name="default_location_id" class="hx-sel form-select">
                  <option value="">— žiadna —</option>
                  <?php foreach ($locations as $l): ?>
                    <option value="<?= (int)$l['id'] ?>" <?= (int)$p['default_location_id'] === (int)$l['id'] ? 'selected' : '' ?>>
                      <?= h($l['wh_code']) ?> / <?= h($l['code']) ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="col-md-6 mb-r"><label>Balenie (MJ v balení)</label>
                <input name="pack_size" type="number" step="0.001" class="form-control text-end"
                       value="<?= h((string)$p['pack_size']) ?>" placeholder="napr. 12">
                <div class="text-muted" style="font-size:11px">0 = nepoužíva sa; v termináli pribudne tlačidlo „+1 balenie"</div></div>
            </div>
            <div class="hx-note">
              Predvolená lokácia hovorí, kam tovar patrí. Pri príjme ju systém navrhne
              ako prvú (riadené zakladanie) – nie je to povinnosť, len návrh. Keď je plná,
              ponúkne miesto, kde tovar už leží, potom jeho zónu.
            </div>
          </div>

          <!-- ===================== VLASTNOSTI ===================== -->
          <div class="hx-sheet-page" data-sheet-page="props">
            <div class="row">
              <div class="col-md-3 mb-r"><label>Hmotnosť (kg)</label>
                <input name="weight_kg" type="number" step="0.001"
                       class="form-control text-end" value="<?= h((string)$p['weight_kg']) ?>"></div>
              <div class="col-md-3 mb-r"><label>Objem (m³)</label>
                <input name="volume_m3" type="number" step="0.0001"
                       class="form-control text-end" value="<?= h((string)$p['volume_m3']) ?>"></div>
            </div>
            <div class="hx-note">
              Z hmotnosti a objemu sa dopočítava váha zásielky a naplnenosť lokácií.
              Bez nich zostanú tieto prehľady prázdne.
            </div>

            <div class="row">
              <div class="col-md-6 mb-r">
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="batch_tracked" value="1" id="bt"
                         <?= (int)$p['batch_tracked'] ? 'checked' : '' ?>>
                  <label class="form-check-label" for="bt">Sledovať šarže</label></div>
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="serial_tracked" value="1" id="st"
                         <?= (int)$p['serial_tracked'] ? 'checked' : '' ?>>
                  <label class="form-check-label" for="st">Sledovať sériové čísla</label></div>
              </div>
              <div class="col-md-6 mb-r">
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="allow_negative" value="1" id="an"
                         <?= (int)($p['allow_negative'] ?? 0) ? 'checked' : '' ?>>
                  <label class="form-check-label" for="an">Povoliť výdaj do mínusu</label></div>
                <div class="text-muted" style="font-size:12px">Vydá sa aj bez zásoby – len používateľ s právom
                  <i>Výdaj do mínusu</i>. Záporný stav vyrovná príjem alebo inventúra.</div>
              </div>
            </div>
            <div class="hx-note">
              Sledovanie sa zapína pred prvým príjmom. Keď už tovar na sklade leží,
              staré pohyby šaržu ani sériové číslo nemajú a doplniť sa im nedá.
            </div>
          </div>

        </div>
      </div>
      <?= modal_save_button() ?>
    </form>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ------------------------------ ZOZNAM ------------------------------ */
$q       = get_str('q');
$catId   = get_int('cat');
$active  = get_str('active', '1');
$stockF  = get_str('stockf');

/* Filtrovanie a triedenie beží na serveri. Keby bežalo v prehliadači,
   hľadaný tovar z tretej strany by sa na prvej nikdy nenašiel a systém
   by tvrdil, že neexistuje. */
$grid = new GridQuery([
    'code'       => ['sql' => 'p.code',          'type' => 'text'],
    'name'       => ['sql' => 'p.name',          'type' => 'text'],
    'category'   => ['sql' => 'pc.name',         'type' => 'text'],
    'ean'        => ['sql' => 'p.ean',           'type' => 'text'],
    'unit'       => ['sql' => 'u.code',          'type' => 'text'],
    'on_hand'    => ['sql' => 'on_hand',         'type' => 'number', 'having' => true],
    'min_stock'  => ['sql' => 'p.min_stock',     'type' => 'number'],
    /* bez práva na nákupné ceny sa podľa nich nedá ani filtrovať či triediť (vyzradilo by ich to) */
    'purchase'   => ['sql' => can_cost() ? 'p.purchase_price' : '0', 'type' => 'number'],
    'sale'       => ['sql' => 'p.sale_price',    'type' => 'number'],
    'value'      => ['sql' => can_cost() ? 'stock_value' : '0', 'type' => 'number', 'having' => true],
]);
$perPage = $grid->perPage();
$page    = $grid->page();

$where  = ['p.company_id = :c'];
$params = ['c' => $cid];
if ($q !== '') {
    $where[] = '(p.code LIKE :q1 OR p.name LIKE :q2 OR p.ean LIKE :q3)';
    $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
}
if ($catId > 0) {
    $where[] = 'p.category_id = :cat';
    $params['cat'] = $catId;
}
if ($active !== '') {
    $where[] = 'p.is_active = :act';
    $params['act'] = (int)$active;
}
$having = '';
if ($stockF === 'positive') {
    $having = 'HAVING on_hand > 0';
} elseif ($stockF === 'zero') {
    $having = 'HAVING on_hand = 0';
} elseif ($stockF === 'low') {
    $having = 'HAVING p.min_stock > 0 AND on_hand < p.min_stock';
} elseif ($stockF === 'negative') {
    /* záporný stav aspoň na jednom regáli (súčet môže byť kladný) */
    $where[] = 'p.id IN (SELECT si2.product_id FROM stock_items si2 WHERE si2.company_id = :negc AND si2.quantity < 0)';
    $params['negc'] = $cid;
}
/* Zásoba na karte = zásoba na sklade z pätičky (alebo na povolených). */
$prWh     = wh_cond('si.warehouse_id');
$whereSql = implode(' AND ', $where) . $grid->whereSql($params);
$having   = $grid->havingSql($params, $having);

/* Spojenia a podmienka zvlášť: export pripája ešte dodávateľa a to
   musí byť pred WHERE, nie za ním. */
$sqlFrom = "FROM products p
            JOIN units u ON u.id = p.unit_id
            LEFT JOIN product_categories pc ON pc.id = p.category_id";

$sqlBase = "$sqlFrom WHERE $whereSql";

$rows = DB::all(
    "SELECT p.id, p.code, p.ean, p.name, p.purchase_price, p.sale_price, p.min_stock, p.is_active,
            u.code AS unit_code, pc.name AS category_name,
            COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS on_hand,
            COALESCE((SELECT SUM(si.quantity * si.avg_price) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS stock_value
     $sqlBase
     GROUP BY p.id, p.code, p.ean, p.name, p.purchase_price, p.sale_price, p.min_stock, p.is_active, u.code, pc.name
     $having
     ORDER BY " . $grid->orderSql('p.code ASC') . $grid->limitSql(),
    $params
);

if ($having !== '') {
    /* Keď sa filtruje podľa dopočítaného stĺpca, počet sa nedá zistiť
       obyčajným COUNT – podmienka platí až po zoskupení. */
    $total = (int)DB::val(
        "SELECT COUNT(*) FROM (SELECT p.id,
              COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS on_hand,
              COALESCE((SELECT SUM(si.quantity * si.avg_price) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS stock_value,
              p.min_stock
              $sqlBase GROUP BY p.id, p.min_stock $having) t",
        $params, 0
    );
} else {
    $total = (int)DB::val("SELECT COUNT(*) $sqlBase", $params, 0);
}

/* Čo sa nesie do stránkovania, exportu aj odkazov na triedenie. */
$flt = ['q' => $q, 'cat' => $catId, 'active' => $active, 'stockf' => $stockF]
     + $grid->queryArgs();

/* ---------- export do CSV ---------- */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    $all = DB::each(
        "SELECT p.code, p.ean, p.name, pc.name AS category_name, u.code AS unit_code,
                p.purchase_price, p.sale_price, p.vat_rate, p.min_stock, p.max_stock, p.pack_size,
                sup.name AS supplier_name, p.weight_kg, p.volume_m3, p.batch_tracked, p.is_active,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS on_hand,
                COALESCE((SELECT SUM(si.quantity * si.avg_price) FROM stock_items si WHERE si.product_id = p.id" . $prWh . "),0) AS stock_value
         $sqlFrom
         LEFT JOIN partners sup ON sup.id = p.default_supplier_id
         WHERE $whereSql
         GROUP BY p.id, p.code, p.ean, p.name, pc.name, u.code, p.purchase_price, p.sale_price,
                  p.vat_rate, p.min_stock, p.max_stock, p.pack_size, sup.name, p.weight_kg, p.volume_m3,
                  p.batch_tracked, p.is_active
         $having ORDER BY p.code LIMIT 200000", $params
    );
    if (!can_cost()) {
        /* nákupná cena a ocenenie zásoby len pre toho, kto na ne má právo */
        $all = (static function (iterable $src): Generator {
            foreach ($src as $r) {
                $r['purchase_price'] = '';
                $r['stock_value'] = '';
                yield $r;
            }
        })($all);
    }
    Audit::log('PRODUCT', 0, 'EXPORT', 'Export skladových kariet');
    Export::xlsx('tovar',
        ['Kód', 'EAN', 'Názov', 'Kategória', 'MJ', 'Nákupná cena', 'Predajná cena', 'DPH %',
         'Min. zásoba', 'Max. zásoba', 'Balenie', 'Dodávateľ', 'Hmotnosť', 'Objem', 'Šarže', 'Aktívna',
         'Na sklade', 'Hodnota zásoby'], $all);
}

$PAGE_TITLE = 'Tovar / skladové karty';
$PAGE_ICON  = 'box';
$PAGE_SUBTITLE = 'evidencia položiek';
$RIBBON['export'] = Export::url('products', $flt);
$RIBBON['labels'] = url('product_labels', ['cat' => $catId, 'q' => $q]);
$prKeep = ['q' => $q, 'cat' => $catId, 'active' => $active, 'stockf' => $stockF];
$prSt = [];
foreach (['positive' => ['boxes-stacked', 'Skladom'], 'zero' => ['box-open', 'Nulová zásoba'],
          'low' => ['triangle-exclamation', 'Pod minimom'], 'negative' => ['circle-minus', 'Záporná zásoba']] as $k => [$ic, $nm]) {
    $prSt[] = [$ic, $nm, url('products', ['stockf' => $stockF === $k ? '' : $k] + $prKeep), 'small', null,
               'on' => $stockF === $k];
}
$prAk = [];
foreach (['1' => ['circle-check', 'Aktívne'], '0' => ['circle-minus', 'Neaktívne'], '' => ['list', 'Všetky']] as $k => [$ic, $nm]) {
    $prAk[] = [$ic, $nm, url('products', ['active' => (string)$k] + $prKeep), 'small', null, 'on' => $active === (string)$k];
}
$RIBBON['actions'] = [['Zásoba', $prSt], ['Karty', $prAk]];
include __DIR__ . '/../views/header.php';
?>

<?php
$canBulk = Auth::can('product.bulk');

/* Hlavička mriežky vrátane filtrov sa vykresľuje zo šablóny – kľúče
   musia sedieť s tým, čo pozná GridQuery vyššie. Stĺpec s kľúčom null
   sa nefiltruje ani netriedi. */
$GRID_Q    = $grid;
$GRID_PAGE = 'products';
$GRID_KEEP = ['q' => $q, 'cat' => $catId, 'active' => $active, 'stockf' => $stockF];
$GRID_COLS = [];
if ($canBulk) {
    $GRID_COLS['__pick'] = ['', 'width' => 28];
}
$GRID_COLS += [
    'code'      => ['Kód',       'width' => 110],
    'name'      => ['Názov'],
    'category'  => ['Kategória', 'width' => 130],
    'ean'       => ['EAN',       'width' => 110],
    'unit'      => ['MJ',        'width' => 45],
    'on_hand'   => ['Na sklade', 'width' => 100, 'num' => true],
    'min_stock' => ['Minimum',   'width' => 90,  'num' => true],
    'purchase'  => ['Nákup',     'width' => 95,  'num' => true],
    'sale'      => ['Predaj',    'width' => 95,  'num' => true],
    'value'     => ['Hodnota',   'width' => 105, 'num' => true],
    '__act'     => ['Akcie',     'width' => 110],
];
include __DIR__ . '/../views/grid_form.php';
?>
<?php $prDel = []; ?>
<form method="post" id="bulkForm">
<?= csrf_field() ?>
<input type="hidden" name="bulk" value="1">
<?php if ($canBulk): ?>
<details class="hx-panel mb-2" id="bulkPanel">
  <summary class="hx-panel-head" style="cursor:pointer"><i class="fa-solid fa-pen-to-square"></i>
    Hromadná zmena označených kariet <span class="text-muted" id="bulkCnt" style="font-weight:400"></span></summary>
  <div class="hx-panel-body">
    <div class="text-muted mb-2" style="font-size:12px">Zaškrtnite, čo sa má zmeniť – ostatné zostane, ako je.
      Karty označte v prvom stĺpci zoznamu.</div>
    <div class="row g-2 align-items-center">
      <?php
      $bulkRow = static function (string $ch, string $label, string $field): void { ?>
        <div class="col-md-6 col-xl-4"><div class="input-group input-group-sm">
          <span class="input-group-text"><input class="form-check-input mt-0 me-1" type="checkbox" name="ch_<?= h($ch) ?>" value="1"
            id="ch_<?= h($ch) ?>"><label for="ch_<?= h($ch) ?>" style="min-width:120px"><?= h($label) ?></label></span>
          <?= $field ?></div></div>
      <?php };
      $catOpt = '<option value="0">— bez kategórie —</option>';
      foreach ($categories as $c) {
          $catOpt .= '<option value="' . (int)$c['id'] . '">' . h((string)$c['code']) . ' – ' . h((string)$c['name']) . '</option>';
      }
      $supOpt = '<option value="0">— žiadny —</option>';
      foreach (DB::all("SELECT id, code, name FROM partners WHERE company_id = :c AND is_active = 1
                         AND partner_type IN ('SUPPLIER','BOTH') ORDER BY name", ['c' => $cid]) as $sp) {
          $supOpt .= '<option value="' . (int)$sp['id'] . '">' . h((string)$sp['code']) . ' – ' . h((string)$sp['name']) . '</option>';
      }
      $yn = static fn(string $n) => '<select name="' . $n . '" class="form-select"><option value="1">áno</option><option value="0">nie</option></select>';
      $bulkRow('category', 'Kategória', '<select name="category_id" class="form-select">' . $catOpt . '</select>');
      $bulkRow('vat', 'DPH %', '<input name="vat_rate" class="form-control text-end" inputmode="decimal" value="23">');
      $bulkRow('min', 'Minimum', '<input name="min_stock" class="form-control text-end" inputmode="decimal" value="0">');
      $bulkRow('max', 'Maximum', '<input name="max_stock" class="form-control text-end" inputmode="decimal" value="0">');
      $bulkRow('supplier', 'Hlavný dodávateľ', '<select name="default_supplier_id" class="form-select">' . $supOpt . '</select>');
      $bulkRow('active', 'Aktívna karta', $yn('is_active'));
      $bulkRow('batch', 'Sledovať šarže', $yn('batch_tracked'));
      $bulkRow('negative', 'Výdaj do mínusu', $yn('allow_negative'));
      $bulkRow('price', 'Zmena ceny o %', '<select name="price_col" class="form-select" style="max-width:120px">'
          . '<option value="sale_price">predajná</option>' . (can_cost() ? '<option value="purchase_price">nákupná</option>' : '')
          . '</select><input name="price_pct" class="form-control text-end" inputmode="decimal" placeholder="napr. 5 alebo -10">');
      ?>
    </div>
    <button class="btn btn-primary btn-sm mt-2" data-confirm="Zmeniť označené karty?">
      <i class="fa-solid fa-check"></i> Zmeniť označené karty</button>
  </div>
</details>
<?php endif; ?>

<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php include __DIR__ . '/../views/grid_filters.php'; ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="<?= $canBulk ? 12 : 11 ?>" class="hx-empty">Neboli nájdené žiadne skladové karty zodpovedajúce filtru.</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r):
      $low = (float)$r['min_stock'] > 0 && (float)$r['on_hand'] < (float)$r['min_stock']; ?>
      <tr <?= (int)$r['is_active'] === 0 ? 'style="opacity:.55"' : '' ?>>
        <?php if ($canBulk): ?>
          <td class="text-center"><input type="checkbox" name="pick[]" class="pickOne"
                                         value="<?= (int)$r['id'] ?>"></td>
        <?php endif; ?>
        <td><a href="<?= url('product_card', ['id' => $r['id']]) ?>"><strong><?= h($r['code']) ?></strong></a></td>
        <td><?= h($r['name']) ?></td>
        <td><?= h((string)($r['category_name'] ?? '')) ?></td>
        <td><?= h((string)$r['ean']) ?></td>
        <td><?= h($r['unit_code']) ?></td>
        <td class="hx-num <?= $low ? 'text-danger fw-bold' : '' ?>"><?= fmt_qty($r['on_hand']) ?></td>
        <td class="hx-num"><?= fmt_qty($r['min_stock']) ?></td>
        <td class="hx-num"><?= fmt_cost($r['purchase_price'], 4) ?></td>
        <td class="hx-num"><?= fmt_money($r['sale_price'], 4) ?></td>
        <td class="hx-num"><?= fmt_cost($r['stock_value']) ?></td>
        <td>
          <a class="btn btn-sm btn-outline-secondary py-0 px-1" href="<?= url('product_card', ['id' => $r['id']]) ?>" title="Detail"><i class="fa-solid fa-eye"></i></a>
          <?php if (Auth::can('product.edit')): ?>
            <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('products', ['a' => 'edit', 'id' => $r['id']]) ?>" data-modal="Skladová karta" title="Upraviť"><i class="fa-solid fa-pen"></i></a>
          <?php endif; ?>
          <?php if (Auth::can('product.delete')): ?>
            <?php $prDel[] = (int)$r['id']; ?>
            <button type="submit" form="prDel<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                    data-confirm="Naozaj zmazať kartu <?= h($r['code']) ?>?" title="Zmazať"><i class="fa-solid fa-trash"></i></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
</form>
<?php /* Formuláre na mazanie stoja mimo hromadného formulára – vnorený
         formulár prehliadač ignoruje. Tlačidlo v riadku sa na ne
         odvoláva atribútom form="…". */
foreach ($prDel as $delId): ?>
  <form method="post" action="<?= url('products', ['a' => 'delete']) ?>" id="prDel<?= $delId ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $delId ?>">
  </form>
<?php endforeach; ?>
<?= paginator($total, $page, $perPage, 'products', $flt) ?>
<script>
/* Hlavička stĺpca s výberom je prázdna – doplníme do nej „označiť
   všetky", aby šablóna mriežky nemusela vedieť o hromadných zmenách. */
(function () {
  var th = document.querySelector('table[data-server-filter] thead tr:first-child th:first-child');
  if (!th || !document.querySelector('.pickOne')) { return; }
  th.innerHTML = '<input type="checkbox" id="pickAll" title="Označiť všetky">';
  th.className = 'text-center';
  th.querySelector('input').addEventListener('change', function () {
    var on = this.checked;
    document.querySelectorAll('.pickOne').forEach(function (c) { c.checked = on; });
    cnt();
  });
  function cnt() {
    var n = document.querySelectorAll('.pickOne:checked').length, el = document.getElementById('bulkCnt');
    if (el) { el.textContent = n ? '(' + n + ' označených)' : ''; }
    var pn = document.getElementById('bulkPanel');
    if (pn && n && !pn.open) { pn.open = true; }
  }
  document.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('pickOne')) { cnt(); } });
  /* pole s hodnotou zaškrtne aj „zmeniť" – nech sa nezabudne */
  document.querySelectorAll('#bulkPanel .input-group').forEach(function (g) {
    var ch = g.querySelector('input[type=checkbox]');
    g.querySelectorAll('select, input:not([type=checkbox])').forEach(function (f) {
      f.addEventListener('change', function () { ch.checked = true; });
    });
  });
}());
</script>

<?php include __DIR__ . '/../views/footer.php'; ?>
