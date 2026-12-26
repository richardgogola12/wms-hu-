<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Zadanie a oprava odberateľskej objednávky.
 *
 * Opraviť sa dá len rozpracovaná objednávka. Po potvrdení už systém drží
 * tovar odložený a menenie riadkov pod rukami by rezervácie rozhádzalo –
 * vtedy treba objednávku najprv vrátiť do rozpracovaných.
 */
Auth::require('sales.edit');
$cid = Auth::companyId();
$id  = get_int('id');

/* ------------------------------ ULOŽENIE ------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id   = post_int('id');
    $head = [
        'partner_id'       => post_int('partner_id') ?: null,
        /* Nová objednávka ide zo skladu v pätičke, rozpracovaná si svoj nechá. */
        'warehouse_id'     => $id > 0
            ? (int)DB::val("SELECT warehouse_id FROM orders WHERE id = :i AND company_id = :c AND order_type = 'SALES'",
                           ['i' => $id, 'c' => $cid], 0)
            : require_context_wh(url('sales')),
        'order_date'       => post_str('order_date') ?: date('Y-m-d'),
        'required_date'    => post_str('required_date') ?: null,
        'currency_id'      => post_int('currency_id') ?: null,
        'reference'        => post_str('reference'),
        'delivery_address' => post_str('delivery_address'),
        'note'             => post_str('note'),
    ];
    $head['exchange_rate'] = Money::rate($head['currency_id'], (string)$head['order_date']);

    $err = '';
    if (!$head['warehouse_id'] || !own_warehouse((int)$head['warehouse_id'])) {
        $err = 'Vyberte v pätičke sklad, z ktorého sa bude vydávať.';
    } elseif (!$head['partner_id']) {
        $err = 'Vyberte odberateľa.';
    } elseif ($head['currency_id'] && !Money::hasRate($head['currency_id'], (string)$head['order_date'])) {
        $err = 'Pre zvolenú menu nie je k dátumu objednávky zadaný kurz. Doplňte ho v číselníku mien.';
    }

    /* riadky prídu ako tri rovnako dlhé polia */
    $pids  = (array)($_POST['product_id'] ?? []);
    $qtys  = (array)($_POST['qty'] ?? []);
    $units = (array)($_POST['unit_id'] ?? []);
    $prcs  = (array)($_POST['price'] ?? []);
    $discs = (array)($_POST['disc'] ?? []);
    $notes = (array)($_POST['line_note'] ?? []);

    /* len karty vlastnej spoločnosti; čísla len konečné a rozumné (aj bez JavaScriptu) */
    $okPids = [];
    $askP = array_values(array_filter(array_map(static fn($v) => is_scalar($v) ? (int)$v : 0, $pids)));
    if ($askP) {
        foreach (DB::all('SELECT id FROM products WHERE company_id = :c AND id IN (' . implode(',', $askP) . ')', ['c' => $cid]) as $okr) {
            $okPids[(int)$okr['id']] = true;
        }
    }
    $numOf = static function ($v): float {
        $f = is_scalar($v) ? (float)str_replace([' ', ','], ['', '.'], (string)$v) : 0.0;
        return is_finite($f) && abs($f) <= 1e9 ? $f : 0.0;
    };
    $lines = [];
    foreach ($pids as $i => $pid) {
        $pid = is_scalar($pid) ? (int)$pid : 0;
        $qty = $numOf($qtys[$i] ?? 0);
        if ($pid <= 0 || $qty <= 0 || !isset($okPids[$pid])) {
            continue;
        }
        /* Jednotka je povinná – bez výberu platí evidenčná z karty. */
        $unitId = (int)($units[$i] ?? 0) ?: Units::baseFor($pid);
        $lines[] = [
            'product_id'   => $pid,
            'quantity'     => round($qty, 3),
            'unit_id'      => $unitId,
            'unit_factor'  => Units::factor($pid, $unitId),
            'unit_price'   => round(max(0.0, $numOf($prcs[$i] ?? 0)), 4),
            'discount_pct' => round(min(100.0, max(0.0, $numOf($discs[$i] ?? 0))), 3),
            'note'         => mb_substr(is_scalar($notes[$i] ?? '') ? (string)($notes[$i] ?? '') : '', 0, 200),
        ];
    }
    if ($err === '' && !$lines) {
        $err = 'Objednávka musí mať aspoň jednu položku s množstvom.';
    }

    if ($err !== '') {
        flash('danger', $err);
        redirect(url('sales_form', $id ? ['id' => $id] : []));
    }

    DB::begin();
    try {
        if ($id > 0) {
            $cur = SalesOrders::get($id);
            if (!$cur || (string)$cur['status'] !== 'DRAFT') {
                throw new RuntimeException('Opraviť sa dá len rozpracovaná objednávka.');
            }
            DB::update('orders', $head, 'id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            DB::q('DELETE FROM order_items WHERE order_id = :o', ['o' => $id]);
        } else {
            $id = retry_unique(static fn(): int => DB::insert('orders', $head + [
                'company_id' => $cid,
                'order_type' => 'SALES',
                'number'     => SalesOrders::nextNumber($cid),
                'status'     => 'DRAFT',
                'created_by' => Auth::id(),
            ]));
        }

        $no = 1;
        foreach ($lines as $l) {
            $net = $l['quantity'] * $l['unit_price'] * (1 - $l['discount_pct'] / 100);
            DB::insert('order_items', $l + [
                'order_id'   => $id,
                'line_no'    => $no++,
                'line_total' => round($net, 2),
            ]);
        }
        SalesOrders::recalc($id);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        flash('danger', 'Objednávku sa nepodarilo uložiť: ' . h($e->getMessage()));
        redirect(url('sales'));
    }

    Audit::log('SALESORDER', $id, 'SAVE', 'Uloženie odberateľskej objednávky');
    flash('success', 'Objednávka bola uložená.');
    redirect(url('sales_view', ['id' => $id]));
}

