<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Evidencia sériových čísel.
 *
 * Hlavná otázka, na ktorú obrazovka odpovedá, je „kde je kus s týmto
 * číslom a čo sa s ním stalo". Preto je navrchu vyhľadávanie a pod ním
 * celá história kusa – kedy prišiel, kam ho uložili, komu odišiel.
 *
 * Bez toho sa pri reklamácii alebo záruke hľadá v papieroch.
 */
Auth::require('serial.view');
$cid = Auth::companyId();
$uid = Auth::id();
$q   = trim(get_str('q'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (post_str('act') === 'scrap') {
        if (!Auth::can('stock.block')) {
            flash('danger', 'Na vyradenie kusa nemáte oprávnenie.');
        } else {
            $r = Serials::scrap(post_int('id'), $uid, post_str('note'));
            flash($r['ok'] ? 'success' : 'danger', $r['message']);
        }
    }
    redirect(url('serials', $q !== '' ? ['q' => $q] : []));
}

/* ----------------------- DETAIL JEDNÉHO ČÍSLA ------------------------ */
$detail = [];
$docs   = [];
if ($q !== '') {
    $detail = Serials::history($cid, $q);
    if ($detail) {
        $docs = Serials::documents($cid, $q);
    }
}

/* --------------------------- ZOZNAM / FILTER ------------------------- */
$grid = new GridQuery([
    'serial'  => ['sql' => 'sn.serial_no',  'type' => 'text'],
    'product' => ['sql' => 'p.code',        'type' => 'text'],
    'name'    => ['sql' => 'p.name',        'type' => 'text'],
    'status'  => ['sql' => 'sn.status',     'type' => 'enum', 'enum' => Serials::statuses()],
    'wh'      => ['sql' => 'w.code',        'type' => 'text'],
    'loc'     => ['sql' => 'l.code',        'type' => 'text'],
    'batch'   => ['sql' => 'sn.batch_no',   'type' => 'text'],
    'in_date' => ['sql' => 'sn.in_date',    'type' => 'date'],
    'out_date' => ['sql' => 'sn.out_date',  'type' => 'date'],
]);

$snArg   = ['c' => $cid];
$snWhere = 'sn.company_id = :c';
if ($q !== '' && !$detail) {
    /* Nepresná zhoda – hľadá sa časť čísla. */
    $snWhere .= ' AND sn.serial_no LIKE :q';
    $snArg['q'] = '%' . $q . '%';
}
if (Context::warehouseId() > 0 && !$grid->hasFilter('wh')) {
    $snWhere .= " AND (sn.warehouse_id = :ctxwh OR sn.status <> 'IN_STOCK')";
    $snArg['ctxwh'] = Context::warehouseId();
}

$rows = DB::all(
    'SELECT sn.*, p.code AS product_code, p.name AS product_name,
            w.code AS wh_code, l.code AS loc_code,
            din.number AS in_number, dout.number AS out_number
       FROM serial_numbers sn
       JOIN products p ON p.id = sn.product_id
       LEFT JOIN warehouses w ON w.id = sn.warehouse_id
       LEFT JOIN locations  l ON l.id = sn.location_id
       LEFT JOIN documents din  ON din.id = sn.in_document_id
       LEFT JOIN documents dout ON dout.id = sn.out_document_id
      WHERE ' . $snWhere . $grid->whereSql($snArg) . '
      ORDER BY ' . $grid->orderSql('sn.updated_at DESC, sn.id DESC') . $grid->limitSql(),
    $snArg
);

$snStat = DB::one(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status = 'IN_STOCK' THEN 1 ELSE 0 END),0) AS in_stock,
            COALESCE(SUM(CASE WHEN status = 'SHIPPED'  THEN 1 ELSE 0 END),0) AS shipped,
            COALESCE(SUM(CASE WHEN status = 'SCRAPPED' THEN 1 ELSE 0 END),0) AS scrapped
       FROM serial_numbers WHERE company_id = :c",
    ['c' => $cid]
) ?: ['total' => 0, 'in_stock' => 0, 'shipped' => 0, 'scrapped' => 0];

