<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid    = Auth::companyId();
$uid    = Auth::id();
$id     = max(0, get_int('id'));   /* záporné ID z adresy = nový doklad, nie chyba */
$type   = get_str('type', 'PR');

/* ---------- načítanie dokladu ---------- */
$doc = null;
if ($id > 0) {
    $doc = DB::one('SELECT * FROM documents WHERE id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
    if (!$doc) {
        flash('danger', 'Doklad nebol nájdený.');
        redirect(url('documents'));
    }
    $type = (string)$doc['doc_type'];
    if ($doc['status'] !== 'DRAFT') {
        flash('warning', 'Editovať je možné iba rozpracovaný doklad.');
        redirect(url('document_view', ['id' => $id]));
    }
    Auth::requireWarehouse((int)$doc['warehouse_id']);
}

if (!in_array($type, doc_type_codes(), true)) {
    $type = 'PR';
}
if (!Auth::canDoc($type, 'edit')) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    $DENY_PERM = $DENY_PERM ?? Auth::docPerm($type ?? 'PR', 'edit');
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    return;
}

$allowedWh  = Auth::warehouseIds();
$warehouses = DB::all('SELECT id, code, name, is_default FROM warehouses
                       WHERE company_id = :c AND is_active = 1'
                       . ($allowedWh === null ? '' : ($allowedWh
                           ? ' AND id IN (' . implode(',', array_map('intval', $allowedWh)) . ')'
                           : ' AND 1 = 0'))
                       . ' ORDER BY code', ['c' => $cid]);
if (!$warehouses) {
    flash('danger', 'Najprv vytvorte aspoň jeden sklad.');
    redirect(url('warehouses'));
}
/* Nový doklad sa zakladá na sklade zvolenom v pätičke; rozpracovaný
   doklad svoj sklad už má a ten sa nemení (položky sú naň rezervované). */
$docWh = $doc ? (int)$doc['warehouse_id'] : require_context_wh(url('documents', ['type' => $type]));
/* Lokácia z formulára musí patriť správnemu skladu (0 = bez lokácie). */
$locOk = static function (int $locId, int $whId): bool {
    return $locId === 0 || (int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :l AND warehouse_id = :w',
                                        ['l' => $locId, 'w' => $whId], 0) > 0;
};
$docTgtWh = (int)($doc['target_warehouse_id'] ?? 0);
$partners = DB::all('SELECT id, code, name FROM partners WHERE company_id = :c AND is_active = 1 ORDER BY name LIMIT 1000', ['c' => $cid]);
$seriesList = DB::all(
    'SELECT id, code, name FROM document_series WHERE company_id = :c AND doc_type = :t AND is_active = 1 ORDER BY is_default DESC, year_part DESC',
    ['c' => $cid, 't' => $type]
);