/* ------------------------------ NAČÍTANIE ----------------------------- */
$order = $id > 0 ? SalesOrders::get($id) : null;
if ($id > 0 && !$order) {
    flash('danger', 'Objednávka sa nenašla.');
    redirect(url('sales'));
}
if ($order) {
    Auth::requireWarehouse((int)$order['warehouse_id']);
}
if ($order && (string)$order['status'] !== 'DRAFT') {
    flash('warning', 'Potvrdenú objednávku nemožno meniť. Najprv ju vráťte medzi rozpracované.');
    redirect(url('sales_view', ['id' => $id]));
}

$items = $order ? SalesOrders::items($id) : [];
$order ??= [
    'number' => '(pridelí sa po uložení)', 'partner_id' => 0, 'warehouse_id' => 0,
    'order_date' => date('Y-m-d'), 'required_date' => '', 'currency_id' => Money::homeId(),
    'reference' => '', 'delivery_address' => '', 'note' => '',
];

$sfWh = $id > 0 ? (int)$order['warehouse_id'] : require_context_wh(url('sales'));
$RIBBON['actions'] = [['Objednávka', [
    ['floppy-disk', 'Uložiť', '#', 'big', null, 'submit' => 'soForm'],
    ['arrow-left', 'Späť na zoznam', url('sales'), 'small', null],
]]];
$partners   = DB::all(
    "SELECT id, code, name, price_level_id FROM partners
      WHERE company_id = :c AND is_active = 1 AND partner_type IN ('CUSTOMER','BOTH')
      ORDER BY name",
    ['c' => $cid]
);
/* Do výberu sa načítajú len karty, ktoré už sú na objednávke – ostatné sa
   hľadajú na serveri (pri desaťtisícoch kariet by stránka mala megabajty). */
$soPids = array_values(array_filter(array_map(static fn($it) => (int)$it['product_id'], $items ?? [])));
$products = $soPids ? DB::all(
    'SELECT id, code, name, sale_price, unit_id FROM products
      WHERE company_id = :c AND id IN (' . implode(',', array_map('intval', $soPids)) . ') ORDER BY code',
    ['c' => $cid]
) : [];

$PAGE_TITLE = $id ? 'Odberateľská objednávka – oprava' : 'Nová odberateľská objednávka';
$PAGE_ICON  = 'truck-fast';
include __DIR__ . '/../views/header.php';
?>