$PAGE_TITLE    = 'Sériové čísla';
$PAGE_ICON     = 'barcode';
$PAGE_SUBTITLE = 'kde je kus a čo sa s ním stalo';
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">V evidencii</span>
    <span class="k-value"><?= (int)$snStat['total'] ?></span>
    <span class="k-sub">kusov celkom</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi k-green">
    <span class="k-label">Na sklade</span>
    <span class="k-value"><?= (int)$snStat['in_stock'] ?></span>
    <span class="k-sub">dá sa vydať</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">Odišlo</span>
    <span class="k-value"><?= (int)$snStat['shipped'] ?></span>
    <span class="k-sub">u odberateľov</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi <?= (int)$snStat['scrapped'] > 0 ? 'k-amber' : '' ?>">
    <span class="k-label">Vyradené</span>
    <span class="k-value"><?= (int)$snStat['scrapped'] ?></span>
    <span class="k-sub">mimo evidencie</span></div></div>
</div>

<form method="get" action="index.php" class="hx-toolbar">
  <input type="hidden" name="p" value="serials">
  <input type="text" name="q" value="<?= h($q) ?>" class="form-control" style="max-width:280px"
         placeholder="Sériové číslo – naskenujte alebo napíšte" autofocus>
  <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Hľadať</button>
  <?php if ($q !== ''): ?>
    <a class="btn btn-outline-secondary" href="<?= url('serials') ?>">Zrušiť hľadanie</a>
  <?php endif; ?>
</form>

<?php if ($q !== '' && !$detail): ?>
  <div class="alert alert-info" style="font-size:12.5px">
    Číslo <b><?= h($q) ?></b> nie je v evidencii presne. Nižšie sú kusy,
    ktorých číslo ho obsahuje. Ak chýba úplne, jeho príjem nebol zapísaný –
    sledovanie sériových čísel sa zapína na karte tovaru.
  </div>
<?php endif; ?>