/* =====================================================================
 * POST akcie
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* --------- uloženie hlavičky (vytvorenie / úprava) --------- */
    if ($act === 'saveheader') {
        $whId     = $docWh;
        $targetWh = post_int('target_warehouse_id') ?: null;
        $docDate  = post_str('doc_date') === '' ? date('Y-m-d') : valid_date(post_str('doc_date'));
        $seriesId = post_int('series_id') ?: Numbering::defaultSeriesId($cid, $type);
        $partnerId = post_int('partner_id');

        $head = [
            'doc_date'            => $docDate,
            'warehouse_id'        => $whId,
            'target_warehouse_id' => $type === 'PP' ? $targetWh : null,
            'partner_id'          => $partnerId ?: null,
            'external_number'     => post_str('external_number') ?: null,
            'reference'           => post_str('reference') ?: null,
            'note'                => post_str('note') ?: null,
            'updated_by'          => $uid,
            'updated_at'          => date('Y-m-d H:i:s'),
        ];

        $err = '';
        /* Sklad musí patriť tejto spoločnosti a používateľ naň musí mať
           prístup. Kedysi sa overovalo len to, že je nejaký vyplnený –
           prevodkou sa tak dal tovar poslať do skladu cudzej firmy. */
        if ($whId && !own_warehouse($whId)) {
            $err = 'Na zvolený sklad nemáte prístup.';
        } elseif ($type === 'PP' && $targetWh && !own_warehouse($targetWh)) {
            $err = 'Na cieľový sklad nemáte prístup.';
        } elseif (!$whId) {
            $err = 'Vyberte sklad.';
        } elseif ($type === 'PP' && (!$targetWh || $targetWh === $whId)) {
            $err = 'Prevodka vyžaduje odlišný cieľový sklad.';
        } elseif ($docDate === null) {
            $err = 'Neplatný dátum dokladu.';
        } elseif ($partnerId > 0 && !(int)DB::val('SELECT COUNT(*) FROM partners WHERE id = :p AND company_id = :c',
                                                  ['p' => $partnerId, 'c' => $cid], 0)) {
            $err = 'Vyberte partnera zo zoznamu.';
        } elseif ($seriesId > 0 && !(int)DB::val(
            'SELECT COUNT(*) FROM document_series WHERE id = :s AND company_id = :c AND doc_type = :t',
            ['s' => $seriesId, 'c' => $cid, 't' => $type], 0)) {
            /* Rad iného typu by dal príjemke číslo z radu výdajok. */
            $err = 'Číselný rad nepatrí k tomuto typu dokladu.';
        }
        if ($err !== '') {
            flash('danger', $err);
            redirect($id ? url('document_form', ['id' => $id]) : url('document_form', ['type' => $type]));
        }

        if ($id > 0) {
            DB::update('documents', $head, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
            Audit::log('DOCUMENT', $id, 'UPDATE', 'Úprava hlavičky dokladu ' . $doc['number']);
            flash('success', 'Hlavička dokladu bola uložená.');
        } else {
            DB::begin();
            try {
                $number = Numbering::nextDocumentNumber($cid, $seriesId);
                $id = DB::insert('documents', $head + [
                    'company_id' => $cid,
                    'doc_type'   => $type,
                    'series_id'  => $seriesId,
                    'number'     => $number,
                    'status'     => 'DRAFT',
                    'created_by' => $uid,
                ]);
                DB::commit();
                Audit::log('DOCUMENT', $id, 'CREATE', 'Vytvorenie dokladu ' . $number);
                flash('success', 'Doklad ' . h($number) . ' bol vytvorený. Pridajte položky.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Chyba pri vytváraní dokladu: ' . h($e->getMessage()));
                redirect(url('document_form', ['type' => $type]));
            }
        }
        redirect(url('document_form', ['id' => $id]));
    }

    /* --------- pridanie položky --------- */
    if ($act === 'additem' && $id > 0) {
        $pid   = post_int('product_id');
        $codeQ = post_str('product_code');
        if (!$pid && $codeQ !== '') {
            $pid = (int)DB::val(
                'SELECT id FROM products WHERE company_id = :c AND (code = :k OR ean = :e) AND is_active = 1 LIMIT 1',
                ['c' => $cid, 'k' => $codeQ, 'e' => $codeQ],
                0
            );
        }
        $qty = post_num('quantity');
        if (!$pid) {
            flash('danger', 'Tovar nebol rozpoznaný. Vyberte ho zo zoznamu alebo zadajte presný kód / EAN.');
        } elseif ($qty <= 0) {
            flash('danger', 'Množstvo musí byť väčšie ako nula.');
        } else {
            $prod = DB::one('SELECT * FROM products WHERE id = :id AND company_id = :c', ['id' => $pid, 'c' => $cid]);
            if (!$prod) {
                flash('danger', 'Tovar nepatrí do tejto spoločnosti.');
            } elseif (!$locOk(post_int('location_id'), $docWh)
                      || ($type === 'PP' && !$locOk(post_int('target_location_id'), $docTgtWh))) {
                flash('danger', 'Zvolená lokácia nepatrí skladu dokladu.');
            } elseif (doc_type_dir($type) !== 'in'
                      && ($lim = Stock::issueAvailable($id, $pid, post_int('location_id'), post_str('batch_no')))['limit'] < $qty - 0.0000001
                      && !Stock::negativeAllowed($pid)) {
                /* na výdajku sa nedá dať viac, než sa dá vydať – blokované a cudzie rezervácie sa nerátajú */
                $lc = post_int('location_id') ? (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => post_int('location_id')], '') : '';
                $un = (string)DB::val('SELECT code FROM units WHERE id = :i', ['i' => (int)$prod['unit_id']], '');
                flash('danger', h(Stock::issueLimitText((string)$prod['code'], $lim, $un, $lc)) . ' Položka nebola pridaná.');
            } else {
                if (doc_type_dir($type) !== 'in' && isset($lim) && $lim['limit'] < $qty - 0.0000001) {
                    flash('warning', 'POZOR – ' . h((string)$prod['code']) . ' pôjde do mínusu (voľných ' . fmt_qty($lim['limit']) . ').');
                }
                $price = post_num('unit_price');
                if ($price <= 0) {
                    $price = $type === 'VY' ? (float)$prod['sale_price'] : (float)$prod['purchase_price'];
                }
                $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0) + 1 FROM document_items WHERE document_id = :d', ['d' => $id], 1);
                DB::insert('document_items', [
                    'document_id' => $id,
                    'line_no'     => $lineNo,
                    'product_id'  => $pid,
                    'location_id' => post_int('location_id'),
                    'target_location_id' => $type === 'PP' ? post_int('target_location_id') : 0,
                    'batch_no'    => post_str('batch_no'),
                    'expiry_date' => post_str('expiry_date') ?: null,
                    'serial_no'   => post_str('serial_no'),
                    'quantity'    => $qty,
                    'unit_id'     => (int)$prod['unit_id'],
                    'unit_price'  => $price,
                    'vat_rate'    => (float)$prod['vat_rate'],
                    'line_total'  => round($qty * $price, 2),
                    'note'        => post_str('item_note'),
                ]);
                Stock::recalcDocument($id);
                flash('success', 'Položka <strong>' . h((string)$prod['code']) . '</strong> bola pridaná.');
            }
        }
        redirect(url('document_form', ['id' => $id]));
    }

    /* --------- hromadná úprava položiek --------- */
    if ($act === 'updateitems' && $id > 0) {
        $qtys   = $_POST['qty']   ?? [];
        $prices = $_POST['price'] ?? [];
        $locs   = $_POST['loc']   ?? [];
        $tlocs  = $_POST['tloc']  ?? [];
        $batches = $_POST['batch'] ?? [];
        $notes  = $_POST['inote'] ?? [];
        $n = 0;
        $limErr = [];
        foreach ((array)$qtys as $itemId => $val) {
            $itemId = (int)$itemId;
            $own = (int)DB::val('SELECT COUNT(*) FROM document_items WHERE id = :i AND document_id = :d', ['i' => $itemId, 'd' => $id]);
            if (!$own) {
                continue;
            }
            $qv = num_in($val);
            $pv = num_in($prices[$itemId] ?? 0);
            if ($qv <= 0) {
                continue;
            }
            if (!$locOk((int)($locs[$itemId] ?? 0), $docWh)
                || ($type === 'PP' && !$locOk((int)($tlocs[$itemId] ?? 0), $docTgtWh))) {
                continue;   /* cudzia lokácia – riadok sa nemení */
            }
            if (doc_type_dir($type) !== 'in') {
                $cur = DB::one('SELECT di.product_id, p.code, u.code AS unit FROM document_items di
                                  JOIN products p ON p.id = di.product_id JOIN units u ON u.id = di.unit_id
                                 WHERE di.id = :i', ['i' => $itemId]);
                $lim = Stock::issueAvailable($id, (int)$cur['product_id'], (int)($locs[$itemId] ?? 0),
                                             mb_substr((string)($batches[$itemId] ?? ''), 0, 50), $itemId);
                if ($lim['limit'] < $qv - 0.0000001 && !Stock::negativeAllowed((int)$cur['product_id'])) {
                    $lc = (int)($locs[$itemId] ?? 0) ? (string)DB::val('SELECT code FROM locations WHERE id = :i',
                                                                       ['i' => (int)$locs[$itemId]], '') : '';
                    $limErr[] = Stock::issueLimitText((string)$cur['code'], $lim, (string)$cur['unit'], $lc);
                    continue;   /* riadok zostane s pôvodným množstvom */
                }
            }
            DB::q(
                'UPDATE document_items SET quantity = :q, unit_price = :p, line_total = :t,
                        location_id = :l, target_location_id = :tl, batch_no = :b, note = :n WHERE id = :i',
                ['q' => round($qv, 3), 'p' => round($pv, 4), 't' => round($qv * $pv, 2),
                 'l' => (int)($locs[$itemId] ?? 0), 'tl' => (int)($tlocs[$itemId] ?? 0),
                 'b' => mb_substr((string)($batches[$itemId] ?? ''), 0, 50),
                 'n' => mb_substr((string)($notes[$itemId] ?? ''), 0, 255), 'i' => $itemId]
            );
            $n++;
        }
        Stock::recalcDocument($id);
        Audit::log('DOCUMENT', $id, 'UPDATE_ITEMS', 'Úprava ' . $n . ' položiek dokladu');
        flash('success', 'Položky boli uložené (' . $n . ').');
        if ($limErr) {
            flash('danger', 'Neuložené – viac, než sa dá vydať: ' . h(implode(' ', $limErr)));
        }
        redirect(url('document_form', ['id' => $id]));
    }

    /* --------- rozdelenie riadku na viac lokácií --------- */
    if ($act === 'splititem' && $id > 0) {
        $itemId = post_int('item_id');
        $part   = post_num('part_qty');
        $it = DB::one('SELECT * FROM document_items WHERE id = :i AND document_id = :d',
                      ['i' => $itemId, 'd' => $id]);
        if (!$it) {
            flash('danger', 'Riadok neexistuje.');
        } elseif (!$locOk(post_int('new_location_id'), $docWh)) {
            flash('danger', 'Zvolená lokácia nepatrí skladu dokladu.');
        } elseif ($part <= 0 || $part >= (float)$it['quantity']) {
            flash('danger', 'Množstvo na oddelenie musí byť väčšie ako nula a menšie ako '
                . fmt_qty($it['quantity']) . '.');
        } else {
            DB::begin();
            try {
                $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM document_items WHERE document_id = :d',
                                       ['d' => $id], 1);
                DB::insert('document_items', [
                    'document_id'        => $id,
                    'line_no'            => $lineNo,
                    'product_id'         => (int)$it['product_id'],
                    'location_id'        => post_int('new_location_id'),
                    'target_location_id' => (int)$it['target_location_id'],
                    'batch_no'           => (string)$it['batch_no'],
                    'expiry_date'        => $it['expiry_date'],
                    'serial_no'          => (string)$it['serial_no'],
                    'quantity'           => round($part, 3),
                    'unit_id'            => (int)$it['unit_id'],
                    'unit_price'         => (float)$it['unit_price'],
                    'vat_rate'           => (float)$it['vat_rate'],
                    'line_total'         => round($part * (float)$it['unit_price'], 2),
                    'note'               => (string)$it['note'],
                ]);
                $rest = round((float)$it['quantity'] - $part, 3);
                DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                      ['q' => $rest, 't' => round($rest * (float)$it['unit_price'], 2), 'i' => $itemId]);
                DB::commit();
                Stock::recalcDocument($id);
                Audit::log('DOCUMENT', $id, 'SPLIT_ITEM',
                           'Rozdelenie riadku – oddelené ' . fmt_qty($part));
                flash('success', 'Riadok rozdelený: ' . fmt_qty($part) . ' na novú lokáciu, '
                    . fmt_qty($rest) . ' zostáva na pôvodnej.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Rozdelenie sa nepodarilo: ' . h($e->getMessage()));
            }
        }
        redirect(url('document_form', ['id' => $id]));
    }

    /* --------- zmazanie položky --------- */
    if ($act === 'putaway' && $id > 0) {
        /* Riadené zakladanie – systém doplní lokácie tam, kde chýbajú.
           Riadky, ktoré lokáciu majú, zostávajú nedotknuté: obsluha ich
           zadala naschvál a prepisovať jej to by bolo drzé. */
        $r = Putaway::fillDocument($id);
        if ($r['filled'] === 0 && $r['missing'] === 0) {
            flash('info', 'Všetky riadky už lokáciu majú.');
        } elseif ($r['missing'] > 0) {
            flash('warning', 'Doplnené: ' . $r['filled'] . '. Pre '
                . $r['missing'] . ' riadkov sa nenašla voľná lokácia s dostatočnou kapacitou – '
                . 'doplňte ich ručne alebo zvýšte limit v číselníku lokácií.');
        } else {
            flash('success', 'Doplnené lokácie pre ' . $r['filled'] . ' '
                . zaznamy($r['filled']) . '. Skontrolujte návrh a uložte.');
        }
        redirect(url('document_form', ['id' => $id]));
    }

    if ($act === 'delitem' && $id > 0) {
        $itemId = post_int('item_id');
        DB::q('DELETE FROM document_items WHERE id = :i AND document_id = :d', ['i' => $itemId, 'd' => $id]);
        // prečíslovanie riadkov (bezpečne v PHP, bez MySQL user variables)
        $rest = DB::all('SELECT id FROM document_items WHERE document_id = :d ORDER BY line_no, id', ['d' => $id]);
        $n = 1;
        foreach ($rest as $row) {
            DB::q('UPDATE document_items SET line_no = :n WHERE id = :i', ['n' => $n++, 'i' => $row['id']]);
        }
        Stock::recalcDocument($id);
        flash('info', 'Položka bola odstránená.');
        redirect(url('document_form', ['id' => $id]));
    }
}

