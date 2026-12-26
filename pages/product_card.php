<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$id  = get_int('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('product.edit');
    $act = post_str('act');
    $pid = post_int('id') ?: $id;

    /* ---------- čiarové kódy ---------- */
    if ($act === 'addcode') {
        $code = trim(post_str('code'));
        $pack = post_num('pack_qty') ?: 1;
        if ($code === '') {
            flash('danger', 'Zadajte čiarový kód.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM product_barcodes WHERE company_id = :c AND code = :k',
                               ['c' => $cid, 'k' => $code]) > 0) {
            flash('danger', 'Kód <b>' . h($code) . '</b> je už priradený inému tovaru.');
        } else {
            DB::insert('product_barcodes', [
                'company_id' => $cid, 'product_id' => $pid, 'code' => $code,
                'pack_qty' => $pack, 'note' => mb_substr(post_str('note'), 0, 100),
            ]);
            Audit::log('PRODUCT', $pid, 'BARCODE_ADD', 'Pridaný kód ' . $code . ' (' . fmt_qty($pack) . ' MJ)');
            flash('success', 'Kód <b>' . h($code) . '</b> pridaný.');
        }
        redirect(url('product_card', ['id' => $pid]));
    }
    if ($act === 'delcode') {
        DB::q('DELETE FROM product_barcodes WHERE id = :i AND product_id = :p AND company_id = :c',
              ['i' => post_int('code_id'), 'p' => $pid, 'c' => $cid]);
        flash('info', 'Kód odstránený.');
        redirect(url('product_card', ['id' => $pid]));
    }

    /* ---------- zloženie sady ---------- */
    if (in_array($act, ['addcomp', 'delcomp'], true)) {
        if (!Auth::can('product.edit')) {
            flash('danger', 'Na úpravu karty nemáte oprávnenie.');
            redirect(url('product_card', ['id' => $pid]));
        }
        if ($act === 'addcomp') {
            $r = Kits::setComponent($cid, $pid, post_int('component'),
                                    post_num('quantity'), post_str('compnote'));
        } else {
            $r = Kits::delComponent($cid, $pid, post_int('component'));
        }
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('product_card', ['id' => $pid]));
    }

    /* ---------- ceny dodávateľov ---------- */
    if (in_array($act, ['addprice', 'delprice'], true) && !can_cost()) {
        flash('danger', 'Na nákupné ceny nemáte oprávnenie.');
        redirect(url('product_card', ['id' => $pid]));
    }
    if ($act === 'addprice') {
        $partner = post_int('partner_id');
        if (!$partner) {
            flash('danger', 'Vyberte dodávateľa.');
        } else {
            $from = post_str('valid_from') ?: date('Y-m-d');
            /* predchádzajúcu platnú cenu uzavrieme dňom pred novou platnosťou */
            DB::q('UPDATE supplier_prices SET valid_to = DATE_SUB(:f, INTERVAL 1 DAY)
                   WHERE company_id = :c AND partner_id = :pa AND product_id = :p
                     AND valid_to IS NULL AND valid_from < :f2',
                  ['f' => $from, 'f2' => $from, 'c' => $cid, 'pa' => $partner, 'p' => $pid]);
            DB::insert('supplier_prices', [
                'company_id' => $cid, 'partner_id' => $partner, 'product_id' => $pid,
                'unit_price' => post_num('unit_price'), 'min_qty' => post_num('min_qty'),
                'valid_from' => $from,
                'supplier_code' => mb_substr(post_str('supplier_code'), 0, 60),
                'note' => mb_substr(post_str('pnote'), 0, 150),
                'created_by' => Auth::id(),
            ]);
            Audit::log('PRODUCT', $pid, 'PRICE_ADD', 'Nová cena dodávateľa platná od ' . $from);
            flash('success', 'Cena uložená.');
        }
        redirect(url('product_card', ['id' => $pid]));
    }
    if ($act === 'delprice') {
        DB::q('DELETE FROM supplier_prices WHERE id = :i AND product_id = :p AND company_id = :c',
              ['i' => post_int('price_id'), 'p' => $pid, 'c' => $cid]);
        flash('info', 'Cena odstránená.');
        redirect(url('product_card', ['id' => $pid]));
    }

    /* ---------- balenia a prepočet jednotiek ---------- */
    if ($act === 'addconv') {
        Auth::require('unit.edit');
        $unitId = post_int('conv_unit_id');
        $factor = (float)str_replace(',', '.', post_str('conv_factor'));
        $baseId = (int)DB::val('SELECT unit_id FROM products WHERE id = :p', ['p' => $pid]);
        if ($unitId <= 0 || $factor <= 0) {
            flash('danger', 'Vyberte jednotku a zadajte prevodné číslo väčšie ako nula.');
        } elseif ($unitId === $baseId) {
            flash('danger', 'Evidenčná jednotka karty prevod nepotrebuje – má vždy 1.');
        } else {
            $convId = Units::save([
                'product_id'   => $pid,
                'unit_id'      => $unitId,
                'base_unit_id' => $baseId,
                'factor'       => $factor,
                'ean'          => trim(post_str('conv_ean')),
                'weight_kg'    => post_num('conv_weight'),
                'volume_m3'    => post_num('conv_volume'),
                'use_purchase' => post_int('conv_purchase'),
                'use_sale'     => post_int('conv_sale'),
                'use_stock'    => post_int('conv_stock'),
            ]);
            foreach (['purchase', 'sale', 'stock'] as $purpose) {
                if (post_int('conv_' . $purpose)) {
                    Units::clearDefault($pid, $purpose, $convId);
                }
            }
            Audit::log('PRODUCT', $pid, 'UNIT_CONV',
                       'Balenie 1 ' . Units::code($unitId) . ' = ' . $factor . ' ' . Units::code($baseId));
            flash('success', 'Balenie bolo uložené.');
        }
        redirect(url('product_card', ['id' => $pid]));
    }
    if ($act === 'delconv') {
        Auth::require('unit.edit');
        DB::q('DELETE FROM unit_conversions WHERE id = :i AND product_id = :p AND company_id = :c',
              ['i' => post_int('conv_id'), 'p' => $pid, 'c' => $cid]);
        Units::forget();
        flash('info', 'Balenie odstránené.');
        redirect(url('product_card', ['id' => $pid]));
    }

    /* ---------- predajné ceny podľa cenových úrovní ---------- */
    if ($act === 'addlevel') {
        Auth::require('price.edit');
        $levelId = post_int('level_id');
        $price   = (float)str_replace(',', '.', post_str('level_price'));
        if ($levelId <= 0) {
            flash('danger', 'Vyberte cenovú úroveň.');
        } else {
            DB::insert('product_prices', [
                'company_id'     => $cid,
                'product_id'     => $pid,
                'price_level_id' => $levelId,
                'price'          => $price,
                'min_quantity'   => post_num('level_minqty'),
                'valid_from'     => post_str('level_from') ?: null,
                'valid_to'       => post_str('level_to') ?: null,
                'is_action'      => post_int('level_action') ? 1 : 0,
                'note'           => mb_substr(post_str('level_note'), 0, 100),
                'created_by'     => Auth::id(),
            ]);
            Audit::log('PRODUCT', $pid, 'PRICE_LEVEL', 'Cena v úrovni ' . $levelId . ': ' . $price);
            flash('success', 'Cena bola uložená.');
        }
        redirect(url('product_card', ['id' => $pid]));
    }
    if ($act === 'dellevel') {
        Auth::require('price.edit');
        DB::q('DELETE FROM product_prices WHERE id = :i AND product_id = :p AND company_id = :c',
              ['i' => post_int('pp_id'), 'p' => $pid, 'c' => $cid]);
        flash('info', 'Cena odstránená.');
        redirect(url('product_card', ['id' => $pid]));
    }
}