<?php foreach ($detail as $d): ?>
<div class="hx-panel">
  <div class="hx-panel-head">
    <i class="fa-solid fa-barcode"></i> <?= h((string)$d['serial_no']) ?>
  </div>
  <div class="hx-panel-body">
    <div class="row g-3">
      <div class="col-md-6">
        <table class="hx-kv">
          <tr><td class="text-muted">Tovar</td>
              <td><a href="<?= url('product_card', ['id' => (int)$d['product_id']]) ?>">
                <?= h((string)$d['product_code']) ?></a> – <?= h((string)$d['product_name']) ?></td></tr>
          <tr><td class="text-muted">Stav</td>
              <td><span class="hx-st <?= h(Serials::statusBadge((string)$d['status'])) ?>">
                <?= h(Serials::statusName((string)$d['status'])) ?></span></td></tr>
          <?php if ((string)$d['status'] === 'IN_STOCK'): ?>
            <tr><td class="text-muted">Kde je</td>
                <td><b><?= h((string)($d['warehouse_code'] ?? '—')) ?></b>
                    <?= h((string)($d['location_code'] ?? 'bez lokácie')) ?></td></tr>
          <?php endif; ?>
          <?php if ((string)$d['batch_no'] !== ''): ?>
            <tr><td class="text-muted">Šarža</td><td><?= h((string)$d['batch_no']) ?></td></tr>
          <?php endif; ?>
        </table>
      </div>
      <div class="col-md-6">
        <table class="hx-kv">
          <tr><td class="text-muted">Prijaté</td>
              <td><?php if ($d['in_number']): ?>
                    <a href="<?= url('document_view', ['id' => (int)$d['in_document_id']]) ?>">
                      <?= h((string)$d['in_number']) ?></a>
                    <?= $d['in_date'] ? h(fmt_date($d['in_date'])) : '' ?>
                  <?php else: ?>
                    <span class="text-muted">príjem nebol zapísaný</span>
                  <?php endif; ?></td></tr>
          <tr><td class="text-muted">Odišlo</td>
              <td><?php if ($d['out_number']): ?>
                    <a href="<?= url('document_view', ['id' => (int)$d['out_document_id']]) ?>">
                      <?= h((string)$d['out_number']) ?></a>
                    <?= $d['out_date'] ? h(fmt_date($d['out_date'])) : '' ?>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?></td></tr>
          <?php if ((string)$d['note'] !== ''): ?>
            <tr><td class="text-muted">Poznámka</td><td><?= h((string)$d['note']) ?></td></tr>
          <?php endif; ?>
        </table>
      </div>
    </div>

    <?php if ($docs): ?>
      <div style="margin-top:10px">
        <div style="font-size:12px;font-weight:600;margin-bottom:4px">
          Doklady, na ktorých sa číslo objavilo</div>
        <table class="hx-grid">
          <thead><tr>
            <th style="width:150px">Typ</th><th style="width:130px">Číslo</th>
            <th style="width:100px">Dátum</th><th>Partner</th>
            <th style="width:110px">Stav</th>
          </tr></thead>
          <tbody>
          <?php foreach ($docs as $dd): ?>
            <tr>
              <td><i class="fa-solid fa-<?= h(doc_type_icon((string)$dd['doc_type'])) ?>"></i>
                  <?= h(doc_type_name((string)$dd['doc_type'])) ?></td>
              <td><a href="<?= url('document_view', ['id' => (int)$dd['id']]) ?>">
                <?= h((string)$dd['number']) ?></a></td>
              <td><?= h(fmt_date($dd['doc_date'])) ?></td>
              <td><?= h((string)($dd['partner_name'] ?? '—')) ?></td>
              <td><span class="hx-st st-<?= h(mb_strtolower((string)$dd['status'])) ?>">
                <?= h(status_name((string)$dd['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <?php if (Auth::can('stock.block') && (string)$d['status'] !== 'SCRAPPED'): ?>
    <form method="post" class="hx-panel-body" style="border-top:1px solid var(--hx-border)"
          onsubmit="return confirm('Označiť kus ako vyradený? Zásobu to nezmení – tú rieši doklad.')">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="scrap">
      <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
      <div class="d-flex gap-2 align-items-end flex-wrap">
        <div style="flex:1 1 320px">
          <label>Dôvod vyradenia</label>
          <input name="note" class="form-control" maxlength="200"
                 placeholder="napr. zničené pri servise">
        </div>
        <button class="btn btn-outline-danger">
          <i class="fa-solid fa-ban"></i> Vyradiť z evidencie</button>
      </div>
      <div class="text-muted" style="font-size:11px;margin-top:4px">
        Vyradenie je len záznam o tom, že kus už neexistuje. Zásobu zmení
        výdajka alebo odpis – evidencia čísel ju sama nemení.
      </div>
    </form>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<?php
$GRID_PAGE = 'serials';
$GRID_KEEP = ['q' => $q];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_COLS = [
        'serial'   => ['Sériové číslo', 'width' => 150],
        'product'  => ['Karta',         'width' => 110],
        'name'     => ['Názov'],
        'status'   => ['Stav',          'width' => 110],
        'wh'       => ['Sklad',         'width' => 70],
        'loc'      => ['Lokácia',       'width' => 100],
        'batch'    => ['Šarža',         'width' => 90],
        'in_date'  => ['Prijaté',       'width' => 100],
        'out_date' => ['Odišlo',        'width' => 100],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="9" class="hx-empty">
        <?= $snStat['total'] > 0
            ? 'Žiadne sériové čísla nevyhovujú filtru.'
            : 'Evidencia je prázdna. Sledovanie zapnete na karte tovaru '
              . '(Sledovať sériové čísla) a čísla sa potom zadávajú na doklade.' ?>
      </td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('serials', ['q' => (string)$r['serial_no']]) ?>">
          <strong><?= h((string)$r['serial_no']) ?></strong></a></td>
        <td><a href="<?= url('product_card', ['id' => (int)$r['product_id']]) ?>">
          <?= h((string)$r['product_code']) ?></a></td>
        <td><?= h((string)$r['product_name']) ?></td>
        <td><span class="hx-st <?= h(Serials::statusBadge((string)$r['status'])) ?>">
          <?= h(Serials::statusName((string)$r['status'])) ?></span></td>
        <td><?= h((string)($r['wh_code'] ?? '—')) ?></td>
        <td><?= h((string)($r['loc_code'] ?? '—')) ?></td>
        <td><?= h((string)$r['batch_no']) ?: '—' ?></td>
        <td><?= $r['in_date'] ? h(fmt_date($r['in_date'])) : '—' ?></td>
        <td><?= $r['out_date'] ? h(fmt_date($r['out_date'])) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
