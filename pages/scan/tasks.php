<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – výber dokladu (Kontrola príjmu / výdeja / prevodu).
 *
 * Predvolene sa zobrazujú **rozpracované** doklady, teda tie, na ktorých
 * už niekto začal skenovať alebo ich má otvorené. Tlačidlo *Nový* ukáže
 * doklady, ktorých sa ešte nikto nedotkol, *Všetky doklady* obidve skupiny.
 * *Zrušiť* vymaže všetky skeny na vybranom doklade.
 */
$cid  = Auth::companyId();
$uid  = Auth::id();
$type = get_str('t');
/* Terminál pracuje s dokladmi, ktoré zakladá obsluha – inventúrne
   doklady robí uzávierka inventúry a na terminále sa neotvárajú.
   Zoznam sa berie z registra typov, aby nový typ nevypadol. */
if (!in_array($type, doc_type_manual(), true)) {
    $type = 'PR';
}
if (!Auth::canDoc($type, 'view')) {
    flash('danger', 'Na tento typ dokladu nemáte oprávnenie.');
    header('Location: ' . surl('menu'));
    exit;
}
if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

$view = get_str('v');            /* '' = rozpracované, 'new' = nedotknuté, 'all' = všetky */
$sel  = get_int('sel');

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'opendoc') {
        $code = post_str('code');
        $d = scan_find_document($code);
        if (!$d) {
            flash('danger', 'Doklad <b>' . h($code) . '</b> neexistuje.');
        } elseif (!in_array((string)$d['status'], ['DRAFT', 'CONFIRMED'], true)) {
            flash('warning', 'Doklad je už ' . h(mb_strtolower(status_name((string)$d['status']))) . '.');
        } elseif ((int)$d['warehouse_id'] !== scan_wh()) {
            flash('warning', 'Doklad patrí inému skladu.');
        } else {
            header('Location: ' . surl('task', ['id' => (int)$d['id']]));
            exit;
        }
        header('Location: ' . surl('tasks', ['t' => $type, 'v' => $view]));
        exit;
    }

    /* zrušenie všetkých skenov na doklade */
    if ($act === 'cancelscans') {
        $docId = post_int('doc_id');
        $doc = DB::one("SELECT * FROM documents WHERE id = :i AND company_id = :c AND warehouse_id = :w
                        AND status IN ('DRAFT','CONFIRMED')",
                       ['i' => $docId, 'c' => $cid, 'w' => scan_wh()]);
        if (!$doc) {
            flash('danger', 'Doklad nie je dostupný.');
        } else {
            DB::begin();
            try {
                /* riadky vzniknuté rozdelením sa vrátia do pôvodných */
                foreach (DB::all("SELECT * FROM document_items
                                  WHERE document_id = :d AND note = 'Rozdelené v termináli'",
                                 ['d' => $docId]) as $sp) {
                    $sib = DB::one("SELECT * FROM document_items
                                    WHERE document_id = :d AND product_id = :p AND batch_no = :b
                                      AND id <> :i AND note <> 'Rozdelené v termináli' LIMIT 1",
                                   ['d' => $docId, 'p' => (int)$sp['product_id'],
                                    'b' => (string)$sp['batch_no'], 'i' => (int)$sp['id']]);
                    if ($sib) {
                        $sum = (float)$sib['quantity'] + (float)$sp['quantity'];
                        DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                              ['q' => round($sum, 3), 't' => round($sum * (float)$sib['unit_price'], 2),
                               'i' => (int)$sib['id']]);
                        DB::q('DELETE FROM document_items WHERE id = :i', ['i' => (int)$sp['id']]);
                    }
                }
                DB::q('UPDATE document_items SET picked_quantity = 0, picked_by = NULL, picked_at = NULL
                       WHERE document_id = :d', ['d' => $docId]);
                DB::q('UPDATE documents SET locked_by = NULL, locked_at = NULL WHERE id = :i',
                      ['i' => $docId]);
                DB::commit();
                Stock::recalcDocument($docId);
                Audit::log('DOCUMENT', $docId, 'CANCEL_SCANS', 'Terminál – zrušenie všetkých skenov');
                flash('success', 'Skeny na doklade <b>' . h((string)$doc['number']) . '</b> boli zrušené.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Zrušenie zlyhalo: ' . h($e->getMessage()));
            }
        }
        header('Location: ' . surl('tasks', ['t' => $type, 'v' => $view]));
        exit;
    }
}

/* ===================================================================
 * ZOZNAM DOKLADOV
 * =================================================================== */
$cond = "d.company_id = :c AND d.warehouse_id = :w AND d.doc_type = :t
         AND d.status IN ('DRAFT','CONFIRMED')";
$params = ['c' => $cid, 'w' => scan_wh(), 't' => $type];

/* dotknutý doklad = niekto naň už skenoval alebo ho má otvorený */
$touched = "(COALESCE((SELECT SUM(di.picked_quantity) FROM document_items di
                       WHERE di.document_id = d.id),0) > 0 OR d.locked_by IS NOT NULL)";
/* moje rozpracované = skenoval som naň ja alebo ho mám otvorený */
$mine = "(d.locked_by = :me OR EXISTS (SELECT 1 FROM document_items di2
          WHERE di2.document_id = d.id AND di2.picked_by = :me2))";

if ($view === '') {
    /* predvolene len to, čo mám rozpracované ja */
    $cond .= ' AND ' . $mine;
    $params['me'] = $uid;
    $params['me2'] = $uid;
} elseif ($view === 'new') {
    /* nedotknuté – doklad, ktorý ešte nikto neotvoril */
    $cond .= ' AND NOT ' . $touched;
}
elseif ($view === 'all') {
    /* rozpracované kýmkoľvek – doklady, ktoré už niekto otvoril alebo na ne skenoval */
    $cond .= ' AND ' . $touched;
}