$p = DB::one(
    'SELECT p.*, u.code AS unit_code, u.name AS unit_name, pc.name AS category_name
     FROM products p
     JOIN units u ON u.id = p.unit_id
     LEFT JOIN product_categories pc ON pc.id = p.category_id
     WHERE p.id = :id AND p.company_id = :c',
    ['id' => $id, 'c' => $cid]
);
if (!$p) {
    flash('danger', 'Skladová karta nebola nájdená.');
    redirect(url('products'));
}

$stock = DB::all(
    'SELECT si.quantity, si.reserved_quantity, si.blocked_quantity,
            si.avg_price, si.batch_no, si.last_movement_at,
            w.code AS wh_code, w.name AS wh_name, l.code AS loc_code
     FROM stock_items si
     JOIN warehouses w ON w.id = si.warehouse_id
     LEFT JOIN locations l ON l.id = si.location_id
     WHERE si.company_id = :c AND si.product_id = :p AND si.quantity <> 0
     ORDER BY w.code, l.code, si.batch_no',
    ['c' => $cid, 'p' => $id]
);

$totQty = 0.0;
$totVal = 0.0;
foreach ($stock as $s) {
    $totQty += (float)$s['quantity'];
    $totVal += (float)$s['quantity'] * (float)$s['avg_price'];
}

$movs = DB::all(
    'SELECT m.*, w.code AS wh_code, d.number AS doc_number, d.id AS doc_id, us.full_name AS user_name, l.code AS loc_code
     FROM stock_movements m
     JOIN warehouses w ON w.id = m.warehouse_id
     LEFT JOIN documents d ON d.id = m.document_id
     LEFT JOIN locations l ON l.id = m.location_id
     JOIN users us ON us.id = m.created_by
     WHERE m.company_id = :c AND m.product_id = :p
     ORDER BY m.id DESC LIMIT 100',
    ['c' => $cid, 'p' => $id]
);

$stats = DB::one(
    "SELECT
        COALESCE(SUM(CASE WHEN movement_type='IN'  THEN quantity END),0) AS qty_in,
        COALESCE(SUM(CASE WHEN movement_type='OUT' THEN quantity END),0) AS qty_out,
        COUNT(*) AS mov_count,
        MAX(movement_date) AS last_date
     FROM stock_movements WHERE company_id = :c AND product_id = :p",
    ['c' => $cid, 'p' => $id]
) ?: ['qty_in' => 0, 'qty_out' => 0, 'mov_count' => 0, 'last_date' => null];

