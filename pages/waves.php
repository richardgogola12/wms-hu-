<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Vlnové vychystávanie – zoznam vĺn, založenie novej a obchôdzka.
 *
 * Jedna obrazovka v troch pohľadoch: zoznam (`a=list`), založenie
 * (`a=new`) a detail s obchôdzkou (`a=view`). Držať ich spolu má zmysel –
 * pracuje sa s nimi v jednom slede a zdieľajú ten istý výber skladu.
 */
Auth::require('wave.view');
$cid = Auth::companyId();
$a   = get_str('a', 'list');
$id  = get_int('id');

/* ------------------------------- AKCIE -------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('wave.edit');
    $act = post_str('act');

    if ($act === 'create') {
        $r = Waves::create($cid, require_context_wh(url('waves')), (array)($_POST['pick'] ?? []),
                           post_str('strategy'), Auth::id());
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect($r['ok'] ? url('waves', ['a' => 'view', 'id' => $r['wave_id']])
                          : url('waves', ['a' => 'new']));
    }

    /* Akcie nad existujúcou vlnou – vlna musí patriť tejto firme
       a jej sklad musí byť používateľovi pridelený. */
    $wvRow = Waves::get($id);
    if (!$wvRow || (int)$wvRow['company_id'] !== $cid || !Auth::canWarehouse((int)$wvRow['warehouse_id'])) {
        flash('danger', 'Vlna sa nenašla.');
        redirect(url('waves'));
    }

    if ($act === 'start') {
        $assignee = post_int('assigned_to');
        if ($assignee > 0 && !(int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                                           ['u' => $assignee, 'c' => $cid], 0)) {
            $assignee = 0;
        }
        $r = Waves::start($id, Auth::id(), $assignee ?: null);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    } elseif ($act === 'close') {
        $r = Waves::close($id, Auth::id());
        flash($r['ok'] ? 'success' : 'warning', $r['message']);
    } elseif ($act === 'cancel') {
        $r = Waves::cancel($id, Auth::id());
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('waves'));
    } elseif ($act === 'remove') {
        Waves::removeDocument($id, post_int('doc'));
        flash('success', 'Výdajka bola z vlny vyradená.');
    }
    redirect(url('waves', ['a' => 'view', 'id' => $id]));
}


