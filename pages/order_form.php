<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
Auth::require('order.edit');
$cid = Auth::companyId();
$uid = Auth::id();
$id  = get_int('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');
    $id  = post_int('id') ?: $id;

    /* Každá zmena existujúcej objednávky prejde rovnakou kontrolou:
       patrí tejto firme, je to objednávka u dodávateľa (nie od odberateľa),
       ešte sa dá meniť a používateľ má prístup na jej sklad. */
    $ord = null;
    if ($id > 0) {
        $ord = DB::one("SELECT * FROM orders WHERE id = :i AND company_id = :c AND order_type = 'PURCHASE'",
                       ['i' => $id, 'c' => $cid]);
        if (!$ord) {
            flash('danger', 'Objednávka neexistuje.');
            redirect(url('orders'));
        }
        if (!in_array((string)$ord['status'], ['DRAFT', 'SENT', 'PARTIAL'], true)) {
            flash('danger', 'Objednávka je ' . mb_strtolower(Orders::statusName((string)$ord['status']))
                . ' – už sa nedá meniť.');
            redirect(url('order_view', ['id' => $id]));
        }
        if (!own_warehouse((int)$ord['warehouse_id'])) {
            flash('danger', 'Na sklad objednávky nemáte prístup.');
            redirect(url('orders'));
        }
    }

    /* ---------- hlavička ---------- */
    if ($act === 'save') {
        /* Nová objednávka ide na sklad z pätičky; existujúca si svoj sklad nechá. */
        $whId = $ord ? (int)$ord['warehouse_id'] : require_context_wh(url('orders'));

        /* Dodávateľ musí byť z tejto firmy a musí to byť dodávateľ. */
        $partnerId = post_int('partner_id');
        if ($partnerId > 0 && !(int)DB::val(
            "SELECT COUNT(*) FROM partners WHERE id = :p AND company_id = :c AND partner_type IN ('SUPPLIER','BOTH')",
            ['p' => $partnerId, 'c' => $cid], 0)) {
            flash('danger', 'Vyberte dodávateľa zo zoznamu.');
            redirect($ord ? url('order_form', ['id' => $id]) : url('order_form'));
        }
        $orderDate    = valid_date(post_str('order_date')) ?? date('Y-m-d');
        $expectedDate = valid_date(post_str('expected_date'));

        $data = [
            'warehouse_id'  => $whId,
            'partner_id'    => $partnerId ?: null,
            'order_date'    => $orderDate,
            'expected_date' => $expectedDate,
            'reference'     => mb_substr(post_str('reference'), 0, 100),
            'note'          => post_str('note'),
        ];
        if ($ord) {
            DB::update('orders', $data, 'id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            Audit::log('ORDER', $id, 'UPDATE', 'Úprava objednávky ' . $ord['number']);
            flash('success', 'Objednávka uložená.');
        } else {
            $data['company_id'] = $cid;
            $data['order_type'] = 'PURCHASE';
            $data['status']     = 'DRAFT';
            $data['created_by'] = $uid;
            /* Dvaja naraz by dostali rovnaké číslo – unikátny kľúč to zastaví
               a tu sa jednoducho skúsi ďalšie. */
            [$id, $number] = retry_unique(static function () use ($data, $cid): array {
                $data['number'] = Orders::nextNumber($cid);
                return [DB::insert('orders', $data), $data['number']];
            });
            Audit::log('ORDER', $id, 'CREATE', 'Vytvorenie objednávky ' . $number);
            flash('success', 'Objednávka <b>' . h($number) . '</b> vytvorená.');
        }
        redirect(url('order_form', ['id' => $id]));
    }

    if (!$ord) {
        redirect(url('orders'));
    }

    /* ---------- pridanie položky ---------- */
    if ($act === 'additem') {
        $pid = post_int('product_id');
        $qty = post_num('quantity');
        $prod = DB::one('SELECT * FROM products WHERE id = :i AND company_id = :c', ['i' => $pid, 'c' => $cid]);
        if (!$prod) {
            flash('danger', 'Vyberte tovar zo zoznamu.');
        } elseif ($qty <= 0) {
            flash('danger', 'Množstvo musí byť väčšie ako nula.');
        } else {
            $price = post_str('unit_price') !== ''
                ? post_num('unit_price')
                : Orders::priceFor($cid, $ord['partner_id'] ? (int)$ord['partner_id'] : null, $pid, $qty);
            $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM order_items WHERE order_id = :o',
                                   ['o' => $id], 1);
            DB::insert('order_items', [
                'order_id'   => $id,
                'line_no'    => $lineNo,
                'product_id' => $pid,
                'quantity'   => $qty,
                'unit_id'    => (int)$prod['unit_id'],
                'unit_price' => $price,
                'vat_rate'   => (float)$prod['vat_rate'],
                'line_total' => round($qty * $price, 2),
                'note'       => mb_substr(post_str('note'), 0, 255),
            ]);
            Orders::recalc($id);
            flash('success', 'Pridané: <b>' . h((string)$prod['code']) . '</b> · ' . fmt_qty($qty));
        }
        redirect(url('order_form', ['id' => $id]));
    }

    /* ---------- hromadná úprava položiek ---------- */
    if ($act === 'saveitems') {
        $qtys   = $_POST['qty']   ?? [];
        $prices = $_POST['price'] ?? [];
        $notes  = $_POST['inote'] ?? [];
        $partId = $ord['partner_id'] ? (int)$ord['partner_id'] : null;
        $zmazane = 0;
        $chyby   = [];
        foreach ((array)$qtys as $itemId => $qv) {
            $itemId = (int)$itemId;
            $item = DB::one('SELECT oi.*, p.code FROM order_items oi JOIN products p ON p.id = oi.product_id
                              WHERE oi.id = :i AND oi.order_id = :o', ['i' => $itemId, 'o' => $id]);
            if (!$item) {
                continue;
            }
            $qv  = round((float)str_replace(',', '.', (string)$qv), 3);
            $got = (float)$item['received_quantity'];
            /* Pod to, čo už prišlo, sa ísť nedá – prepočet by potom
               ukazoval viac prijatého ako objednaného. */
            if ($qv < $got - 0.0000001) {
                $chyby[] = h((string)$item['code']) . ': už prišlo ' . fmt_qty($got);
                continue;
            }
            /* Nula znamená „toto už nechcem" – riadok sa zmaže, ak z neho nič neprišlo. */
            if ($qv <= 0) {
                DB::q('DELETE FROM order_items WHERE id = :i AND order_id = :o', ['i' => $itemId, 'o' => $id]);
                $zmazane++;
                continue;
            }
            /* Cena: keď ju niekto prepísal, platí jeho. Keď ju nechal tak
               a zmenilo sa množstvo, prepočíta sa podľa cenníka dodávateľa
               (množstevné ceny). */
            $pRaw = trim((string)($prices[$itemId] ?? ''));
            $pv   = $pRaw === '' ? (float)$item['unit_price'] : (float)str_replace(',', '.', $pRaw);
            if (abs($pv - (float)$item['unit_price']) < 0.00005
                && abs($qv - (float)$item['quantity']) > 0.0000001) {
                $pv = Orders::priceFor($cid, $partId, (int)$item['product_id'], $qv);
            }
            DB::q('UPDATE order_items SET quantity = :q, unit_price = :p, line_total = :t, note = :n
                   WHERE id = :i AND order_id = :o',
                  ['q' => $qv, 'p' => round($pv, 4), 't' => round($qv * $pv, 2),
                   'n' => mb_substr((string)($notes[$itemId] ?? ''), 0, 255), 'i' => $itemId, 'o' => $id]);
        }
        Orders::recalc($id);
        Orders::refreshFulfillment($id);
        if ($chyby) {
            flash('warning', 'Niektoré položky sa nedajú znížiť pod prijaté množstvo: ' . implode(', ', $chyby));
        } else {
            flash('success', 'Položky uložené.' . ($zmazane ? ' Odstránených riadkov s nulou: ' . $zmazane . '.' : ''));
        }
        redirect(url('order_form', ['id' => $id]));
    }

    /* ---------- zmazanie položky ---------- */
    if ($act === 'delitem') {
        $got = (float)DB::val('SELECT received_quantity FROM order_items WHERE id = :i AND order_id = :o',
                              ['i' => post_int('item_id'), 'o' => $id], 0);
        if ($got > 0) {
            flash('danger', 'Z tejto položky už prišlo ' . fmt_qty($got) . ' – nedá sa zmazať, '
                . 'len znížiť na prijaté množstvo.');
            redirect(url('order_form', ['id' => $id]));
        }
        DB::q('DELETE FROM order_items WHERE id = :i AND order_id = :o',
              ['i' => post_int('item_id'), 'o' => $id]);
        Orders::recalc($id);
        Orders::refreshFulfillment($id);
        flash('info', 'Položka odstránená.');
        redirect(url('order_form', ['id' => $id]));
    }

    /* ---------- prevzatie návrhu z podlimitných zásob ---------- */
    if ($act === 'usesuggest') {
        $picked = $_POST['pick'] ?? [];
        $qtys   = $_POST['sq']   ?? [];
        $added  = 0;
        $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0) FROM order_items WHERE order_id = :o', ['o' => $id], 0);
        foreach ((array)$picked as $pid => $on) {
            $pid = (int)$pid;
            $qty = (float)str_replace(',', '.', (string)($qtys[$pid] ?? 0));
            if ($qty <= 0) {
                continue;
            }
            $prod = DB::one('SELECT * FROM products WHERE id = :i AND company_id = :c', ['i' => $pid, 'c' => $cid]);
            if (!$prod) {
                continue;
            }
            $sPrice = Orders::priceFor($cid, $ord['partner_id'] ? (int)$ord['partner_id'] : null, $pid, $qty);
            DB::insert('order_items', [
                'order_id'   => $id,
                'line_no'    => ++$lineNo,
                'product_id' => $pid,
                'quantity'   => $qty,
                'unit_id'    => (int)$prod['unit_id'],
                'unit_price' => $sPrice,
                'vat_rate'   => (float)$prod['vat_rate'],
                'line_total' => round($qty * $sPrice, 2),
                'note'       => 'Doplnenie podlimitnej zásoby',
            ]);
            $added++;
        }
        Orders::recalc($id);
        Audit::log('ORDER', $id, 'SUGGEST', 'Prevzatý návrh: ' . $added . ' položiek');
        flash($added ? 'success' : 'warning', $added
            ? 'Prevzatých položiek: <b>' . $added . '</b>'
            : 'Nebola vybraná žiadna položka.');
        redirect(url('order_form', ['id' => $id]));
    }
}

