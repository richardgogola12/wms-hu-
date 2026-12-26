<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Reklamácie a vratky – zoznam a zakladanie.
 *
 * Detail jednej reklamácie je na samostatnej obrazovke (claim_view),
 * pretože sa tam pracuje s položkami, dokladmi aj vybavením a do
 * jedného zoznamu by sa to nevošlo.
 */
Auth::require('claim.view');
$cid    = Auth::companyId();
$uid    = Auth::id();
$canEdit = Auth::can('claim.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Na zakladanie reklamácií nemáte oprávnenie.');
        redirect(url('claims'));
    }
    if (post_str('act') === 'create') {
        $r = Claims::create($cid, [
            'kind'         => post_str('kind'),
            'partner_id'   => post_int('partner_id'),
            'warehouse_id' => require_context_wh(url('claims')),
            'reason'       => post_str('reason'),
            'claim_date'   => post_str('claim_date'),
            'ext_number'   => post_str('ext_number'),
            'note'         => post_str('note'),
        ], $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect($r['ok']
            ? url('claim_view', ['id' => (int)$r['id']])
            : url('claims', ['a' => 'new']));
    }
    redirect(url('claims'));
}

/* ============================== NOVÁ ================================= */
if (get_str('a') === 'new') {
    if (!$canEdit) {
        flash('danger', 'Na zakladanie reklamácií nemáte oprávnenie.');
        redirect(url('claims'));
    }
    $clPartners = DB::all(
        'SELECT id, code, name FROM partners
          WHERE company_id = :c AND is_active = 1 ORDER BY name',
        ['c' => $cid]
    );

    $PAGE_TITLE    = 'Nová reklamácia';
    $PAGE_ICON     = 'rotate-left';
    $PAGE_SUBTITLE = 'tovar, ktorý sa vracia alebo je vadný';
    include __DIR__ . '/../views/header.php';
    ?>
    <div data-frag>
    <form method="post" class="hx-panel">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">
      <div class="hx-panel-head"><i class="fa-solid fa-rotate-left"></i> Nová reklamácia</div>
      <div class="hx-panel-body">
        <div class="row g-2">
          <div class="col-md-3">
            <label>Druh</label>
            <select name="kind" class="form-select">
              <?php foreach (Claims::kinds() as $k => $n): ?>
                <option value="<?= h($k) ?>"><?= h($n) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="text-muted" style="font-size:11px">
              Od odberateľa = tovar sa vracia k nám.
              Dodávateľovi = vadný tovar posielame späť.
            </div>
          </div>
          <div class="col-md-5">
            <label>Partner</label>
            <select name="partner_id" class="hx-sel form-select" required>
              <option value="">— vyberte —</option>
              <?php foreach ($clPartners as $p): ?>
                <option value="<?= (int)$p['id'] ?>">
                  <?= h((string)$p['code']) ?> – <?= h((string)$p['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label>Sklad</label>
            <?= wh_badge() ?>
          </div>

          <div class="col-md-3">
            <label>Dátum</label>
            <input type="date" name="claim_date" class="form-control"
                   value="<?= h(date('Y-m-d')) ?>">
          </div>
          <div class="col-md-3">
            <label>Číslo u partnera</label>
            <input name="ext_number" class="form-control" maxlength="40"
                   placeholder="nepovinné">
          </div>
          <div class="col-md-6">
            <label>Čo sa vytýka</label>
            <input name="reason" class="form-control" maxlength="200" required
                   placeholder="napr. prasknutý obal, nefunkčný kus, dodané omylom">
          </div>
          <div class="col-md-12">
            <label>Poznámka</label>
            <textarea name="note" class="form-control" rows="2" maxlength="500"></textarea>
          </div>
        </div>
      </div>
      <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <button class="btn btn-success" data-hotkey-save <?= Context::warehouseId() > 0 ? '' : 'disabled' ?>><i class="fa-solid fa-check"></i> Založiť</button>
        <a class="btn btn-secondary" href="<?= url('claims') ?>">
          <i class="fa-solid fa-xmark"></i> Späť</a>
      </div>
    </form>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ============================== ZOZNAM =============================== */
$grid = new GridQuery([
    'number'  => ['sql' => 'c.number',     'type' => 'text'],
    'kind'    => ['sql' => 'c.kind',       'type' => 'enum', 'enum' => Claims::kinds()],
    'partner' => ['sql' => 'p.name',       'type' => 'text'],
    'wh'      => ['sql' => 'w.code',       'type' => 'text'],
    'reason'  => ['sql' => 'c.reason',     'type' => 'text'],
    'items'   => ['sql' => 'c.item_count', 'type' => 'number'],
    'value'   => ['sql' => 'c.total_value', 'type' => 'number'],
    'status'  => ['sql' => 'c.status',     'type' => 'enum', 'enum' => Claims::statuses()],
    'date'    => ['sql' => 'c.claim_date', 'type' => 'date'],
    'author'  => ['sql' => 'u.full_name',  'type' => 'text'],
]);

$clArg   = ['c' => $cid];
/* wh_filter() si spojku AND pridáva sám – druhá by rozbila dotaz. */
$clWhere = 'c.company_id = :c' . wh_filter('c.warehouse_id');
if (Context::warehouseId() > 0) {
    $clWhere .= ' AND c.warehouse_id = :ctxwh';
    $clArg['ctxwh'] = Context::warehouseId();
}
/* Vybavené a zrušené v základnom pohľade nie sú – filtrom stavu áno. */
if (!$grid->hasFilter('status')) {
    $clWhere .= " AND c.status NOT IN ('CLOSED','CANCELLED')";
}

/* prehľad nad zoznamom ide bez filtra stĺpcov – parametre filtra by
   bez jeho podmienky ostrá databáza odmietla */
$clBase = $clArg;
$rows = DB::all(
    'SELECT c.*, p.name AS partner_name, p.code AS partner_code,
            w.code AS wh_code, u.full_name AS author
       FROM claims c
       LEFT JOIN partners   p ON p.id = c.partner_id
       LEFT JOIN warehouses w ON w.id = c.warehouse_id
       LEFT JOIN users      u ON u.id = c.created_by
      WHERE ' . $clWhere . $grid->whereSql($clArg) . '
      ORDER BY ' . $grid->orderSql('c.claim_date DESC, c.id DESC') . $grid->limitSql(),
    $clArg
);

$clSum = DB::one(
    'SELECT COUNT(*) AS cnt, COALESCE(SUM(c.total_value),0) AS val
       FROM claims c WHERE ' . $clWhere,
    $clBase
) ?: ['cnt' => 0, 'val' => 0];

$PAGE_TITLE    = 'Reklamácie a vratky';
$PAGE_ICON     = 'rotate-left';
$PAGE_SUBTITLE = (int)$clSum['cnt'] . ' ' . zaznamy((int)$clSum['cnt'])
               . ', hodnota ' . fmt_money($clSum['val']) . ' EUR';
include __DIR__ . '/../views/header.php';
?>

<?php
$GRID_PAGE = 'claims';
$GRID_KEEP = [];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_COLS = [
        'number'  => ['Číslo',     'width' => 100],
        'kind'    => ['Druh',      'width' => 130],
        'partner' => ['Partner'],
        'wh'      => ['Sklad',     'width' => 70],
        'reason'  => ['Čo sa vytýka'],
        'items'   => ['Položiek',  'width' => 80,  'num' => true],
        'value'   => ['Hodnota',   'width' => 100, 'num' => true],
        'status'  => ['Stav',      'width' => 120],
        'date'    => ['Dátum',     'width' => 100],
        'author'  => ['Zadal',     'width' => 130],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="10" class="hx-empty">
        Žiadne otvorené reklamácie. Vybavené zobrazíte filtrom stavu.
      </td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('claim_view', ['id' => (int)$r['id']]) ?>">
          <strong><?= h((string)$r['number']) ?></strong></a>
          <?php if ((string)$r['ext_number'] !== ''): ?>
            <div class="text-muted" style="font-size:11px">
              u partnera <?= h((string)$r['ext_number']) ?></div>
          <?php endif; ?>
        </td>
        <td><?= h(Claims::kinds()[(string)$r['kind']] ?? (string)$r['kind']) ?></td>
        <td><?= h((string)($r['partner_name'] ?? '—')) ?></td>
        <td><?= h((string)($r['wh_code'] ?? '')) ?></td>
        <td><?= h((string)$r['reason']) ?></td>
        <td class="hx-num"><?= (int)$r['item_count'] ?></td>
        <td class="hx-num"><?= fmt_money($r['total_value']) ?></td>
        <td><span class="hx-st <?= h(Claims::statusBadge((string)$r['status'])) ?>">
          <?= h(Claims::statusName((string)$r['status'])) ?></span>
          <?php if ((string)$r['resolution'] !== ''): ?>
            <div class="text-muted" style="font-size:11px">
              <?= h(Claims::resolutions()[(string)$r['resolution']] ?? '') ?></div>
          <?php endif; ?>
        </td>
        <td><?= h(fmt_date($r['claim_date'])) ?></td>
        <td><?= h((string)($r['author'] ?? '')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