<form method="post" action="<?= url('sales_form') ?>" id="soForm" data-main>
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)$id ?>">

    <div class="hx-panel">
    <div class="hx-panel-body">
      <fieldset class="hx-fieldset"><legend>Hlavička</legend>
        <div class="row">
          <div class="col-md-2 mb-r"><label>Číslo</label>
            <input class="form-control" value="<?= h((string)$order['number']) ?>" disabled></div>
          <div class="col-md-4 mb-r"><label class="hx-req">Odberateľ</label>
            <select name="partner_id" class="hx-sel form-select" required>
              <option value="">— vyberte —</option>
              <?php foreach ($partners as $pa): ?>
                <option value="<?= (int)$pa['id'] ?>" <?= (int)$order['partner_id'] === (int)$pa['id'] ? 'selected' : '' ?>>
                  <?= h((string)$pa['code']) ?> – <?= h((string)$pa['name']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="col-md-3 mb-r"><label class="hx-req">Sklad</label>
            <?= wh_badge($id > 0 ? $sfWh : null) ?></div>
          <div class="col-md-3 mb-r"><label>Mena</label>
            <select name="currency_id" class="hx-sel form-select">
              <?php foreach (Money::all() as $cu): ?>
                <option value="<?= (int)$cu['id'] ?>" <?= (int)$order['currency_id'] === (int)$cu['id'] ? 'selected' : '' ?>>
                  <?= h((string)$cu['code']) ?></option>
              <?php endforeach; ?>
            </select></div>

          <div class="col-md-2 mb-r"><label>Dátum</label>
            <input type="date" name="order_date" class="form-control" value="<?= h((string)$order['order_date']) ?>"></div>
          <div class="col-md-2 mb-r"><label>Termín dodania</label>
            <input type="date" name="required_date" class="form-control" value="<?= h((string)($order['required_date'] ?? '')) ?>"></div>
          <div class="col-md-3 mb-r"><label>Číslo objednávky zákazníka</label>
            <input name="reference" class="form-control" maxlength="60" value="<?= h((string)$order['reference']) ?>"></div>
          <div class="col-md-5 mb-r"><label>Adresa dodania</label>
            <input name="delivery_address" class="form-control" maxlength="200"
                   placeholder="ak je iná než fakturačná"
                   value="<?= h((string)($order['delivery_address'] ?? '')) ?>"></div>
          <div class="col-12 mb-r"><label>Poznámka</label>
            <textarea name="note" class="form-control" rows="2"><?= h((string)$order['note']) ?></textarea></div>
        </div>
      </fieldset>

      <fieldset class="hx-fieldset"><legend>Položky</legend>
        <div class="hx-grid-wrap">
          <table class="hx-grid" id="soLines">
            <thead>
              <tr>
                <th style="width:34px">#</th>
                <th>Tovar</th>
                <th style="width:110px" class="hx-num">Množstvo</th>
                <th style="width:110px">MJ</th>
                <th style="width:110px" class="hx-num">Cena / MJ</th>
                <th style="width:80px" class="hx-num">Zľava %</th>
                <th style="width:110px" class="hx-num">Spolu</th>
                <th>Poznámka</th>
                <th style="width:34px"></th>
              </tr>
            </thead>
            <tbody>
            <?php
            $show = $items ?: [['product_id' => 0, 'quantity' => '', 'unit_id' => 0,
                                'unit_price' => '', 'discount_pct' => 0, 'note' => '']];
            foreach ($show as $i => $it): ?>
              <tr>
                <td class="hx-num"><?= $i + 1 ?></td>
                <td>
                  <select name="product_id[]" class="hx-sel form-select so-prod" data-remote="products"
                          data-warehouse="<?= (int)$sfWh ?>">
                    <option value="0">— vyberte tovar —</option>
                    <?php foreach ($products as $pr): if ((int)$pr['id'] !== (int)$it['product_id']) { continue; } ?>
                      <option value="<?= (int)$pr['id'] ?>"
                              data-price="<?= h((string)$pr['sale_price']) ?>"
                        <?= (int)$it['product_id'] === (int)$pr['id'] ? 'selected' : '' ?>>
                        <?= h((string)$pr['code']) ?> – <?= h((string)$pr['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td><input name="qty[]" class="form-control text-end so-qty" inputmode="decimal"
                           value="<?= h((string)$it['quantity']) ?>"></td>
                <td>
                  <select name="unit_id[]" class="hx-sel form-select so-unit">
                    <?php foreach ((int)$it['product_id'] ? Units::options((int)$it['product_id']) : [] as $uid => $ulabel): ?>
                      <option value="<?= (int)$uid ?>" <?= (int)($it['unit_id'] ?? 0) === (int)$uid ? 'selected' : '' ?>>
                        <?= h((string)$ulabel) ?></option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td><input name="price[]" class="form-control text-end so-price" inputmode="decimal"
                           value="<?= h((string)$it['unit_price']) ?>"></td>
                <td><input name="disc[]" class="form-control text-end so-disc" inputmode="decimal"
                           value="<?= h((string)($it['discount_pct'] ?? 0)) ?>"></td>
                <td class="hx-num so-total">—</td>
                <td><input name="line_note[]" class="form-control" maxlength="200"
                           value="<?= h((string)$it['note']) ?>"></td>
                <td><button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 so-del"
                            title="Odobrať riadok"><i class="fa-solid fa-xmark"></i></button></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
              <tr>
                <th colspan="6" class="text-end">Spolu</th>
                <th class="hx-num" id="soSum">—</th>
                <th colspan="2"></th>
              </tr>
            </tfoot>
          </table>
        </div>
        <button type="button" class="btn btn-outline-primary mt-2" id="soAdd">
          <i class="fa-solid fa-plus"></i> Pridať riadok</button>
      </fieldset>
    </div>
  </div>
</form>

<script>
/* Riadky objednávky: pridávanie, mazanie, prepočet súčtov a ceny podľa
   cenovej úrovne odberateľa. Cenu ťahá server, aby platili tie isté
   pravidlá ako pri uložení. */
(function () {
  const tb  = document.querySelector('#soLines tbody');
  const tok = document.querySelector('meta[name="csrf"]');

  function num(v) { return parseFloat(String(v).replace(',', '.')) || 0; }

  function recalc() {
    let sum = 0;
    tb.querySelectorAll('tr').forEach(function (tr) {
      const q = num(tr.querySelector('.so-qty').value);
      const p = num(tr.querySelector('.so-price').value);
      const d = num(tr.querySelector('.so-disc').value);
      const t = q * p * (1 - d / 100);
      sum += t;
      tr.querySelector('.so-total').textContent =
        q && p ? t.toLocaleString('sk-SK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—';
    });
    document.getElementById('soSum').textContent =
      sum.toLocaleString('sk-SK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  /** Doplní merné jednotky a cenu po výbere tovaru. */
  function fillProduct(tr) {
    const sel = tr.querySelector('.so-prod');
    const pid = parseInt(sel.value, 10) || 0;
    const partner = parseInt(document.querySelector('[name="partner_id"]').value, 10) || 0;
    if (!pid) { return; }

    const qty = num(tr.querySelector('.so-qty').value) || 1;
    fetch('index.php?p=api&act=price&product=' + pid + '&partner=' + partner + '&qty=' + qty)
      .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
      .then(function (d) {
        if (d.price !== undefined && !num(tr.querySelector('.so-price').value)) {
          tr.querySelector('.so-price').value = d.price;
          recalc();
        }
      })
      .catch(function () {
        /* server nedostupný – ponecháme predajnú cenu z karty */
        const o = sel.options[sel.selectedIndex];
        if (o && o.dataset.price && !num(tr.querySelector('.so-price').value)) {
          tr.querySelector('.so-price').value = o.dataset.price;
          recalc();
        }
      });

    fetch('index.php?p=api&act=units&product=' + pid)
      .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
      .then(function (d) {
        const u = tr.querySelector('.so-unit');
        const keep = u.value;
        u.innerHTML = '';
        (d.units || []).forEach(function (x) {
          const op = document.createElement('option');
          op.value = x.id;
          op.textContent = x.label;
          if (String(x.id) === keep || x.default) { op.selected = true; }
          u.appendChild(op);
        });
      })
      .catch(function () { /* jednotky zostanú tak, ako sú */ });
  }

  tb.addEventListener('input', recalc);
  tb.addEventListener('change', function (e) {
    if (e.target.classList.contains('so-prod')) { fillProduct(e.target.closest('tr')); }
    recalc();
  });
  tb.addEventListener('click', function (e) {
    const del = e.target.closest('.so-del');
    if (!del) { return; }
    if (tb.rows.length > 1) { del.closest('tr').remove(); } else {
      del.closest('tr').querySelectorAll('input').forEach(function (i) { i.value = ''; });
    }
    renumber();
    recalc();
  });

  function renumber() {
    Array.prototype.forEach.call(tb.rows, function (tr, i) {
      tr.cells[0].textContent = i + 1;
    });
  }

  document.getElementById('soAdd').addEventListener('click', function () {
    const tr = tb.rows[0].cloneNode(true);
    tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
    /* skopírované vyhľadávacie výbery sú „mŕtve" – vrátime pôvodné <select> a prepneme ich znova */
    tr.querySelectorAll('.hx-sel-wrap').forEach(function (w) {
      const s = w.querySelector('select');
      s.classList.remove('hx-sel-native');
      delete s.dataset.hxSel;
      w.parentNode.replaceChild(s, w);
    });
    const ps = tr.querySelector('.so-prod');
    Array.prototype.slice.call(ps.options).forEach(function (o) { if (o.value !== '0') { o.remove(); } });
    ps.selectedIndex = 0;
    tr.querySelector('.so-unit').innerHTML = '';
    tr.querySelector('.so-total').textContent = '—';
    tb.appendChild(tr);
    if (window.hxSelectScan) { window.hxSelectScan(tr); }
    renumber();
  });

  recalc();
}());
</script>

<?php include __DIR__ . '/../views/footer.php'; ?>
