<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – prehľady.
 * Vybrané zostavy pre prácu v hale: čo chýba, čo sa dnes hýbalo,
 * čo dlho leží a ktoré regály sú prázdne.
 */
Auth::require('report.view');
$cid = Auth::companyId();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}
$whId = scan_wh();
$r = get_str('r');

$SC_TITLE  = 'Prehľady';
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';

/* ================= PODLIMITNÉ ZÁSOBY ================= */
if ($r === 'low'):
    $rows = DB::all(
        'SELECT p.id, p.code, p.name, p.min_stock, u.code AS unit_code,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                          WHERE si.product_id = p.id AND si.warehouse_id = :w),0) AS on_hand
         FROM products p JOIN units u ON u.id = p.unit_id
         WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
           AND COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                         WHERE si.product_id = p.id AND si.warehouse_id = :w2),0) < p.min_stock
         ORDER BY p.code LIMIT 100',
        ['c' => $cid, 'w' => $whId, 'w2' => $whId]
    );
?>
  <div class="sc-doc">
    <div><div class="num">Chýbajúci tovar</div><div class="meta">pod minimálnou zásobou</div></div>
    <div class="cnt"><b><?= count($rows) ?></b><small>položiek</small></div>
  </div>
  <?php if (!$rows): ?>
    <div class="sc-empty">Nič nie je pod minimom.</div>
  <?php endif; ?>
  <ul class="sc-list">
    <?php foreach ($rows as $x): ?>
      <li class="sc-li open">
        <a class="tx" href="<?= surl('stock', ['pid' => (int)$x['id']]) ?>"
           style="color:inherit;text-decoration:none">
          <span class="c"><?= h((string)$x['code']) ?></span>
          <span class="n"><?= h((string)$x['name']) ?></span>
        </a>
        <span class="q"><b class="r-txt"><?= fmt_qty($x['on_hand'], 0) ?></b>
          <small>min <?= fmt_qty($x['min_stock'], 0) ?></small></span>
      </li>
    <?php endforeach; ?>
  </ul>

<?php
/* ================= DNEŠNÉ POHYBY ================= */
elseif ($r === 'today'):
    $rows = DB::all(
        "SELECT m.movement_type, m.quantity, m.created_at, p.code, p.name, u.code AS unit_code,
                d.number AS doc_number, l.code AS loc_code
         FROM stock_movements m
         JOIN products p ON p.id = m.product_id
         JOIN units u ON u.id = p.unit_id
         LEFT JOIN documents d ON d.id = m.document_id
         LEFT JOIN locations l ON l.id = m.location_id
         WHERE m.company_id = :c AND m.warehouse_id = :w AND m.movement_date = CURDATE()
         ORDER BY m.id DESC LIMIT 80",
        ['c' => $cid, 'w' => $whId]
    );
    $in = 0.0;
    $out = 0.0;
    foreach ($rows as $x) {
        if ($x['movement_type'] === 'IN') { $in += (float)$x['quantity']; } else { $out += (float)$x['quantity']; }
    }
?>
  <div class="sc-card">
    <div class="sc-nums">
      <div><div class="v g-txt"><?= fmt_qty($in, 0) ?></div><div class="k">prijaté dnes</div></div>
      <div><div class="v r-txt"><?= fmt_qty($out, 0) ?></div><div class="k">vydané dnes</div></div>
      <div><div class="v"><?= count($rows) ?></div><div class="k">pohybov</div></div>
    </div>
  </div>
  <?php if (!$rows): ?>
    <div class="sc-empty">Dnes sa na sklade nič nehýbalo.</div>
  <?php endif; ?>
  <ul class="sc-list">
    <?php foreach ($rows as $x): ?>
      <li class="sc-li <?= $x['movement_type'] === 'IN' ? 'done' : 'over' ?>" style="opacity:1">
        <span class="mark"><?= $x['movement_type'] === 'IN' ? '&#8681;' : '&#8679;' ?></span>
        <span class="tx">
          <span class="c"><?= h((string)$x['code']) ?><?= $x['loc_code'] ? ' · ' . h((string)$x['loc_code']) : '' ?></span>
          <span class="n"><?= h((string)$x['name']) ?></span>
        <span class="q"><b><?= fmt_qty($x['quantity'], 0) ?></b>
          <small><?= h(date('H:i', strtotime((string)$x['created_at']))) ?></small></span>
      </li>
    <?php endforeach; ?>
  </ul>

