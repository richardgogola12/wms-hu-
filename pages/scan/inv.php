<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – INVENTÚRA.
 *
 * Postavená rovnako ako príjem a výdaj, aby skladník nemusel prepínať
 * myslenie: najprv zoznam inventúr, potom skenovanie, menu Funkcie
 * a nakoniec ukončenie. Rozdiel je len v tom, že sa neskenuje doklad,
 * ale regál a na ňom tovar.
 *
 * Pri slepej inventúre terminál nikde neukazuje systémový stav –
 * počítajúci musí napísať, koľko naozaj napočítal.
 */
Auth::require('inventory.edit');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

$inv   = scan_inv();
$invId = $inv ? (int)$inv['id'] : 0;
$blind = $inv && (int)$inv['is_blind'] === 1;

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* zopakovaný zápis po výpadku signálu sa nezapočíta druhýkrát */
    if (in_array($act, ['count', 'addextra'], true) && !scan_token_consume(post_str('scan_token'))) {
        flash('info', 'Zápis už bol uložený – neopakoval sa.');
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }

    /* ---------- otvorenie inventúry ---------- */
    if ($act === 'openinv') {
        $id = post_int('inv_id');
        $row = DB::one(
            "SELECT * FROM inventories
             WHERE id = :i AND company_id = :c AND warehouse_id = :w
               AND status IN ('OPEN','COUNTING')",
            ['i' => $id, 'c' => $cid, 'w' => scan_wh()]
        );
        if (!$row) {
            flash('danger', 'Inventúra nie je dostupná.');
            header('Location: ' . surl('inv'));
            exit;
        }
        /* prvé otvorenie – vygenerujú sa položky zo stavu skladu */
        $has = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i', ['i' => $id], 0);
        if ($has === 0) {
            try {
                $n = Inventory::generateItems($id);
                flash('success', 'Inventúra pripravená – ' . $n . ' položiek na spočítanie.');
            } catch (Throwable $e) {
                flash('danger', 'Nepodarilo sa pripraviť inventúru: ' . h($e->getMessage()));
                header('Location: ' . surl('inv'));
                exit;
            }
        }
        scan_inv_set($id);
        scan_inv_loc_set(0);
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }

    /* ---------- zrušenie spočítaných údajov inventúry ---------- */
    if ($act === 'cancelcounts') {
        $id = post_int('inv_id');
        $row = DB::one("SELECT * FROM inventories WHERE id = :i AND company_id = :c
                        AND warehouse_id = :w AND status IN ('OPEN','COUNTING')",
                       ['i' => $id, 'c' => $cid, 'w' => scan_wh()]);
        if (!$row) {
            flash('danger', 'Inventúra nie je dostupná.');
        } else {
            DB::q('UPDATE inventory_items
                   SET counted_quantity = 0, difference_quantity = 0, difference_value = 0,
                       is_counted = 0, counted_by = NULL, counted_at = NULL, note = :n
                   WHERE inventory_id = :i', ['n' => '', 'i' => $id]);
            Audit::log('INVENTORY', $id, 'CANCEL_COUNTS', 'Terminál – zrušenie všetkých zápisov');
            flash('success', 'Zápisy inventúry <b>' . h((string)$row['number']) . '</b> boli zrušené.');
        }
        header('Location: ' . surl('inv', ['v' => get_str('v')]));
        exit;
    }

    if (!$inv) {
        flash('danger', 'Nie je otvorená žiadna inventúra.');
        header('Location: ' . surl('inv'));
        exit;
    }

    /* ---------- naskenovanie regálu ---------- */
    if ($act === 'scanloc') {
        $loc = scan_find_location(post_str('code'));
        if (!$loc) {
            flash('danger', 'Lokácia <b>' . h(post_str('code')) . '</b> na tomto sklade neexistuje.');
        } else {
            scan_inv_loc_set((int)$loc['id']);
        }
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }

    /* ---------- naskenovanie tovaru v regáli ---------- */
    if ($act === 'scanitem') {
        $locId = scan_inv_loc();
        $code  = post_str('code');

        /* iný regál = prepnutie lokácie */
        $otherLoc = scan_find_location($code);
        if ($otherLoc) {
            scan_inv_loc_set((int)$otherLoc['id']);
            header('Location: ' . surl('inv', ['v' => 'scan']));
            exit;
        }
        $prod = scan_find_product($code);
        if (!$prod) {
            flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
            header('Location: ' . surl('inv', ['v' => 'scan']));
            exit;
        }
        $item = DB::one(
            'SELECT id FROM inventory_items
             WHERE inventory_id = :i AND product_id = :p AND location_id = :l LIMIT 1',
            ['i' => $invId, 'p' => (int)$prod['id'], 'l' => $locId]
        );
        if ($item) {
            scan_inv_pos_set((int)$item['id']);
            /* Kód balenia rovno pripočíta celé balenie – pri počítaní
               kartónov je to presne to, čo človek robí rukami. */
            $packQty = (float)($prod['scanned_factor'] ?? 0);
            if ($packQty > 0) {
                DB::q('UPDATE inventory_items
                          SET counted_quantity = counted_quantity + :q, is_counted = 1,
                              counted_by = :u, counted_at = NOW()
                        WHERE id = :i AND inventory_id = :inv',
                      ['q' => $packQty, 'u' => Auth::id(), 'i' => (int)$item['id'], 'inv' => $invId]);
                flash('success', '<b>' . h((string)$prod['code']) . '</b> · 1× '
                    . h((string)($prod['scanned_unit'] ?? 'balenie')) . ' = +'
                    . fmt_qty($packQty, 0) . ' ' . h((string)$prod['unit_code']));
                header('Location: ' . surl('inv', ['v' => 'scan']));
                exit;
            }
            header('Location: ' . surl('inv', ['v' => 'qty', 'item' => (int)$item['id']]));
            exit;
        }
        /* tovar, ktorý tu podľa systému nemá byť */
        header('Location: ' . surl('inv', ['v' => 'extra', 'pid' => (int)$prod['id']]));
        exit;
    }

    /* ---------- zápis napočítaného množstva ---------- */
    if ($act === 'count') {
        $itemId = post_int('item_id');
        $qty    = post_num('qty');
        $own = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE id = :i AND inventory_id = :inv',
                            ['i' => $itemId, 'inv' => $invId], 0);
        if (!$own) {
            flash('danger', 'Položka nepatrí tejto inventúre.');
        } elseif ($qty < 0) {
            flash('danger', 'Množstvo nesmie byť záporné.');
        } else {
            try {
                Inventory::saveCount($itemId, $qty, $uid, 'Terminál');
                flash('success', 'Zapísané: <b>' . fmt_qty($qty, 0) . '</b>');
                $next = inv_next_open($invId, scan_inv_loc(), $itemId);
                scan_inv_pos_set($next);
                if ($next) {
                    header('Location: ' . surl('inv', ['v' => 'qty', 'item' => $next]));
                    exit;
                }
            } catch (Throwable $e) {
                flash('danger', h($e->getMessage()));
            }
        }
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }

    /* ---------- tovar nájdený navyše ---------- */
    if ($act === 'addextra') {
        $pid   = post_int('product_id');
        $locId = scan_inv_loc();
        $qty   = post_num('qty');
        $prod  = DB::one('SELECT * FROM products WHERE id = :i AND company_id = :c', ['i' => $pid, 'c' => $cid]);
        if (!$prod || $qty <= 0) {
            flash('danger', 'Neplatný tovar alebo množstvo.');
            header('Location: ' . surl('inv', ['v' => 'scan']));
            exit;
        }
        $sys = (float)DB::val(
            'SELECT COALESCE(SUM(quantity),0) FROM stock_items
             WHERE company_id = :c AND warehouse_id = :w AND product_id = :p AND location_id = :l',
            ['c' => $cid, 'w' => scan_wh(), 'p' => $pid, 'l' => $locId], 0.0
        );
        try {
            $itemId = DB::insert('inventory_items', [
                'inventory_id'        => $invId,
                'product_id'          => $pid,
                'location_id'         => $locId,
                'batch_no'            => '',
                'system_quantity'     => $sys,
                'counted_quantity'    => 0,
                'difference_quantity' => 0,
                'unit_price'          => (float)$prod['purchase_price'],
                'difference_value'    => 0,
                'is_counted'          => 0,
            ]);
            Inventory::saveCount($itemId, $qty, $uid, 'Terminál – nájdené navyše');
            flash('success', '<b>' . h((string)$prod['code']) . '</b> zapísané ako nález: ' . fmt_qty($qty, 0));
        } catch (Throwable $e) {
            flash('danger', 'Nepodarilo sa doplniť: ' . h($e->getMessage()));
        }
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }

    /* ---------- vykrytie položky podľa systému ---------- */
    if ($act === 'cover' || $act === 'coverall') {
        if ($blind) {
            flash('danger', 'Pri slepej inventúre treba každú položku skutočne spočítať.');
            header('Location: ' . surl('inv', ['v' => 'lines']));
            exit;
        }
        if ($act === 'cover') {
            $itemId = post_int('item_id');
            $it = DB::one('SELECT * FROM inventory_items WHERE id = :i AND inventory_id = :inv',
                          ['i' => $itemId, 'inv' => $invId]);
            if (!$it) {
                flash('danger', 'Položka nepatrí tejto inventúre.');
            } else {
                Inventory::saveCount($itemId, (float)$it['system_quantity'], $uid, 'Terminál – vykryté');
                flash('success', 'Položka vykrytá podľa systému.');
            }
        } else {
            $n = (int)DB::val('SELECT COUNT(*) FROM inventory_items
                               WHERE inventory_id = :i AND is_counted = 0', ['i' => $invId], 0);
            DB::q(
                'UPDATE inventory_items
                 SET counted_quantity = system_quantity, difference_quantity = 0, difference_value = 0,
                     is_counted = 1, counted_by = :u, counted_at = NOW(), note = :n
                 WHERE inventory_id = :i AND is_counted = 0',
                ['u' => $uid, 'n' => 'Terminál – vykryté hromadne', 'i' => $invId]
            );
            Audit::log('INVENTORY', $invId, 'COVER_ALL', 'Terminál – vykrytie ' . $n . ' nespočítaných položiek');
            flash('success', 'Vykrytých ' . $n . ' položiek podľa systému.');
        }
        header('Location: ' . surl('inv', ['v' => 'lines', 'f' => get_str('f')]));
        exit;
    }

    /* ---------- zrušenie zápisu na položke ---------- */
    if ($act === 'clearline') {
        $itemId = post_int('item_id');
        $own = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE id = :i AND inventory_id = :inv',
                            ['i' => $itemId, 'inv' => $invId], 0);
        if ($own) {
            DB::q('UPDATE inventory_items
                   SET counted_quantity = 0, difference_quantity = 0, difference_value = 0,
                       is_counted = 0, counted_by = NULL, counted_at = NULL, note = :n
                   WHERE id = :i', ['n' => '', 'i' => $itemId]);
            flash('success', 'Zápis na položke bol zrušený.');
        }
        header('Location: ' . surl('inv', ['v' => get_str('back') ?: 'scan']));
        exit;
    }

    /* ---------- odloženie inventúry ---------- */
    if ($act === 'park') {
        scan_inv_set(0);
        flash('info', 'Inventúra odložená – môžete sa k nej vrátiť.');
        header('Location: ' . surl('inv'));
        exit;
    }

    /* ---------- ukončenie inventúry ---------- */
    if ($act === 'close') {
        try {
            $res = Inventory::close($invId, $uid);
            if (empty($res['ok'])) {
                flash('danger', h((string)($res['message'] ?? 'Ukončenie zlyhalo.')));
                header('Location: ' . surl('inv', ['v' => 'finish']));
                exit;
            }
            flash('success', 'Inventúra <b>' . h((string)$inv['number']) . '</b> bola ukončená. '
                . h((string)($res['message'] ?? '')));
            scan_inv_set(0);
            header('Location: ' . surl('menu'));
            exit;
        } catch (Throwable $e) {
            flash('danger', h($e->getMessage()));
            header('Location: ' . surl('inv', ['v' => 'finish']));
            exit;
        }
    }
}

