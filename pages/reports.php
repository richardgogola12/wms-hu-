<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$r   = get_str('r', 'valuation');
$whId = Context::warehouseId();   /* sklad z pätičky; 0 = všetky povolené */
/* Sklad sa musí overiť. Bez toho si používateľ obmedzený na
   sklad A prečítal cez ?wh=<sklad B> ocenenie, obrátkovosť aj ležiaky
   skladu B – a s wh=0 všetky sklady naraz. */
if ($whId > 0 && !own_warehouse($whId)) {
    $whId = 0;
}
$from = get_str('from', date('Y-m-01', strtotime('-5 months')));
$to   = get_str('to', date('Y-m-d'));

/**
 * Výkon obsluhy za obdobie.
 * Čas na doklad sa počíta ako rozpätie medzi prvým a posledným skenom
 * na doklade; doklady s jediným riadkom sa do priemeru nerátajú, lebo
 * z nich sa trvanie určiť nedá.
 *
 * @return array<int,array>
 */
function report_performance(int $cid, string $from, string $to): array
{
    $df = $from . ' 00:00:00';
    $dt = $to . ' 23:59:59';

    $rows = DB::all(
        "SELECT us.id, us.full_name, COALESCE(ro.name, '—') AS role_name,
                COUNT(DISTINCT di.document_id) AS docs,
                COUNT(*) AS lines_cnt,
                COALESCE(SUM(di.picked_quantity),0) AS qty
         FROM document_items di
         JOIN documents d ON d.id = di.document_id
         JOIN users us ON us.id = di.picked_by
         LEFT JOIN user_companies uc ON uc.user_id = us.id AND uc.company_id = d.company_id
         LEFT JOIN roles ro ON ro.id = uc.role_id
         WHERE d.company_id = :c AND di.picked_at BETWEEN :df AND :dt
         GROUP BY us.id, us.full_name, ro.name
         ORDER BY lines_cnt DESC",
        ['c' => $cid, 'df' => $df, 'dt' => $dt]
    );
    if (!$rows) {
        return [];
    }

    /* trvanie práce na doklade – rozpätie medzi prvým a posledným skenom */
    $spans = DB::all(
        'SELECT di.picked_by, di.document_id,
                TIMESTAMPDIFF(SECOND, MIN(di.picked_at), MAX(di.picked_at)) AS span_sec,
                COUNT(*) AS cnt
         FROM document_items di
         JOIN documents d ON d.id = di.document_id
         WHERE d.company_id = :c AND di.picked_at BETWEEN :df AND :dt AND di.picked_by IS NOT NULL
         GROUP BY di.picked_by, di.document_id',
        ['c' => $cid, 'df' => $df, 'dt' => $dt]
    );
    $agg = [];
    foreach ($spans as $sp) {
        if ((int)$sp['cnt'] < 2) {
            continue;   // z jedného riadku sa trvanie určiť nedá
        }
        $u = (int)$sp['picked_by'];
        $agg[$u]['sec']  = ($agg[$u]['sec'] ?? 0) + (int)$sp['span_sec'];
        $agg[$u]['docs'] = ($agg[$u]['docs'] ?? 0) + 1;
        $agg[$u]['lines'] = ($agg[$u]['lines'] ?? 0) + (int)$sp['cnt'];
    }

    $posted = [];
    foreach (DB::all(
        'SELECT posted_by, COUNT(*) AS c FROM documents
         WHERE company_id = :c AND posted_at BETWEEN :df AND :dt AND posted_by IS NOT NULL
         GROUP BY posted_by', ['c' => $cid, 'df' => $df, 'dt' => $dt]) as $x) {
        $posted[(int)$x['posted_by']] = (int)$x['c'];
    }
    $cancelled = [];
    foreach (DB::all(
        'SELECT cancelled_by, COUNT(*) AS c FROM documents
         WHERE company_id = :c AND cancelled_at BETWEEN :df AND :dt AND cancelled_by IS NOT NULL
         GROUP BY cancelled_by', ['c' => $cid, 'df' => $df, 'dt' => $dt]) as $x) {
        $cancelled[(int)$x['cancelled_by']] = (int)$x['c'];
    }
    $adjusts = [];
    foreach (DB::all(
        "SELECT user_id, COUNT(*) AS c FROM audit_log
         WHERE company_id = :c AND action = 'PICK_ADJUST' AND created_at BETWEEN :df AND :dt
           AND user_id IS NOT NULL GROUP BY user_id",
        ['c' => $cid, 'df' => $df, 'dt' => $dt]) as $x) {
        $adjusts[(int)$x['user_id']] = (int)$x['c'];
    }

    foreach ($rows as &$r) {
        $u = (int)$r['id'];
        $r['posted']    = $posted[$u] ?? 0;
        $r['cancelled'] = $cancelled[$u] ?? 0;
        $r['adjusts']   = $adjusts[$u] ?? 0;
        $sec  = $agg[$u]['sec']   ?? 0;
        $dcnt = $agg[$u]['docs']  ?? 0;
        $lcnt = $agg[$u]['lines'] ?? 0;
        $r['avg_min']  = $dcnt > 0 ? round($sec / $dcnt / 60, 1) : null;
        $r['per_hour'] = $sec > 0 ? round($lcnt / ($sec / 3600), 1) : null;
    }
    unset($r);
    return $rows;
}

$reports = [
    'valuation' => ['Ocenenie zásob', 'money-bill-wave'],
    'lowstock'  => ['Podlimitné zásoby', 'triangle-exclamation'],
    'turnover'  => ['Obrátkovosť tovaru', 'chart-line'],
    'abc'       => ['ABC analýza', 'chart-simple'],
    'partners'  => ['Obrat podľa partnerov', 'users'],
    'monthly'   => ['Mesačná štatistika', 'calendar-days'],
    'dead'      => ['Ležiaky (bez pohybu)', 'hourglass-half'],
    'performance' => ['Výkon obsluhy', 'gauge-high'],
    'capacity'  => ['Naplnenosť lokácií', 'warehouse'],
];

/* Prehľady, ktoré sú celé o obstarávacích cenách, sa bez práva na
   nákupné ceny vôbec neponúkajú – inak by sa dala hodnota zásob
   prečítať z prehľadu, hoci v stave skladu je skrytá. */
if (!can_cost()) {
    unset($reports['valuation'], $reports['abc'], $reports['partners']);
    if (in_array($r, ['valuation', 'abc', 'partners'], true)) {
        flash('warning', 'Na prehľady s obstarávacími cenami nemáte oprávnenie.');
        $r = 'lowstock';
    }
}

if (!isset($reports[$r])) {
    $r = can_cost() ? 'valuation' : 'lowstock';
}


/* ---------- export prehľadu do CSV ----------
   Každý report má vlastný dotaz, preto sa dáta pripravia rovnako ako
   pri zobrazení a odošlú sa cez Export::xlsx(). */
if (in_array(get_str('export'), ['xlsx', 'csv'], true)) {
    /* Keď sklad nie je zvolený, neznamená to „všetky sklady firmy",
       ale „všetky, na ktoré mám právo" – o to sa stará wh_filter(). */
    $whCond  = $whId > 0 ? ' AND si.warehouse_id = :w' : wh_filter('si.warehouse_id');
    $whCondM = $whId > 0 ? ' AND m.warehouse_id = :w'  : wh_filter('m.warehouse_id');
    $pw      = $whId > 0 ? ['w' => $whId] : [];
    $head = [];
    $data = [];

    if ($r === 'valuation') {
        $head = ['Kód', 'Názov', 'Kategória', 'MJ', 'Množstvo', 'Priemerná cena', 'Hodnota'];
        $data = DB::all(
            "SELECT p.code, p.name, pc.name AS category_name, u.code AS unit_code,
                    SUM(si.quantity) AS qty,
                    CASE WHEN SUM(si.quantity) <> 0 THEN SUM(si.quantity * si.avg_price) / SUM(si.quantity) ELSE 0 END AS avg_price,
                    SUM(si.quantity * si.avg_price) AS val
             FROM stock_items si
             JOIN products p ON p.id = si.product_id
             JOIN units u ON u.id = p.unit_id
             LEFT JOIN product_categories pc ON pc.id = p.category_id
             WHERE si.company_id = :c AND si.quantity <> 0 $whCond
             GROUP BY p.id, p.code, p.name, pc.name, u.code ORDER BY val DESC",
            ['c' => $cid] + $pw);
    } elseif ($r === 'lowstock') {
        $head = ['Kód', 'Názov', 'MJ', 'Na sklade', 'Minimum', 'Maximum', 'Chýba', 'Nákupná cena'];
        $data = DB::all(
            'SELECT p.code, p.name, u.code AS unit_code,
                    COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) AS on_hand,
                    p.min_stock, p.max_stock,
                    (p.min_stock - COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0)) AS missing,
                    p.purchase_price
             FROM products p JOIN units u ON u.id = p.unit_id
             WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
               AND COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) < p.min_stock
             ORDER BY p.code', ['c' => $cid]);
    } elseif ($r === 'turnover') {
        $head = ['Kód', 'Názov', 'MJ', 'Príjem', 'Výdaj', 'Hodnota výdaja', 'Na sklade', 'Pohybov'];
        $data = DB::all(
            "SELECT p.code, p.name, u.code AS unit_code,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'IN' THEN m.quantity END),0) AS qty_in,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.quantity END),0) AS qty_out,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value END),0) AS val_out,
                    COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) AS on_hand,
                    COUNT(*) AS mov_count
             FROM stock_movements m
             JOIN products p ON p.id = m.product_id
             JOIN units u ON u.id = p.unit_id
             WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt $whCondM
             GROUP BY p.id, p.code, p.name, u.code ORDER BY qty_out DESC",
            ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw);
    } elseif ($r === 'abc') {
        $head = ['Kód', 'Názov', 'Vydané množstvo', 'Hodnota výdaja'];
        $data = DB::all(
            "SELECT p.code, p.name,
                    COALESCE(SUM(m.quantity),0) AS qty_out,
                    COALESCE(SUM(m.total_value),0) AS val_out
             FROM stock_movements m JOIN products p ON p.id = m.product_id
             WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt
               AND m.movement_type = 'OUT' $whCondM
             GROUP BY p.id, p.code, p.name HAVING val_out > 0 ORDER BY val_out DESC",
            ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw);
    } elseif ($r === 'partners') {
        $head = ['Kód', 'Partner', 'Dokladov', 'Množstvo', 'Nákup', 'Predaj', 'Posledný doklad'];
        $data = DB::all(
            "SELECT pa.code, pa.name, COUNT(DISTINCT d.id) AS doc_count,
                    COALESCE(SUM(d.total_quantity),0) AS qty,
                    COALESCE(SUM(CASE WHEN d.doc_type = 'PR' THEN d.total_value END),0) AS val_in,
                    COALESCE(SUM(CASE WHEN d.doc_type = 'VY' THEN d.total_value END),0) AS val_out,
                    MAX(d.doc_date) AS last_doc
             FROM documents d JOIN partners pa ON pa.id = d.partner_id
             WHERE d.company_id = :c AND d.status = 'POSTED' AND d.doc_date BETWEEN :df AND :dt
             GROUP BY pa.id, pa.code, pa.name ORDER BY (val_in + val_out) DESC",
            ['c' => $cid, 'df' => $from, 'dt' => $to]);
    } elseif ($r === 'monthly') {
        $head = ['Mesiac', 'Príjem množstvo', 'Výdaj množstvo', 'Hodnota príjmu', 'Hodnota výdaja',
                 'Pohybov', 'Dokladov', 'Položiek'];
        $data = DB::all(
            "SELECT DATE_FORMAT(m.movement_date,'%Y-%m') AS ym,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'IN' THEN m.quantity END),0) AS qty_in,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.quantity END),0) AS qty_out,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'IN' THEN m.total_value END),0) AS val_in,
                    COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value END),0) AS val_out,
                    COUNT(*) AS mov_count, COUNT(DISTINCT m.document_id) AS doc_count,
                    COUNT(DISTINCT m.product_id) AS prod_count
             FROM stock_movements m
             WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt $whCondM
             GROUP BY ym ORDER BY ym DESC",
            ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw);
    } elseif ($r === 'dead') {
        $head = ['Kód', 'Názov', 'MJ', 'Na sklade', 'Viazaná hodnota', 'Posledný pohyb', 'Dní bez pohybu'];
        $data = DB::all(
            "SELECT p.code, p.name, u.code AS unit_code, SUM(si.quantity) AS qty,
                    SUM(si.quantity * si.avg_price) AS val, MAX(si.last_movement_at) AS last_mov,
                    DATEDIFF(CURDATE(), COALESCE(MAX(si.last_movement_at), p.created_at)) AS days_idle
             FROM stock_items si
             JOIN products p ON p.id = si.product_id
             JOIN units u ON u.id = p.unit_id
             WHERE si.company_id = :c AND si.quantity > 0 $whCond
             GROUP BY p.id, p.code, p.name, u.code, p.created_at
             HAVING days_idle > 30 ORDER BY days_idle DESC",
            ['c' => $cid] + $pw);
    } elseif ($r === 'performance') {
        $head = ['Používateľ', 'Rola', 'Vybavených dokladov', 'Riadkov', 'Množstvo',
                 'Zrealizovaných', 'Stornovaných', 'Úprav množstiev', 'Minút na doklad', 'Riadkov za hodinu'];
        $data = [];
        foreach (report_performance($cid, $from, $to) as $x) {
            $data[] = [$x['full_name'], $x['role_name'], $x['docs'], $x['lines_cnt'], $x['qty'],
                       $x['posted'], $x['cancelled'], $x['adjusts'],
                       $x['avg_min'] !== null ? $x['avg_min'] : '', $x['per_hour'] ?? ''];
        }
    }
    Audit::log('REPORT', 0, 'EXPORT', 'Export prehľadu ' . $r . ' (' . count($data) . ' riadkov)');
    /* To isté platí pre prehľady: čo je na obrazovke zakryté, nesmie
       odísť ani v súbore. */
    if (!can_cost()) {
        $exCost = ['avg_price', 'val', 'val_in', 'val_out', 'purchase_price',
                   'stock_value', 'total_value', 'cost'];
        foreach ($data as &$exRow) {
            foreach ($exCost as $exC) {
                if (array_key_exists($exC, $exRow)) {
                    $exRow[$exC] = '';
                }
            }
        }
        unset($exRow);
    }
    Export::xlsx('prehlad_' . $r, $head, $data);
}

