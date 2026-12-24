<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Detail odberateľskej objednávky.
 *
 * Tu sa objednávka potvrdí (tovar sa odloží bokom), vytvorí sa z nej
 * výdajka a vidno, čo z nej už odišlo a čo ešte chýba na sklade.
 */
Auth::require('sales.view');
$cid = Auth::companyId();
$id  = get_int('id');

$order = SalesOrders::get($id);
if (!$order || (int)$order['company_id'] !== $cid) {
    flash('danger', 'Objednávka sa nenašla.');
    redirect(url('sales'));
}
Auth::requireWarehouse((int)$order['warehouse_id']);

/* ------------------------------- AKCIE -------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('sales.edit');
    $act = post_str('act');

    if ($act === 'confirm') {
        $r = SalesOrders::confirm($id, Auth::id());
        flash($r['ok'] ? 'success' : 'danger', $r['message']);

    } elseif ($act === 'reopen') {
        if ((string)$order['status'] !== 'CONFIRMED') {
            flash('warning', 'Medzi rozpracované sa dá vrátiť len potvrdená objednávka, z ktorej ešte nič neodišlo.');
        } else {
            DB::begin();
            try {
                SalesOrders::release($id);
                DB::q("UPDATE orders SET status = 'DRAFT', confirmed_at = NULL WHERE id = :o", ['o' => $id]);
                DB::commit();
                Audit::log('SALESORDER', $id, 'REOPEN', 'Objednávka vrátená medzi rozpracované');
                flash('success', 'Objednávka je späť medzi rozpracovanými, odložený tovar sa uvoľnil.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Nepodarilo sa: ' . h($e->getMessage()));
            }
        }

    } elseif ($act === 'reserve') {
        DB::begin();
        try {
            $r = SalesOrders::reserve($id);
            DB::commit();
            flash($r['missing'] ? 'warning' : 'success',
                $r['reserved'] > 0
                    ? 'Odložené ďalšie množstvo: ' . fmt_qty($r['reserved']) . '.'
                    : 'Nebolo čo odložiť – buď je už všetko odložené, alebo tovar na sklade nie je.');
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Rezervácia zlyhala: ' . h($e->getMessage()));
        }

    } elseif ($act === 'issue') {
        $r = SalesOrders::createIssue($id, Auth::id());
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        if ($r['ok']) {
            redirect(url('document_view', ['id' => $r['doc_id']]));
        }

    } elseif ($act === 'cancel') {
        $r = SalesOrders::cancel($id, Auth::id(), post_str('reason'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    }
    redirect(url('sales_view', ['id' => $id]));
}

$order  = SalesOrders::get($id);
$items  = SalesOrders::items($id, (int)$order['warehouse_id']);
$status = (string)$order['status'];

/* výdajky, ktoré z objednávky vznikli */
$docs = DB::all(
    "SELECT id, number, doc_date, status, total_quantity
       FROM documents WHERE sales_order_id = :o ORDER BY id",
    ['o' => $id]
);

$canEdit = Auth::can('sales.edit');
$sumNet  = 0.0;
foreach ($items as $it) {
    $sumNet += (float)$it['line_total'];
}

$PAGE_TITLE    = 'Objednávka ' . (string)$order['number'];
$PAGE_ICON     = 'truck-fast';
$PAGE_SUBTITLE = (string)($order['partner_name'] ?? '');
$RIBBON['print'] = url('sales_print', ['id' => $id]);
$svA = [];
if ($canEdit && $status === 'DRAFT') {
    $svA[] = ['pen', 'Opraviť', url('sales_form', ['id' => $id]), 'big', null];
    $svA[] = ['lock', "Potvrdiť a\nodložiť tovar", '#', 'big', null, 'post' => ['act' => 'confirm']];
}
if ($canEdit && in_array($status, ['CONFIRMED', 'PARTIAL'], true)) {
    $svA[] = ['arrow-up-from-bracket', "Vytvoriť\nvýdajku", '#', 'big', null, 'post' => ['act' => 'issue']];
    $svA[] = ['boxes-packing', 'Doodložiť tovar', '#', 'small', null, 'post' => ['act' => 'reserve']];
}
if ($canEdit && $status === 'CONFIRMED') {
    $svA[] = ['rotate-left', 'Späť na rozpracovanú', '#', 'small', null, 'post' => ['act' => 'reopen'],
              'confirm' => 'Vrátiť objednávku medzi rozpracované? Odložený tovar sa uvoľní.'];
}
if ($canEdit && !in_array($status, ['CANCELLED', 'COMPLETED'], true)) {
    $svA[] = ['ban', 'Zrušiť objednávku', '#', 'small', null, 'toggle' => 'soCancel', 'danger' => true];
}
$svA[] = ['arrow-left', 'Späť na zoznam', url('sales'), 'small', null];
$RIBBON['actions'] = [['Spracovanie', $svA]];
include __DIR__ . '/../views/header.php';
?>