/* ===================================================================
 * Pomocné funkcie
 * =================================================================== */

/** Najbližšia nespočítaná položka – najprv v tom istom regáli */
function inv_next_open(int $invId, int $locId, int $afterId = 0): int
{
    if ($locId) {
        $n = (int)DB::val(
            'SELECT ii.id FROM inventory_items ii JOIN products p ON p.id = ii.product_id
             WHERE ii.inventory_id = :i AND ii.location_id = :l AND ii.is_counted = 0 AND ii.id <> :a
             ORDER BY p.code LIMIT 1',
            ['i' => $invId, 'l' => $locId, 'a' => $afterId], 0
        );
        if ($n) {
            return $n;
        }
    }
    return 0;
}

/** Počty pre priebeh inventúry */
function inv_stats(int $invId): array
{
    $r = DB::one(
        'SELECT COUNT(*) AS total, COALESCE(SUM(is_counted),0) AS counted
         FROM inventory_items WHERE inventory_id = :i', ['i' => $invId]
    ) ?: ['total' => 0, 'counted' => 0];
    $total = (int)$r['total'];
    $done  = (int)$r['counted'];
    return ['total' => $total, 'done' => $done, 'open' => $total - $done,
            'pct' => $total > 0 ? (int)round($done / $total * 100) : 0,
            'complete' => $total > 0 && $done >= $total];
}

