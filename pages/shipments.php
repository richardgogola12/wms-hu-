<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Expedícia – zoznam zásielok a zakladanie.
 *
 * Detail zásielky je samostatná obrazovka (shipment_view), pretože sa
 * tam pracuje s dokladmi, balíkmi aj baliacim listom.
 */
Auth::require('shipment.view');
$cid     = Auth::companyId();
$uid     = Auth::id();
$canEdit = Auth::can('shipment.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Na expedíciu nemáte oprávnenie.');
        redirect(url('shipments'));
    }
    if (post_str('act') === 'create') {
        $r = Shipments::create($cid, [
            'warehouse_id' => require_context_wh(url('shipments')),
            'partner_id'   => post_int('partner_id'),
            'carrier_id'   => post_int('carrier_id'),
            'ship_date'    => post_str('ship_date'),
            'note'         => post_str('note'),
        ], $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect($r['ok']
            ? url('shipment_view', ['id' => (int)$r['id']])
            : url('shipments', ['a' => 'new']));
    }
    redirect(url('shipments'));
}

/* ------------------------- PODKLAD PRE PREPRAVCU --------------------- */
if (get_str('a') === 'export') {
    $ids = array_map('intval', (array)($_GET['id'] ?? []));
    if (!$ids) {
        $ids = array_map(
            static fn($r) => (int)$r['id'],
            DB::all("SELECT id FROM shipments
                      WHERE company_id = :c AND status = 'PACKED'
                        " . wh_filter('warehouse_id') . '
                      ORDER BY id', ['c' => $cid])
        );
    }
    if (!$ids) {
        flash('warning', 'Nie je čo vyexportovať – žiadna zabalená zásielka.');
        redirect(url('shipments'));
    }
    $ex = Shipments::exportRows($cid, $ids);
    /* Toto nejde do Excelu, ale do systému prepravcu – ten čaká CSV. */
    Export::csvRaw('zasielky_' . date('Ymd-Hi'), $ex['head'], $ex['rows']);
}

/* ============================== NOVÁ ================================= */
if (get_str('a') === 'new') {
    if (!$canEdit) {
        flash('danger', 'Na expedíciu nemáte oprávnenie.');
        redirect(url('shipments'));
    }
    $shPartners = DB::all(
        'SELECT id, code, name FROM partners
          WHERE company_id = :c AND is_active = 1 ORDER BY name',
        ['c' => $cid]
    );
    $shCarriers = DB::all(
        'SELECT id, code, name FROM carriers
          WHERE company_id = :c AND is_active = 1 ORDER BY name',
        ['c' => $cid]
    );

    $PAGE_TITLE    = 'Nová zásielka';
    $PAGE_ICON     = 'truck';
    $PAGE_SUBTITLE = 'čím a komu tovar odchádza';
    include __DIR__ . '/../views/header.php';
    ?>
    <div data-frag>
    <form method="post" class="hx-panel">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">
      <div class="hx-panel-head"><i class="fa-solid fa-truck"></i> Nová zásielka</div>
      <div class="hx-panel-body">
        <div class="row g-2">
          <div class="col-md-6">
            <label>Odberateľ</label>
            <select name="partner_id" class="hx-sel form-select" required>
              <option value="">— vyberte —</option>
              <?php foreach ($shPartners as $p): ?>
                <option value="<?= (int)$p['id'] ?>">
                  <?= h((string)$p['code']) ?> – <?= h((string)$p['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="text-muted" style="font-size:11px">
              Jedna zásielka ide jednému odberateľovi – inak by sa nedala
              odovzdať prepravcovi ako jeden celok.
            </div>
          </div>
          <div class="col-md-3">
            <label>Sklad</label>
            <?= wh_badge() ?>
          </div>
          <div class="col-md-3">
            <label>Prepravca</label>
            <select name="carrier_id" class="hx-sel form-select">
              <option value="0">— doplní sa neskôr —</option>
              <?php foreach ($shCarriers as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= h((string)$c['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (!$shCarriers): ?>
              <div class="text-muted" style="font-size:11px">
                <a href="<?= url('carriers') ?>">Zadajte prepravcov</a>
              </div>
            <?php endif; ?>
          </div>
          <div class="col-md-3">
            <label>Dátum odvozu</label>
            <input type="date" name="ship_date" class="form-control"
                   value="<?= h(date('Y-m-d')) ?>">
          </div>
          <div class="col-md-9">
            <label>Poznámka</label>
            <input name="note" class="form-control" maxlength="300"
                   placeholder="napr. volať pred doručením, doručiť do 12:00">
          </div>
        </div>
      </div>
      <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <button class="btn btn-success" data-hotkey-save <?= Context::warehouseId() > 0 ? '' : 'disabled' ?>><i class="fa-solid fa-check"></i> Založiť</button>
        <a class="btn btn-secondary" href="<?= url('shipments') ?>">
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
    'number'   => ['sql' => 's.number',        'type' => 'text'],
    'partner'  => ['sql' => 'p.name',          'type' => 'text'],
    'carrier'  => ['sql' => 'c.name',          'type' => 'text'],
    'tracking' => ['sql' => 's.tracking_no',   'type' => 'text'],
    'docs'     => ['sql' => 's.doc_count',     'type' => 'number'],
    'packages' => ['sql' => 's.package_count', 'type' => 'number'],
    'weight'   => ['sql' => 's.weight_kg',     'type' => 'number'],
    'status'   => ['sql' => 's.status',        'type' => 'enum',
                   'enum' => Shipments::statuses()],
    'date'     => ['sql' => 's.ship_date',     'type' => 'date'],
    'author'   => ['sql' => 'u.full_name',     'type' => 'text'],
]);

$shArg   = ['c' => $cid];
/* wh_filter() si spojku AND pridáva sám – druhá by rozbila dotaz. */
$shWhere = 's.company_id = :c' . wh_filter('s.warehouse_id');
if (Context::warehouseId() > 0) {
    $shWhere .= ' AND s.warehouse_id = :ctxwh';
    $shArg['ctxwh'] = Context::warehouseId();
}
if (!$grid->hasFilter('status')) {
    $shWhere .= " AND s.status <> 'CANCELLED'";
}

/* prehľad nad zoznamom ide bez filtra stĺpcov – parametre filtra by
   bez jeho podmienky ostrá databáza odmietla */
$shBase = $shArg;
$rows = DB::all(
    'SELECT s.*, p.name AS partner_name, p.city AS partner_city,
            c.name AS carrier_name, c.tracking_url,
            w.code AS wh_code, u.full_name AS author
       FROM shipments s
       LEFT JOIN partners   p ON p.id = s.partner_id
       LEFT JOIN carriers   c ON c.id = s.carrier_id
       LEFT JOIN warehouses w ON w.id = s.warehouse_id
       LEFT JOIN users      u ON u.id = s.created_by
      WHERE ' . $shWhere . $grid->whereSql($shArg) . '
      ORDER BY ' . $grid->orderSql('s.ship_date DESC, s.id DESC') . $grid->limitSql(),
    $shArg
);

$shStat = DB::one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status = 'NEW'    THEN 1 ELSE 0 END),0) AS new_cnt,
            COALESCE(SUM(CASE WHEN status = 'PACKED' THEN 1 ELSE 0 END),0) AS packed_cnt,
            COALESCE(SUM(package_count),0) AS packages
       FROM shipments s WHERE " . $shWhere,
    $shBase
) ?: ['total' => 0, 'new_cnt' => 0, 'packed_cnt' => 0, 'packages' => 0];

$PAGE_TITLE    = 'Expedícia';
$PAGE_ICON     = 'truck';
$PAGE_SUBTITLE = 'balenie, odvoz a čísla zásielok';
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-6 col-md-3"><div class="hx-kpi <?= (int)$shStat['new_cnt'] > 0 ? 'k-amber' : '' ?>">
    <span class="k-label">Chystá sa</span>
    <span class="k-value"><?= (int)$shStat['new_cnt'] ?></span>
    <span class="k-sub">čaká na zabalenie</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi k-green">
    <span class="k-label">Zabalené</span>
    <span class="k-value"><?= (int)$shStat['packed_cnt'] ?></span>
    <span class="k-sub">čaká na odvoz</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">Balíkov</span>
    <span class="k-value"><?= (int)$shStat['packages'] ?></span>
    <span class="k-sub">celkom</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">Zásielok</span>
    <span class="k-value"><?= (int)$shStat['total'] ?></span>
    <span class="k-sub">v zobrazení</span></div></div>
</div>

<?php
$GRID_PAGE = 'shipments';
$GRID_KEEP = [];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_COLS = [
        'number'   => ['Zásielka',  'width' => 110],
        'partner'  => ['Odberateľ'],
        'carrier'  => ['Prepravca', 'width' => 130],
        'tracking' => ['Číslo zásielky', 'width' => 160],
        'docs'     => ['Dokladov',  'width' => 80,  'num' => true],
        'packages' => ['Balíkov',   'width' => 80,  'num' => true],
        'weight'   => ['Hmotnosť',  'width' => 95,  'num' => true],
        'status'   => ['Stav',      'width' => 110],
        'date'     => ['Odvoz',     'width' => 100],
        'author'   => ['Zadal',     'width' => 130],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="10" class="hx-empty">
        Žiadne zásielky. Novú založíte tlačidlom vyššie – potom do nej
        pridáte výdajky, zadáte počet balíkov a odošlete.
      </td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): $trk = Shipments::trackingUrl($r); ?>
      <tr>
        <td><a href="<?= url('shipment_view', ['id' => (int)$r['id']]) ?>">
          <strong><?= h((string)$r['number']) ?></strong></a></td>
        <td><?= h((string)($r['partner_name'] ?? '—')) ?>
          <?php if ((string)($r['partner_city'] ?? '') !== ''): ?>
            <span class="text-muted" style="font-size:11px">
              · <?= h((string)$r['partner_city']) ?></span>
          <?php endif; ?></td>
        <td><?= h((string)($r['carrier_name'] ?? '—')) ?></td>
        <td><?php if ($trk !== ''): ?>
              <a href="<?= h($trk) ?>" target="_blank" rel="noopener"
                 title="Sledovať u prepravcu"><?= h((string)$r['tracking_no']) ?>
                <i class="fa-solid fa-arrow-up-right-from-square" style="font-size:9px"></i></a>
            <?php else: ?>
              <?= h((string)$r['tracking_no']) ?: '—' ?>
            <?php endif; ?></td>
        <td class="hx-num"><?= (int)$r['doc_count'] ?></td>
        <td class="hx-num"><?= (int)$r['package_count'] ?: '—' ?></td>
        <td class="hx-num"><?= (float)$r['weight_kg'] > 0
              ? fmt_qty($r['weight_kg']) . ' kg'
              : '<span class="text-muted">' . fmt_qty($r['calc_weight_kg']) . ' kg</span>' ?></td>
        <td><span class="hx-st <?= h(Shipments::statusBadge((string)$r['status'])) ?>">
          <?= h(Shipments::statusName((string)$r['status'])) ?></span></td>
        <td><?= $r['ship_date'] ? h(fmt_date($r['ship_date'])) : '—' ?></td>
        <td><?= h((string)($r['author'] ?? '')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="hx-note">
  Hmotnosť v šedom je dopočítaná z kariet – skutočnú zadá balič, pretože
  obal a výplň sa na kartách neevidujú. <b>Podklad pre prepravcu</b>
  vypíše zabalené zásielky do CSV; každý prepravca má vlastný portál a
  vlastný formát, takže sa súbor nahrá tam, namiesto napojenia na jedno
  konkrétne rozhranie, ktoré by sa pri zmene prepravcu zahodilo.
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