<?php
/* ================= LEŽIAKY ================= */
elseif ($r === 'dead'):
    $rows = DB::all(
        'SELECT p.id, p.code, p.name, u.code AS unit_code,
                SUM(si.quantity) AS qty, MAX(si.last_movement_at) AS last_mov,
                DATEDIFF(CURDATE(), COALESCE(MAX(si.last_movement_at), p.created_at)) AS days_idle
         FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE si.company_id = :c AND si.warehouse_id = :w AND si.quantity > 0
         GROUP BY p.id, p.code, p.name, u.code, p.created_at
         HAVING days_idle > 90 ORDER BY days_idle DESC LIMIT 60',
        ['c' => $cid, 'w' => $whId]
    );
?>
  <div class="sc-doc">
    <div><div class="num">Ležiaky</div><div class="meta">bez pohybu viac než 90 dní</div></div>
    <div class="cnt"><b><?= count($rows) ?></b><small>položiek</small></div>
  </div>
  <?php if (!$rows): ?>
    <div class="sc-empty">Všetko sa hýbe.</div>
  <?php endif; ?>
  <ul class="sc-list">
    <?php foreach ($rows as $x): ?>
      <li class="sc-li">
        <a class="tx" href="<?= surl('stock', ['pid' => (int)$x['id']]) ?>"
           style="color:inherit;text-decoration:none">
          <span class="c"><?= h((string)$x['code']) ?></span>
          <span class="n"><?= h((string)$x['name']) ?></span>
        </a>
        <span class="q"><b><?= fmt_qty($x['qty'], 0) ?></b>
          <small><?= (int)$x['days_idle'] ?> dní</small></span>
      </li>
    <?php endforeach; ?>
  </ul>

<?php
/* ================= PRÁZDNE REGÁLY ================= */
elseif ($r === 'empty'):
    $rows = DB::all(
        'SELECT l.id, l.code, l.name, l.zone FROM locations l
         WHERE l.warehouse_id = :w AND l.is_active = 1
           AND NOT EXISTS (SELECT 1 FROM stock_items si
                           WHERE si.location_id = l.id AND si.quantity <> 0)
         ORDER BY l.code LIMIT 120',
        ['w' => $whId]
    );
?>
  <div class="sc-doc">
    <div><div class="num">Voľné regály</div><div class="meta">bez zásoby – kam sa dá uložiť</div></div>
    <div class="cnt"><b><?= count($rows) ?></b><small>lokácií</small></div>
  </div>
  <ul class="sc-list">
    <?php foreach ($rows as $x): ?>
      <li class="sc-li">
        <a class="tx" href="<?= surl('loc', ['id' => (int)$x['id']]) ?>"
           style="color:inherit;text-decoration:none">
          <span class="n"><?= h((string)$x['code']) ?></span>
          <span class="c"><?= h((string)($x['name'] ?: ($x['zone'] ? 'zóna ' . $x['zone'] : ''))) ?></span>
        </a>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if (!$rows): ?>
    <div class="sc-empty">Všetky regály sú obsadené.</div>
  <?php endif; ?>

<?php
/* ================= VÝBER PREHĽADU ================= */
else:
?>
  <div class="sc-grid">
    <a class="sc-tile low" href="<?= surl('reports', ['r' => 'low']) ?>">
      <span class="lb">CHÝBAJÚCI TOVAR</span>
      <span class="n">pod minimom</span>
    </a>
    <a class="sc-tile low" href="<?= surl('reports', ['r' => 'today']) ?>">
      <span class="lb">DNEŠNÉ POHYBY</span>
      <span class="n">príjem a výdaj</span>
    </a>
    <a class="sc-tile low" href="<?= surl('reports', ['r' => 'dead']) ?>">
      <span class="lb">LEŽIAKY</span>
      <span class="n">bez pohybu 90 dní</span>
    </a>
    <a class="sc-tile low" href="<?= surl('reports', ['r' => 'empty']) ?>">
      <span class="lb">VOĽNÉ REGÁLY</span>
      <span class="n">kam uložiť</span>
    </a>
  </div>
<?php endif; ?>

<a class="sc-btn sm" href="<?= $r !== '' ? surl('reports') : surl('menu') ?>">Späť</a>

<?php ?>
 <div class="sc-bar">
   <a class="sc-btn third" style="margin-left:auto" href="<?= surl('menu') ?>">Späť</a>
 </div>
 <?php
 include __DIR__ . '/../../views/scan_footer.php'; ?>