<?php if ($canEdit && !in_array($status, ['CANCELLED', 'COMPLETED'], true)): ?>
  <div class="hx-panel mb-2" id="soCancel" hidden>
    <div class="hx-panel-body">
      <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?><input type="hidden" name="act" value="cancel">
        <div class="col-md-8"><label>Dôvod zrušenia</label>
          <input name="reason" class="form-control" maxlength="200" placeholder="napr. zákazník odstúpil"></div>
        <div class="col-md-4">
          <button class="btn btn-danger w-100"
                  data-confirm="Naozaj zrušiť objednávku? Odložený tovar sa vráti medzi voľný.">
            <i class="fa-solid fa-ban"></i> Zrušiť objednávku</button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Stav</span>
    <span class="k-value" style="font-size:16px"><?= Orders::statusBadge($status) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Termín dodania</span>
    <span class="k-value"><?= $order['required_date'] ? h(fmt_date($order['required_date'])) : '—' ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Položiek</span>
    <span class="k-value"><?= (int)$order['item_count'] ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Hodnota bez DPH</span>
    <span class="k-value"><?= fmt_money($sumNet) ?></span>
    <span class="k-sub"><?= h((string)($order['currency_code'] ?? Money::homeCode())) ?></span></div></div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Položky objednávky</div>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead>
        <tr>
          <th style="width:34px">#</th>
          <th style="width:110px">Kód</th>
          <th>Názov</th>
          <th style="width:100px" class="hx-num">Objednané</th>
          <th style="width:70px">MJ</th>
          <th style="width:100px" class="hx-num">Odložené</th>
          <th style="width:100px" class="hx-num">Vydané</th>
          <th style="width:110px" class="hx-num">Zostáva</th>
          <th style="width:100px" class="hx-num">Cena / MJ</th>
          <th style="width:80px" class="hx-num">Zľava</th>
          <th style="width:110px" class="hx-num">Spolu</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$items): ?>
        <tr><td colspan="11" class="hx-empty">Objednávka nemá položky.</td></tr>
      <?php endif; ?>
      <?php foreach ($items as $i => $it):
          $need = (float)$it['quantity'] * (float)($it['unit_factor'] ?: 1);
          $sent = (float)$it['delivered_quantity'];
          $rest = round($need - $sent, 3);
          $free = (float)($it['on_hand'] ?? 0);
          $short = $rest > 0 && $free + 0.0000001 < $rest; ?>
        <tr>
          <td class="hx-num"><?= $i + 1 ?></td>
          <td><a href="<?= url('product_card', ['id' => (int)$it['product_id']]) ?>"><?= h((string)$it['product_code']) ?></a></td>
          <td><?= h((string)$it['product_name']) ?></td>
          <td class="hx-num"><?= fmt_qty($it['quantity']) ?></td>
          <td><?= h((string)($it['unit_code'] ?? '')) ?></td>
          <td class="hx-num"><?= (float)$it['reserved_quantity'] > 0 ? fmt_qty($it['reserved_quantity']) : '—' ?></td>
          <td class="hx-num"><?= $sent > 0 ? fmt_qty($sent) : '—' ?></td>
          <td class="hx-num <?= $short ? 'text-danger fw-bold' : '' ?>">
            <?= $rest > 0 ? fmt_qty($rest) : '<span class="text-success">vybavené</span>' ?>
            <?php if ($short): ?>
              <i class="fa-solid fa-triangle-exclamation"
                 title="Na sklade je len <?= h(fmt_qty($free)) ?>"></i>
            <?php endif; ?>
          </td>
          <td class="hx-num"><?= fmt_money($it['unit_price']) ?></td>
          <td class="hx-num"><?= (float)($it['discount_pct'] ?? 0) > 0 ? fmt_qty($it['discount_pct']) . ' %' : '—' ?></td>
          <td class="hx-num"><?= fmt_money($it['line_total']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr><th colspan="10" class="text-end">Spolu bez DPH</th>
            <th class="hx-num"><?= fmt_money($sumNet) ?></th></tr>
      </tfoot>
    </table>
  </div>
</div>

<?php if ($docs): ?>
  <div class="hx-panel mt-2">
    <div class="hx-panel-head"><i class="fa-solid fa-arrow-up-from-bracket"></i> Výdajky k objednávke</div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:140px">Číslo</th><th style="width:100px">Dátum</th>
          <th style="width:120px">Stav</th><th class="hx-num" style="width:120px">Množstvo</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($docs as $d): ?>
          <tr>
            <td><a href="<?= url('document_view', ['id' => (int)$d['id']]) ?>"><strong><?= h((string)$d['number']) ?></strong></a></td>
            <td><?= h(fmt_date($d['doc_date'])) ?></td>
            <td><?= status_badge((string)$d['status']) ?></td>
            <td class="hx-num"><?= fmt_qty($d['total_quantity']) ?></td>
            <td></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php if ((string)$order['note'] !== '' || (string)($order['delivery_address'] ?? '') !== ''): ?>
  <div class="hx-panel mt-2">
    <div class="hx-panel-body">
      <?php if ((string)($order['delivery_address'] ?? '') !== ''): ?>
        <div class="mb-2"><strong>Adresa dodania:</strong> <?= h((string)$order['delivery_address']) ?></div>
      <?php endif; ?>
      <?php if ((string)$order['note'] !== ''): ?>
        <div><strong>Poznámka:</strong><br><?= nl2br(h((string)$order['note'])) ?></div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php
/* Prílohy a komentáre – ten istý panel ako na ostatných detailoch. */
$NOTES_ENTITY = 'SALESORDER';
$NOTES_ID = (int)($id ?? 0);
include __DIR__ . '/../views/notes.php';
?>

<?php include __DIR__ . '/../views/footer.php'; ?>