$PAGE_TITLE = 'Prehľad: ' . $reports[$r][0];
$PAGE_ICON  = $reports[$r][1];
/* Výber zostavy je v páse kariet – každá zostava jedno tlačidlo. */
$rpBtns = [];
foreach ($reports as $rk => [$rName, $rIcon]) {
    $rpBtns[] = [$rIcon, $rName, url('reports', ['r' => $rk]), $rk === $r ? 'big' : 'small', null, 'on' => $rk === $r];
}
$RIBBON['actions'] = [['Zostava', $rpBtns]];
include __DIR__ . '/../views/header.php';
?>
<?php if (in_array($r, ['turnover', 'abc', 'partners', 'monthly', 'performance'], true)): ?>
<div class="hx-toolbar no-print">
  <form method="get" action="index.php" class="d-flex gap-1 align-items-center">
    <input type="hidden" name="p" value="reports">
    <input type="hidden" name="r" value="<?= h($r) ?>">
    <label class="m-0">Obdobie</label>
    <input type="date" name="from" class="form-control" style="width:135px" value="<?= h($from) ?>" data-autosubmit>
    <input type="date" name="to" class="form-control" style="width:135px" value="<?= h($to) ?>" data-autosubmit>
  </form>
</div>
<?php endif; ?>

<?php
/* ================== spoločné fragmenty podmienok ================== */
$whCond   = $whId > 0 ? ' AND si.warehouse_id = :w' : wh_filter('si.warehouse_id');
$whCondM  = $whId > 0 ? ' AND m.warehouse_id = :w'  : wh_filter('m.warehouse_id');
$pw       = $whId > 0 ? ['w' => $whId] : [];

