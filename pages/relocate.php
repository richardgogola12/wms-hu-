<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Presun materiálu medzi lokáciami v rámci skladu (plná verzia) */
Auth::require('doc.transfer.edit');
$cid = Auth::companyId();
$uid = Auth::id();

/* Presúva sa vždy na sklade zvolenom v pätičke. */
$whId   = Context::warehouseId();
if ($whId && !Auth::canWarehouse($whId)) {
    flash('danger', 'Na tento sklad nemáte prístup.');
    redirect(url('dashboard'));
}
$fromId = get_int('from');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');
    $whId = require_context_wh(url('relocate'));
    Auth::requireWarehouse($whId);

    if ($act === 'move') {
        $si = DB::one('SELECT * FROM stock_items WHERE id = :i AND company_id = :c AND warehouse_id = :w',
                      ['i' => post_int('item_id'), 'c' => $cid, 'w' => $whId]);
        if (!$si) {
            flash('danger', 'Skladová položka neexistuje.');
        } else {
            $res = Stock::relocate($cid, $whId, (int)$si['product_id'], (int)$si['location_id'],
                                   post_int('to'), (string)$si['batch_no'], post_num('qty'), $uid,
                                   post_str('note'));
            flash($res['ok'] ? 'success' : 'danger', $res['message']);
        }
        redirect(url('relocate', ['from' => post_int('from')]));
    }

    if ($act === 'moveall') {
        $res = Stock::relocateAll($cid, $whId, post_int('from'), post_int('to'), $uid);
        flash($res['ok'] ? 'success' : 'warning', $res['message']);
        redirect(url('relocate', ['from' => post_int('from')]));
    }
}

$locations = $whId
    ? DB::all('SELECT l.id, l.code, l.name, l.zone,
                      (SELECT COUNT(*) FROM stock_items si WHERE si.location_id = l.id AND si.quantity <> 0) AS cards
               FROM locations l WHERE l.warehouse_id = :w AND l.is_active = 1 ORDER BY l.code',
              ['w' => $whId])
    : [];

$rows = ($whId && $fromId)
    ? DB::all('SELECT si.id, si.quantity, si.reserved_quantity, si.blocked_quantity, si.batch_no, si.expiry_date,
                      p.code, p.name, u.code AS unit_code
               FROM stock_items si
               JOIN products p ON p.id = si.product_id
               JOIN units u ON u.id = p.unit_id
               WHERE si.company_id = :c AND si.warehouse_id = :w AND si.location_id = :l
                 AND si.quantity <> 0 ORDER BY p.code',
              ['c' => $cid, 'w' => $whId, 'l' => $fromId])
    : [];

$fromRow = $fromId ? DB::one('SELECT code, name FROM locations WHERE id = :i', ['i' => $fromId]) : null;

$PAGE_TITLE = 'Presun medzi lokáciami';
$PAGE_ICON  = 'right-left';
$PAGE_SUBTITLE = 'premiestnenie tovaru v rámci skladu';
include __DIR__ . '/../views/header.php';
?>

<?= wh_badge() ?>
<div class="hx-toolbar">
  <form method="get" action="index.php" class="d-flex gap-1 align-items-center">
    <input type="hidden" name="p" value="relocate">
    <label class="m-0">Zdrojová lokácia</label>
    <select name="from" class="form-select" onchange="this.form.submit()">
      <option value="0">— vyberte zdrojovú lokáciu —</option>
      <?php foreach ($locations as $l): ?>
        <option value="<?= (int)$l['id'] ?>" <?= $fromId === (int)$l['id'] ? 'selected' : '' ?>>
          <?= h((string)$l['code']) ?><?= (int)$l['cards'] ? ' (' . (int)$l['cards'] . ')' : ' – prázdna' ?></option>
      <?php endforeach; ?>
    </select>
  </form>
  <div class="sep"></div>
  <span class="text-muted" style="font-size:12px">
    Presun nemení stav skladu, len umiestnenie. V histórii vzniknú dva pohyby typu
    <strong>Presun lokácie</strong>.
  </span>
</div>