$docs = DB::all(
    "SELECT d.id, d.number, d.doc_date, d.item_count, d.locked_by, d.reference,
            pa.name AS partner_name, tw.code AS target_wh_code,
            lu.full_name AS locked_name, w.code AS wh_code,
            COALESCE((SELECT SUM(di.picked_quantity) FROM document_items di WHERE di.document_id = d.id),0) AS picked,
            COALESCE((SELECT SUM(di.quantity) FROM document_items di WHERE di.document_id = d.id),0) AS planned
     FROM documents d
     JOIN warehouses w ON w.id = d.warehouse_id
     LEFT JOIN partners pa ON pa.id = d.partner_id
     LEFT JOIN warehouses tw ON tw.id = d.target_warehouse_id
     LEFT JOIN users lu ON lu.id = d.locked_by
     WHERE $cond ORDER BY d.doc_date, d.id LIMIT 100",
    $params
);
if (!$sel && $docs) {
    $sel = (int)$docs[0]['id'];
}

/* dvojité ťuknutie na riadok otvorí doklad – musí sa vyhodnotiť ešte
   pred akýmkoľvek výstupom, inak PHP nedokáže poslať hlavičku */
if (get_int('go') && $sel) {
    header('Location: ' . surl('task', ['id' => $sel]));
    exit;
}

$titles = ['PR' => 'Kontrola príjmu', 'VY' => 'Kontrola výdeja', 'PP' => 'Kontrola prevodu'];
$SC_TITLE  = $titles[$type] ?? 'Doklady';
$SC_CAMERA = true;
$whRow = scan_wh_row();
include __DIR__ . '/../../views/scan_header.php';

$grid = [];
foreach ($docs as $i => $d) {
    $planned = (float)$d['planned'];
    $picked  = (float)$d['picked'];
    $pct     = $planned > 0 ? min(100, (int)round($picked / $planned * 100)) : 0;
    $busy    = $d['locked_by'] && (int)$d['locked_by'] !== $uid;
    $src     = $type === 'PP'
        ? '&rarr; ' . h((string)($d['target_wh_code'] ?? '?'))
        : h(mb_strimwidth((string)($d['partner_name'] ?? '—'), 0, 18, '…'));
    $grid[] = [
        'url'   => surl('tasks', ['t' => $type, 'v' => $view, 'sel' => (int)$d['id'], 'go' => 1]),
        'id'    => (int)$d['id'],
        'sel'   => (int)$d['id'] === $sel,
        'cells' => [
            (string)($i + 1),
            h((string)$d['number']),
            h((string)$d['wh_code']),
            $src . ($picked > 0 ? ' <span class="m-txt">(' . $pct . ' %)</span>' : '')
                 . ($busy ? '<br><span style="font-size:14px">' . h(mb_strimwidth((string)$d['locked_name'], 0, 12, '…')) . '</span>' : ''),
        ],
    ];
}

?>

<?php scan_box([
    'label' => 'Čiarový kód',
    'act'   => 'opendoc',
]); ?>

<?php
scan_grid(
    [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
     ['label' => 'Číslo', 'width' => '120px'],
     ['label' => 'Sklad', 'class' => 'ctr', 'width' => '80px'],
     ['label' => 'Zdrojový doklad']],
    $grid,
    ['empty' => $view === 'new'
        ? 'Všetky doklady už niekto otvoril – pozrite Všetky doklady.'
        : ($view === 'all' ? 'Nikto nemá rozpracovaný žiadny doklad – začnite tlačidlom Nový.'
                           : 'Nemáte rozpracovaný žiadny doklad – začnite tlačidlom Nový.')]
);
?>

<div class="sc-bar">
  <a class="sc-btn third<?= $view === 'new' ? ' light' : '' ?>"
     href="<?= surl('tasks', ['t' => $type, 'v' => 'new']) ?>"><?= scan_icon('plus') ?>Nový</a>
  <a class="sc-btn third<?= $view === 'all' ? ' light' : '' ?>"
     href="<?= surl('tasks', ['t' => $type, 'v' => $view === 'all' ? '' : 'all']) ?>">
     <?= $view === 'all' ? 'Moje<br>doklady' : 'Všetky<br>rozprac.' ?></a>
  <a class="sc-btn green third<?= $sel ? '' : ' off' ?>" data-grid-confirm
     data-sel-url="index.php?p=task&id=__SEL__"
     href="<?= $sel ? surl('task', ['id' => $sel]) : '#' ?>"><?= scan_icon('ok') ?>Výber</a>
</div>
<div class="sc-bar" style="border:none;padding-top:0;margin-top:0">
  <form method="post" style="flex:1 1 30%;margin:0">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="cancelscans">
    <input type="hidden" name="doc_id" value="<?= (int)$sel ?>" data-sel-input>
    <button class="sc-btn red" style="margin:0" <?= $sel ? '' : 'disabled' ?>
            data-confirm="Zrušiť všetky skeny na vybranom doklade?"><?= scan_icon('x') ?>Zrušiť</button>
  </form>
  <span class="third"></span>
  <?php /* späť sa vraciame do toho menu, z ktorého sa sem vstúpilo */
  $backUrl = ['PR' => surl('receipt'), 'VY' => surl('issue')][$type] ?? surl('menu'); ?>
  <a class="sc-btn orange third" href="<?= h($backUrl) ?>"><?= scan_icon('back') ?>Späť</a>
</div>
<a class="sc-btn light sm" href="<?= surl('warehouse') ?>">
  <?= scan_icon('wh') ?><?= h((string)($whRow['name'] ?? 'Sklad')) ?></a>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