$PAGE_TITLE = 'Skladová karta ' . $p['code'];
$PAGE_ICON  = 'box';
$PAGE_SUBTITLE = (string)$p['name'];
$pcA = [];
if (Auth::can('product.edit')) {
    $pcA[] = ['pen', 'Upraviť', url('products', ['a' => 'edit', 'id' => $id]), 'big', null];
}
$pcA[] = ['arrow-left', 'Späť na zoznam', url('products'), 'small', null];
$pcD = [['arrows-up-down', "Všetky\npohyby", url('movements', ['product' => $id]), 'big', null]];
if (Auth::can('doc.in.edit')) {
    $pcD[] = ['inbox', 'Naskladniť', url('document_form', ['type' => 'PR', 'add_product' => $id]), 'small', null];
}
if (Auth::can('doc.out.edit')) {
    $pcD[] = ['arrow-up-from-bracket', 'Vyskladniť', url('document_form', ['type' => 'VY', 'add_product' => $id]), 'small', null];
}
$RIBBON['actions'] = [['Karta', $pcA], ['Pohyb', $pcD]];
$RIBBON['labels']  = url('product_labels', ['q' => (string)$p['code']]);
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2">
  <div class="col-lg-4">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Kmeňové údaje</div>
      <div class="hx-panel-body">
        <table class="table table-sm mb-0" style="font-size:12px">
          <tr><td class="text-muted" style="width:45%">Kód</td><td><strong><?= h($p['code']) ?></strong></td></tr>
          <tr><td class="text-muted">Názov</td><td><?= h($p['name']) ?></td></tr>
          <tr><td class="text-muted">EAN</td><td><?= h((string)$p['ean']) ?></td></tr>
          <tr><td class="text-muted">Kategória</td><td><?= h((string)($p['category_name'] ?? '—')) ?></td></tr>
          <tr><td class="text-muted">Merná jednotka</td><td><?= h($p['unit_code']) ?> (<?= h($p['unit_name']) ?>)</td></tr>
          <?php if (can_cost()): ?>
            <tr><td class="text-muted">Nákupná cena</td><td><?= fmt_money($p['purchase_price'], 4) ?> EUR</td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Predajná cena</td><td><?= fmt_money($p['sale_price'], 4) ?> EUR</td></tr>
          <tr><td class="text-muted">DPH</td><td><?= fmt_money($p['vat_rate']) ?> %</td></tr>
          <tr><td class="text-muted">Min. / max. zásoba</td><td><?= fmt_qty($p['min_stock']) ?> / <?= fmt_qty($p['max_stock']) ?></td></tr>
          <tr><td class="text-muted">Hmotnosť / objem</td><td><?= fmt_qty($p['weight_kg']) ?> kg / <?= fmt_qty($p['volume_m3'], 4) ?> m³</td></tr>
          <tr><td class="text-muted">Šarže / sériové č.</td>
              <td><?= (int)$p['batch_tracked'] ? 'áno' : 'nie' ?> / <?= (int)$p['serial_tracked'] ? 'áno' : 'nie' ?></td></tr>
          <tr><td class="text-muted">Výdaj do mínusu</td>
              <td><?= (int)($p['allow_negative'] ?? 0) ? '<b class="text-danger">povolený</b>' : 'nie' ?></td></tr>
          <tr><td class="text-muted">Stav karty</td>
              <td><?= (int)$p['is_active'] ? '<span class="hx-status st-posted">Aktívna</span>' : '<span class="hx-status st-cancelled">Neaktívna</span>' ?></td></tr>
          <tr><td class="text-muted">Vytvorená</td><td><?= h(fmt_datetime($p['created_at'])) ?></td></tr>
        </table>
      </div>
    </div>

    <div class="row g-2">
      <div class="col-6"><div class="hx-kpi k-green"><span class="k-label">Celkom prijaté</span><span class="k-value" style="font-size:17px"><?= fmt_qty($stats['qty_in']) ?></span><span class="k-sub"><?= h($p['unit_code']) ?></span></div></div>
      <div class="col-6"><div class="hx-kpi k-red"><span class="k-label">Celkom vydané</span><span class="k-value" style="font-size:17px"><?= fmt_qty($stats['qty_out']) ?></span><span class="k-sub"><?= h($p['unit_code']) ?></span></div></div>
      <div class="col-6"><div class="hx-kpi"><span class="k-label">Počet pohybov</span><span class="k-value" style="font-size:17px"><?= (int)$stats['mov_count'] ?></span><span class="k-sub">záznamov</span></div></div>
      <div class="col-6"><div class="hx-kpi k-amber"><span class="k-label">Posledný pohyb</span><span class="k-value" style="font-size:14px"><?= h(fmt_date($stats['last_date'])) ?: '—' ?></span><span class="k-sub">dátum</span></div></div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-clipboard-list"></i> Stav zásob podľa skladov a lokácií</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Sklad</th><th>Lokácia</th><th>Šarža</th>
            <th class="hx-num">Množstvo</th><th class="hx-num">Rezervované</th>
            <th class="hx-num">Blokované</th>
            <th class="hx-num">Priem. cena</th><th class="hx-num">Hodnota</th><th>Posledný pohyb</th>
          </tr></thead>
          <tbody>
          <?php if (!$stock): ?>
            <tr><td colspan="9" class="hx-empty">Tovar nie je momentálne na žiadnom sklade.</td></tr>
          <?php endif; ?>
          <?php foreach ($stock as $s): ?>
            <tr>
              <td><strong><?= h($s['wh_code']) ?></strong> <?= h($s['wh_name']) ?></td>
              <td><?= h((string)($s['loc_code'] ?? '—')) ?></td>
              <td><?= h((string)$s['batch_no']) ?: '—' ?></td>
              <td class="hx-num"><strong><?= fmt_qty($s['quantity']) ?></strong></td>
              <td class="hx-num"><?= fmt_qty($s['reserved_quantity']) ?></td>
              <td class="hx-num <?= (float)($s['blocked_quantity'] ?? 0) > 0 ? 'text-danger fw-bold' : '' ?>">
                <?= fmt_qty($s['blocked_quantity'] ?? 0) ?></td>
              <td class="hx-num"><?= fmt_cost($s['avg_price'], 4) ?></td>
              <td class="hx-num"><?= fmt_cost((float)$s['quantity'] * (float)$s['avg_price']) ?></td>
              <td><?= h(fmt_datetime($s['last_movement_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <?php if ($stock): ?>
          <tfoot><tr>
            <td colspan="3">SPOLU</td>
            <td class="hx-num"><?= fmt_qty($totQty) ?></td>
            <td colspan="3"></td>
            <td class="hx-num"><?= fmt_cost($totVal) ?> EUR</td>
            <td></td>
          </tr></tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>

    <?php
    /* Zloženie sady – panel je tu len vtedy, keď karta sadou je alebo sa
       ňou má stať. Zloženie sa upravuje tu, montuje sa v Montáži sád. */
    $pcKitComps = Kits::components($id, Context::warehouseId());
    $pcKitEdit  = Auth::can('product.edit');
    ?>
    <?php if ($pcKitComps || $pcKitEdit): ?>
    <div class="hx-panel">
      <div class="hx-panel-head">
        <i class="fa-solid fa-boxes-packing"></i> Zloženie sady
        <?php if ($pcKitComps): ?>
          <a class="btn btn-sm btn-outline-primary" style="margin-left:auto"
             href="<?= url('kits', ['product' => $id]) ?>">
            <i class="fa-solid fa-screwdriver-wrench"></i> Montovať</a>
        <?php endif; ?>
      </div>
      <?php if ($pcKitComps): ?>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:110px">Karta</th><th>Komponent</th>
            <th class="hx-num" style="width:100px">Na sadu</th>
            <th class="hx-num" style="width:100px">Voľné</th>
            <th>Poznámka</th>
            <?php if ($pcKitEdit): ?><th style="width:40px"></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php foreach ($pcKitComps as $pcC): ?>
            <tr>
              <td><a href="<?= url('product_card', ['id' => (int)$pcC['component_product_id']]) ?>">
                <?= h((string)$pcC['component_code']) ?></a></td>
              <td><?= h((string)$pcC['component_name']) ?></td>
              <td class="hx-num"><?= fmt_qty($pcC['quantity']) ?>
                <?= h((string)($pcC['unit_code'] ?? '')) ?></td>
              <td class="hx-num"><?= fmt_qty($pcC['available']) ?></td>
              <td><?= h((string)$pcC['note']) ?></td>
              <?php if ($pcKitEdit): ?>
                <td>
                  <form method="post" onsubmit="return confirm('Odobrať komponent zo zloženia?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="delcomp">
                    <input type="hidden" name="component" value="<?= (int)$pcC['component_product_id'] ?>">
                    <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať">
                      <i class="fa-solid fa-xmark"></i></button>
                  </form>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <?php if ($pcKitEdit): ?>
      <form method="post" class="hx-panel-body"
            <?= $pcKitComps ? 'style="border-top:1px solid var(--hx-border)"' : '' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="addcomp">
        <div class="row g-2">
          <div class="col-md-7">
            <label>Komponent</label>
            <select name="component" class="hx-sel form-select" required>
              <option value="">— vyberte kartu —</option>
              <?php foreach (DB::all(
                  'SELECT id, code, name FROM products
                    WHERE company_id = :c AND is_active = 1 AND id <> :p
                    ORDER BY code LIMIT 2000', ['c' => $cid, 'p' => $id]) as $pcP): ?>
                <option value="<?= (int)$pcP['id'] ?>">
                  <?= h((string)$pcP['code']) ?> – <?= h((string)$pcP['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <label>Na jednu sadu</label>
            <input name="quantity" class="form-control text-end" inputmode="decimal"
                   value="1" required>
          </div>
          <div class="col-md-3">
            <label>Poznámka</label>
            <input name="compnote" class="form-control" maxlength="120">
          </div>
        </div>
        <div style="margin-top:8px">
          <button class="btn btn-success btn-sm">
            <i class="fa-solid fa-plus"></i> Pridať do zloženia</button>
        </div>
        <div class="text-muted" style="font-size:11px;margin-top:4px">
          Keď karta má zloženie, dá sa montovať a rozoberať v
          <a href="<?= url('kits') ?>">Sklad → Montáž sád</a>. Montáž urobí
          výdajku na komponenty a príjemku na sadu; cenu preberie z pohybov.
        </div>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php
    /* Sériové čísla karty – len keď ich karta sleduje, inak by panel
       zbytočne zaberal miesto. */
    $pcSerials = (int)($p['serial_tracked'] ?? 0) === 1 && Auth::can('serial.view')
        ? DB::all(
            "SELECT sn.*, w.code AS wh_code, l.code AS loc_code
               FROM serial_numbers sn
               LEFT JOIN warehouses w ON w.id = sn.warehouse_id
               LEFT JOIN locations  l ON l.id = sn.location_id
              WHERE sn.company_id = :c AND sn.product_id = :p
              ORDER BY (sn.status <> 'IN_STOCK'), sn.serial_no
              LIMIT 50",
            ['c' => $cid, 'p' => $id]
          )
        : [];
    $pcSerialTotal = (int)($p['serial_tracked'] ?? 0) === 1
        ? (int)DB::val('SELECT COUNT(*) FROM serial_numbers
                         WHERE company_id = :c AND product_id = :p',
                       ['c' => $cid, 'p' => $id], 0)
        : 0;
    ?>
    <?php if ($pcSerials): ?>
    <div class="hx-panel">
      <div class="hx-panel-head">
        <i class="fa-solid fa-barcode"></i> Sériové čísla
        <?php if ($pcSerialTotal > count($pcSerials)): ?>
          <span style="margin-left:auto;font-size:11px;font-weight:400">
            zobrazených <?= count($pcSerials) ?> z <?= $pcSerialTotal ?></span>
        <?php endif; ?>
      </div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:160px">Číslo</th><th style="width:110px">Stav</th>
            <th style="width:70px">Sklad</th><th style="width:100px">Lokácia</th>
            <th style="width:100px">Prijaté</th><th style="width:100px">Odišlo</th>
          </tr></thead>
          <tbody>
          <?php foreach ($pcSerials as $pcS): ?>
            <tr>
              <td><a href="<?= url('serials', ['q' => (string)$pcS['serial_no']]) ?>">
                <?= h((string)$pcS['serial_no']) ?></a></td>
              <td><span class="hx-st <?= h(Serials::statusBadge((string)$pcS['status'])) ?>">
                <?= h(Serials::statusName((string)$pcS['status'])) ?></span></td>
              <td><?= h((string)($pcS['wh_code'] ?? '—')) ?></td>
              <td><?= h((string)($pcS['loc_code'] ?? '—')) ?></td>
              <td><?= $pcS['in_date'] ? h(fmt_date($pcS['in_date'])) : '—' ?></td>
              <td><?= $pcS['out_date'] ? h(fmt_date($pcS['out_date'])) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
        Celú evidenciu aj vyhľadávanie podľa čísla nájdete v
        <a href="<?= url('serials') ?>">Sklad → Sériové čísla</a>.
      </div>
    </div>
    <?php endif; ?>

    <?php $pcBlocks = Blocking::forProduct($cid, $id); ?>
    <?php if ($pcBlocks): ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-ban"></i> Blokovaná zásoba</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Sklad</th><th>Lokácia</th><th>Šarža</th><th class="hx-num">Množstvo</th>
            <th>Dôvod</th><th>Popis</th><th>Odkedy</th>
          </tr></thead>
          <tbody>
          <?php foreach ($pcBlocks as $pcB): ?>
            <tr>
              <td><?= h((string)($pcB['warehouse_name'] ?? '')) ?></td>
              <td><?= h((string)($pcB['location_code'] ?? 'bez lokácie')) ?></td>
              <td><?= h((string)$pcB['batch_no']) ?: '—' ?></td>
              <td class="hx-num text-danger fw-bold"><?= fmt_qty($pcB['quantity']) ?></td>
              <td><?= h(Blocking::kindName((string)$pcB['kind'])) ?></td>
              <td><?= h((string)$pcB['reason']) ?></td>
              <td><?= h(fmt_datetime($pcB['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
        Tento tovar sa z uvedených miest nedá vydať ani vychystať.
        Blokovanie sa uvoľňuje v <a href="<?= url('blocked') ?>">Sklad → Blokovaná zásoba</a>.
      </div>
    </div>
    <?php endif; ?>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-clock-rotate-left"></i> História pohybov (posledných 100)</div>
      <div class="hx-grid-wrap" style="max-height:420px;overflow-y:auto">
        <table class="hx-grid">
          <thead><tr>
            <th>Dátum</th><th>Doklad</th><th>Typ</th><th>Sklad</th><th>Lokácia</th>
            <th class="hx-num">Pohyb</th><th class="hx-num">Pred</th><th class="hx-num">Po</th>
            <th class="hx-num">Cena</th><th>Používateľ</th>
          </tr></thead>
          <tbody>
          <?php if (!$movs): ?>
            <tr><td colspan="10" class="hx-empty">Zatiaľ neboli zaznamenané žiadne pohyby.</td></tr>
          <?php endif; ?>
          <?php foreach ($movs as $m): $in = $m['movement_type'] === 'IN'; ?>
            <tr>
              <td><?= h(fmt_date($m['movement_date'])) ?></td>
              <td><?php if ($m['doc_id']): ?><a href="<?= url('document_view', ['id' => $m['doc_id']]) ?>"><?= h((string)$m['doc_number']) ?></a><?php else: ?>—<?php endif; ?></td>
              <td><?= h(doc_type_name((string)$m['doc_type'])) ?></td>
              <td><?= h($m['wh_code']) ?></td>
              <td><?= h((string)($m['loc_code'] ?? '—')) ?></td>
              <td class="hx-num" style="color:<?= $in ? '#2e7d32' : '#b3261e' ?>">
                <strong><?= $in ? '+' : '−' ?><?= fmt_qty($m['quantity']) ?></strong></td>
              <td class="hx-num text-muted"><?= fmt_qty($m['quantity_before']) ?></td>
              <td class="hx-num"><?= fmt_qty($m['quantity_after']) ?></td>
              <td class="hx-num"><?= fmt_money($m['unit_price'], 4) ?></td>
              <td><?= h($m['user_name']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php
$barcodes = DB::all('SELECT * FROM product_barcodes WHERE company_id = :c AND product_id = :p ORDER BY pack_qty, code',
                    ['c' => $cid, 'p' => $id]);
$prices = DB::all(
    'SELECT sp.*, pa.name AS partner_name, pa.code AS partner_code
     FROM supplier_prices sp JOIN partners pa ON pa.id = sp.partner_id
     WHERE sp.company_id = :c AND sp.product_id = :p
     ORDER BY (sp.valid_to IS NOT NULL), sp.valid_from DESC LIMIT 40',
    ['c' => $cid, 'p' => $id]);
$suppliers = DB::all("SELECT id, code, name FROM partners WHERE company_id = :c AND is_active = 1
                      AND partner_type IN ('SUPPLIER','BOTH') ORDER BY name", ['c' => $cid]);
$canEdit = Auth::can('product.edit');

/* balenia karty – prepočet na evidenčnú jednotku */
$convs = DB::all(
    'SELECT c.*, u.code AS unit_code, u.name AS unit_name
       FROM unit_conversions c JOIN units u ON u.id = c.unit_id
      WHERE c.company_id = :c AND c.product_id = :p
      ORDER BY c.factor',
    ['c' => $cid, 'p' => $id]
);

/* predajné ceny podľa cenových úrovní */
$levelPrices = DB::all(
    'SELECT pp.*, l.code AS level_code, l.name AS level_name, cu.code AS currency_code
       FROM product_prices pp
       JOIN price_levels l ON l.id = pp.price_level_id
       LEFT JOIN currencies cu ON cu.id = l.currency_id
      WHERE pp.company_id = :c AND pp.product_id = :p
      ORDER BY l.sort_order, pp.is_action DESC, pp.min_quantity',
    ['c' => $cid, 'p' => $id]
);
/* a k tomu, čo z nich dnes naozaj vyjde */
$effective = Pricing::forProduct($id);
?>

<div class="row">
  <!-- ============ ČIAROVÉ KÓDY ============ -->
  <div class="col-lg-6">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-barcode"></i>
        Čiarové kódy (<?= count($barcodes) ?>)</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th>Kód</th><th style="width:110px" class="hx-num">MJ v balení</th>
            <th style="width:150px">Popis</th><?php if ($canEdit): ?><th style="width:40px"></th><?php endif; ?></tr></thead>
          <tbody>
          <?php if (!$barcodes): ?>
            <tr><td colspan="4" class="hx-empty">Karta nemá žiadny čiarový kód.</td></tr>
          <?php endif; ?>
          <?php foreach ($barcodes as $bc): ?>
            <tr>
              <td><strong><?= h((string)$bc['code']) ?></strong></td>
              <td class="hx-num"><?= fmt_qty($bc['pack_qty']) ?>
                <?= (float)$bc['pack_qty'] > 1 ? '<span class="badge bg-warning text-dark">balenie</span>' : '' ?></td>
              <td class="text-muted"><?= h((string)$bc['note']) ?></td>
              <?php if ($canEdit): ?>
                <td><button type="submit" form="dc<?= (int)$bc['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Odstrániť kód <?= h((string)$bc['code']) ?>?"><i class="fa-solid fa-trash"></i></button></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canEdit): ?>
        <div class="hx-panel-body">
          <form method="post" class="hx-form row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addcode">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-4"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" maxlength="60" required></div>
            <div class="col-md-3"><label>MJ v balení</label>
              <input type="number" step="0.001" name="pack_qty" class="form-control text-end" value="1"></div>
            <div class="col-md-3"><label>Popis</label>
              <input name="note" class="form-control" maxlength="100" placeholder="kartón, kód dodávateľa…"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-success w-100"><i class="fa-solid fa-plus"></i></button></div>
          </form>
          <div class="text-muted mt-2" style="font-size:11.5px">
            <i class="fa-solid fa-circle-info"></i> Naskenovanie kódu s balením väčším než 1 započíta
            v termináli rovno celé balenie – skladník nemusí rátať kusy.
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ============ BALENIA / PREPOČET JEDNOTIEK ============ -->
  <div class="col-lg-6">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-boxes-packing"></i> Balenia a prepočet jednotiek
        <small class="ms-2 text-muted">evidenčná jednotka: <?= h((string)$p['unit_code']) ?></small></div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:110px">Balenie</th>
            <th style="width:120px" class="hx-num">= koľko <?= h((string)$p['unit_code']) ?></th>
            <th style="width:140px">Čiarový kód</th>
            <th>Predvolené pre</th>
            <?php if ($canEdit): ?><th style="width:40px"></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php if (!$convs): ?>
            <tr><td colspan="5" class="hx-empty">
              Karta sa zadáva len v <?= h((string)$p['unit_code']) ?>. Pridajte balenie, ak sa objednáva
              alebo expeduje po kartónoch či paletách.</td></tr>
          <?php endif; ?>
          <?php foreach ($convs as $cv):
              $use = [];
              if ((int)$cv['use_purchase']) { $use[] = 'nákup'; }
              if ((int)$cv['use_sale'])     { $use[] = 'predaj'; }
              if ((int)$cv['use_stock'])    { $use[] = 'sklad'; }
          ?>
            <tr>
              <td><strong>1 <?= h((string)$cv['unit_code']) ?></strong>
                <span class="text-muted" style="font-size:11px"><?= h((string)$cv['unit_name']) ?></span></td>
              <td class="hx-num"><?= h(number_format((float)$cv['factor'], 3, ',', ' ')) ?></td>
              <td><?= $cv['ean'] ? '<code>' . h((string)$cv['ean']) . '</code>' : '<span class="text-muted">—</span>' ?></td>
              <td><?= $use ? h(implode(', ', $use)) : '<span class="text-muted">—</span>' ?></td>
              <?php if ($canEdit): ?>
                <td><button type="submit" form="dcv<?= (int)$cv['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                            data-confirm="Zmazať balenie <?= h((string)$cv['unit_code']) ?>?">
                      <i class="fa-solid fa-trash"></i></button></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canEdit && Auth::can('unit.edit')): ?>
        <div class="hx-panel-body">
          <form method="post" class="row g-1 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addconv">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-4"><label class="small">Jednotka</label>
              <select name="conv_unit_id" class="form-select form-select-sm" required>
                <option value="">— vyberte —</option>
                <?php foreach (Units::all() as $un): if ((int)$un['id'] === (int)$p['unit_id']) { continue; } ?>
                  <option value="<?= (int)$un['id'] ?>"><?= h($un['code']) ?> – <?= h($un['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-3"><label class="small">= <?= h((string)$p['unit_code']) ?></label>
              <input name="conv_factor" class="form-control form-control-sm text-end" required placeholder="12"></div>
            <div class="col-5"><label class="small">Čiarový kód balenia</label>
              <input name="conv_ean" class="form-control form-control-sm" maxlength="20"></div>
            <div class="col-4"><label class="small">Hmotnosť (kg)</label>
              <input name="conv_weight" type="number" step="0.001" class="form-control form-control-sm text-end" value="0"></div>
            <div class="col-4"><label class="small">Objem (m³)</label>
              <input name="conv_volume" type="number" step="0.0001" class="form-control form-control-sm text-end" value="0"></div>
            <div class="col-4 d-flex align-items-end">
              <button class="btn btn-sm btn-success w-100"><i class="fa-solid fa-plus"></i> Pridať</button></div>
            <div class="col-12 mt-1">
              <span class="small text-muted me-2">Predvolené pre:</span>
              <?php foreach ([['purchase', 'nákup'], ['sale', 'predaj'], ['stock', 'sklad']] as [$k, $lbl]): ?>
                <div class="form-check form-check-inline">
                  <input class="form-check-input" type="checkbox" name="conv_<?= $k ?>" value="1" id="cv<?= $k ?>">
                  <label class="form-check-label small" for="cv<?= $k ?>"><?= h($lbl) ?></label></div>
              <?php endforeach; ?>
            </div>
          </form>
          <p class="text-muted small mb-0 mt-2">
            Na sklad sa vždy zapíše množstvo v <?= h((string)$p['unit_code']) ?>. Balenie je len
            spôsob, ako ho zadať – zadáte 3 kartóny a systém naskladní zodpovedajúci počet.
          </p>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ============ PREDAJNÉ CENY PODĽA ÚROVNÍ ============ -->
  <div class="col-lg-6">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-money-bill-wave"></i> Predajné ceny</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Cenová úroveň</th>
            <th style="width:110px" class="hx-num">Dnes platí</th>
            <th>Odkiaľ</th>
          </tr></thead>
          <tbody>
          <?php foreach ($effective as $ef): ?>
            <tr>
              <td><strong><?= h((string)$ef['level']['code']) ?></strong>
                <span class="text-muted" style="font-size:11px"><?= h((string)$ef['level']['name']) ?></span></td>
              <td class="hx-num"><strong><?= h(Money::fmt((float)$ef['price'], $ef['currency'])) ?></strong></td>
              <td style="font-size:11.5px"><?= h((string)$ef['source']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$effective): ?>
            <tr><td colspan="3" class="hx-empty">Nie sú nastavené žiadne cenové úrovne.</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if ($levelPrices): ?>
        <div class="hx-panel-head" style="border-top:1px solid var(--hx-border)">
          <i class="fa-solid fa-list"></i> Cenník a akcie</div>
        <div class="hx-grid-wrap">
          <table class="hx-grid">
            <thead><tr>
              <th style="width:90px">Úroveň</th>
              <th style="width:95px" class="hx-num">Cena</th>
              <th style="width:80px" class="hx-num">Od množ.</th>
              <th style="width:150px">Platnosť</th>
              <?php if ($canEdit): ?><th style="width:40px"></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($levelPrices as $lp): ?>
              <tr <?= (int)$lp['is_action'] ? 'style="background:#fff6e5"' : '' ?>>
                <td><?= h((string)$lp['level_code']) ?>
                  <?php if ((int)$lp['is_action']): ?><span class="hx-status st-confirmed">akcia</span><?php endif; ?></td>
                <td class="hx-num"><strong><?= fmt_money($lp['price'], 4) ?></strong></td>
                <td class="hx-num"><?= (float)$lp['min_quantity'] > 0 ? fmt_qty($lp['min_quantity']) : '—' ?></td>
                <td style="font-size:11.5px">
                  <?= $lp['valid_from'] ? 'od ' . h(fmt_date($lp['valid_from'])) : 'bez obmedzenia' ?>
                  <?= $lp['valid_to'] ? '<br>do ' . h(fmt_date($lp['valid_to'])) : '' ?></td>
                <?php if ($canEdit): ?>
                  <td><button type="submit" form="dlp<?= (int)$lp['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                              data-confirm="Zmazať cenu?"><i class="fa-solid fa-trash"></i></button></td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($canEdit && Auth::can('price.edit')): ?>
        <div class="hx-panel-body">
          <form method="post" class="row g-1 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addlevel">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-5"><label class="small">Cenová úroveň</label>
              <select name="level_id" class="form-select form-select-sm" required>
                <?php foreach (Pricing::levels() as $lv): ?>
                  <option value="<?= (int)$lv['id'] ?>"><?= h($lv['code']) ?> – <?= h($lv['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-4"><label class="small">Cena</label>
              <input name="level_price" class="form-control form-control-sm text-end" required></div>
            <div class="col-3"><label class="small">Od množstva</label>
              <input name="level_minqty" type="number" step="0.001" class="form-control form-control-sm text-end" value="0"></div>
            <div class="col-4"><label class="small">Platí od</label>
              <input name="level_from" type="date" class="form-control form-control-sm"></div>
            <div class="col-4"><label class="small">Platí do</label>
              <input name="level_to" type="date" class="form-control form-control-sm"></div>
            <div class="col-4 d-flex align-items-end">
              <button class="btn btn-sm btn-success w-100"><i class="fa-solid fa-plus"></i> Pridať</button></div>
            <div class="col-12 mt-1">
              <div class="form-check form-check-inline">
                <input class="form-check-input" type="checkbox" name="level_action" value="1" id="lvact">
                <label class="form-check-label small" for="lvact">Akcia – prebije bežnú cenu</label></div>
              <input name="level_note" class="form-control form-control-sm d-inline-block" style="width:200px"
                     maxlength="100" placeholder="poznámka">
            </div>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ============ CENY DODÁVATEĽOV ============ -->
  <?php if (can_cost()): ?>
  <div class="col-lg-6">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-tags"></i> Ceny dodávateľov</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th>Dodávateľ</th><th style="width:95px" class="hx-num">Cena</th>
            <th style="width:80px" class="hx-num">Od množ.</th><th style="width:150px">Platnosť</th>
            <?php if ($canEdit): ?><th style="width:40px"></th><?php endif; ?></tr></thead>
          <tbody>
          <?php if (!$prices): ?>
            <tr><td colspan="5" class="hx-empty">Zatiaľ bez cenníka – použije sa nákupná cena z karty.</td></tr>
          <?php endif; ?>
          <?php foreach ($prices as $pr):
              $active = $pr['valid_to'] === null && strtotime((string)$pr['valid_from']) <= time(); ?>
            <tr <?= $active ? 'style="background:#eefaf1"' : '' ?>>
              <td><?= h((string)$pr['partner_name']) ?>
                <?= $pr['supplier_code'] ? '<br><span class="text-muted" style="font-size:11px">'
                    . h((string)$pr['supplier_code']) . '</span>' : '' ?></td>
              <td class="hx-num"><strong><?= fmt_money($pr['unit_price'], 4) ?></strong></td>
              <td class="hx-num"><?= (float)$pr['min_qty'] > 0 ? fmt_qty($pr['min_qty']) : '—' ?></td>
              <td style="font-size:11.5px">
                od <?= h(fmt_date($pr['valid_from'])) ?>
                <?= $pr['valid_to'] ? '<br>do ' . h(fmt_date($pr['valid_to'])) : '<br><span class="text-success">platná</span>' ?>
              </td>
              <?php if ($canEdit): ?>
                <td><button type="submit" form="dp<?= (int)$pr['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Odstrániť tento cenový záznam?"><i class="fa-solid fa-trash"></i></button></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($canEdit && $suppliers): ?>
        <div class="hx-panel-body">
          <form method="post" class="hx-form row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addprice">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-4"><label class="hx-req">Dodávateľ</label>
              <select name="partner_id" class="hx-sel form-select" required>
                <option value="0">— vyberte —</option>
                <?php foreach ($suppliers as $sp): ?>
                  <option value="<?= (int)$sp['id'] ?>"
                    <?= (int)$p['default_supplier_id'] === (int)$sp['id'] ? 'selected' : '' ?>>
                    <?= h((string)$sp['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-md-2"><label class="hx-req">Cena</label>
              <input type="number" step="0.0001" name="unit_price" class="form-control text-end" required></div>
            <div class="col-md-2"><label>Od množstva</label>
              <input type="number" step="0.001" name="min_qty" class="form-control text-end" value="0"></div>
            <div class="col-md-2"><label>Platí od</label>
              <input type="date" name="valid_from" class="form-control" value="<?= h(date('Y-m-d')) ?>"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-success w-100"><i class="fa-solid fa-plus"></i></button></div>
            <div class="col-md-6"><label>Kód u dodávateľa</label>
              <input name="supplier_code" class="form-control" maxlength="60"></div>
            <div class="col-md-6"><label>Poznámka</label>
              <input name="pnote" class="form-control" maxlength="150"></div>
          </form>
          <div class="text-muted mt-2" style="font-size:11.5px">
            <i class="fa-solid fa-circle-info"></i> Nová cena automaticky ukončí platnosť predchádzajúcej,
            takže vzniká história – vidíte, za koľko ste tovar kupovali kedysi.
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php if ($canEdit): ?>
  <?php foreach ($barcodes as $bc): ?>
    <form method="post" id="dc<?= (int)$bc['id'] ?>" class="d-none"><?= csrf_field() ?>
      <input type="hidden" name="act" value="delcode"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="code_id" value="<?= (int)$bc['id'] ?>"></form>
  <?php endforeach; ?>
  <?php foreach ($prices as $pr): ?>
    <form method="post" id="dp<?= (int)$pr['id'] ?>" class="d-none"><?= csrf_field() ?>
      <input type="hidden" name="act" value="delprice"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="price_id" value="<?= (int)$pr['id'] ?>"></form>
  <?php endforeach; ?>
  <?php foreach ($convs as $cv): ?>
    <form method="post" id="dcv<?= (int)$cv['id'] ?>" class="d-none"><?= csrf_field() ?>
      <input type="hidden" name="act" value="delconv"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="conv_id" value="<?= (int)$cv['id'] ?>"></form>
  <?php endforeach; ?>
  <?php foreach ($levelPrices as $lp): ?>
    <form method="post" id="dlp<?= (int)$lp['id'] ?>" class="d-none"><?= csrf_field() ?>
      <input type="hidden" name="act" value="dellevel"><input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="pp_id" value="<?= (int)$lp['id'] ?>"></form>
  <?php endforeach; ?>
<?php endif; ?>


<?php
/* Prílohy a komentáre – ten istý panel ako na ostatných detailoch. */
$NOTES_ENTITY = 'PRODUCT';
$NOTES_ID = (int)($id ?? 0);
include __DIR__ . '/../views/notes.php';
?>

<?php include __DIR__ . '/../views/footer.php'; ?>