/* ===================================================================
 * ZOBRAZENIE
 * =================================================================== */
$ord = null;
if ($id > 0) {
    $ord = DB::one("SELECT * FROM orders WHERE id = :i AND company_id = :c AND order_type = 'PURCHASE'",
                   ['i' => $id, 'c' => $cid]);
    if (!$ord) {
        flash('danger', 'Objednávka neexistuje.');
        redirect(url('orders'));
    }
    Auth::requireWarehouse((int)$ord['warehouse_id']);
    if (!in_array((string)$ord['status'], ['DRAFT', 'SENT', 'PARTIAL'], true)) {
        flash('warning', 'Objednávka je ' . mb_strtolower(Orders::statusName((string)$ord['status']))
            . ' – otvorená len na čítanie.');
        redirect(url('order_view', ['id' => $id]));
    }
}

$ofWh = $ord ? (int)$ord['warehouse_id'] : require_context_wh(url('orders'));
$partners   = DB::all("SELECT id, code, name FROM partners WHERE company_id = :c AND is_active = 1
                       AND partner_type IN ('SUPPLIER','BOTH') ORDER BY name", ['c' => $cid]);
$RIBBON['actions'] = [['Objednávka', array_values(array_filter([
    ['floppy-disk', "Uložiť\nhlavičku", '#', 'big', null, 'submit' => 'ofHead'],
    $ord ? ['eye', "Detail\nobjednávky", url('order_view', ['id' => $id]), 'big', null] : null,
    ['arrow-left', 'Späť na zoznam', url('orders'), 'small', null],
]))]];

$PAGE_TITLE = $ord ? 'Objednávka ' . $ord['number'] : 'Nová objednávka';
$PAGE_ICON  = 'cart-shopping';
include __DIR__ . '/../views/header.php';
?>

<form method="post" class="hx-form" id="ofHead" data-main>
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="save">
  <input type="hidden" name="id" value="<?= (int)$id ?>">

  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-heading"></i> Hlavička objednávky</div>
    <div class="hx-panel-body">
      <div class="row">
        <div class="col-md-3 mb-r">
          <label class="hx-req">Sklad (kam sa má dodať)</label>
          <?= wh_badge($ord ? $ofWh : null) ?>
        </div>
        <div class="col-md-4 mb-r">
          <label>Dodávateľ</label>
          <select name="partner_id" class="hx-sel form-select">
            <option value="0">— nezadaný —</option>
            <?php foreach ($partners as $pa): ?>
              <option value="<?= (int)$pa['id'] ?>"
                <?= $ord && (int)$ord['partner_id'] === (int)$pa['id'] ? 'selected' : '' ?>>
                <?= h($pa['code']) ?> – <?= h($pa['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2 mb-r">
          <label class="hx-req">Dátum objednávky</label>
          <input type="date" name="order_date" class="form-control" required
                 value="<?= h((string)($ord['order_date'] ?? date('Y-m-d'))) ?>">
        </div>
        <div class="col-md-2 mb-r">
          <label>Očakávaná dodávka</label>
          <input type="date" name="expected_date" class="form-control"
                 value="<?= h((string)($ord['expected_date'] ?? '')) ?>">
        </div>
        <div class="col-md-3 mb-r">
          <label>Referencia</label>
          <input name="reference" class="form-control" maxlength="100"
                 value="<?= h((string)($ord['reference'] ?? '')) ?>">
        </div>
        <div class="col-md-9 mb-r">
          <label>Poznámka</label>
          <input name="note" class="form-control" value="<?= h((string)($ord['note'] ?? '')) ?>">
        </div>
      </div>
    </div>
  </div>
</form>

<?php if (!$ord): ?>
  <div class="alert alert-info hx-alert">
    <i class="fa-solid fa-circle-info"></i> Najprv uložte hlavičku, potom sa dajú pridávať položky.
  </div>
<?php else:
    $items = DB::all(
        'SELECT oi.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
         FROM order_items oi
         JOIN products p ON p.id = oi.product_id
         JOIN units u ON u.id = oi.unit_id
         WHERE oi.order_id = :o ORDER BY oi.line_no, oi.id', ['o' => $id]
    );
    $sumQty = 0.0;
    $sumVal = 0.0;
    foreach ($items as $it) {
        $sumQty += (float)$it['quantity'];
        $sumVal += (float)$it['line_total'];
    }
?>

  <!-- ============ NÁVRH Z PODLIMITNÝCH ZÁSOB ============ -->
  <?php if (get_int('suggest') === 1):
      $groups = Orders::suggestBySupplier($cid, (int)$ord['warehouse_id']);
      $sugCount = 0;
      foreach ($groups as $g) { $sugCount += count($g['items']); }
      $curSup = (int)($ord['partner_id'] ?? 0); ?>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="usesuggest">
      <input type="hidden" name="id" value="<?= $id ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-wand-magic-sparkles"></i>
          Návrh objednávky z podlimitných zásob (<?= $sugCount ?>)</div>
        <?php if ($curSup): ?>
          <div class="hx-panel-body" style="padding-bottom:0">
            <div class="alert alert-info py-2 mb-2" style="font-size:12px">
              <i class="fa-solid fa-circle-info"></i> Táto objednávka je pre konkrétneho dodávateľa –
              predvolene sú zaškrtnuté len položky, ktoré ho majú nastaveného ako hlavného.
              Pre ostatných dodávateľov si vytvorte samostatné objednávky.
            </div>
          </div>
        <?php endif; ?>
        <div class="hx-grid-wrap" style="max-height:460px;overflow-y:auto">
          <table class="hx-grid">
            <thead><tr>
              <th style="width:40px"></th>
              <th style="width:120px">Kód</th><th>Názov</th>
              <th style="width:100px" class="hx-num" title="na sklade bez odloženého a zablokovaného">Dostupné</th>
              <th style="width:80px" class="hx-num">Min.</th>
              <th style="width:80px" class="hx-num">Max.</th>
              <th style="width:120px" class="hx-num">Objednať</th>
            </tr></thead>
            <tbody>
            <?php if (!$sugCount): ?>
              <tr><td colspan="7" class="hx-empty">Žiadny tovar nie je pod minimom – netreba objednávať.</td></tr>
            <?php endif; ?>
            <?php foreach ($groups as $g):
                $gid = $g['partner'] ? (int)$g['partner']['id'] : 0;
                $mine = $curSup === 0 || $gid === $curSup; ?>
              <tr style="background:#eef2f6">
                <td colspan="7" style="font-weight:700">
                  <i class="fa-solid fa-truck"></i>
                  <?= $g['partner'] ? h((string)$g['partner']['name']) : 'Bez určeného dodávateľa' ?>
                  <span class="text-muted" style="font-weight:400">
                    · <?= count($g['items']) ?> položiek</span>
                  <?php if ($curSup && $gid === $curSup): ?>
                    <span class="badge bg-success">dodávateľ tejto objednávky</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php foreach ($g['items'] as $sgg):
                  $need   = (float)$sgg['need']; ?>
                <tr>
                  <td><input type="checkbox" class="form-check-input" name="pick[<?= (int)$sgg['id'] ?>]"
                             value="1" <?= $mine ? 'checked' : '' ?>></td>
                  <td><strong><?= h((string)$sgg['code']) ?></strong></td>
                  <td><?= h((string)$sgg['name']) ?></td>
                  <td class="hx-num text-danger"><?= fmt_qty($sgg['on_hand']) ?>
                    <?php if ((float)$sgg['on_order'] > 0): ?>
                      <div class="text-muted" style="font-size:10.5px">+ <?= fmt_qty($sgg['on_order']) ?> na ceste</div>
                    <?php endif; ?></td>
                  <td class="hx-num"><?= fmt_qty($sgg['min_stock']) ?></td>
                  <td class="hx-num"><?= fmt_qty($sgg['max_stock']) ?></td>
                  <td><input type="number" step="0.001" class="form-control text-end"
                             name="sq[<?= (int)$sgg['id'] ?>]"
                             value="<?= h(rtrim(rtrim(number_format($need, 3, '.', ''), '0'), '.')) ?>"></td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="hx-panel-body">
          <button class="btn btn-sm btn-success" <?= $sugCount ? '' : 'disabled' ?>>
            <i class="fa-solid fa-plus"></i> Pridať vybrané do objednávky</button>
          <a class="btn btn-sm btn-secondary" href="<?= url('order_form', ['id' => $id]) ?>">Preskočiť</a>
        </div>
      </div>
    </form>
  <?php endif; ?>

  <!-- ============ RÝCHLE PRIDANIE ============ -->
  <form method="post" class="hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="additem">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-plus"></i> Pridať položku</div>
      <div class="hx-panel-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-5">
            <label class="hx-req">Tovar</label>
            <input type="text" class="form-control" id="prodSearch" name="product_code" autocomplete="off"
                   data-product-search data-target-id="prodId"
                   data-warehouse="<?= (int)$ord['warehouse_id'] ?>"
                   placeholder="Kód, názov alebo EAN…">
            <input type="hidden" name="product_id" id="prodId">
          </div>
          <div class="col-md-2">
            <label class="hx-req">Množstvo</label>
            <input type="number" step="0.001" name="quantity" id="prodId_qty"
                   class="form-control text-end" value="1" required>
          </div>
          <div class="col-md-2">
            <label>Cena za MJ</label>
            <input type="number" step="0.0001" name="unit_price" id="prodId_price"
                   class="form-control text-end" placeholder="z cenníka">
          </div>
          <div class="col-md-2">
            <label>Poznámka</label>
            <input name="note" class="form-control" maxlength="255">
          </div>
          <div class="col-md-1">
            <button class="btn btn-success w-100"><i class="fa-solid fa-plus"></i></button>
          </div>
        </div>
      </div>
    </div>
  </form>

  <!-- ============ POLOŽKY ============ -->
  <form method="post" class="hx-form">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="saveitems">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-list-ol"></i> Položky objednávky (<?= count($items) ?>)</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:40px">#</th>
            <th style="width:120px">Kód</th>
            <th>Názov</th>
            <th style="width:50px">MJ</th>
            <th style="width:110px" class="hx-num">Objednané</th>
            <th style="width:100px" class="hx-num">Dodané</th>
            <th style="width:110px" class="hx-num">Cena / MJ</th>
            <th style="width:110px" class="hx-num">Spolu</th>
            <th style="width:160px">Poznámka</th>
            <th style="width:40px"></th>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="10" class="hx-empty">Objednávka zatiaľ nemá položky.</td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= (int)$it['line_no'] ?></td>
              <td><strong><?= h((string)$it['product_code']) ?></strong></td>
              <td><?= h((string)$it['product_name']) ?></td>
              <td><?= h((string)$it['unit_code']) ?></td>
              <td><input type="text" name="qty[<?= (int)$it['id'] ?>]" class="form-control text-end"
                         value="<?= h(rtrim(rtrim(number_format((float)$it['quantity'], 3, '.', ''), '0'), '.')) ?>"></td>
              <td class="hx-num <?= (float)$it['received_quantity'] > 0 ? 'text-success fw-bold' : 'text-muted' ?>">
                <?= fmt_qty($it['received_quantity']) ?></td>
              <td><input type="text" name="price[<?= (int)$it['id'] ?>]" class="form-control text-end"
                         value="<?= h(rtrim(rtrim(number_format((float)$it['unit_price'], 4, '.', ''), '0'), '.')) ?>"></td>
              <td class="hx-num"><?= fmt_money($it['line_total']) ?></td>
              <td><input name="inote[<?= (int)$it['id'] ?>]" class="form-control" maxlength="255"
                         value="<?= h((string)$it['note']) ?>"></td>
              <td>
                <button type="submit" form="delOi<?= (int)$it['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Odstrániť <?= h((string)$it['product_code']) ?>?"><i class="fa-solid fa-trash"></i></button>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr>
            <td colspan="4">SPOLU</td>
            <td class="hx-num"><?= fmt_qty($sumQty) ?></td>
            <td colspan="2"></td>
            <td class="hx-num"><?= fmt_money($sumVal) ?> EUR</td>
            <td colspan="2"></td>
          </tr></tfoot>
        </table>
      </div>
      <?php if ($items): ?>
        <div class="hx-panel-body">
          <button class="btn btn-sm btn-primary"><i class="fa-solid fa-floppy-disk"></i> Uložiť zmeny položiek</button>
          <a class="btn btn-sm btn-success" href="<?= url('order_view', ['id' => $id]) ?>">
            <i class="fa-solid fa-check"></i> Hotovo – prejsť na detail</a>
        </div>
      <?php endif; ?>
    </div>
  </form>

  <?php foreach ($items as $it): ?>
    <form method="post" id="delOi<?= (int)$it['id'] ?>" class="d-none">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="delitem">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
    </form>
  <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