/* ===================================================================
 * 1) OCENENIE ZÁSOB
 * =================================================================== */
if ($r === 'valuation'):
    $rows = DB::all(
        "SELECT p.id, p.code, p.name, u.code AS unit_code, pc.name AS category_name,
                SUM(si.quantity) AS qty,
                SUM(si.quantity * si.avg_price) AS val,
                CASE WHEN SUM(si.quantity) <> 0
                     THEN SUM(si.quantity * si.avg_price) / SUM(si.quantity) ELSE 0 END AS avg_price
         FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         LEFT JOIN product_categories pc ON pc.id = p.category_id
         WHERE si.company_id = :c AND si.quantity <> 0 $whCond
         GROUP BY p.id, p.code, p.name, u.code, pc.name
         ORDER BY val DESC LIMIT 1000",
        ['c' => $cid] + $pw
    );
    $tot = 0.0;
    foreach ($rows as $x) {
        $tot += (float)$x['val'];
    } ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Kód</th><th>Názov</th><th style="width:150px">Kategória</th><th style="width:45px">MJ</th>
          <th style="width:110px" class="hx-num">Množstvo</th><th style="width:110px" class="hx-num">Priem. cena</th>
          <th style="width:120px" class="hx-num">Hodnota</th><th style="width:90px" class="hx-num">Podiel %</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="8" class="hx-empty">Žiadne zásoby.</td></tr><?php endif; ?>
        <?php foreach ($rows as $x): ?>
          <tr>
            <td><a href="<?= url('product_card', ['id' => $x['id']]) ?>"><?= h($x['code']) ?></a></td>
            <td><?= h($x['name']) ?></td>
            <td><?= h((string)($x['category_name'] ?? '')) ?></td>
            <td><?= h($x['unit_code']) ?></td>
            <td class="hx-num"><?= fmt_qty($x['qty']) ?></td>
            <td class="hx-num"><?= fmt_cost($x['avg_price'], 4) ?></td>
            <td class="hx-num"><strong><?= fmt_cost($x['val']) ?></strong></td>
            <td class="hx-num"><?= $tot > 0 ? fmt_money((float)$x['val'] / $tot * 100) : '0,00' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="6">CELKOVÁ HODNOTA ZÁSOB</td>
          <td class="hx-num"><?= fmt_cost($tot) ?> EUR</td><td class="hx-num">100,00</td></tr></tfoot>
      </table>
    </div>

