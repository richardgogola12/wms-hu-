<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
Auth::require('order.view');
$cid = Auth::companyId();
$uid = Auth::id();
$id  = get_int('id');

$ord = DB::one(
    'SELECT o.*, w.code AS wh_code, w.name AS wh_name, pa.name AS partner_name, pa.code AS partner_code,
            pa.email AS partner_email, pa.phone AS partner_phone, us.full_name AS creator
     FROM orders o
     JOIN warehouses w ON w.id = o.warehouse_id
     LEFT JOIN partners pa ON pa.id = o.partner_id
     JOIN users us ON us.id = o.created_by
     WHERE o.id = :i AND o.company_id = :c AND o.order_type = \'PURCHASE\'',
    ['i' => $id, 'c' => $cid]
);
if (!$ord) {
    flash('danger', 'Objednávka neexistuje.');
    redirect(url('orders'));
}
Auth::requireWarehouse((int)$ord['warehouse_id']);


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('order.edit');
    $act = post_str('act');

    $ovStatus = (string)$ord['status'];
    $ovOpen   = in_array($ovStatus, ['DRAFT', 'SENT', 'PARTIAL'], true);
    /* Rozpracované príjemky k objednávke – kým existujú, objednávka sa
       nesmie zrušiť ani uzavrieť, inak by sa po ich realizácii tovar
       pripísal k objednávke, ktorá už „neplatí". */
    $ovOpenDocs = (int)DB::val(
        "SELECT COUNT(*) FROM documents WHERE order_id = :o AND status IN ('DRAFT','CONFIRMED')",
        ['o' => $id], 0
    );
    $ovReceived = (float)DB::val('SELECT COALESCE(SUM(received_quantity),0) FROM order_items WHERE order_id = :o',
                                 ['o' => $id], 0);

    if ($act === 'send' && $ovStatus === 'DRAFT') {
        if ((int)$ord['item_count'] === 0) {
            flash('danger', 'Objednávka neobsahuje položky.');
            redirect(url('order_view', ['id' => $id]));
        }
        DB::q("UPDATE orders SET status = 'SENT', sent_at = NOW() WHERE id = :i AND status = 'DRAFT'", ['i' => $id]);
        Audit::log('ORDER', $id, 'SEND', 'Objednávka ' . $ord['number'] . ' označená ako odoslaná');
        flash('success', 'Objednávka označená ako odoslaná dodávateľovi.');
        redirect(url('order_view', ['id' => $id]));
    }

    if ($act === 'reopen' && $ovStatus === 'SENT') {
        if ($ovOpenDocs > 0 || $ovReceived > 0) {
            flash('danger', 'K objednávke už existuje príjemka – do rozpracovania sa vrátiť nedá.');
            redirect(url('order_view', ['id' => $id]));
        }
        DB::q("UPDATE orders SET status = 'DRAFT', sent_at = NULL WHERE id = :i AND status = 'SENT'", ['i' => $id]);
        Audit::log('ORDER', $id, 'REOPEN', 'Objednávka vrátená do rozpracovania');
        flash('info', 'Objednávka vrátená do rozpracovania.');
        redirect(url('order_view', ['id' => $id]));
    }

    if ($act === 'email' && $ovOpen) {
        $res = Orders::sendByEmail($id, post_str('to') ?: null);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        if ($res['ok'] && $ovStatus === 'DRAFT') {
            DB::q("UPDATE orders SET status = 'SENT', sent_at = NOW() WHERE id = :i AND status = 'DRAFT'", ['i' => $id]);
        }
        redirect(url('order_view', ['id' => $id]));
    }

    if ($act === 'receipt') {
        Auth::require('doc.in.edit');
        $res = Orders::createReceipt($id, $uid);
        flash($res['ok'] ? 'success' : 'danger', $res['message']);
        if ($res['ok']) {
            redirect(url('document_form', ['id' => $res['doc_id']]));
        }
        redirect(url('order_view', ['id' => $id]));
    }

    if ($act === 'close' || $act === 'cancel') {
        if (!$ovOpen) {
            flash('danger', 'Objednávka je už ' . mb_strtolower(Orders::statusName($ovStatus)) . '.');
            redirect(url('order_view', ['id' => $id]));
        }
        if ($ovOpenDocs > 0) {
            flash('danger', 'K objednávke je rozpracovaná príjemka (' . $ovOpenDocs . '). '
                . 'Najprv ju zrealizujte alebo stornujte.');
            redirect(url('order_view', ['id' => $id]));
        }
        if ($act === 'cancel' && $ovReceived > 0) {
            flash('danger', 'Časť tovaru už prišla – objednávku nemožno zrušiť, použite Uzavrieť.');
            redirect(url('order_view', ['id' => $id]));
        }
        $newSt = $act === 'close' ? 'COMPLETED' : 'CANCELLED';
        DB::q("UPDATE orders SET status = :s, closed_at = NOW()
                WHERE id = :i AND status IN ('DRAFT','SENT','PARTIAL')", ['s' => $newSt, 'i' => $id]);
        Audit::log('ORDER', $id, $act === 'close' ? 'CLOSE' : 'CANCEL',
                   ($act === 'close' ? 'Objednávka ' . $ord['number'] . ' uzavretá ručne: '
                                     : 'Zrušenie objednávky ' . $ord['number'] . ': ') . post_str('reason'));
        flash($act === 'close' ? 'success' : 'warning', $act === 'close' ? 'Objednávka uzavretá.' : 'Objednávka zrušená.');
        redirect(url('order_view', ['id' => $id]));
    }

    if ($act === 'delete' && $ovStatus === 'DRAFT') {
        Auth::require('order.delete');
        if ((int)DB::val('SELECT COUNT(*) FROM documents WHERE order_id = :o', ['o' => $id], 0) > 0) {
            flash('danger', 'K objednávke existujú doklady – nedá sa zmazať, len zrušiť.');
            redirect(url('order_view', ['id' => $id]));
        }
        DB::q('DELETE FROM orders WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        Audit::log('ORDER', $id, 'DELETE', 'Zmazanie objednávky ' . $ord['number']);
        flash('info', 'Objednávka zmazaná.');
        redirect(url('orders'));
    }
    redirect(url('order_view', ['id' => $id]));
}

$items = DB::all(
    'SELECT oi.*, p.code AS product_code, p.name AS product_name, p.ean, u.code AS unit_code
     FROM order_items oi
     JOIN products p ON p.id = oi.product_id
     JOIN units u ON u.id = oi.unit_id
     WHERE oi.order_id = :o ORDER BY oi.line_no, oi.id', ['o' => $id]
);
$receipts = DB::all(
    'SELECT d.id, d.number, d.doc_date, d.status, d.total_quantity, d.total_value
     FROM documents d WHERE d.order_id = :o ORDER BY d.id DESC', ['o' => $id]
);
$history = DB::all(
    "SELECT * FROM audit_log WHERE entity_type = 'ORDER' AND entity_id = :i ORDER BY id DESC LIMIT 30",
    ['i' => $id]
);

$plannedQty = (float)$ord['total_quantity'];
$gotQty = 0.0;
foreach ($items as $it) {
    $gotQty += (float)$it['received_quantity'];
}
$pct = $plannedQty > 0 ? min(100, (int)round($gotQty / $plannedQty * 100)) : 0;
$pending = array_values(array_filter($items,
    static fn($i) => (float)$i['quantity'] - (float)$i['received_quantity'] > 0.0000001));

$editable = in_array((string)$ord['status'], ['DRAFT', 'SENT', 'PARTIAL'], true);

$PAGE_TITLE = 'Objednávka ' . $ord['number'];
$PAGE_ICON  = 'cart-shopping';
$PAGE_SUBTITLE = Orders::statusName((string)$ord['status']);
$ovSt   = (string)$ord['status'];
$ovEdit = Auth::can('order.edit');
$ovA = [];
if ($ovEdit && $editable) {
    $ovA[] = ['pen', 'Upraviť', url('order_form', ['id' => $id]), 'big', null];
}
if ($ovEdit && $ovSt === 'DRAFT') {
    $ovA[] = ['paper-plane', "Odoslať\ndodávateľovi", '#', 'big', null, 'post' => ['act' => 'send'],
              'confirm' => 'Označiť objednávku ako odoslanú dodávateľovi?'];
}
if ($ovEdit && $ovSt === 'SENT') {
    $ovA[] = ['arrow-rotate-left', 'Vrátiť do rozpracovania', '#', 'small', null, 'post' => ['act' => 'reopen']];
}
if ($ovEdit && $editable && (int)$ord['item_count'] > 0) {
    $ovA[] = ['envelope', 'Odoslať e-mailom', '#', 'small', null, 'bsmodal' => 'mailM'];
}
if ($ovEdit && $editable) {
    $ovA[] = ['check-double', 'Uzavrieť', '#', 'small', null, 'bsmodal' => 'closeM'];
    $ovA[] = ['circle-xmark', 'Zrušiť', '#', 'small', null, 'bsmodal' => 'cancelM', 'danger' => true];
}
if (Auth::can('order.delete') && $ovSt === 'DRAFT') {
    $ovA[] = ['trash', 'Zmazať', '#', 'small', null, 'post' => ['act' => 'delete'], 'danger' => true,
              'confirm' => 'Nenávratne zmazať objednávku?'];
}
$ovP = [];
if (Auth::can('doc.in.edit') && $pending && in_array($ovSt, ['SENT', 'PARTIAL', 'DRAFT'], true)) {
    $ovP[] = ['inbox', "Vytvoriť\npríjemku (" . count($pending) . ')', '#', 'big', null, 'post' => ['act' => 'receipt'],
              'confirm' => 'Vytvoriť príjemku so zostávajúcimi množstvami?'];
}
$ovP[] = ['arrow-left', 'Späť na zoznam', url('orders'), 'small', null];
$RIBBON['actions'] = array_values(array_filter([
    $ovA ? ['Spracovanie', $ovA] : null,
    ['Príjem', $ovP],
]));
$RIBBON['print'] = url('order_print', ['id' => $id]);
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Stav</span>
    <span class="k-value" style="font-size:18px"><?= h(Orders::statusName((string)$ord['status'])) ?></span>
    <span class="k-sub"><?= h(fmt_date($ord['order_date'])) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-amber"><span class="k-label">Dodané</span>
    <span class="k-value"><?= $pct ?> %</span>
    <span class="k-sub"><?= fmt_qty($gotQty) ?> z <?= fmt_qty($plannedQty) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Položiek</span>
    <span class="k-value"><?= count($items) ?></span>
    <span class="k-sub">nedodaných <?= count($pending) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Hodnota</span>
    <span class="k-value"><?= fmt_money($ord['total_value']) ?></span>
    <span class="k-sub">EUR bez DPH</span></div></div>
</div>

<div class="row">
  <div class="col-lg-8">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-list-ol"></i> Položky</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:40px">#</th><th style="width:120px">Kód</th><th>Názov</th>
            <th style="width:50px">MJ</th>
            <th style="width:100px" class="hx-num">Objednané</th>
            <th style="width:100px" class="hx-num">Dodané</th>
            <th style="width:100px" class="hx-num">Zostáva</th>
            <th style="width:100px" class="hx-num">Cena / MJ</th>
            <th style="width:110px" class="hx-num">Spolu</th>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="9" class="hx-empty">Objednávka neobsahuje položky.</td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it):
              $rest = (float)$it['quantity'] - (float)$it['received_quantity']; ?>
            <tr>
              <td><?= (int)$it['line_no'] ?></td>
              <td><a href="<?= url('product_card', ['id' => (int)$it['product_id']]) ?>">
                <strong><?= h((string)$it['product_code']) ?></strong></a></td>
              <td><?= h((string)$it['product_name']) ?></td>
              <td><?= h((string)$it['unit_code']) ?></td>
              <td class="hx-num"><?= fmt_qty($it['quantity']) ?></td>
              <td class="hx-num <?= (float)$it['received_quantity'] > 0 ? 'text-success' : 'text-muted' ?>">
                <?= fmt_qty($it['received_quantity']) ?></td>
              <td class="hx-num <?= $rest > 0 ? 'text-danger fw-bold' : 'text-muted' ?>">
                <?= $rest > 0 ? fmt_qty($rest) : '—' ?></td>
              <td class="hx-num"><?= fmt_money($it['unit_price'], 4) ?></td>
              <td class="hx-num"><?= fmt_money($it['line_total']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php $ovExtra = Orders::overDelivered($id); if ($ovExtra): ?>
      <div class="alert alert-warning py-2">
        <i class="fa-solid fa-triangle-exclamation"></i> Prišlo viac, než sa objednalo
        (na sklad sa to pripísalo):
        <?php foreach ($ovExtra as $ex): ?>
          <b><?= h((string)$ex['code']) ?></b> +<?= fmt_qty($ex['qty']) ?>&nbsp;
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-inbox"></i>
        Príjemky k objednávke (<?= count($receipts) ?>)</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th style="width:140px">Číslo</th><th style="width:100px">Dátum</th>
            <th style="width:110px">Stav</th><th class="hx-num">Množstvo</th><th class="hx-num">Hodnota</th></tr></thead>
          <tbody>
          <?php if (!$receipts): ?>
            <tr><td colspan="5" class="hx-empty">Zatiaľ žiadna príjemka.</td></tr>
          <?php endif; ?>
          <?php foreach ($receipts as $rc): ?>
            <tr>
              <td><a href="<?= url('document_view', ['id' => (int)$rc['id']]) ?>">
                <strong><?= h((string)$rc['number']) ?></strong></a></td>
              <td><?= h(fmt_date($rc['doc_date'])) ?></td>
              <td><?= status_badge((string)$rc['status']) ?></td>
              <td class="hx-num"><?= fmt_qty($rc['total_quantity']) ?></td>
              <td class="hx-num"><?= fmt_money($rc['total_value']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Údaje</div>
      <div class="hx-panel-body">
        <div class="hx-kv"><span>Číslo</span><b><?= h((string)$ord['number']) ?></b></div>
        <div class="hx-kv"><span>Sklad</span><b><?= h((string)$ord['wh_code']) ?> – <?= h((string)$ord['wh_name']) ?></b></div>
        <div class="hx-kv"><span>Dodávateľ</span><b><?= h((string)($ord['partner_name'] ?? '—')) ?></b></div>
        <?php if ($ord['partner_email']): ?>
          <div class="hx-kv"><span>E-mail</span><b><?= h((string)$ord['partner_email']) ?></b></div>
        <?php endif; ?>
        <?php if ($ord['partner_phone']): ?>
          <div class="hx-kv"><span>Telefón</span><b><?= h((string)$ord['partner_phone']) ?></b></div>
        <?php endif; ?>
        <div class="hx-kv"><span>Očakávaná dodávka</span>
          <b><?= $ord['expected_date'] ? h(fmt_date($ord['expected_date'])) : '—' ?></b></div>
        <div class="hx-kv"><span>Referencia</span><b><?= h((string)$ord['reference']) ?: '—' ?></b></div>
        <div class="hx-kv"><span>Vytvoril</span><b><?= h((string)$ord['creator']) ?></b></div>
        <div class="hx-kv"><span>Vytvorené</span><b><?= h(fmt_datetime($ord['created_at'])) ?></b></div>
        <?php if ($ord['sent_at']): ?>
          <div class="hx-kv"><span>Odoslané</span><b><?= h(fmt_datetime($ord['sent_at'])) ?></b></div>
        <?php endif; ?>
        <?php if ($ord['note']): ?>
          <div class="mt-2 p-2" style="background:#f6f8fa;font-size:12px"><?= nl2br(h((string)$ord['note'])) ?></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-clock-rotate-left"></i> História</div>
      <div class="hx-panel-body" style="max-height:300px;overflow-y:auto">
        <?php foreach ($history as $hst): ?>
          <div style="font-size:11.5px;border-bottom:1px solid var(--hx-border);padding:5px 0">
            <strong><?= h((string)$hst['action']) ?></strong> ·
            <span class="text-muted"><?= h(fmt_datetime($hst['created_at'])) ?>
              · <?= h((string)$hst['username']) ?></span><br>
            <?= h((string)$hst['description']) ?>
          </div>
        <?php endforeach; ?>
        <?php if (!$history): ?><div class="text-muted" style="font-size:12px">Zatiaľ nič.</div><?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php if (Auth::can('order.edit') && $editable): ?>
  <div class="modal fade" id="closeM" tabindex="-1"><div class="modal-dialog">
    <form method="post" class="modal-content hx-form"><?= csrf_field() ?>
      <input type="hidden" name="act" value="close">
      <div class="modal-header py-2"><h6 class="modal-title">Uzavrieť objednávku</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px">
          Použite, keď dodávateľ už nič ďalšie nedodá, hoci objednávka nie je naplnená.
          Zvyšné množstvá zostanú evidované ako nedodané.</p>
        <label>Dôvod</label>
        <input name="reason" class="form-control" maxlength="200" placeholder="napr. dodávateľ zvyšok neposiela">
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Späť</button>
        <button class="btn btn-sm btn-warning">Uzavrieť</button></div>
    </form></div></div>

  <div class="modal fade" id="mailM" tabindex="-1"><div class="modal-dialog">
    <form method="post" class="modal-content hx-form"><?= csrf_field() ?>
      <input type="hidden" name="act" value="email">
      <div class="modal-header py-2"><h6 class="modal-title">
        <i class="fa-solid fa-envelope"></i> Odoslať objednávku dodávateľovi</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px">
          Odošle sa textová podoba objednávky so zoznamom položiek, množstvami,
          cenami a adresou dodania. Ak má tovar u dodávateľa vlastný kód
          (z cenníka), použije sa ten.</p>
        <label>Adresa príjemcu</label>
        <input type="email" name="to" class="form-control"
               value="<?= h((string)($ord['partner_email'] ?? '')) ?>"
               placeholder="doplnte@dodavatel.sk">
        <div class="text-muted mt-1" style="font-size:11.5px">
          Prázdne = použije sa e-mail z karty partnera.
          <?php if (empty(cfg('mail', [])['enabled'])): ?>
            <div class="text-danger mt-1"><i class="fa-solid fa-triangle-exclamation"></i>
              Odosielanie pošty je vypnuté v config.php – e-mail sa neodošle.</div>
          <?php endif; ?>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Späť</button>
        <button class="btn btn-sm btn-primary"><i class="fa-solid fa-paper-plane"></i> Odoslať</button></div>
    </form></div></div>

  <div class="modal fade" id="cancelM" tabindex="-1"><div class="modal-dialog">
    <form method="post" class="modal-content hx-form"><?= csrf_field() ?>
      <input type="hidden" name="act" value="cancel">
      <div class="modal-header py-2"><h6 class="modal-title">Zrušiť objednávku</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px">
          Objednávka sa označí ako zrušená. Už zrealizované príjemky zostanú v systéme bez zmeny.</p>
        <label class="hx-req">Dôvod</label>
        <input name="reason" class="form-control" maxlength="200" required>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Späť</button>
        <button class="btn btn-sm btn-danger">Zrušiť objednávku</button></div>
    </form></div></div>
<?php endif; ?>


<?php
/* Prílohy a komentáre – ten istý panel ako na ostatných detailoch. */
$NOTES_ENTITY = 'ORDER';
$NOTES_ID = (int)($id ?? 0);
include __DIR__ . '/../views/notes.php';
?>

<?php include __DIR__ . '/../views/footer.php'; ?>