/* ================================ DETAIL =============================== */
if ($a === 'view' && $id > 0) {
    $wave = Waves::get($id);
    if (!$wave || (int)$wave['company_id'] !== $cid || !Auth::canWarehouse((int)$wave['warehouse_id'])) {
        flash('danger', 'Vlna sa nenašla.');
        redirect(url('waves'));
    }
    $docs    = Waves::documents($id);
    $plan    = Waves::plan($id);
    $status  = (string)$wave['status'];
    $canEdit = Auth::can('wave.edit');
    $pickers = DB::all(
        'SELECT u.id, u.full_name FROM users u
           JOIN user_companies uc ON uc.user_id = u.id
          WHERE uc.company_id = :c AND u.is_active = 1
          ORDER BY u.full_name',
        ['c' => $cid]
    );

    $PAGE_TITLE    = 'Vlna ' . (string)$wave['number'];
    $PAGE_ICON     = 'layer-group';
    $PAGE_SUBTITLE = (string)$wave['wh_name'];
    $wvAkcie = [];
    if ($canEdit && $status === 'OPEN') {
        $wvAkcie[] = ['play', "Spustiť\nvlnu", '#', 'big', null,
                      'post' => ['act' => 'start', '_from' => 'wvStart']];
    }
    if ($canEdit && $status === 'PICKING') {
        $wvAkcie[] = ['flag-checkered', "Uzavrieť\nvlnu", '#', 'big', null, 'post' => ['act' => 'close']];
    }
    if ($canEdit && in_array($status, ['OPEN', 'PICKING'], true)) {
        $wvAkcie[] = ['ban', 'Zrušiť vlnu', '#', 'small', null, 'post' => ['act' => 'cancel'],
                      'confirm' => 'Zrušiť vlnu? Výdajky zostanú, len sa z vlny vyradia.', 'danger' => true];
    }
    $wvAkcie[] = ['print', "Vytlačiť\nobchôdzku", url('wave_print', ['id' => $id]), 'big', null, 'target' => '_blank'];
    $wvAkcie[] = ['arrow-left', 'Späť na zoznam', url('waves'), 'small', null];
    $RIBBON['actions'] = [['Vlna', $wvAkcie]];
    include __DIR__ . '/../views/header.php';
    ?>

        <?php if ($canEdit && $status === 'OPEN'): ?>
      <div class="hx-panel" id="wvStart">
        <div class="hx-panel-body d-flex gap-2 align-items-center">
          <label class="m-0">Vychystáva</label>
          <select name="assigned_to" class="hx-sel form-select" style="width:240px">
            <option value="">— priradiť sebe —</option>
            <?php foreach ($pickers as $pk): ?>
              <option value="<?= (int)$pk['id'] ?>"><?= h((string)$pk['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="text-muted" style="font-size:11px">vlna sa spustí tlačidlom Spustiť vlnu v páse hore</span>
        </div>
      </div>
    <?php endif; ?>

    <div class="row g-2 mb-2">
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Stav</span>
        <span class="k-value" style="font-size:16px"><?= Waves::statusBadge($status) ?></span></div></div>
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Výdajok</span>
        <span class="k-value"><?= (int)$wave['doc_count'] ?></span></div></div>
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Krokov obchôdzky</span>
        <span class="k-value"><?= count($plan) ?></span></div></div>
      <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Vychystáva</span>
        <span class="k-value" style="font-size:14px"><?= h((string)($wave['assigned_name'] ?? '—')) ?></span>
        <span class="k-sub"><?= h(Waves::strategies()[(string)$wave['strategy']] ?? '') ?></span></div></div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-route"></i> Obchôdzka</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:50px" class="hx-num">Krok</th>
            <th style="width:120px">Lokácia</th>
            <th style="width:110px">Kód</th>
            <th>Tovar</th>
            <th style="width:100px">Šarža</th>
            <th style="width:100px" class="hx-num">Množstvo</th>
            <th style="width:60px">MJ</th>
            <th style="width:160px">Pre výdajku</th>
          </tr></thead>
          <tbody>
          <?php if (!$plan): ?>
            <tr><td colspan="8" class="hx-empty">Vlna nemá čo vychystávať – výdajky sú prázdne alebo už zrealizované.</td></tr>
          <?php endif; ?>
          <?php foreach ($plan as $s): ?>
            <tr>
              <td class="hx-num"><?= (int)$s['step'] ?></td>
              <td>
                <?php if ((string)$s['location_code'] !== ''): ?>
                  <strong><?= h((string)$s['location_code']) ?></strong>
                  <?php if (!empty($s['suggested'])): ?>
                    <i class="fa-solid fa-lightbulb" title="Lokáciu navrhol systém – na doklade určená nebola"></i>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="text-danger"><i class="fa-solid fa-triangle-exclamation"></i> nie je na sklade</span>
                <?php endif; ?>
              </td>
              <td><?= h((string)$s['product_code']) ?></td>
              <td><?= h((string)$s['product_name']) ?></td>
              <td><?= h((string)$s['batch_no']) ?: '—' ?></td>
              <td class="hx-num"><strong><?= fmt_qty($s['quantity']) ?></strong></td>
              <td><?= h((string)($s['unit_code'] ?? '')) ?></td>
              <td style="font-size:11px"><?= h(implode(', ', array_unique((array)$s['docs']))) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="hx-panel mt-2">
      <div class="hx-panel-head"><i class="fa-solid fa-arrow-up-from-bracket"></i> Výdajky vo vlne</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:140px">Číslo</th><th style="width:95px">Dátum</th>
            <th style="width:120px">Stav</th><th>Odberateľ</th>
            <th style="width:130px">Objednávka</th>
            <th style="width:110px" class="hx-num">Množstvo</th>
            <th style="width:80px">Akcie</th>
          </tr></thead>
          <tbody>
          <?php foreach ($docs as $d): ?>
            <tr>
              <td><a href="<?= url('document_view', ['id' => (int)$d['id']]) ?>"><strong><?= h((string)$d['number']) ?></strong></a></td>
              <td><?= h(fmt_date($d['doc_date'])) ?></td>
              <td><?= status_badge((string)$d['status']) ?></td>
              <td><?= h((string)($d['partner_name'] ?? '—')) ?></td>
              <td><?= h((string)($d['order_number'] ?? '—')) ?></td>
              <td class="hx-num"><?= fmt_qty($d['total_quantity']) ?></td>
              <td>
                <?php if ($canEdit && in_array($status, ['OPEN', 'PICKING'], true)): ?>
                  <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="remove">
                    <input type="hidden" name="doc" value="<?= (int)$d['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Vyradiť z vlny">
                      <i class="fa-solid fa-xmark"></i></button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ============================== ZALOŽENIE ============================== */
if ($a === 'new') {
    Auth::require('wave.edit');
    $whId = require_context_wh(url('waves'));
    $cand = $whId > 0 ? Waves::candidates($cid, $whId) : [];

    $PAGE_TITLE = 'Nová vlna vychystávania';
    $PAGE_ICON  = 'layer-group';
    $RIBBON['actions'] = [['Vlna', [
        ['check', "Založiť\nvlnu", '#', 'big', null, 'submit' => 'wvNew'],
        ['arrow-left', 'Späť na zoznam', url('waves'), 'small', null],
    ]]];
    include __DIR__ . '/../views/header.php';
    ?>
    <?= wh_badge() ?>
        <form method="post" action="<?= url('waves') ?>" id="wvNew" data-main>
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">

      <div class="hx-panel">
        <div class="hx-panel-body">
          <div class="row g-2 align-items-end mb-2">
            <div class="col-md-6">
              <label>Poradie obchôdzky</label>
              <select name="strategy" class="form-select">
                <?php foreach (Waves::strategies() as $k => $v): ?>
                  <option value="<?= h($k) ?>"><?= h($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </div>
      </div>

      <div class="hx-panel mt-2">
        <div class="hx-panel-head"><i class="fa-solid fa-list-check"></i> Výdajky čakajúce na vychystanie</div>
        <div class="hx-grid-wrap">
          <table class="hx-grid">
            <thead><tr>
              <th style="width:34px"><input type="checkbox" id="wvAll" title="Označiť všetky"></th>
              <th style="width:140px">Číslo</th><th style="width:95px">Dátum</th>
              <th style="width:110px">Stav</th><th>Odberateľ</th>
              <th style="width:130px">Objednávka</th>
              <th style="width:95px">Termín</th>
              <th style="width:70px" class="hx-num">Riadkov</th>
              <th style="width:100px" class="hx-num">Množstvo</th>
            </tr></thead>
            <tbody>
            <?php if (!$cand): ?>
              <tr><td colspan="9" class="hx-empty">
                V tomto sklade nečaká žiadna výdajka. Vytvorte ju z odberateľskej objednávky
                alebo ručne medzi dokladmi.</td></tr>
            <?php endif; ?>
            <?php foreach ($cand as $c):
                $late = $c['required_date'] && strtotime((string)$c['required_date']) < strtotime('today'); ?>
              <tr>
                <td><input type="checkbox" name="pick[]" value="<?= (int)$c['id'] ?>" class="wv-pick"></td>
                <td><a href="<?= url('document_view', ['id' => (int)$c['id']]) ?>"><strong><?= h((string)$c['number']) ?></strong></a></td>
                <td><?= h(fmt_date($c['doc_date'])) ?></td>
                <td><?= status_badge((string)$c['status']) ?></td>
                <td><?= h((string)($c['partner_name'] ?? '—')) ?></td>
                <td><?= h((string)($c['order_number'] ?? '—')) ?></td>
                <td class="<?= $late ? 'text-danger fw-bold' : '' ?>">
                  <?= $c['required_date'] ? h(fmt_date($c['required_date'])) : '—' ?></td>
                <td class="hx-num"><?= (int)$c['item_count'] ?></td>
                <td class="hx-num"><?= fmt_qty($c['total_quantity']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </form>

    <script>
    document.getElementById('wvAll').addEventListener('change', function () {
      var on = this.checked;
      document.querySelectorAll('.wv-pick').forEach(function (c) { c.checked = on; });
    });
    </script>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* =============================== ZOZNAM ================================ */
$status = get_str('status');

$grid = new GridQuery([
    'number'   => ['sql' => 'pw.number', 'type' => 'text'],
    'status'   => ['sql' => 'pw.status', 'type' => 'enum',
                   'enum' => ['OPEN' => 'Otvorená', 'PICKING' => 'Vychystáva sa',
                              'DONE' => 'Uzavretá', 'CANCELLED' => 'Zrušená']],
    'wh'       => ['sql' => 'wh.code',   'type' => 'text'],
    'strategy' => ['sql' => 'pw.strategy', 'type' => 'enum',
                   'enum' => ['BY_LOCATION' => 'Podľa lokácií',
                              'BY_DOCUMENT' => 'Podľa výdajok',
                              'BY_PRODUCT'  => 'Podľa tovaru']],
    'picker'   => ['sql' => 'u.full_name',  'type' => 'text'],
    'docs'     => ['sql' => 'pw.doc_count', 'type' => 'number'],
    'lines'    => ['sql' => 'pw.line_count', 'type' => 'number'],
    'created'  => ['sql' => 'pw.created_at', 'type' => 'date'],
]);

$w      = ['pw.company_id = :c'];
$arg    = ['c' => $cid];
Context::applyFilter($w, $arg, 'pw.warehouse_id');
if ($status !== '') {
    $w[] = 'pw.status = :s';
    $arg['s'] = $status;
}
$rows = DB::all(
    'SELECT pw.*, wh.code AS wh_code, u.full_name AS assigned_name
       FROM pick_waves pw
       JOIN warehouses wh ON wh.id = pw.warehouse_id
       LEFT JOIN users u ON u.id = pw.assigned_to
      WHERE ' . implode(' AND ', $w) . $grid->whereSql($arg) . '
      ORDER BY ' . $grid->orderSql('pw.id DESC') . $grid->limitSql(),
    $arg
);

$PAGE_TITLE    = 'Vlnové vychystávanie';
$PAGE_ICON     = 'layer-group';
$PAGE_SUBTITLE = 'jedna obchôdzka pre viac výdajok';
$RIBBON['new'] = Auth::can('wave.edit') ? url('waves', ['a' => 'new']) : '';
$wvZobr = [];
foreach (['OPEN' => 'folder-open', 'PICKING' => 'person-walking', 'DONE' => 'flag-checkered'] as $st => $ic) {
    $wvZobr[] = [$ic, Waves::statusName($st), url('waves', ['status' => $status === $st ? '' : $st]),
                 $st === 'OPEN' ? 'big' : 'small', null, 'on' => $status === $st];
}
$wvZobr[] = ['list', 'Všetky', url('waves'), 'small', null];
$RIBBON['actions'] = [['Zobraziť', $wvZobr]];
include __DIR__ . '/../views/header.php';
?>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Vlny</div>
  <?php
  $GRID_PAGE = 'waves';
  $GRID_KEEP = ['status' => $status];
  /* Formulár filtra musí stáť mimo tabuľky – HTML nedovoľuje
     <form> ako rodiča <table> a prehliadač by ho vytiahol von. */
  include __DIR__ . '/../views/grid_form.php';
  ?>
  <div class="hx-grid-wrap">
    <table class="hx-grid" data-server-filter="1">
      <?php
      $GRID_Q    = $grid;
      $GRID_PAGE = 'waves';
      $GRID_KEEP = ['status' => $status];
      $GRID_COLS = [
          'number'   => ['Číslo',   'width' => 140],
          'status'   => ['Stav',    'width' => 130],
          'wh'       => ['Sklad',   'width' => 70],
          'strategy' => ['Poradie obchôdzky'],
          'picker'   => ['Vychystáva', 'width' => 160],
          'docs'     => ['Výdajok', 'width' => 80, 'num' => true],
          'lines'    => ['Riadkov', 'width' => 80, 'num' => true],
          'created'  => ['Založená', 'width' => 130],
      ];
      include __DIR__ . '/../views/grid_filters.php';
      ?>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="8" class="hx-empty">
          Zatiaľ žiadna vlna. Založte ju tlačidlom <strong>Nový</strong> –
          označíte výdajky a systém z nich spraví jednu obchôdzku skladom.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><a href="<?= url('waves', ['a' => 'view', 'id' => (int)$r['id']]) ?>">
            <strong><?= h((string)$r['number']) ?></strong></a></td>
          <td><?= Waves::statusBadge((string)$r['status']) ?></td>
          <td><?= h((string)$r['wh_code']) ?></td>
          <td><?= h(Waves::strategies()[(string)$r['strategy']] ?? (string)$r['strategy']) ?></td>
          <td><?= h((string)($r['assigned_name'] ?? '—')) ?></td>
          <td class="hx-num"><?= (int)$r['doc_count'] ?></td>
          <td class="hx-num"><?= (int)$r['line_count'] ?></td>
          <td><?= h(fmt_datetime($r['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
