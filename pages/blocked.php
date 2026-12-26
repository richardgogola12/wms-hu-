<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Blokovaná zásoba (karanténa).
 *
 * Tovar je fyzicky na sklade, ale vydať sa nesmie. Zoznam ukazuje, čo je
 * zablokované, prečo, kto to urobil a odkedy – a hlavne sa z neho dá
 * blokovanie uvoľniť alebo tovar odpísať.
 *
 * Záznamy sa nemažú. Keď sa blokovanie uzavrie, zostane v histórii:
 * sklad musí byť schopný ukázať, čo s tovarom bolo, aj po roku.
 */
Auth::require('stock.view');
$cid    = Auth::companyId();
$uid    = Auth::id();
$canAct = Auth::can('stock.block');

/* ------------------------------- AKCIE -------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canAct) {
        flash('danger', 'Na blokovanie zásoby nemáte oprávnenie.');
        redirect(url('blocked'));
    }
    $act = post_str('act');

    if ($act === 'block') {
        $wh = post_int('warehouse_id') ?: Context::warehouseId();
        /* Riadok zásoby musí byť zo skladu zvoleného v pätičke. */
        if (Context::warehouseId() > 0 && $wh !== Context::warehouseId()) {
            flash('warning', 'Zásoba nie je zo skladu vybraného v pätičke.');
            redirect(url('blocked', ['a' => 'new']));
        }
        if ($wh <= 0) {
            flash('warning', 'Vyberte sklad.');
            redirect(url('blocked', ['a' => 'new']));
        }
        if (!Auth::canWarehouse($wh)) {
            flash('danger', 'Na tento sklad nemáte prístup.');
            redirect(url('blocked'));
        }
        $r = Blocking::block($cid, $wh, [
            'product_id'  => post_int('product_id'),
            'location_id' => post_int('location_id'),
            'batch_no'    => post_str('batch_no'),
            'quantity'    => post_num('quantity'),
            'kind'        => post_str('kind'),
            'reason'      => post_str('reason'),
        ], $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('blocked', $r['ok'] ? [] : ['a' => 'new']));
    }

    if ($act === 'release') {
        $r = Blocking::release(post_int('id'), $uid, post_str('note'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('blocked'));
    }

    if ($act === 'writeoff') {
        $r = Blocking::writeOff(post_int('id'), $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect($r['ok'] && !empty($r['doc_id'])
            ? url('document_view', ['id' => (int)$r['doc_id']])
            : url('blocked'));
    }

    redirect(url('blocked'));
}

/* ============================ NOVÉ BLOKOVANIE ========================== */
if (get_str('a') === 'new') {
    if (!$canAct) {
        flash('danger', 'Na blokovanie zásoby nemáte oprávnenie.');
        redirect(url('blocked'));
    }
    $blWh = Context::warehouseId() ?: 0;
    $blProducts = DB::all(
        'SELECT DISTINCT p.id, p.code, p.name
           FROM stock_items si JOIN products p ON p.id = si.product_id
          WHERE si.company_id = :c AND si.quantity > si.reserved_quantity + si.blocked_quantity'
        . ($blWh > 0 ? ' AND si.warehouse_id = :w' : '')
        . ' ORDER BY p.code',
        $blWh > 0 ? ['c' => $cid, 'w' => $blWh] : ['c' => $cid]
    );
    /* Riadky zásoby, z ktorých sa dá vybrať – obsluha nemá hádať, na
       ktorej lokácii tovar leží a koľko z neho je ešte voľné. */
    $blRows = DB::all(
        'SELECT si.product_id, si.location_id, si.batch_no,
                si.quantity, si.reserved_quantity, si.blocked_quantity,
                si.warehouse_id, l.code AS loc_code, w.code AS wh_code,
                p.code AS product_code, p.name AS product_name
           FROM stock_items si
           JOIN products p ON p.id = si.product_id
           LEFT JOIN locations  l ON l.id = si.location_id
           LEFT JOIN warehouses w ON w.id = si.warehouse_id
          WHERE si.company_id = :c
            AND si.quantity - si.reserved_quantity - si.blocked_quantity > 0'
        . ($blWh > 0 ? ' AND si.warehouse_id = :w' : '')
        . wh_filter('si.warehouse_id')
        . ' ORDER BY p.code, l.code LIMIT 500',
        $blWh > 0 ? ['c' => $cid, 'w' => $blWh] : ['c' => $cid]
    );

    $PAGE_TITLE    = 'Zablokovať zásobu';
    $PAGE_ICON     = 'ban';
    $PAGE_SUBTITLE = 'tovar zostane na mieste, ale nedá sa vydať';
    include __DIR__ . '/../views/header.php';
    ?>
    <div data-frag>
    <form method="post" class="hx-panel">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="block">
      <div class="hx-panel-head"><i class="fa-solid fa-ban"></i> Nové blokovanie</div>
      <div class="hx-panel-body">
        <div class="row g-2">
          <div class="col-md-12">
            <label>Zásoba</label>
            <select name="stock" class="hx-sel form-select" id="blStock" required>
              <option value="">— vyberte riadok zásoby —</option>
              <?php foreach ($blRows as $i => $r):
                  $free = (float)$r['quantity'] - (float)$r['reserved_quantity']
                        - (float)$r['blocked_quantity']; ?>
                <option value="<?= $i ?>"
                        data-p="<?= (int)$r['product_id'] ?>"
                        data-l="<?= (int)$r['location_id'] ?>"
                        data-w="<?= (int)$r['warehouse_id'] ?>"
                        data-b="<?= h((string)$r['batch_no']) ?>"
                        data-q="<?= h(number_format($free, 3, '.', '')) ?>">
                  <?= h((string)$r['product_code']) ?> – <?= h((string)$r['product_name']) ?>
                  · <?= h((string)($r['wh_code'] ?? '')) ?>/<?= h((string)($r['loc_code'] ?? 'bez lokácie')) ?>
                  <?= (string)$r['batch_no'] !== '' ? '· šarža ' . h((string)$r['batch_no']) : '' ?>
                  · voľné <?= fmt_qty($free) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (!$blRows): ?>
              <div class="text-muted" style="font-size:12px">
                V tomto sklade nie je nič, čo by sa dalo zablokovať.
              </div>
            <?php endif; ?>
          </div>
          <input type="hidden" name="product_id"   id="blProduct">
          <input type="hidden" name="location_id"  id="blLocation">
          <input type="hidden" name="warehouse_id" id="blWarehouse">
          <input type="hidden" name="batch_no"     id="blBatch">

          <div class="col-md-3">
            <label>Množstvo</label>
            <input name="quantity" id="blQty" class="form-control text-end"
                   inputmode="decimal" required>
            <div class="text-muted" style="font-size:11px" id="blMax"></div>
          </div>
          <div class="col-md-4">
            <label>Dôvod</label>
            <select name="kind" class="form-select">
              <?php foreach (Blocking::kinds() as $k => $n): ?>
                <option value="<?= h($k) ?>"><?= h($n) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-5">
            <label>Popis</label>
            <input name="reason" class="form-control" maxlength="200" required
                   placeholder="napr. reklamácia 2026/114, čaká na vyjadrenie dodávateľa">
          </div>
        </div>
      </div>
      <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <button class="btn btn-danger" data-hotkey-save>
          <i class="fa-solid fa-ban"></i> Zablokovať (F2)</button>
        <a class="btn btn-secondary" href="<?= url('blocked') ?>">
          <i class="fa-solid fa-xmark"></i> Späť</a>
      </div>
    </form>
    <script>
    /* Skript patrí dovnútra `data-frag` – v modálnom okne sa berie len
       tá časť stránky a čokoľvek za ňou sa zahodí. */
    (function () {
      var sel = document.getElementById('blStock');
      if (!sel) { return; }
      function fill() {
        var o = sel.options[sel.selectedIndex];
        if (!o || !o.dataset.p) { return; }
        document.getElementById('blProduct').value   = o.dataset.p;
        document.getElementById('blLocation').value  = o.dataset.l;
        document.getElementById('blWarehouse').value = o.dataset.w;
        document.getElementById('blBatch').value     = o.dataset.b;
        var q = document.getElementById('blQty');
        if (!q.value) { q.value = o.dataset.q; }
        document.getElementById('blMax').textContent = 'najviac ' + o.dataset.q;
      }
      sel.addEventListener('change', fill);
      fill();
    }());
    </script>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* =============================== ZOZNAM ================================ */
$grid = new GridQuery([
    'product'  => ['sql' => 'p.code',          'type' => 'text'],
    'name'     => ['sql' => 'p.name',          'type' => 'text'],
    'wh'       => ['sql' => 'w.code',          'type' => 'text'],
    'loc'      => ['sql' => 'l.code',          'type' => 'text'],
    'batch'    => ['sql' => 'sb.batch_no',     'type' => 'text'],
    'quantity' => ['sql' => 'sb.quantity',     'type' => 'number'],
    'kind'     => ['sql' => 'sb.kind',         'type' => 'enum', 'enum' => Blocking::kinds()],
    'status'   => ['sql' => 'sb.status',       'type' => 'enum',
                   'enum' => ['ACTIVE' => 'Blokované', 'RELEASED' => 'Uvoľnené',
                              'WRITTEN_OFF' => 'Odpísané']],
    'reason'   => ['sql' => 'sb.reason',       'type' => 'text'],
    'author'   => ['sql' => 'u.full_name',     'type' => 'text'],
    'created'  => ['sql' => 'sb.created_at',   'type' => 'date'],
]);

$blArg   = ['c' => $cid];
/* wh_filter() si spojku AND pridáva sám – druhá by rozbila dotaz. */
$blWhere = 'sb.company_id = :c' . wh_filter('sb.warehouse_id');
if (Context::warehouseId() > 0) {
    $blWhere .= ' AND sb.warehouse_id = :ctxwh';
    $blArg['ctxwh'] = Context::warehouseId();
}
/* Uzavreté blokovania zaberajú zoznam – v základnom pohľade nie sú.
   Filtrom stavu sa k nim dá dostať kedykoľvek. */
if (!$grid->hasFilter('status')) {
    $blWhere .= " AND sb.status = 'ACTIVE'";
}

/* filter stĺpcov si pridáva vlastné parametre – súčet nižšie musí
   dostať tie isté podmienky aj väzby, inak PDO hlási chýbajúci parameter */
$blGrid  = $grid->whereSql($blArg);
$blJoins = '
       JOIN products p ON p.id = sb.product_id
       LEFT JOIN units      un ON un.id = p.unit_id
       LEFT JOIN locations  l  ON l.id = sb.location_id
       LEFT JOIN warehouses w  ON w.id = sb.warehouse_id
       LEFT JOIN users      u  ON u.id = sb.created_by
       LEFT JOIN users      uc ON uc.id = sb.closed_by
       LEFT JOIN documents  d  ON d.id = sb.document_id';
$rows = DB::all(
    'SELECT sb.*, p.code AS product_code, p.name AS product_name,
            l.code AS loc_code, w.code AS wh_code, u.full_name AS author,
            uc.full_name AS closer, d.number AS doc_number,
            un.code AS unit_code
       FROM stock_blocks sb' . $blJoins . '
      WHERE ' . $blWhere . $blGrid . '
      ORDER BY ' . $grid->orderSql('sb.created_at DESC, sb.id DESC') . $grid->limitSql(),
    $blArg
);

$blSum = DB::one(
    'SELECT COUNT(*) AS cnt, COALESCE(SUM(sb.quantity),0) AS qty
       FROM stock_blocks sb' . $blJoins . '
      WHERE ' . $blWhere . $blGrid,
    $blArg
) ?: ['cnt' => 0, 'qty' => 0];

$PAGE_TITLE    = 'Blokovaná zásoba';
$PAGE_ICON     = 'ban';
$PAGE_SUBTITLE = 'tovar na sklade, ktorý sa nesmie vydať';
include __DIR__ . '/../views/header.php';
?>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-ban"></i> Blokovania
    <span class="ms-auto" style="font-weight:normal;font-size:11.5px"><?= (int)$blSum['cnt'] ?> <?= h(zaznamy((int)$blSum['cnt'])) ?>, celkom <?= fmt_qty($blSum['qty']) ?></span></div>
  <?php
  $GRID_PAGE = 'blocked';
  $GRID_KEEP = [];
  /* Formulár filtra musí stáť mimo tabuľky – HTML nedovoľuje
     <form> ako rodiča <table> a prehliadač by ho vytiahol von. */
  include __DIR__ . '/../views/grid_form.php';
  ?>
  <div class="hx-grid-wrap">
    <table class="hx-grid" data-server-filter="1">
      <?php
      $GRID_Q    = $grid;
      $GRID_PAGE = 'blocked';
      $GRID_KEEP = [];
      $GRID_COLS = [
          'product'  => ['Karta',     'width' => 120],
          'name'     => ['Názov'],
          'wh'       => ['Sklad',     'width' => 70],
          'loc'      => ['Lokácia',   'width' => 110],
          'batch'    => ['Šarža',     'width' => 100],
          'quantity' => ['Množstvo',  'width' => 110, 'num' => true],
          'kind'     => ['Dôvod',     'width' => 170],
          'reason'   => ['Popis'],
          'status'   => ['Stav',      'width' => 100],
          'author'   => ['Zadal',     'width' => 130],
          'created'  => ['Odkedy',    'width' => 130],
          '__act'    => ['',          'width' => 150],
      ];
      include __DIR__ . '/../views/grid_filters.php';
      ?>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="12" class="hx-empty">
          Nič nie je blokované – celá zásoba je k dispozícii.
        </td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): $st = (string)$r['status']; ?>
        <tr>
          <td><a href="<?= url('product_card', ['id' => (int)$r['product_id']]) ?>">
            <strong><?= h((string)$r['product_code']) ?></strong></a></td>
          <td><?= h((string)$r['product_name']) ?></td>
          <td><?= h((string)($r['wh_code'] ?? '—')) ?></td>
          <td><?= h((string)($r['loc_code'] ?? 'bez lokácie')) ?></td>
          <td><?= h((string)$r['batch_no']) ?: '—' ?></td>
          <td class="hx-num"><?= fmt_qty($r['quantity']) ?> <?= h((string)($r['unit_code'] ?? '')) ?></td>
          <td><?= h(Blocking::kindName((string)$r['kind'])) ?></td>
          <td>
            <?= h((string)$r['reason']) ?>
            <?php if ($r['doc_number']): ?>
              <span class="text-muted">· odpis <?= h((string)$r['doc_number']) ?></span>
            <?php endif; ?>
            <?php if ((string)$r['close_note'] !== ''): ?>
              <span class="text-muted">· <?= h((string)$r['close_note']) ?></span>
            <?php endif; ?>
          </td>
          <td><span class="hx-st <?= h(Blocking::statusBadge($st)) ?>">
            <?= h(Blocking::statusName($st)) ?></span></td>
          <td><?= h((string)($r['author'] ?? '')) ?></td>
          <td><?= h(fmt_datetime($r['created_at'])) ?></td>
          <td>
            <?php if ($st === 'ACTIVE' && $canAct): ?>
              <form method="post" class="d-inline"
                    onsubmit="return confirm('Uvoľniť blokovanie? Tovar sa vráti medzi voľnú zásobu.')">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="release">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button class="btn btn-sm btn-outline-success" title="Uvoľniť">
                  <i class="fa-solid fa-lock-open"></i></button>
              </form>
              <form method="post" class="d-inline"
                    onsubmit="return confirm('Pripraviť výdajku na odpis tohto tovaru?')">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="writeoff">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" title="Odpísať výdajkou">
                  <i class="fa-solid fa-trash-can"></i></button>
              </form>
            <?php elseif ($st !== 'ACTIVE'): ?>
              <span class="text-muted" style="font-size:11px">
                <?= h((string)($r['closer'] ?? '')) ?>
                <?= $r['closed_at'] ? h(fmt_datetime($r['closed_at'])) : '' ?>
              </span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="hx-note">
  Blokovaná zásoba zostáva fyzicky tam, kde je – systém ju len nepustí do
  výdaja ani do vychystávania. Voľná zásoba je množstvo mínus rezervované
  mínus blokované, takže sa blokovanie prejaví všade, kde sa pozerá na to,
  čo je k dispozícii. Odpis sa robí výdajkou, aby tovar zo skladu odišiel
  dokladom a dal sa zaúčtovať.
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