<?php
/* ===================================================================
 * 2) PODLIMITNÉ ZÁSOBY
 * =================================================================== */
elseif ($r === 'lowstock'):
    $rows = DB::all(
        'SELECT p.id, p.code, p.name, p.min_stock, p.max_stock, p.purchase_price, u.code AS unit_code,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                          WHERE si.product_id = p.id' . ($whId > 0 ? ' AND si.warehouse_id = :w' : wh_filter('si.warehouse_id')) . '),0) AS on_hand
         FROM products p
         JOIN units u ON u.id = p.unit_id
         WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
           AND COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                         WHERE si.product_id = p.id' . ($whId > 0 ? ' AND si.warehouse_id = :w2' : wh_filter('si.warehouse_id')) . '),0) < p.min_stock
         ORDER BY p.code LIMIT 1000',
        ['c' => $cid] + ($whId > 0 ? ['w' => $whId, 'w2' => $whId] : [])
    ); ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Kód</th><th>Názov</th><th style="width:45px">MJ</th>
          <th style="width:110px" class="hx-num">Na sklade</th><th style="width:100px" class="hx-num">Minimum</th>
          <th style="width:100px" class="hx-num">Maximum</th><th style="width:110px" class="hx-num">Chýba</th>
          <th style="width:120px" class="hx-num">Odporúčaná objednávka</th><th style="width:110px" class="hx-num">Odhad. náklad</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="9" class="hx-empty">Všetky zásoby sú nad minimálnou hladinou.</td></tr><?php endif; ?>
        <?php $costTot = 0.0; foreach ($rows as $x):
          $missing = (float)$x['min_stock'] - (float)$x['on_hand'];
          $order   = (float)$x['max_stock'] > 0 ? (float)$x['max_stock'] - (float)$x['on_hand'] : $missing;
          $cost    = $order * (float)$x['purchase_price'];
          $costTot += $cost; ?>
          <tr>
            <td><a href="<?= url('product_card', ['id' => $x['id']]) ?>"><?= h($x['code']) ?></a></td>
            <td><?= h($x['name']) ?></td>
            <td><?= h($x['unit_code']) ?></td>
            <td class="hx-num text-danger"><strong><?= fmt_qty($x['on_hand']) ?></strong></td>
            <td class="hx-num"><?= fmt_qty($x['min_stock']) ?></td>
            <td class="hx-num"><?= fmt_qty($x['max_stock']) ?></td>
            <td class="hx-num"><?= fmt_qty($missing) ?></td>
            <td class="hx-num"><strong><?= fmt_qty($order) ?></strong></td>
            <td class="hx-num"><?= fmt_cost($cost) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="8">ODHADOVANÝ NÁKLAD NA DOPLNENIE</td>
          <td class="hx-num"><?= fmt_cost($costTot) ?> EUR</td></tr></tfoot>
      </table>
    </div>

<?php
/* ===================================================================
 * 3) OBRÁTKOVOSŤ
 * =================================================================== */