<?php if (!$fromId): ?>
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-table-cells-large"></i> Obsadené lokácie</div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr><th style="width:140px">Kód</th><th>Popis</th>
          <th style="width:100px">Zóna</th><th style="width:90px" class="hx-num">Druhov</th></tr></thead>
        <tbody>
        <?php foreach ($locations as $l): if (!(int)$l['cards']) { continue; } ?>
          <tr>
            <td><a href="<?= url('relocate', ['from' => (int)$l['id']]) ?>">
              <strong><?= h((string)$l['code']) ?></strong></a></td>
            <td><?= h((string)$l['name']) ?></td>
            <td><?= h((string)$l['zone']) ?></td>
            <td class="hx-num"><?= (int)$l['cards'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php else: ?>

  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-box"></i>
      Obsah lokácie <?= h((string)($fromRow['code'] ?? '')) ?> (<?= count($rows) ?>)</div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:130px">Kód</th><th>Názov</th>
          <th style="width:110px">Šarža</th>
          <th style="width:90px" class="hx-num">Na lokácii</th>
          <th style="width:90px" class="hx-num">Rezerv. / blok.</th>
          <th style="width:90px" class="hx-num">Voľné</th>
          <th style="width:110px"></th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="7" class="hx-empty">Lokácia je prázdna.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): $free = max(0, (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity']); ?>
          <tr>
            <td><strong><?= h((string)$r['code']) ?></strong></td>
            <td><?= h((string)$r['name']) ?></td>
            <td><?= h((string)$r['batch_no']) ?: '—' ?></td>
            <td class="hx-num"><?= fmt_qty($r['quantity']) ?></td>
            <td class="hx-num <?= (float)$r['reserved_quantity'] > 0 ? 'text-warning' : 'text-muted' ?>">
              <?= fmt_qty($r['reserved_quantity']) ?><?php if ((float)$r['blocked_quantity'] > 0): ?>
              <span class="text-danger" title="blokované"> / <?= fmt_qty($r['blocked_quantity']) ?></span><?php endif; ?></td>
            <td class="hx-num"><strong><?= fmt_qty($free) ?></strong></td>
            <td>
              <button class="btn btn-sm btn-outline-primary py-0 px-2" data-bs-toggle="modal"
                      data-bs-target="#mv<?= (int)$r['id'] ?>" <?= $free > 0 ? '' : 'disabled' ?>>
                <i class="fa-solid fa-arrow-right"></i> Presunúť</button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($rows): ?>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="moveall">
      <input type="hidden" name="from" value="<?= $fromId ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-right-from-bracket"></i> Presunúť celý obsah lokácie</div>
        <div class="hx-panel-body">
          <div class="row g-2 align-items-end">
            <div class="col-md-5">
              <label class="hx-req">Cieľová lokácia</label>
              <select name="to" class="form-select" required>
                <option value="">— vyberte —</option>
                <?php foreach ($locations as $l): if ((int)$l['id'] === $fromId) { continue; } ?>
                  <option value="<?= (int)$l['id'] ?>"><?= h((string)$l['code']) ?>
                    <?= (int)$l['cards'] ? '' : '(voľná)' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <button class="btn btn-warning w-100"
                      data-confirm="Presunúť celý obsah lokácie <?= h((string)($fromRow['code'] ?? '')) ?>?">
                <i class="fa-solid fa-right-from-bracket"></i> Presunúť všetko</button>
            </div>
          </div>
          <div class="text-muted mt-2" style="font-size:12px">
            Rezervované kusy zostanú na pôvodnej lokácii – počíta s nimi potvrdený doklad.
          </div>
        </div>
      </div>
    </form>

    <?php foreach ($rows as $r): $free = max(0, (float)$r['quantity'] - (float)$r['reserved_quantity'] - (float)$r['blocked_quantity']); ?>
      <div class="modal fade" id="mv<?= (int)$r['id'] ?>" tabindex="-1"><div class="modal-dialog">
        <form method="post" class="modal-content hx-form"><?= csrf_field() ?>
          <input type="hidden" name="act" value="move">
          <input type="hidden" name="from" value="<?= $fromId ?>">
          <input type="hidden" name="item_id" value="<?= (int)$r['id'] ?>">
          <div class="modal-header py-2">
            <h6 class="modal-title">Presun – <?= h((string)$r['code']) ?></h6>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
          <div class="modal-body">
            <p class="text-muted" style="font-size:12px">
              <?= h((string)$r['name']) ?><?= $r['batch_no'] ? ' · šarža ' . h((string)$r['batch_no']) : '' ?><br>
              Z lokácie <strong><?= h((string)($fromRow['code'] ?? '')) ?></strong>,
              voľné množstvo <strong><?= fmt_qty($free) ?> <?= h((string)$r['unit_code']) ?></strong>.
            </p>
            <div class="row">
              <div class="col-6 mb-r">
                <label class="hx-req">Množstvo</label>
                <input type="number" step="0.001" name="qty" class="form-control text-end" required
                       max="<?= h((string)$free) ?>" value="<?= h(rtrim(rtrim(number_format($free, 3, '.', ''), '0'), '.')) ?>">
              </div>
              <div class="col-6 mb-r">
                <label class="hx-req">Cieľová lokácia</label>
                <select name="to" class="form-select" required>
                  <option value="">— vyberte —</option>
                  <?php foreach ($locations as $l): if ((int)$l['id'] === $fromId) { continue; } ?>
                    <option value="<?= (int)$l['id'] ?>"><?= h((string)$l['code']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 mb-r">
                <label>Poznámka</label>
                <input name="note" class="form-control" maxlength="150">
              </div>
            </div>
          </div>
          <div class="modal-footer py-2">
            <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Späť</button>
            <button class="btn btn-sm btn-primary"><i class="fa-solid fa-arrow-right"></i> Presunúť</button></div>
        </form></div></div>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