$view = get_str('v');

/* ===================================================================
 * ZOZNAM INVENTÚR
 * =================================================================== */
if (!$inv || $view === 'list') {
    $sel  = get_int('sel');
    $mode = get_str('m');        /* '' = rozpracované, 'new' = nezačaté, 'all' = všetky */

    /* dvojité ťuknutie na už rozpracovanú inventúru ju rovno otvorí;
       vyhodnotiť sa to musí ešte pred akýmkoľvek výstupom */
    if (get_int('go')) {
        $row = DB::one(
            "SELECT i.id,
                    (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id) AS total
             FROM inventories i
             WHERE i.id = :i AND i.company_id = :c AND i.warehouse_id = :w
               AND i.status IN ('OPEN','COUNTING')",
            ['i' => get_int('go'), 'c' => $cid, 'w' => scan_wh()]
        );
        if ($row && (int)$row['total'] > 0) {
            scan_inv_set((int)$row['id']);
            scan_inv_loc_set(0);
            header('Location: ' . surl('inv', ['v' => 'scan']));
            exit;
        }
        flash('info', 'Inventúru treba najprv spustiť – použite tlačidlo Výber.');
        header('Location: ' . surl('inv', ['m' => $mode, 'sel' => get_int('go')]));
        exit;
    }

    $cond = "i.company_id = :c AND i.warehouse_id = :w AND i.status IN ('OPEN','COUNTING')";
    $params = ['c' => $cid, 'w' => scan_wh()];
    $touched = '(SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id AND ii.is_counted = 1)';
    if ($mode === 'new') {
        $cond .= ' AND ' . $touched . ' = 0';
    } elseif ($mode === '') {
        $cond .= ' AND ' . $touched . ' > 0';
    }

    $list = DB::all(
        "SELECT i.id, i.number, i.name, i.status, i.is_blind, i.inventory_date, w.code AS wh_code,
                (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id) AS total,
                (SELECT COUNT(*) FROM inventory_items ii WHERE ii.inventory_id = i.id AND ii.is_counted = 1) AS done
         FROM inventories i JOIN warehouses w ON w.id = i.warehouse_id
         WHERE $cond ORDER BY i.inventory_date DESC, i.id DESC LIMIT 100",
        $params
    );
    if (!$sel && $list) {
        $sel = (int)$list[0]['id'];
    }

    $SC_TITLE  = 'Inventúra';
    $SC_CAMERA = false;
    $whRow = scan_wh_row();
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($list as $i => $x) {
        $t = (int)$x['total'];
        $d = (int)$x['done'];
        $grid[] = [
            'url'   => surl('inv', ['m' => $mode, 'go' => (int)$x['id']]),
            'id'    => (int)$x['id'],
            'sel'   => (int)$x['id'] === $sel,
            'class' => $t > 0 && $d >= $t ? 'done' : '',
            'cells' => [
                (string)($i + 1),
                h((string)$x['number']),
                h((string)$x['wh_code']),
                h(mb_strimwidth((string)$x['name'], 0, 18, '…'))
                    . ((int)$x['is_blind'] === 1 ? ' <span class="m-txt">slepá</span>' : '')
                    . ($t > 0 ? '<br><span style="font-size:14px">' . $d . ' / ' . $t . ' spočítaných</span>' : ''),
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Číslo', 'width' => '120px'],
         ['label' => 'Sklad', 'class' => 'ctr', 'width' => '80px'],
         ['label' => 'Inventúra']],
        $grid,
        ['empty' => $mode === 'new'
            ? 'Všetky inventúry sú už rozpracované.'
            : ($mode === 'all' ? 'Na tomto sklade neprebieha žiadna inventúra. Zakladá ju kancelária.'
                               : 'Nie je rozpracovaná žiadna inventúra – začnite tlačidlom Nový.')]
    );
    ?>

    <div class="sc-bar">
      <a class="sc-btn third<?= $mode === 'new' ? ' light' : '' ?>"
         href="<?= surl('inv', ['m' => 'new']) ?>">Nový</a>
      <a class="sc-btn third<?= $mode === 'all' ? ' light' : '' ?>"
         href="<?= surl('inv', ['m' => $mode === 'all' ? '' : 'all']) ?>">
         <?= $mode === 'all' ? 'Rozprac.<br>inventúry' : 'Všetky<br>inventúry' ?></a>
      <form method="post" style="flex:1 1 0;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="openinv">
        <input type="hidden" name="inv_id" value="<?= (int)$sel ?>" data-sel-input>
        <button class="sc-btn" style="margin:0" <?= $sel ? '' : 'disabled' ?>>Výber</button>
      </form>
    </div>
    <div class="sc-bar" style="border:none;padding-top:0;margin-top:0">
      <form method="post" style="flex:1 1 30%;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="cancelcounts">
        <input type="hidden" name="inv_id" value="<?= (int)$sel ?>" data-sel-input>
        <button class="sc-btn light" style="margin:0" <?= $sel ? '' : 'disabled' ?>
                data-confirm="Zrušiť všetky zápisy na vybranej inventúre?">Zrušiť</button>
      </form>
      <span class="third"></span>
      <a class="sc-btn third" href="<?= surl('menu') ?>">Späť</a>
    </div>
    <a class="sc-btn" href="<?= surl('warehouse') ?>"><?= h((string)($whRow['name'] ?? 'Sklad')) ?></a>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ďalej sa pracuje s otvorenou inventúrou */
$st     = inv_stats($invId);
$locRow = scan_inv_loc()
    ? DB::one('SELECT * FROM locations WHERE id = :i AND warehouse_id = :w',
              ['i' => scan_inv_loc(), 'w' => scan_wh()])
    : null;
if (scan_inv_loc() && !$locRow) {
    scan_inv_loc_set(0);
}
$SC_INFO = ['Inventúra č. ' . h((string)$inv['number']),
            'Sklad: ' . h((string)$inv['wh_code']) . ($blind ? ' · slepá' : '')];

/* ===================================================================
 * INFORMÁCIE HLAVIČKY
 * =================================================================== */
if ($view === 'info') {
    $SC_TITLE  = 'Informácie hlavičky';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    $diff = DB::one(
        'SELECT COALESCE(SUM(CASE WHEN difference_quantity > 0 THEN difference_quantity END),0) AS plus,
                COALESCE(SUM(CASE WHEN difference_quantity < 0 THEN difference_quantity END),0) AS minus
         FROM inventory_items WHERE inventory_id = :i AND is_counted = 1', ['i' => $invId]
    ) ?: ['plus' => 0, 'minus' => 0];
    ?>
    <div class="sc-card acc">
      <div class="sc-code"><?= h((string)$inv['number']) ?></div>
      <div class="sc-name"><?= h((string)$inv['name']) ?></div>
    </div>
    <div class="sc-kv"><span class="lbl">Sklad</span><b><?= h((string)$inv['wh_code']) ?> · <?= h((string)$inv['wh_name']) ?></b></div>
    <div class="sc-kv"><span class="lbl">Dátum</span><b><?= h(fmt_date((string)$inv['inventory_date'])) ?></b></div>
    <div class="sc-kv"><span class="lbl">Spôsob</span><b><?= $blind ? 'slepá inventúra' : 'so systémovým stavom' ?></b></div>
    <div class="sc-kv"><span class="lbl">Položiek</span><b><?= $st['total'] ?></b></div>
    <div class="sc-kv"><span class="lbl">Spočítaných</span><b class="g-txt"><?= $st['done'] ?></b></div>
    <div class="sc-kv"><span class="lbl">Zostáva</span><b class="<?= $st['open'] ? 'a-txt' : 'g-txt' ?>"><?= $st['open'] ?></b></div>
    <?php if (!$blind): ?>
      <div class="sc-kv"><span class="lbl">Prebytok</span><b class="a-txt">+<?= fmt_qty($diff['plus'], 0) ?></b></div>
      <div class="sc-kv"><span class="lbl">Manko</span><b class="r-txt"><?= fmt_qty($diff['minus'], 0) ?></b></div>
    <?php endif; ?>
    <div class="sc-bar">
      <a class="sc-btn third" style="margin-left:auto" href="<?= surl('inv', ['v' => 'func']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * POLOŽKY INVENTÚRY (s filtrom)
 * =================================================================== */
if ($view === 'lines' || $view === 'done' || $view === 'sum') {
    $f = get_str('f');                       /* 'open' = len nespočítané */
    $onlyDone = $view === 'done';

    if ($view === 'sum') {
        /* nasnímané položky Σ – zrátané cez všetky regály */
        $rows = DB::all(
            'SELECT p.code, p.name, u.code AS unit_code,
                    SUM(ii.counted_quantity) AS cq, SUM(ii.system_quantity) AS sq,
                    SUM(ii.difference_quantity) AS dq, COUNT(*) AS n
             FROM inventory_items ii
             JOIN products p ON p.id = ii.product_id
             JOIN units u ON u.id = p.unit_id
             WHERE ii.inventory_id = :i AND ii.is_counted = 1
             GROUP BY p.id, p.code, p.name, u.code
             ORDER BY p.code',
            ['i' => $invId]
        );
        $SC_TITLE  = 'Nasnímané položky &Sigma;';
        $SC_CAMERA = false;
        include __DIR__ . '/../../views/scan_header.php';

        $grid = [];
        foreach ($rows as $i => $r) {
            $cells = [
                (string)($i + 1),
                h((string)$r['code']),
                h(mb_strimwidth((string)$r['name'], 0, 20, '…')),
                fmt_qty($r['cq'], 0),
                (string)(int)$r['n'],
            ];
            $grid[] = ['url' => '#', 'cells' => $cells];
        }
        scan_grid(
            [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
             ['label' => 'Reg. číslo', 'width' => '130px'],
             ['label' => 'Názov'],
             ['label' => 'Spolu', 'class' => 'num', 'width' => '92px'],
             ['label' => 'Regálov', 'class' => 'num', 'width' => '88px']],
            $grid,
            ['empty' => 'Zatiaľ nie je nič spočítané.',
             'head'  => ['title' => 'Nasnímané položky Σ', 'count' => '[' . count($rows) . ']'],
             'hint'  => 'Súčet za celú inventúru. Hlavička stĺpca zoradí zoznam.',
             'buttons' => [
                 ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('inv', ['v' => 'func'])],
             ]]
        );
        include __DIR__ . '/../../views/scan_footer.php';
        return;
    }

    $cond = 'ii.inventory_id = :i';
    $params = ['i' => $invId];
    if ($onlyDone) {
        $cond .= ' AND ii.is_counted = 1';
    } elseif ($f === 'open') {
        $cond .= ' AND ii.is_counted = 0';
    }
    $rows = DB::all(
        "SELECT ii.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code,
                l.code AS loc_code
         FROM inventory_items ii
         JOIN products p ON p.id = ii.product_id
         JOIN units u ON u.id = p.unit_id
         LEFT JOIN locations l ON l.id = ii.location_id
         WHERE $cond
         ORDER BY " . ($onlyDone ? 'ii.counted_at DESC' : 'l.code, p.code') . '
         LIMIT 500',
        $params
    );
    $all = (int)DB::val('SELECT COUNT(*) FROM inventory_items WHERE inventory_id = :i', ['i' => $invId], 0);
    $sel = get_int('sel') ?: ($rows ? (int)$rows[0]['id'] : 0);

    $SC_TITLE  = $onlyDone ? 'Nasnímané položky' : 'Položky inventúry';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';

    $cols = [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
             ['label' => 'Regál', 'width' => '110px'],
             ['label' => 'Tovar', 'width' => '130px']];
    if (!$blind) {
        $cols[] = ['label' => 'Systém', 'class' => 'num', 'width' => '92px'];
    }
    $cols[] = ['label' => 'Spočítané', 'class' => 'num', 'width' => '104px'];
    $cols[] = ['label' => $blind ? 'MJ' : 'Rozdiel', 'class' => 'num', 'width' => '92px'];

    $grid = [];
    foreach ($rows as $i => $r) {
        $done = (int)$r['is_counted'] === 1;
        $d = (float)$r['difference_quantity'];
        $cells = [
            (string)($i + 1),
            h((string)($r['loc_code'] ?? '—')),
            h((string)$r['product_code']),
        ];
        if (!$blind) {
            $cells[] = fmt_qty($r['system_quantity'], 0);
        }
        $cells[] = $done
            ? '<b>' . fmt_qty($r['counted_quantity'], 0) . '</b>'
            : '<span class="m-txt">—</span>';
        $cells[] = $blind
            ? h((string)$r['unit_code'])
            : ($done
                ? '<span class="' . ($d == 0.0 ? 'g-txt' : ($d > 0 ? 'a-txt' : 'r-txt')) . '">'
                    . ($d > 0 ? '+' : '') . fmt_qty($d, 0) . '</span>'
                : '<span class="m-txt">—</span>');

        $grid[] = [
            'url'   => surl('inv', ['v' => 'qty', 'item' => (int)$r['id']]),
            'id'    => (int)$r['id'],
            'sel'   => (int)$r['id'] === $sel,
            'class' => $done ? ($d == 0.0 ? 'done' : 'warn') : '',
            'cells' => $cells,
        ];
    }

    $buttons = [];
    if ($onlyDone) {
        $buttons[] = ['label' => 'Oprava', 'selurl' => 'index.php?p=inv&v=qty&item=__SEL__',
                      'class' => 'third', 'off' => !$sel];
        $buttons[] = ['label' => 'Zrušiť<br>zápis', 'post' => 'clearline', 'class' => 'third light',
                      'hidden' => ['item_id' => '__SEL__', 'back' => 'done'], 'off' => !$sel,
                      'confirm' => 'Zrušiť zápis na vybranej položke?'];
        $buttons[] = ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('inv', ['v' => 'func'])];
    } else {
        $buttons[] = ['label' => 'Vykryť', 'post' => 'cover', 'class' => 'third',
                      'hidden' => ['item_id' => '__SEL__'], 'off' => !$sel || $blind,
                      'confirm' => 'Zapísať vybranú položku podľa systému?'];
        $buttons[] = ['label' => 'Vykryť všetky<br>nespočítané', 'post' => 'coverall', 'class' => 'third light',
                      'off' => $blind || $st['open'] === 0,
                      'confirm' => 'Zapísať VŠETKY nespočítané položky podľa systému?'];
        $buttons[] = ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('inv', ['v' => 'func'])];
    }

    scan_grid(
        $cols,
        $grid,
        ['empty' => $f === 'open' ? 'Všetko je spočítané.' : 'Inventúra nemá položky.',
         'head' => [
             'title'     => $onlyDone ? 'Nasnímané položky' : 'Položky inventúry',
             'count'     => '(' . $all . ')  [' . count($rows) . ']',
             'filter'    => $onlyDone ? null
                 : surl('inv', ['v' => 'lines', 'f' => $f === 'open' ? '' : 'open']),
             'filter_on' => $f === 'open',
         ],
         'hint' => $onlyDone
             ? 'Dvojitým ťuknutím položku opravíte.'
             : ($f === 'open' ? 'Zobrazené sú len nespočítané položky – F zruší filter.'
                              : 'F zobrazí len nespočítané položky.'),
         'buttons' => $buttons]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * MENU FUNKCIE
 * =================================================================== */
if ($view === 'func') {
    $doneCnt = $st['done'];
    $SC_TITLE  = 'Funkcie';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-prog <?= $st['complete'] ? 'done' : '' ?>">
      <div style="width:<?= $st['pct'] ?>%"></div>
    </div>

    <div class="sc-grid">
      <a class="sc-tile low" href="<?= surl('inv', ['v' => 'info']) ?>">
        <span class="lb">Informácie<br>hlavičky</span></a>
      <a class="sc-tile low" href="<?= surl('inv', ['v' => 'lines']) ?>">
        <span class="lb">Položky<br>inventúry</span></a>

      <a class="sc-tile low" href="<?= surl('inv', ['v' => 'done']) ?>">
        <span class="lb">Nasnímané<br>položky(<?= $doneCnt ?>)</span></a>
      <a class="sc-tile low" href="<?= surl('inv', ['v' => 'sum']) ?>">
        <span class="lb">Nasnímané<br>položky &Sigma;</span></a>

      <a class="sc-tile low" href="<?= surl('inv', ['v' => 'scan', 'newloc' => 1]) ?>">
        <span class="lb">Zmena<br>regálu</span></a>
      <form method="post" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="clearline">
        <input type="hidden" name="item_id" value="<?= scan_inv_pos() ?>">
        <button class="sc-tile low light" style="width:100%" <?= scan_inv_pos() ? '' : 'disabled' ?>
                data-confirm="Zrušiť zápis na tejto položke?">
          <span class="lb">Zrušiť zápis<br>položky</span></button>
      </form>
    </div>

    <div class="sc-hint">
      Spočítaných <?= $doneCnt ?> z <?= $st['total'] ?> položiek<?= $st['open']
          ? ', zostáva ' . $st['open'] : '' ?>.
    </div>

    <div class="sc-bar">
      <a class="sc-btn third<?= $st['complete'] ? '' : ' off' ?>"
         href="<?= surl('inv', ['v' => 'finish']) ?>">Generuj</a>
      <form method="post" style="flex:1 1 0;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="park">
        <button class="sc-btn light" style="margin:0">Odložiť<br>inventúru</button>
      </form>
      <a class="sc-btn third" href="<?= surl('inv', ['v' => 'scan']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * UKONČENIE INVENTÚRY
 * =================================================================== */
if ($view === 'finish') {
    $SC_TITLE  = 'Ukončenie inventúry';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    $diff = DB::one(
        'SELECT COALESCE(SUM(CASE WHEN difference_quantity > 0 THEN 1 END),0) AS plus,
                COALESCE(SUM(CASE WHEN difference_quantity < 0 THEN 1 END),0) AS minus
         FROM inventory_items WHERE inventory_id = :i', ['i' => $invId]
    ) ?: ['plus' => 0, 'minus' => 0];
    ?>
    <div class="sc-card acc">
      <div class="sc-code"><?= h((string)$inv['number']) ?></div>
      <div class="sc-name"><?= h((string)$inv['name']) ?></div>
    </div>

    <?php if (!$st['complete']): ?>
      <div class="sc-flash sc-err" data-flash="err">
        Zostáva <?= $st['open'] ?> nespočítaných položiek. Inventúru nie je možné ukončiť.
      </div>
    <?php else: ?>
      <div class="sc-kv"><span class="lbl">Položiek s prebytkom</span><b class="a-txt"><?= (int)$diff['plus'] ?></b></div>
      <div class="sc-kv"><span class="lbl">Položiek s mankom</span><b class="r-txt"><?= (int)$diff['minus'] ?></b></div>
      <div class="sc-hint">
        Ukončením sa vytvoria doklady inventúrneho prebytku a manka
        a rovno sa zrealizujú na sklad. Späť sa to už vziať nedá.
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="close">
        <button class="sc-btn" style="min-height:64px;font-size:19px"
                data-confirm="Ukončiť inventúru a vygenerovať doklady?">&#10003; UKONČIŤ INVENTÚRU</button>
      </form>
    <?php endif; ?>

    <div class="sc-bar">
      <a class="sc-btn third" style="margin-left:auto" href="<?= surl('inv', ['v' => 'func']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * TOVAR NAVYŠE NA REGÁLI
 * =================================================================== */
if ($view === 'extra') {
    $prod = DB::one('SELECT p.*, u.code AS unit_code FROM products p JOIN units u ON u.id = p.unit_id
                     WHERE p.id = :i AND p.company_id = :c', ['i' => get_int('pid'), 'c' => $cid]);
    if (!$prod || !$locRow) {
        flash('danger', 'Tovar alebo regál nie je dostupný.');
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }
    $SC_TITLE  = 'Tovar navyše';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-flash sc-warn" data-flash="warn">
      Tento tovar tu podľa systému nemá byť – zapíšeme ho ako nález.
    </div>
    <div class="sc-card acc">
      <div class="sc-code"><?= h((string)$prod['code']) ?> · <?= h((string)$locRow['code']) ?></div>
      <div class="sc-name"><?= h((string)$prod['name']) ?></div>
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="addextra">
      <input type="hidden" name="scan_token" value="<?= h(scan_token_new()) ?>">
      <input type="hidden" name="product_id" value="<?= (int)$prod['id'] ?>">

      <div class="sc-label">Množstvo</div>
      <div class="sc-qty">
        <button type="button" data-qty-minus>&minus;</button>
        <input type="text" inputmode="decimal" name="qty" data-qty data-step="1" value="1" autocomplete="off">
        <button type="button" data-qty-plus>+</button>
      </div>

      <div class="sc-bar">
        <button class="sc-btn third">OK</button>
        <span class="third"></span>
        <a class="sc-btn third light" href="<?= surl('inv', ['v' => 'scan']) ?>">Späť</a>
      </div>
    </form>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * ZADANIE NAPOČÍTANÉHO MNOŽSTVA
 * =================================================================== */
if ($view === 'qty') {
    $it = DB::one(
        'SELECT ii.*, p.code AS product_code, p.name AS product_name,
                u.code AS unit_code, l.code AS loc_code
         FROM inventory_items ii
         JOIN products p ON p.id = ii.product_id
         JOIN units u ON u.id = p.unit_id
         LEFT JOIN locations l ON l.id = ii.location_id
         WHERE ii.id = :i AND ii.inventory_id = :inv',
        ['i' => get_int('item'), 'inv' => $invId]
    );
    if (!$it) {
        flash('danger', 'Položka neexistuje.');
        header('Location: ' . surl('inv', ['v' => 'scan']));
        exit;
    }
    scan_inv_pos_set((int)$it['id']);
    if ((int)$it['location_id'] && (int)$it['location_id'] !== scan_inv_loc()) {
        scan_inv_loc_set((int)$it['location_id']);
        scan_inv_pos_set((int)$it['id']);
    }

    $SC_TITLE  = 'Inventúra';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-item">
      <div class="tx">
        <div class="c1"><?= h((string)$it['product_code']) ?></div>
        <div class="c2"><?= h((string)$it['product_name']) ?></div>
        <div class="c3">Mn.: <?= (int)$it['is_counted'] === 1 ? fmt_qty($it['counted_quantity'], 0) : '0' ?>
          <?= h((string)$it['unit_code']) ?></div>
      </div>
    </div>

    <form method="post" data-queue>
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="count">
      <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
      <input type="hidden" name="scan_token" value="<?= h(scan_token_new()) ?>">

      <div class="sc-label">Umiestnenie</div>
      <div class="sc-field">
        <input type="text" class="sc-input" readonly
               value="<?= h((string)($it['loc_code'] ?? '')) ?>" placeholder="bez lokácie">
      </div>

      <div class="sc-label" style="display:flex;align-items:baseline;gap:14px">
        <span>Množstvo</span>
        <?php if (!$blind): ?>
          <span class="sc-req">Systém: <?= fmt_qty($it['system_quantity'], 0) ?> <?= h((string)$it['unit_code']) ?></span>
        <?php else: ?>
          <span class="sc-req">slepá inventúra</span>
        <?php endif; ?>
      </div>
      <div class="sc-qty">
        <button type="button" data-qty-minus>&minus;</button>
        <input type="text" inputmode="decimal" name="qty" data-qty data-step="1" autocomplete="off"
               value="<?= (int)$it['is_counted'] === 1
                   ? h(rtrim(rtrim(number_format((float)$it['counted_quantity'], 3, '.', ''), '0'), '.'))
                   : '0' ?>">
        <button type="button" data-qty-plus>+</button>
      </div>

      <div class="sc-bar">
        <button class="sc-btn third">OK</button>
        <span class="third"></span>
        <a class="sc-btn third light" href="<?= surl('inv', ['v' => 'scan']) ?>">Späť</a>
      </div>
    </form>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * VÝBER REGÁLU ZO ZOZNAMU
 * =================================================================== */
if ($view === 'picloc') {
    $q = get_str('q');
    $params = ['i' => $invId, 'i2' => $invId, 'w' => scan_wh()];
    $sql = 'SELECT l.id, l.code, l.name,
                   (SELECT COUNT(*) FROM inventory_items ii
                     WHERE ii.inventory_id = :i AND ii.location_id = l.id) AS total,
                   (SELECT COUNT(*) FROM inventory_items ii
                     WHERE ii.inventory_id = :i2 AND ii.location_id = l.id AND ii.is_counted = 1) AS done
            FROM locations l
            WHERE l.warehouse_id = :w AND l.is_active = 1';
    if ($q !== '') {
        $sql .= ' AND (l.code LIKE :q1 OR l.name LIKE :q2)';
        $params['q1'] = $params['q2'] = '%' . $q . '%';
    }
    $sql .= ' ORDER BY l.code LIMIT 300';
    $locs = DB::all($sql, $params);

    $SC_TITLE  = 'Výber regálu';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <form method="get" action="index.php">
      <input type="hidden" name="p" value="inv">
      <input type="hidden" name="v" value="picloc">
      <input type="text" name="q" class="sc-search" value="<?= h($q) ?>"
             placeholder="Hľadať regál…" autocomplete="off">
    </form>
    <?php
    $grid = [];
    foreach ($locs as $l) {
        $t = (int)$l['total'];
        $d = (int)$l['done'];
        $grid[] = [
            'url'   => surl('inv', ['v' => 'goloc', 'id' => (int)$l['id']]),
            'class' => $t > 0 && $d >= $t ? 'done' : '',
            'cells' => [
                h((string)$l['code']),
                h((string)($l['name'] ?: '—')),
                $t === 0 ? '<span class="m-txt">prázdny</span>' : $d . ' / ' . $t,
            ],
        ];
    }
    scan_grid(
        [['label' => 'Regál', 'width' => '130px'], ['label' => 'Popis'],
         ['label' => 'Spočítané', 'class' => 'num', 'width' => '104px']],
        $grid,
        ['empty' => $q !== '' ? 'Nič nezodpovedá hľadaniu.' : 'Na sklade nie sú lokácie.',
         'bar' => true, 'back' => surl('inv', ['v' => 'scan']), 'confirm' => 'Výber']
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

if ($view === 'goloc') {
    $l = DB::one('SELECT id FROM locations WHERE id = :i AND warehouse_id = :w AND is_active = 1',
                 ['i' => get_int('id'), 'w' => scan_wh()]);
    if ($l) {
        scan_inv_loc_set((int)$l['id']);
    } else {
        flash('danger', 'Lokácia nepatrí aktívnemu skladu.');
    }
    header('Location: ' . surl('inv', ['v' => 'scan']));
    exit;
}

/* ===================================================================
 * SKENOVACIA OBRAZOVKA
 * =================================================================== */
if (get_int('newloc')) {
    scan_inv_loc_set(0);
    header('Location: ' . surl('inv', ['v' => 'scan']));
    exit;
}

/* listovanie medzi položkami regálu */
$locItems = [];
if ($locRow) {
    $locItems = DB::all(
        'SELECT ii.id, ii.is_counted, ii.counted_quantity, ii.system_quantity,
                p.code AS product_code, p.name AS product_name, u.code AS unit_code
         FROM inventory_items ii
         JOIN products p ON p.id = ii.product_id
         JOIN units u ON u.id = p.unit_id
         WHERE ii.inventory_id = :i AND ii.location_id = :l
         ORDER BY p.code',
        ['i' => $invId, 'l' => (int)$locRow['id']]
    );
}
$ids = array_map(static fn($x) => (int)$x['id'], $locItems);
$pos = scan_inv_pos();
if ($pos && !in_array($pos, $ids, true)) {
    $pos = 0;
    scan_inv_pos_set(0);
}
$idx = $pos ? (int)array_search($pos, $ids, true) : -1;
$cur = $idx >= 0 ? $locItems[$idx] : null;
$prevId = $idx > 0 ? $ids[$idx - 1] : ($ids && $idx < 0 ? $ids[count($ids) - 1] : 0);
$nextId = ($idx >= 0 && $idx < count($ids) - 1) ? $ids[$idx + 1] : ($ids && $idx < 0 ? $ids[0] : 0);

$locDone = 0;
foreach ($locItems as $x) {
    if ((int)$x['is_counted'] === 1) {
        $locDone++;
    }
}

$SC_TITLE  = 'Inventúra';
$SC_CAMERA = true;
include __DIR__ . '/../../views/scan_header.php';
?>

<div class="sc-prog <?= $st['complete'] ? 'done' : '' ?>">
  <div style="width:<?= $st['pct'] ?>%"></div>
</div>

<?php if (!$locRow): ?>

  <?php scan_box([
      'label' => 'Čiarový kód regálu',
      'hint'  => 'Naskenujte regál, ktorý idete počítať',
      'act'   => 'scanloc',
      'pick_url' => surl('inv', ['v' => 'picloc']),
  ]); ?>
  <div class="sc-empty"><span class="ic">&#9636;</span>Čaká sa na naskenovanie regálu.</div>

<?php else: ?>

  <div class="sc-doc">
    <div><div class="num"><?= h((string)$locRow['code']) ?></div>
      <div class="meta"><?= h((string)($locRow['name'] ?: 'regál')) ?></div></div>
    <div class="cnt"><b><?= $locDone ?>/<?= count($locItems) ?></b><small>spočítaných</small></div>
  </div>

  <?php if ($cur): ?>
    <div class="sc-item">
      <div class="tx">
        <div class="c1"><?= h((string)$cur['product_code']) ?></div>
        <div class="c2"><?= h((string)$cur['product_name']) ?></div>
        <div class="c3">
          <?php if ((int)$cur['is_counted'] === 1): ?>
            Mn.: <?= fmt_qty($cur['counted_quantity'], 0) ?> <?= h((string)$cur['unit_code']) ?>
          <?php elseif (!$blind): ?>
            Systém: <?= fmt_qty($cur['system_quantity'], 0) ?> <?= h((string)$cur['unit_code']) ?>
          <?php else: ?>
            nespočítané
          <?php endif; ?>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="sc-nav4">
    <a class="<?= $prevId ? '' : 'off' ?>"
       href="<?= $prevId ? surl('inv', ['v' => 'qty', 'item' => $prevId]) : '#' ?>">&lt;-</a>
    <a href="<?= surl('inv', ['v' => 'lines']) ?>">&hellip;</a>
    <a href="<?= surl('inv', ['v' => 'scan', 'newloc' => 1]) ?>">Iný<br>regál</a>
    <a class="<?= $nextId ? '' : 'off' ?>"
       href="<?= $nextId ? surl('inv', ['v' => 'qty', 'item' => $nextId]) : '#' ?>">-&gt;</a>
  </div>

  <?php scan_box([
      'label' => 'Čiarový kód tovaru',
      'hint'  => 'Iný regál prepne lokáciu · neznámy tovar zapíšeme ako nález',
      'act'   => 'scanitem',
  ]); ?>

  <?php if (!$locItems): ?>
    <div class="sc-empty"><span class="ic">&#9634;</span>
      Podľa systému je regál prázdny.<br>Ak tu niečo leží, naskenujte to.</div>
  <?php endif; ?>

<?php endif; ?>

<div class="sc-bar">
  <a class="sc-btn third" href="<?= surl('inv', ['v' => 'func']) ?>">Funkcie</a>
  <span class="third"></span>
  <a class="sc-btn third light" href="<?= surl('inv', ['v' => 'list']) ?>">Späť</a>
</div>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
