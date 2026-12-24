<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid     = Auth::companyId();
$entity  = get_str('entity');
$action  = get_str('action');
$userId  = get_int('user');
$q       = get_str('q');
$from    = get_str('from');
$to      = get_str('to');
$grid = new GridQuery([
    'id'      => ['sql' => 'a.id',          'type' => 'number'],
    'at'      => ['sql' => 'a.created_at',  'type' => 'date'],
    'user'    => ['sql' => 'a.username',    'type' => 'text'],
    'entity'  => ['sql' => 'a.entity_type', 'type' => 'text'],
    'eid'     => ['sql' => 'a.entity_id',   'type' => 'number'],
    'action'  => ['sql' => 'a.action',      'type' => 'text'],
    'descr'   => ['sql' => 'a.description', 'type' => 'text'],
    'ip'      => ['sql' => 'a.ip_address',  'type' => 'text'],
]);
$perPage = $grid->perPage();
$page    = $grid->page();

$where  = ['a.company_id = :c'];
$params = ['c' => $cid];
if ($entity !== '') {
    $where[] = 'a.entity_type = :e';
    $params['e'] = $entity;
}
if ($action !== '') {
    $where[] = 'a.action = :ac';
    $params['ac'] = $action;
}
if ($userId > 0) {
    $where[] = 'a.user_id = :u';
    $params['u'] = $userId;
}
if ($q !== '') {
    $where[] = '(a.description LIKE :q1 OR a.username LIKE :q2)';
    $params['q1'] = $params['q2'] = '%' . $q . '%';
}
if ($from !== '') {
    $where[] = 'a.created_at >= :df';
    $params['df'] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 'a.created_at <= :dt';
    $params['dt'] = $to . ' 23:59:59';
}
$whereSql = implode(' AND ', $where) . $grid->whereSql($params);
$base = "FROM audit_log a WHERE $whereSql";

$total = (int)DB::val("SELECT COUNT(*) $base", $params, 0);
$rows  = DB::all("SELECT a.* $base ORDER BY " . $grid->orderSql('a.id DESC') . $grid->limitSql(), $params);

$entities = DB::all('SELECT DISTINCT entity_type FROM audit_log WHERE company_id = :c ORDER BY entity_type', ['c' => $cid]);
$actions  = DB::all('SELECT DISTINCT action FROM audit_log WHERE company_id = :c ORDER BY action', ['c' => $cid]);
$users    = DB::all(
    'SELECT u.id, u.full_name FROM user_companies uc JOIN users u ON u.id = uc.user_id
     WHERE uc.company_id = :c ORDER BY u.full_name',
    ['c' => $cid]
);

$flt = ['entity' => $entity, 'action' => $action, 'user' => $userId, 'q' => $q,
        'from' => $from, 'to' => $to] + $grid->queryArgs();

$PAGE_TITLE = 'Auditný denník';
$PAGE_ICON  = 'clock-rotate-left';
$PAGE_SUBTITLE = 'kompletná história operácií v systéme';
include __DIR__ . '/../views/header.php';
?>
<div class="hx-toolbar">
  <form method="get" action="index.php">
    <input type="hidden" name="p" value="audit">
    <input type="text" name="q" class="form-control" style="width:200px" placeholder="Popis alebo používateľ…" value="<?= h($q) ?>">
    <select name="entity" class="form-select" style="width:150px" data-autosubmit>
      <option value="">— všetky objekty —</option>
      <?php foreach ($entities as $e): ?>
        <option value="<?= h($e['entity_type']) ?>" <?= $entity === $e['entity_type'] ? 'selected' : '' ?>><?= h($e['entity_type']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="action" class="form-select" style="width:150px" data-autosubmit>
      <option value="">— všetky akcie —</option>
      <?php foreach ($actions as $ac): ?>
        <option value="<?= h($ac['action']) ?>" <?= $action === $ac['action'] ? 'selected' : '' ?>><?= h($ac['action']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="user" class="form-select" style="width:170px" data-autosubmit>
      <option value="0">— všetci používatelia —</option>
      <?php foreach ($users as $u): ?>
        <option value="<?= (int)$u['id'] ?>" <?= $userId === (int)$u['id'] ? 'selected' : '' ?>><?= h($u['full_name']) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="from" class="form-control" style="width:135px" value="<?= h($from) ?>">
    <input type="date" name="to" class="form-control" style="width:135px" value="<?= h($to) ?>">
    <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Filtrovať</button>
    <a class="btn btn-outline-secondary" href="<?= url('audit') ?>"><i class="fa-solid fa-arrow-rotate-left"></i></a>
  </form>
</div>

<?php
$GRID_Q    = $grid;
$GRID_PAGE = 'audit';
$GRID_KEEP = ['entity' => $entity, 'action' => $action, 'user' => $userId,
              'q' => $q, 'from' => $from, 'to' => $to];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_PAGE = 'audit';
    $GRID_KEEP = ['entity' => $entity, 'action' => $action, 'user' => $userId,
                  'q' => $q, 'from' => $from, 'to' => $to];
    $GRID_COLS = [
        'id'     => ['ID',           'width' => 80],
        'at'     => ['Dátum a čas',  'width' => 130],
        'user'   => ['Používateľ',   'width' => 140],
        'entity' => ['Objekt',       'width' => 110],
        'eid'    => ['ID obj.',      'width' => 70, 'num' => true],
        'action' => ['Akcia',        'width' => 130],
        'descr'  => ['Popis'],
        'ip'     => ['IP adresa',    'width' => 120],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="8" class="hx-empty">Neboli nájdené žiadne záznamy.</td></tr><?php endif; ?>
    <?php foreach ($rows as $a): ?>
      <tr>
        <td class="text-muted"><?= (int)$a['id'] ?></td>
        <td><?= h(fmt_datetime($a['created_at'])) ?></td>
        <td><?= h((string)$a['username']) ?></td>
        <td><?= h((string)$a['entity_type']) ?></td>
        <td class="hx-num">
          <?php if ($a['entity_type'] === 'DOCUMENT' && (int)$a['entity_id'] > 0): ?>
            <a href="<?= url('document_view', ['id' => $a['entity_id']]) ?>"><?= (int)$a['entity_id'] ?></a>
          <?php elseif ($a['entity_type'] === 'PRODUCT' && (int)$a['entity_id'] > 0): ?>
            <a href="<?= url('product_card', ['id' => $a['entity_id']]) ?>"><?= (int)$a['entity_id'] ?></a>
          <?php else: ?><?= (int)$a['entity_id'] ?><?php endif; ?>
        </td>
        <td><strong><?= h((string)$a['action']) ?></strong></td>
        <td style="white-space:normal"><?= h((string)$a['description']) ?></td>
        <td class="text-muted"><?= h((string)$a['ip_address']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= paginator($total, $page, $perPage, 'audit', $flt) ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