/* =====================================================================
 * VÝPIS
 * ===================================================================== */

$items = [];
$locations = [];
$targetLocations = [];
$locRemote = $tlocRemote = false;
if ($id > 0) {
    $items = DB::all(
        'SELECT di.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code,
                p.serial_tracked,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si
                          WHERE si.product_id = di.product_id AND si.warehouse_id = :w),0) AS on_hand,
                (SELECT COUNT(*) FROM document_item_serials dis
                  WHERE dis.document_item_id = di.id) AS serial_count
         FROM document_items di
         JOIN products p ON p.id = di.product_id
         JOIN units u ON u.id = di.unit_id
         WHERE di.document_id = :d ORDER BY di.line_no, di.id',
        ['d' => $id, 'w' => (int)($doc['warehouse_id'] ?? 0)]
    );
    /* Malý sklad: celý zoznam lokácií v každom výbere. Veľký sklad (stovky
       a tisíce lokácií): vo výbere len zvolená lokácia, ostatné sa hľadajú
       na serveri – inak by doklad s 200 riadkami mal desiatky megabajtov. */
    $locLoad = static function (int $whId, array $ids): array {
        $n = (int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w AND is_active = 1', ['w' => $whId], 0);
        if ($n <= 300) {
            return [DB::all('SELECT id, code, name FROM locations WHERE warehouse_id = :w AND is_active = 1 ORDER BY code',
                            ['w' => $whId]), false];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return [$ids ? DB::all('SELECT id, code, name FROM locations WHERE warehouse_id = :w AND id IN ('
                               . implode(',', $ids) . ') ORDER BY code', ['w' => $whId]) : [], true];
    };
    [$locations, $locRemote] = $locLoad((int)$doc['warehouse_id'], array_column($items, 'location_id'));
    [$targetLocations, $tlocRemote] = ($type === 'PP' && $doc['target_warehouse_id'])
        ? $locLoad((int)$doc['target_warehouse_id'], array_column($items, 'target_location_id'))
        : [[], false];
}

/* predvyplnenie tovaru z karty */
$preProduct = null;
if (get_int('add_product')) {
    $preProduct = DB::one('SELECT id, code, name FROM products WHERE id = :i AND company_id = :c', ['i' => get_int('add_product'), 'c' => $cid]);
}

$PAGE_TITLE = $id ? doc_type_name($type) . ' ' . $doc['number'] : 'Nová ' . mb_strtolower(doc_type_name($type));
$PAGE_ICON  = doc_type_icon($type);
$PAGE_SUBTITLE = $id ? 'editácia rozpracovaného dokladu · ' . strip_tags(status_badge((string)$doc['status']))
                     : 'vytvorenie nového dokladu';
$dfAkcie = [
    ['floppy-disk', "Uložiť\nhlavičku", '#', 'big', null, 'submit' => 'hdrForm'],
    ['arrow-left', 'Späť na zoznam', url('documents', ['type' => $type]), 'small', null],
];
$RIBBON['actions'] = [['Doklad', $dfAkcie]];
if ($id) {
    $RIBBON['print'] = url('document_print', ['id' => $id]);
    $dfDalej = [
        ['eye', "Detail a\nrealizácia", url('document_view', ['id' => $id]), 'big', null],
        ['file-arrow-up', 'Import položiek', url('import'), 'small', null],
    ];
    if (in_array($type, ['PR', 'PP', 'VO'], true)) {
        $dfDalej[] = ['diagram-project', 'Doplniť lokácie', '#', 'small', null,
                      'post' => ['act' => 'putaway']];
    }
    $RIBBON['actions'][] = ['Ďalej', $dfDalej];
}
include __DIR__ . '/../views/header.php';
?>

<!-- ============ HLAVIČKA ============ -->
<form method="post" id="hdrForm" class="hx-form" data-main action="<?= $id ? url('document_form', ['id' => $id]) : url('document_form', ['type' => $type]) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="saveheader">
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-<?= h(doc_type_icon($type)) ?>"></i> Hlavička dokladu – <?= h(doc_type_name($type)) ?></div>
    <div class="hx-panel-body">
      <div class="row">
        <div class="col-md-2 mb-r">
          <label>Číslo dokladu</label>
          <input class="form-control" value="<?= $id ? h((string)$doc['number']) : '(pridelí sa automaticky)' ?>" readonly style="background:#eef2f6;font-weight:600">
        </div>
        <?php if (!$id): ?>
        <div class="col-md-2 mb-r">
          <label>Číselný rad</label>
          <select name="series_id" class="hx-sel form-select">
            <?php foreach ($seriesList as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= h($s['code']) ?> – <?= h($s['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="col-md-2 mb-r">
          <label class="hx-req">Dátum dokladu</label>
          <input type="date" name="doc_date" class="form-control" required value="<?= h((string)($doc['doc_date'] ?? date('Y-m-d'))) ?>">
        </div>
        <div class="col-md-2 mb-r">
          <label class="hx-req"><?= $type === 'PP' ? 'Zdrojový sklad' : 'Sklad' ?></label>
          <?= wh_badge($doc ? $docWh : null) ?>
        </div>
        <?php if ($type === 'PP'): ?>
        <div class="col-md-2 mb-r">
          <label class="hx-req">Cieľový sklad</label>
          <select name="target_warehouse_id" class="hx-sel form-select" required>
            <option value="">— vyberte —</option>
            <?php foreach ($warehouses as $w): if ((int)$w['id'] === $docWh) { continue; } ?>
              <option value="<?= (int)$w['id'] ?>" <?= (int)($doc['target_warehouse_id'] ?? 0) === (int)$w['id'] ? 'selected' : '' ?>>
                <?= h($w['code']) ?> – <?= h($w['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php else: ?>
        <div class="col-md-3 mb-r">
          <label><?= in_array($type, ['PR', 'VD'], true) ? 'Dodávateľ' : 'Odberateľ' ?></label>
          <select name="partner_id" class="hx-sel form-select">
            <option value="">— nezadaný —</option>
            <?php foreach ($partners as $pp): ?>
              <option value="<?= (int)$pp['id'] ?>" <?= (int)($doc['partner_id'] ?? 0) === (int)$pp['id'] ? 'selected' : '' ?>>
                <?= h($pp['code']) ?> – <?= h($pp['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="col-md-2 mb-r">
          <label>Externé číslo</label>
          <input name="external_number" class="form-control" maxlength="50" value="<?= h((string)($doc['external_number'] ?? '')) ?>"
                 placeholder="<?= doc_type_dir($type) === 'in' ? 'č. dodacieho listu' : 'č. objednávky' ?>">
        </div>
        <div class="col-md-3 mb-r">
          <label>Referencia</label>
          <input name="reference" class="form-control" maxlength="100" value="<?= h((string)($doc['reference'] ?? '')) ?>">
        </div>
        <div class="col-md-9 mb-r">
          <label>Poznámka</label>
          <input name="note" class="form-control" value="<?= h((string)($doc['note'] ?? '')) ?>">
        </div>
      </div>
    </div>
  </div>
</form>

<?php if (!$id): ?>
  <div class="alert alert-info hx-alert">
    <i class="fa-solid fa-circle-info"></i> Najprv uložte hlavičku dokladu – následne bude pridelené číslo a budete môcť pridávať položky.
  </div>
<?php else: ?>

<!-- ============ RÝCHLE PRIDANIE POLOŽKY ============ -->
<form method="post" class="hx-form" action="<?= url('document_form', ['id' => $id]) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="additem">
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-circle-plus"></i> Pridanie položky <small class="ms-2 text-muted">(vyhľadajte podľa kódu, názvu alebo naskenujte EAN)</small></div>
    <div class="hx-panel-body hx-quickadd">
      <div class="row g-2 align-items-end">
        <div class="col-md-4">
          <label class="hx-req">Tovar</label>
          <input type="text" class="form-control" id="prodSearch" name="product_code" autocomplete="off"
                 data-product-search data-target-id="prodId" data-warehouse="<?= (int)$doc['warehouse_id'] ?>"
                 placeholder="Zadajte min. 2 znaky…"
                 value="<?= $preProduct ? h($preProduct['code'] . ' – ' . $preProduct['name']) : '' ?>">
          <input type="hidden" name="product_id" id="prodId" value="<?= $preProduct ? (int)$preProduct['id'] : '' ?>">
        </div>
        <div class="col-md-1">
          <label class="hx-req">Množstvo</label>
          <input type="number" step="0.001" name="quantity" id="prodId_qty" class="form-control text-end" value="1" required>
        </div>
        <div class="col-md-1">
          <label>Cena / MJ</label>
          <input type="number" step="0.0001" name="unit_price" id="prodId_price" class="form-control text-end" placeholder="auto">
        </div>
        <div class="col-md-2">
          <label>Lokácia</label>
          <select name="location_id" class="hx-sel form-select"
                  <?= $locRemote ? 'data-remote="locations" data-warehouse="' . (int)$doc['warehouse_id'] . '"' : '' ?>>
            <option value="0">— nezadaná —</option>
            <?php foreach ($locRemote ? [] : $locations as $l): ?>
              <option value="<?= (int)$l['id'] ?>"><?= h($l['code']) ?><?= $l['name'] ? ' – ' . h($l['name']) : '' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($type === 'PP' && ($targetLocations || $tlocRemote)): ?>
        <div class="col-md-2">
          <label>Cieľová lokácia</label>
          <select name="target_location_id" class="hx-sel form-select"
                  <?= $tlocRemote ? 'data-remote="locations" data-warehouse="' . (int)$doc['target_warehouse_id'] . '"' : '' ?>>
            <option value="0">— nezadaná —</option>
            <?php foreach ($tlocRemote ? [] : $targetLocations as $tl): ?>
              <option value="<?= (int)$tl['id'] ?>"><?= h($tl['code']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="col-md-1">
          <label>Šarža</label>
          <input name="batch_no" class="form-control" maxlength="50">
        </div>
        <div class="col-md-1">
          <label>Expirácia</label>
          <input type="date" name="expiry_date" class="form-control">
        </div>
        <div class="col-md-1">
          <label>Poznámka</label>
          <input name="item_note" class="form-control" maxlength="255">
        </div>
        <div class="col-md-1">
          <button class="btn btn-success w-100"><i class="fa-solid fa-plus"></i> Pridať</button>
        </div>
      </div>
    </div>
  </div>
</form>

<!-- ============ POLOŽKY ============ -->
<form method="post" class="hx-form hx-items" action="<?= url('document_form', ['id' => $id]) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="updateitems">
  <div class="hx-panel">
    <div class="hx-panel-head">
      <i class="fa-solid fa-list-ol"></i> Položky dokladu (<?= count($items) ?>)
      <button class="btn btn-sm btn-primary ms-auto py-0"><i class="fa-solid fa-floppy-disk"></i> Uložiť zmeny v položkách</button>
    </div>
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:35px">#</th>
          <th style="width:110px">Kód</th>
          <th>Názov tovaru</th>
          <th style="width:45px">MJ</th>
          <th style="width:90px" class="hx-num">Na sklade</th>
          <th style="width:100px" class="hx-num">Množstvo</th>
          <th style="width:100px" class="hx-num">Cena / MJ</th>
          <th style="width:95px" class="hx-num">Spolu</th>
          <th style="width:130px">Lokácia</th>
          <?php if ($type === 'PP'): ?><th style="width:130px">Cieľová lokácia</th><?php endif; ?>
          <th style="width:90px">Šarža</th>
          <th style="width:140px">Poznámka</th>
          <th style="width:40px"></th>
        </tr></thead>
        <tbody>
        <?php if (!$items): ?>
          <tr><td colspan="<?= $type === 'PP' ? 13 : 12 ?>" class="hx-empty">Doklad zatiaľ neobsahuje žiadne položky. Pridajte ich pomocou formulára vyššie.</td></tr>
        <?php endif; ?>
        <?php $sumQty = 0; $sumVal = 0; foreach ($items as $it):
          $sumQty += (float)$it['quantity']; $sumVal += (float)$it['line_total'];
          $short = in_array($type, ['VY', 'PP', 'IM'], true) && (float)$it['on_hand'] < (float)$it['quantity']; ?>
          <tr>
            <td><?= (int)$it['line_no'] ?></td>
            <td><a href="<?= url('product_card', ['id' => $it['product_id']]) ?>" target="_blank"><?= h($it['product_code']) ?></a></td>
            <td><?= h($it['product_name']) ?></td>
            <td><?= h($it['unit_code']) ?></td>
            <td class="hx-num <?= $short ? 'text-danger fw-bold' : 'text-muted' ?>"><?= fmt_qty($it['on_hand']) ?>
              <?php if ($short): ?><i class="fa-solid fa-triangle-exclamation" title="Nedostatočná zásoba"></i><?php endif; ?></td>
            <td><input type="number" step="0.001" name="qty[<?= (int)$it['id'] ?>]" class="form-control text-end" data-calc-row value="<?= h((string)$it['quantity']) ?>"></td>
            <td><input type="number" step="0.0001" name="price[<?= (int)$it['id'] ?>]" class="form-control text-end" data-calc-row value="<?= h((string)$it['unit_price']) ?>"></td>
            <td class="hx-num" data-line-total><?= fmt_money($it['line_total']) ?></td>
            <td><select name="loc[<?= (int)$it['id'] ?>]" class="form-select<?= $locRemote ? ' hx-sel' : '' ?>"
                        <?= $locRemote ? 'data-remote="locations" data-warehouse="' . (int)$doc['warehouse_id'] . '"' : '' ?>>
                  <option value="0">—</option>
                  <?php foreach ($locations as $l): if ($locRemote && (int)$l['id'] !== (int)$it['location_id']) { continue; } ?>
                    <option value="<?= (int)$l['id'] ?>" <?= (int)$it['location_id'] === (int)$l['id'] ? 'selected' : '' ?>><?= h($l['code']) ?></option>
                  <?php endforeach; ?>
                </select></td>
            <?php if ($type === 'PP'): ?>
              <td><select name="tloc[<?= (int)$it['id'] ?>]" class="form-select<?= $tlocRemote ? ' hx-sel' : '' ?>"
                          <?= $tlocRemote ? 'data-remote="locations" data-warehouse="' . (int)$doc['target_warehouse_id'] . '"' : '' ?>>
                    <option value="0">—</option>
                    <?php foreach ($targetLocations as $tl): if ($tlocRemote && (int)$tl['id'] !== (int)$it['target_location_id']) { continue; } ?>
                      <option value="<?= (int)$tl['id'] ?>" <?= (int)$it['target_location_id'] === (int)$tl['id'] ? 'selected' : '' ?>><?= h($tl['code']) ?></option>
                    <?php endforeach; ?>
                  </select></td>
            <?php endif; ?>
            <td><input name="batch[<?= (int)$it['id'] ?>]" class="form-control" maxlength="50" value="<?= h((string)$it['batch_no']) ?>"></td>
            <td><input name="inote[<?= (int)$it['id'] ?>]" class="form-control" maxlength="255" value="<?= h((string)$it['note']) ?>"></td>
            <td class="text-nowrap">
              <?php if ((int)$it['serial_tracked'] === 1):
                  $snNeed = (int)round((float)$it['quantity']);
                  $snHave = (int)$it['serial_count'];
                  $snOk   = $snHave === $snNeed; ?>
                <a class="btn btn-sm py-0 px-1 <?= $snOk ? 'btn-outline-success' : 'btn-warning' ?>"
                   href="<?= url('serials_item', ['item' => (int)$it['id']]) ?>"
                   data-modal="Sériové čísla – <?= h((string)$it['product_code']) ?>"
                   title="Sériové čísla: <?= $snHave ?> z <?= $snNeed ?>">
                  <i class="fa-solid fa-barcode"></i> <?= $snHave ?>/<?= $snNeed ?></a>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-outline-primary py-0 px-1"
                      data-bs-toggle="modal" data-bs-target="#splitModal<?= (int)$it['id'] ?>"
                      title="Rozdeliť na viac lokácií"><i class="fa-solid fa-signs-post"></i></button>
              <button type="submit" form="delForm<?= (int)$it['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                      data-confirm="Odstrániť položku <?= h($it['product_code']) ?>?"><i class="fa-solid fa-trash"></i></button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($items): ?>
        <tfoot><tr>
          <td colspan="5">SPOLU</td>
          <td class="hx-num"><?= fmt_qty($sumQty) ?></td>
          <td></td>
          <td class="hx-num"><?= fmt_money($sumVal) ?> EUR</td>
          <td colspan="<?= $type === 'PP' ? 5 : 4 ?>"></td>
        </tr></tfoot>
        <?php endif; ?>
      </table>
    </div>
  </div>
</form>

<?php foreach ($items as $it): ?>
  <form method="post" id="delForm<?= (int)$it['id'] ?>" action="<?= url('document_form', ['id' => $id]) ?>" class="d-none">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="delitem">
    <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
  </form>

  <!-- rozdelenie riadku na viac lokácií -->
  <div class="modal fade" id="splitModal<?= (int)$it['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
      <form method="post" class="modal-content hx-form" action="<?= url('document_form', ['id' => $id]) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="splititem">
        <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
        <div class="modal-header py-2">
          <h6 class="modal-title"><i class="fa-solid fa-signs-post"></i>
            Rozdeliť na viac lokácií – <?= h($it['product_code']) ?></h6>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p class="text-muted" style="font-size:12px">
            Z riadku sa oddelí zadané množstvo do nového riadku s vlastnou lokáciou.
            Rovnaký tovar tak môže byť na doklade na viacerých lokáciách s rôznymi počtami.
          </p>
          <div class="row">
            <div class="col-6 mb-r">
              <label>Na riadku je</label>
              <input class="form-control" value="<?= fmt_qty($it['quantity']) ?> <?= h($it['unit_code']) ?>"
                     readonly style="background:#eef2f6">
            </div>
            <div class="col-6 mb-r">
              <label class="hx-req">Oddeliť množstvo</label>
              <input type="number" step="0.001" name="part_qty" class="form-control text-end" required
                     max="<?= h((string)((float)$it['quantity'])) ?>"
                     value="<?= h(rtrim(rtrim(number_format((float)$it['quantity'] / 2, 3, '.', ''), '0'), '.')) ?>">
            </div>
            <div class="col-12 mb-r">
              <label>Lokácia oddelenej časti</label>
              <select name="new_location_id" class="form-select<?= $locRemote ? ' hx-sel' : '' ?>"
                      <?= $locRemote ? 'data-remote="locations" data-warehouse="' . (int)$doc['warehouse_id'] . '"' : '' ?>>
                <option value="0">— nezadaná —</option>
                <?php foreach ($locRemote ? [] : $locations as $l): ?>
                  <option value="<?= (int)$l['id'] ?>"><?= h($l['code']) ?><?= $l['name'] ? ' – ' . h($l['name']) : '' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
          <button class="btn btn-sm btn-primary"><i class="fa-solid fa-signs-post"></i> Rozdeliť</button>
        </div>
      </form>
    </div>
  </div>
<?php endforeach; ?>

<?php if ($items && Auth::canDoc($type, 'post')): ?>
  <form method="post" action="<?= url('document_view', ['id' => $id]) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="post">
    <button class="btn btn-success" data-confirm="Realizovať doklad na sklad? Po realizácii už nebude možná editácia.">
      <i class="fa-solid fa-circle-check"></i> Realizovať doklad na sklad
    </button>
  </form>
<?php endif; ?>

<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