elseif ($r === 'turnover'):
    $rows = DB::all(
        "SELECT p.id, p.code, p.name, u.code AS unit_code,
                COALESCE(SUM(CASE WHEN m.movement_type = 'IN'  THEN m.quantity END),0) AS qty_in,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.quantity END),0) AS qty_out,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value END),0) AS val_out,
                COUNT(*) AS mov_count,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) AS on_hand
         FROM stock_movements m
         JOIN products p ON p.id = m.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt $whCondM
         GROUP BY p.id, p.code, p.name, u.code
         ORDER BY qty_out DESC LIMIT 500",
        ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw
    ); ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Kód</th><th>Názov</th><th style="width:45px">MJ</th>
          <th style="width:110px" class="hx-num">Príjem</th><th style="width:110px" class="hx-num">Výdaj</th>
          <th style="width:110px" class="hx-num">Hodnota výdaja</th>
          <th style="width:100px" class="hx-num">Na sklade</th>
          <th style="width:100px" class="hx-num">Obrátka</th><th style="width:90px" class="hx-num">Pohybov</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="9" class="hx-empty">V zvolenom období neboli zaznamenané pohyby.</td></tr><?php endif; ?>
        <?php foreach ($rows as $x):
          $turn = (float)$x['on_hand'] > 0 ? (float)$x['qty_out'] / (float)$x['on_hand'] : 0; ?>
          <tr>
            <td><a href="<?= url('product_card', ['id' => $x['id']]) ?>"><?= h($x['code']) ?></a></td>
            <td><?= h($x['name']) ?></td>
            <td><?= h($x['unit_code']) ?></td>
            <td class="hx-num" style="color:#2e7d32">+<?= fmt_qty($x['qty_in']) ?></td>
            <td class="hx-num" style="color:#b3261e">−<?= fmt_qty($x['qty_out']) ?></td>
            <td class="hx-num"><?= fmt_cost($x['val_out']) ?></td>
            <td class="hx-num"><?= fmt_qty($x['on_hand']) ?></td>
            <td class="hx-num"><strong><?= fmt_money($turn) ?>×</strong></td>
            <td class="hx-num"><?= (int)$x['mov_count'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

<?php
/* ===================================================================
 * 4) ABC ANALÝZA
 * =================================================================== */
elseif ($r === 'abc'):
    $rows = DB::all(
        "SELECT p.id, p.code, p.name,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value END),0) AS val_out,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.quantity END),0) AS qty_out
         FROM stock_movements m
         JOIN products p ON p.id = m.product_id
         WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt AND m.movement_type = 'OUT' $whCondM
         GROUP BY p.id, p.code, p.name
         HAVING val_out > 0
         ORDER BY val_out DESC LIMIT 1000",
        ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw
    );
    $tot = 0.0;
    foreach ($rows as $x) {
        $tot += (float)$x['val_out'];
    }
    $cum = 0.0; ?>
    <div class="hx-panel"><div class="hx-panel-body" style="font-size:12px">
      <i class="fa-solid fa-circle-info"></i> Kategória <strong>A</strong> = prvých 80 % obratu (kľúčové položky),
      <strong>B</strong> = ďalších 15 %, <strong>C</strong> = zvyšných 5 % (okrajové položky).
    </div></div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:50px">Por.</th><th style="width:110px">Kód</th><th>Názov</th>
          <th style="width:110px" class="hx-num">Vydané množ.</th><th style="width:120px" class="hx-num">Hodnota výdaja</th>
          <th style="width:90px" class="hx-num">Podiel %</th><th style="width:100px" class="hx-num">Kumulatív %</th>
          <th style="width:80px">Kategória</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="8" class="hx-empty">V zvolenom období nebol zaznamenaný žiadny výdaj.</td></tr><?php endif; ?>
        <?php foreach ($rows as $i => $x):
          $share = $tot > 0 ? (float)$x['val_out'] / $tot * 100 : 0;
          $cum  += $share;
          $cat   = $cum <= 80 ? 'A' : ($cum <= 95 ? 'B' : 'C');
          $cls   = $cat === 'A' ? 'st-posted' : ($cat === 'B' ? 'st-confirmed' : 'st-draft'); ?>
          <tr>
            <td><?= $i + 1 ?></td>
            <td><a href="<?= url('product_card', ['id' => $x['id']]) ?>"><?= h($x['code']) ?></a></td>
            <td><?= h($x['name']) ?></td>
            <td class="hx-num"><?= fmt_qty($x['qty_out']) ?></td>
            <td class="hx-num"><strong><?= fmt_cost($x['val_out']) ?></strong></td>
            <td class="hx-num"><?= fmt_money($share) ?></td>
            <td class="hx-num"><?= fmt_money($cum) ?></td>
            <td><span class="hx-status <?= $cls ?>"><?= $cat ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="4">SPOLU</td><td class="hx-num"><?= fmt_cost($tot) ?> EUR</td><td colspan="3"></td></tr></tfoot>
      </table>
    </div>

<?php
/* ===================================================================
 * 5) OBRAT PODĽA PARTNEROV
 * =================================================================== */
elseif ($r === 'partners'):
    $rows = DB::all(
        "SELECT pa.id, pa.code, pa.name, pa.partner_type,
                COUNT(DISTINCT d.id) AS doc_count,
                COALESCE(SUM(CASE WHEN d.doc_type = 'PR' THEN d.total_value END),0) AS val_in,
                COALESCE(SUM(CASE WHEN d.doc_type = 'VY' THEN d.total_value END),0) AS val_out,
                COALESCE(SUM(d.total_quantity),0) AS qty,
                MAX(d.doc_date) AS last_doc
         FROM documents d
         JOIN partners pa ON pa.id = d.partner_id
         WHERE d.company_id = :c AND d.status = 'POSTED' AND d.doc_date BETWEEN :df AND :dt
         GROUP BY pa.id, pa.code, pa.name, pa.partner_type
         ORDER BY (COALESCE(SUM(CASE WHEN d.doc_type = 'PR' THEN d.total_value END),0)
                 + COALESCE(SUM(CASE WHEN d.doc_type = 'VY' THEN d.total_value END),0)) DESC
         LIMIT 500",
        ['c' => $cid, 'df' => $from, 'dt' => $to]
    );
    $typeNames = ['SUPPLIER' => 'Dodávateľ', 'CUSTOMER' => 'Odberateľ', 'BOTH' => 'Obojaký']; ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Kód</th><th>Partner</th><th style="width:110px">Typ</th>
          <th style="width:90px" class="hx-num">Dokladov</th><th style="width:110px" class="hx-num">Množstvo</th>
          <th style="width:120px" class="hx-num">Nákup (príjemky)</th><th style="width:120px" class="hx-num">Predaj (výdajky)</th>
          <th style="width:120px" class="hx-num">Spolu</th><th style="width:100px">Posledný doklad</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="9" class="hx-empty">V období nie sú realizované doklady s partnermi.</td></tr><?php endif; ?>
        <?php $ti = 0.0; $to2 = 0.0; foreach ($rows as $x):
          $ti += (float)$x['val_in']; $to2 += (float)$x['val_out']; ?>
          <tr>
            <td><strong><?= h($x['code']) ?></strong></td>
            <td><?= h($x['name']) ?></td>
            <td><?= h($typeNames[$x['partner_type']] ?? '') ?></td>
            <td class="hx-num"><?= (int)$x['doc_count'] ?></td>
            <td class="hx-num"><?= fmt_qty($x['qty']) ?></td>
            <td class="hx-num" style="color:#2e7d32"><?= fmt_cost($x['val_in']) ?></td>
            <td class="hx-num" style="color:#b3261e"><?= fmt_cost($x['val_out']) ?></td>
            <td class="hx-num"><strong><?= fmt_cost((float)$x['val_in'] + (float)$x['val_out']) ?></strong></td>
            <td><?= h(fmt_date($x['last_doc'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="5">SPOLU</td>
          <td class="hx-num"><?= fmt_cost($ti) ?></td><td class="hx-num"><?= fmt_cost($to2) ?></td>
          <td class="hx-num"><?= fmt_cost($ti + $to2) ?></td><td></td></tr></tfoot>
      </table>
    </div>

<?php
/* ===================================================================
 * 6) MESAČNÁ ŠTATISTIKA
 * =================================================================== */
elseif ($r === 'monthly'):
    $rows = DB::all(
        "SELECT DATE_FORMAT(m.movement_date,'%Y-%m') AS ym,
                COALESCE(SUM(CASE WHEN m.movement_type = 'IN'  THEN m.quantity END),0) AS qty_in,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.quantity END),0) AS qty_out,
                COALESCE(SUM(CASE WHEN m.movement_type = 'IN'  THEN m.total_value END),0) AS val_in,
                COALESCE(SUM(CASE WHEN m.movement_type = 'OUT' THEN m.total_value END),0) AS val_out,
                COUNT(*) AS mov_count,
                COUNT(DISTINCT m.document_id) AS doc_count,
                COUNT(DISTINCT m.product_id) AS prod_count
         FROM stock_movements m
         WHERE m.company_id = :c AND m.movement_date BETWEEN :df AND :dt $whCondM
         GROUP BY ym ORDER BY ym DESC",
        ['c' => $cid, 'df' => $from, 'dt' => $to] + $pw
    ); ?>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Mesiac</th>
          <th style="width:120px" class="hx-num">Príjem množ.</th><th style="width:120px" class="hx-num">Výdaj množ.</th>
          <th style="width:130px" class="hx-num">Hodnota príjmu</th><th style="width:130px" class="hx-num">Hodnota výdaja</th>
          <th style="width:130px" class="hx-num">Rozdiel</th>
          <th style="width:100px" class="hx-num">Pohybov</th><th style="width:100px" class="hx-num">Dokladov</th>
          <th style="width:100px" class="hx-num">Položiek</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="9" class="hx-empty">V období neboli zaznamenané pohyby.</td></tr><?php endif; ?>
        <?php foreach ($rows as $x): $diff = (float)$x['val_in'] - (float)$x['val_out']; ?>
          <tr>
            <td><strong><?= h($x['ym']) ?></strong></td>
            <td class="hx-num" style="color:#2e7d32"><?= fmt_qty($x['qty_in']) ?></td>
            <td class="hx-num" style="color:#b3261e"><?= fmt_qty($x['qty_out']) ?></td>
            <td class="hx-num" style="color:#2e7d32"><?= fmt_cost($x['val_in']) ?></td>
            <td class="hx-num" style="color:#b3261e"><?= fmt_cost($x['val_out']) ?></td>
            <td class="hx-num" style="color:<?= $diff < 0 ? '#b3261e' : '#2e7d32' ?>"><strong><?= fmt_cost($diff) ?></strong></td>
            <td class="hx-num"><?= (int)$x['mov_count'] ?></td>
            <td class="hx-num"><?= (int)$x['doc_count'] ?></td>
            <td class="hx-num"><?= (int)$x['prod_count'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

<?php
/* ===================================================================
 * 7) LEŽIAKY
 * =================================================================== */
elseif ($r === 'dead'):
    $rows = DB::all(
        "SELECT p.id, p.code, p.name, u.code AS unit_code,
                SUM(si.quantity) AS qty,
                SUM(si.quantity * si.avg_price) AS val,
                MAX(si.last_movement_at) AS last_mov,
                DATEDIFF(CURDATE(), COALESCE(MAX(si.last_movement_at), p.created_at)) AS days_idle
         FROM stock_items si
         JOIN products p ON p.id = si.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE si.company_id = :c AND si.quantity > 0 $whCond
         GROUP BY p.id, p.code, p.name, u.code, p.created_at
         HAVING days_idle > 30
         ORDER BY days_idle DESC LIMIT 500",
        ['c' => $cid] + $pw
    ); ?>
    <div class="hx-panel"><div class="hx-panel-body" style="font-size:12px">
      <i class="fa-solid fa-circle-info"></i> Položky so zásobou, ktoré nemali pohyb viac než 30 dní. Viazaný kapitál
      v ležiakoch je vhodné riešiť zľavou, presunom alebo odpisom.
    </div></div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:110px">Kód</th><th>Názov</th><th style="width:45px">MJ</th>
          <th style="width:110px" class="hx-num">Na sklade</th><th style="width:120px" class="hx-num">Viazaná hodnota</th>
          <th style="width:130px">Posledný pohyb</th><th style="width:110px" class="hx-num">Dní bez pohybu</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="7" class="hx-empty">Žiadne ležiaky – všetky zásoby sa hýbu.</td></tr><?php endif; ?>
        <?php $tv = 0.0; foreach ($rows as $x): $tv += (float)$x['val'];
          $d = (int)$x['days_idle']; ?>
          <tr>
            <td><a href="<?= url('product_card', ['id' => $x['id']]) ?>"><?= h($x['code']) ?></a></td>
            <td><?= h($x['name']) ?></td>
            <td><?= h($x['unit_code']) ?></td>
            <td class="hx-num"><?= fmt_qty($x['qty']) ?></td>
            <td class="hx-num"><strong><?= fmt_cost($x['val']) ?></strong></td>
            <td><?= h(fmt_datetime($x['last_mov'])) ?: '—' ?></td>
            <td class="hx-num" style="color:<?= $d > 180 ? '#b3261e' : ($d > 90 ? '#f0a30a' : '#6b7c8d') ?>">
              <strong><?= $d ?></strong></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="4">VIAZANÝ KAPITÁL V LEŽIAKOCH</td>
          <td class="hx-num"><?= fmt_cost($tv) ?> EUR</td><td colspan="2"></td></tr></tfoot>
      </table>
    </div>
<?php endif; ?>

<?php
/* ============ VÝKON OBSLUHY ============ */
if ($r === 'performance'):
    $perf = report_performance($cid, $from, $to);
    $totLines = 0;
    $totDocs  = 0;
    $totAdj   = 0;
    foreach ($perf as $x) {
        $totLines += (int)$x['lines_cnt'];
        $totDocs  += (int)$x['docs'];
        $totAdj   += (int)$x['adjusts'];
    }
    $errRate = $totDocs > 0 ? round($totAdj / $totDocs * 100, 1) : 0.0;
?>
  <div class="row g-2 mb-2">
    <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Vybavených dokladov</span>
      <span class="k-value"><?= $totDocs ?></span></div></div>
    <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Naskenovaných riadkov</span>
      <span class="k-value"><?= number_format($totLines, 0, ',', ' ') ?></span></div></div>
    <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Aktívnych pracovníkov</span>
      <span class="k-value"><?= count($perf) ?></span></div></div>
    <div class="col-md-3"><div class="hx-kpi <?= $errRate > 20 ? 'k-red' : 'k-amber' ?>">
      <span class="k-label">Dokladov s úpravou</span>
      <span class="k-value"><?= $errRate ?> %</span>
      <span class="k-sub">skutočnosť sa líšila od dokladu</span></div></div>
  </div>

  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th>Pracovník</th>
        <th style="width:110px">Rola</th>
        <th style="width:90px" class="hx-num">Dokladov</th>
        <th style="width:90px" class="hx-num">Riadkov</th>
        <th style="width:110px" class="hx-num">Množstvo</th>
        <th style="width:110px" class="hx-num">Min. na doklad</th>
        <th style="width:110px" class="hx-num">Riadkov / hod.</th>
        <th style="width:100px" class="hx-num">Zrealizoval</th>
        <th style="width:90px" class="hx-num">Storien</th>
        <th style="width:100px" class="hx-num">Úprav</th>
      </tr></thead>
      <tbody>
      <?php if (!$perf): ?>
        <tr><td colspan="10" class="hx-empty">
          Za zvolené obdobie nemáme záznamy o skenovaní.
          Údaje vznikajú vybavovaním dokladov v termináli.</td></tr>
      <?php endif; ?>
      <?php foreach ($perf as $x):
          $adjPct = (int)$x['docs'] > 0 ? round((int)$x['adjusts'] / (int)$x['docs'] * 100) : 0; ?>
        <tr>
          <td><strong><?= h((string)$x['full_name']) ?></strong></td>
          <td class="text-muted"><?= h((string)$x['role_name']) ?></td>
          <td class="hx-num"><?= (int)$x['docs'] ?></td>
          <td class="hx-num"><strong><?= number_format((int)$x['lines_cnt'], 0, ',', ' ') ?></strong></td>
          <td class="hx-num"><?= fmt_qty($x['qty']) ?></td>
          <td class="hx-num"><?= $x['avg_min'] !== null ? fmt_money($x['avg_min'], 1) : '<span class="text-muted">—</span>' ?></td>
          <td class="hx-num"><?= $x['per_hour'] !== null ? fmt_money($x['per_hour'], 1) : '<span class="text-muted">—</span>' ?></td>
          <td class="hx-num"><?= (int)$x['posted'] ?></td>
          <td class="hx-num <?= (int)$x['cancelled'] > 0 ? 'text-warning' : '' ?>"><?= (int)$x['cancelled'] ?></td>
          <td class="hx-num <?= $adjPct > 25 ? 'text-danger fw-bold' : '' ?>">
            <?= (int)$x['adjusts'] ?><?= $adjPct > 0 ? ' <small>(' . $adjPct . ' %)</small>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="hx-panel mt-2">
    <div class="hx-panel-body text-muted" style="font-size:12px;line-height:1.6">
      <i class="fa-solid fa-circle-info"></i>
      <strong>Ako čítať čísla.</strong>
      <em>Min. na doklad</em> je rozpätie medzi prvým a posledným skenom na doklade –
      doklady s jediným riadkom sa do priemeru nerátajú, lebo z nich trvanie určiť nejde.
      <em>Úprav</em> hovorí, na koľkých dokladoch sa skutočne naskenované množstvo líšilo
      od predpisu; vysoké číslo nemusí znamenať chybu pracovníka – častejšie ukazuje na
      nepresné zadania z kancelárie alebo na nepresný stav zásob.
      Čísla porovnávajte len medzi porovnateľnou prácou (kusový výdaj vs. paletový príjem
      sa porovnávať nedajú) a berte ich ako podklad na rozhovor, nie ako hodnotenie.
    </div>
  </div>
<?php endif; ?>

<?php
/* ===================================================================
 * 9) NAPLNENOSŤ LOKÁCIÍ
 *
 * Ukazuje, kde už nie je kam ukladať. Lokácie bez nastaveného limitu
 * sú v zozname tiež – aby bolo vidieť, že sa nestrážia – ale bez pruhu.
 * =================================================================== */
if ($r === 'capacity'):
    $capWh = $whId;   /* naplnenosť má zmysel len pre jeden sklad */
    $zone  = get_str('zone');
    $zones = $capWh > 0 ? Capacity::zones($cid, $capWh) : [];
    $rows  = $capWh > 0 ? Capacity::overview($cid, $capWh, $zone) : [];

    $full = 0;
    $near = 0;
    foreach ($rows as $x) {
        if (!$x['has_limit']) {
            continue;
        }
        if ((float)$x['fill_pct'] >= 100) {
            $full++;
        } elseif ((float)$x['fill_pct'] >= 85) {
            $near++;
        }
    }
    $watched = count(array_filter($rows, static fn($x) => $x['has_limit']));
?>
  <?php if ($capWh <= 0): ?><?= wh_badge() ?><?php endif; ?>
  <?php if ($zones): ?>
    <div class="hx-toolbar">
      <form method="get" action="index.php" class="d-flex gap-1 align-items-center">
        <input type="hidden" name="p" value="reports">
        <input type="hidden" name="r" value="capacity">
        <label class="me-1">Zóna</label>
        <select name="zone" class="form-select" onchange="this.form.submit()">
          <option value="">— všetky zóny —</option>
          <?php foreach ($zones as $z): ?>
            <option value="<?= h($z) ?>" <?= $zone === $z ? 'selected' : '' ?>><?= h($z) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
  <?php endif; ?>

  <div class="row g-2 mb-2">
    <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Lokácií</span>
      <span class="k-value"><?= count($rows) ?></span></div></div>
    <div class="col-md-3"><div class="hx-kpi"><span class="k-label">S limitom</span>
      <span class="k-value"><?= $watched ?></span>
      <span class="k-sub">ostatné sa nestrážia</span></div></div>
    <div class="col-md-3"><div class="hx-kpi <?= $near ? 'k-amber' : '' ?>">
      <span class="k-label">Takmer plné</span>
      <span class="k-value"><?= $near ?></span><span class="k-sub">nad 85 %</span></div></div>
    <div class="col-md-3"><div class="hx-kpi <?= $full ? 'k-red' : '' ?>">
      <span class="k-label">Nad limit</span>
      <span class="k-value"><?= $full ?></span></div></div>
  </div>

  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-warehouse"></i> Naplnenosť lokácií</div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:120px">Lokácia</th>
          <th style="width:80px">Zóna</th>
          <th style="width:180px">Naplnenosť</th>
          <th style="width:130px" class="hx-num">Kusov</th>
          <th style="width:130px" class="hx-num">Hmotnosť</th>
          <th style="width:130px" class="hx-num">Objem</th>
          <th style="width:80px" class="hx-num">Kariet</th>
          <th style="width:150px">Pri prekročení</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="8" class="hx-empty">V tomto sklade nie sú žiadne aktívne lokácie.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $x):
            $pct  = (float)$x['fill_pct'];
            $col  = $pct >= 100 ? '#c0392b' : ($pct >= 85 ? '#e08c0a' : '#1f8a3b'); ?>
          <tr>
            <td><strong><?= h((string)$x['code']) ?></strong></td>
            <td><?= h((string)$x['zone']) ?: '—' ?></td>
            <td>
              <?php if ($x['has_limit']): ?>
                <div style="height:6px;background:#e3e7eb;border-radius:3px;overflow:hidden">
                  <div style="height:100%;width:<?= min(100, $pct) ?>%;background:<?= $col ?>"></div>
                </div>
                <div style="font-size:10.5px;color:#6d747c"><?= fmt_qty($pct) ?> %</div>
              <?php else: ?>
                <span class="text-muted" style="font-size:11px">bez limitu</span>
              <?php endif; ?>
            </td>
            <td class="hx-num"><?= fmt_qty($x['qty']) ?><?php if ((float)$x['capacity'] > 0): ?>
              <span class="text-muted"> / <?= fmt_qty($x['capacity']) ?></span><?php endif; ?></td>
            <td class="hx-num"><?= fmt_qty($x['weight']) ?><?php if ((float)$x['max_weight_kg'] > 0): ?>
              <span class="text-muted"> / <?= fmt_qty($x['max_weight_kg']) ?></span><?php endif; ?> kg</td>
            <td class="hx-num"><?= fmt_qty($x['volume']) ?><?php if ((float)$x['max_volume_m3'] > 0): ?>
              <span class="text-muted"> / <?= fmt_qty($x['max_volume_m3']) ?></span><?php endif; ?> m³</td>
            <td class="hx-num"><?= (int)$x['products'] ?></td>
            <td style="font-size:11.5px"><?= h(Capacity::modes()[(string)$x['capacity_mode']] ?? '') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="hx-panel mt-2">
    <div class="hx-panel-body text-muted" style="font-size:12px;line-height:1.6">
      <i class="fa-solid fa-circle-info"></i>
      <strong>Ako čítať čísla.</strong> Naplnenosť je najvyššia z troch pomerov –
      kusy, hmotnosť a objem. Lokácia môže byť na 20 % podľa počtu kusov a pritom
      na 100 % podľa hmotnosti; rozhoduje ten limit, ktorý sa minie prvý.
      Limity a prísnosť sa nastavujú v číselníku lokácií; <em>nestrážiť</em> znamená,
      že systém príjem nad limit prepustí bez slova.
    </div>
  </div>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
