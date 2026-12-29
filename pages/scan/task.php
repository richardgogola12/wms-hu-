<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – vybavenie pripraveného dokladu.
 * Doklad sa tu NEVYTVÁRA, iba sa fyzicky spracuje: naskenované množstvá
 * sa zapisujú do document_items.picked_quantity proti plánovanému množstvu.
 */
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

/* otvorenie úlohy z odkazu */
if (get_int('id')) {
    $t = scan_load_task(get_int('id'));
    if (!$t) {
        flash('danger', 'Doklad nie je dostupný na tomto sklade alebo už bol vybavený.');
        header('Location: ' . surl('tasks'));
        exit;
    }
    $holder = scan_lock_holder($t);
    if ($holder && get_str('force') !== '1') {
        flash('warning', 'Doklad <b>' . h((string)$t['number']) . '</b> práve vybavuje <b>'
            . h($holder['name']) . '</b> (od ' . h(fmt_datetime($holder['at'])) . ').');
        header('Location: ' . surl('tasks', ['busy' => (int)$t['id']]));
        exit;
    }
    scan_task_set((int)$t['id']);
    scan_lock_take((int)$t['id']);
    /* výdajka a prevodka sa otvárajú rovno v riadenom výbere */
    scan_guided_set(doc_type_dir((string)$t['doc_type']) !== 'in');
    scan_pos_set(0);
    /* Automat je pri každom otvorení dokladu vypnutý – zapína sa vedome. */
    scan_fast_set(false);
}

$doc = scan_task();
if (!$doc) {
    flash('warning', 'Vyberte doklad na vybavenie.');
    header('Location: ' . surl('tasks'));
    exit;
}
$docId = (int)$doc['id'];
$type  = (string)$doc['doc_type'];

/* ===================================================================
 * POST AKCIE
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');
    $selfUrl = surl('task', ['v' => 'scan']);

    /* Sken z offline fronty mohol prísť s oneskorením – overíme,
       že patrí k dokladu, ktorý je stále otvorený. */
    $forDoc = post_int('doc_id');
    if ($forDoc > 0 && $forDoc !== $docId) {
        flash('warning', 'Sken patril inému dokladu a nebol započítaný.');
        header('Location: ' . $selfUrl);
        exit;
    }

    /* Zopakovaný sken (výpadok signálu, opakované odoslanie) sa nezapočíta. */
    if (in_array($act, ['scan', 'pick'], true) && !scan_token_consume(post_str('scan_token'))) {
        flash('info', 'Sken už bol započítaný – neopakoval sa.');
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- naskenovanie tovaru ---------- */
    if ($act === 'scan') {
        scan_lock_take($docId);   // obnovenie zámku – doklad je stále v práci
        $code = post_str('code');

        /* naskenovanie iného dokladu = prepnutie úlohy */
        $other = scan_find_document($code);
        if ($other && (int)$other['id'] !== $docId) {
            header('Location: ' . surl('task', ['id' => (int)$other['id']]));
            exit;
        }

        /* naskenovanie regálovej etikety = nastavenie pracovnej lokácie */
        $loc = scan_find_location($code);
        if ($loc) {
            scan_ctx_loc_set((int)$loc['id']);
            $atLoc = (int)DB::val(
                'SELECT COUNT(*) FROM document_items
                 WHERE document_id = :d AND location_id = :l AND picked_quantity < quantity',
                ['d' => $docId, 'l' => (int)$loc['id']], 0
            );
            flash($atLoc > 0 ? 'success' : 'info',
                'Lokácia <b>' . h((string)$loc['code']) . '</b> · '
                . ($atLoc > 0 ? $atLoc . ' položiek na vybavenie' : 'na doklade tu nič nezostáva'));
            header('Location: ' . $selfUrl);
            exit;
        }

        $prod = scan_find_product($code);
        if (!$prod) {
            flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
            header('Location: ' . $selfUrl);
            exit;
        }
        /* riadky dokladu s týmto tovarom, ktoré ešte nie sú dobrané */
        $lines = DB::all(
            'SELECT di.*, l.code AS loc_code FROM document_items di
             LEFT JOIN locations l ON l.id = di.location_id
             WHERE di.document_id = :d AND di.product_id = :p
             ORDER BY (di.picked_quantity >= di.quantity), di.line_no',
            ['d' => $docId, 'p' => (int)$prod['id']]
        );
        if (!$lines) {
            header('Location: ' . surl('task', ['notfound' => (int)$prod['id']]));
            exit;
        }
        $open = array_values(array_filter($lines,
            static fn($l) => (float)$l['picked_quantity'] < (float)$l['quantity']));
        if (!$open) {
            flash('warning', '<b>' . h((string)$prod['code']) . '</b> je už na doklade kompletne vybavený.');
            header('Location: ' . $selfUrl);
            exit;
        }
        if (count($open) > 1) {
            header('Location: ' . surl('task', ['choose' => (int)$prod['id']]));
            exit;
        }

        $line = $open[0];
        $rem  = (float)$line['quantity'] - (float)$line['picked_quantity'];

        /* ---------- čiarový kód balenia ----------
           Keď sa načítal kód kartóna, neprichádza jeden kus, ale toľko,
           koľko je v balení. Pripíše sa rovno – opakované snímanie tak
           počíta kartóny, presne ako to skladník robí rukami. Rýchly
           režim sa tu zámerne nepoužije: dobrať celý riadok jedným
           kartónom by bolo prekvapenie, nie pomoc. */
        $packQty = (float)($prod['scanned_factor'] ?? 0);
        if ($packQty > 0) {
            if ($rem <= 0) {
                flash('warning', '<b>' . h((string)$prod['code']) . '</b> je už vybavený.');
                header('Location: ' . $selfUrl);
                exit;
            }
            $add = min($packQty, $rem);
            $enough = true;
            if (doc_type_dir($type) !== 'in') {
                $enough = scan_on_hand((int)$prod['id']) + 0.0000001
                        >= (float)$line['picked_quantity'] + $add;
            }
            if (!$enough) {
                flash('warning', 'Na sklade nie je dosť kusov – zadajte skutočné množstvo.');
                header('Location: ' . surl('task', ['line' => (int)$line['id']]));
                exit;
            }
            scan_undo_store((int)$line['id'], (float)$line['picked_quantity'],
                            (string)$prod['code'] . ' · ' . fmt_qty($add, 0));
            DB::q('UPDATE document_items
                      SET picked_quantity = picked_quantity + :q, picked_by = :u, picked_at = NOW()
                    WHERE id = :i',
                  ['q' => $add, 'u' => $uid, 'i' => (int)$line['id']]);
            scan_pos_set((int)$line['id']);
            flash('success', '<b>' . h((string)$prod['code']) . '</b> · 1× '
                . h((string)($prod['scanned_unit'] ?? 'balenie')) . ' = '
                . fmt_qty($add, 0) . ' ' . h((string)$prod['unit_code'])
                . ($add < $packQty ? ' (viac sa na riadok nezmestilo)' : ''));
            header('Location: ' . $selfUrl);
            exit;
        }

        /* RÝCHLY REŽIM – sken rovno odpíše celé zostávajúce množstvo.
           Pri výdaji sa najprv overí, či toľko na sklade naozaj je. */
        if (scan_fast() && $rem > 0) {
            $enough = true;
            if (doc_type_dir($type) !== 'in') {
                $onHand = scan_on_hand((int)$prod['id']);
                $otherPicked = (float)DB::val(
                    'SELECT COALESCE(SUM(picked_quantity),0) FROM document_items
                     WHERE document_id = :d AND product_id = :p AND id <> :i',
                    ['d' => $docId, 'p' => (int)$prod['id'], 'i' => (int)$line['id']], 0.0
                );
                $enough = ((float)$line['quantity'] + $otherPicked) <= $onHand + 0.0000001;
            }
            if ($enough) {
                scan_undo_store((int)$line['id'], (float)$line['picked_quantity'],
                                (string)$prod['code'] . ' · ' . fmt_qty($rem, 0));
                /* rýchly režim riadok uzavrel – prejdeme na ďalší nevybavený */
                scan_pos_set(scan_next_open($docId, (int)$line['id']) ?: (int)$line['id']);
                DB::q('UPDATE document_items SET picked_quantity = quantity, picked_by = :u, picked_at = NOW()
                       WHERE id = :i', ['u' => $uid, 'i' => (int)$line['id']]);
                flash('success', '<b>' . h((string)$prod['code']) . '</b> · '
                    . fmt_qty($rem, 0) . ' ' . h((string)$prod['unit_code']) . ' vybavené');
                header('Location: ' . $selfUrl);
                exit;
            }
            flash('warning', 'Na sklade nie je dosť kusov – zadajte skutočné množstvo.');
        }

        header('Location: ' . surl('task', ['line' => (int)$line['id']]));
        exit;
    }

    /* ---------- zápis naskenovaného množstva ---------- */
    if ($act === 'pick') {
        $itemId = post_int('item_id');
        $qty    = post_num('qty');
        $item = DB::one(
            'SELECT di.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
             FROM document_items di
             JOIN products p ON p.id = di.product_id
             JOIN units u ON u.id = di.unit_id
             WHERE di.id = :i AND di.document_id = :d',
            ['i' => $itemId, 'd' => $docId]
        );
        if (!$item) {
            flash('danger', 'Riadok dokladu neexistuje.');
            header('Location: ' . $selfUrl);
            exit;
        }
        if ($qty < 0) {
            flash('danger', 'Množstvo nesmie byť záporné.');
            header('Location: ' . surl('task', ['line' => $itemId]));
            exit;
        }
        $mode = post_str('mode', 'add');
        $new  = $mode === 'set' ? $qty : (float)$item['picked_quantity'] + $qty;
        $new  = round(max(0, $new), 3);

        /* pri výdaji strážime skutočnú zásobu na sklade */
        if (doc_type_dir($type) !== 'in') {
            $onHand = scan_on_hand((int)$item['product_id']);
            $otherPicked = (float)DB::val(
                'SELECT COALESCE(SUM(picked_quantity),0) FROM document_items
                 WHERE document_id = :d AND product_id = :p AND id <> :i',
                ['d' => $docId, 'p' => (int)$item['product_id'], 'i' => $itemId], 0.0
            );
            if ($new + $otherPicked > $onHand + 0.0000001) {
                flash('danger', 'Na sklade je len <b>' . fmt_qty($onHand) . ' '
                    . h((string)$item['unit_code']) . '</b> – toľko sa vydať nedá.');
                header('Location: ' . surl('task', ['line' => $itemId]));
                exit;
            }
        }

        /* zvolená lokácia – overenie príslušnosti k skladu */
        $newLoc = post_int('location_id');

        /* Príjem musí ísť na konkrétny regál. Zásoba „bez lokácie" alebo na
           zástupnom kóde „-" sa v hale nedá nájsť, preto ju nepovolíme. */
        if (doc_type_dir($type) === 'in') {
            $locCodeChk = $newLoc > 0
                ? (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $newLoc], '')
                : '';
            if ($newLoc <= 0 || $locCodeChk === '' || $locCodeChk === '-') {
                flash('danger', 'Pri príjme treba zadať skutočnú lokáciu – '
                    . 'naskladnenie bez umiestnenia nie je povolené.');
                header('Location: ' . surl('task', ['line' => $itemId, 'pickloc' => 1]));
                exit;
            }
        }

        if ($newLoc > 0) {
            $okLoc = (int)DB::val('SELECT COUNT(*) FROM locations WHERE id = :i AND warehouse_id = :w',
                                  ['i' => $newLoc, 'w' => scan_wh()]);
            /* Lokácia z iného skladu sa nesmie potichu zmeniť na „bez
               lokácie" – pri príjme je to zakázané a pri výdaji by tovar
               odišiel z iného miesta, než skladník naskenoval. */
            if (!$okLoc) {
                flash('danger', 'Naskenovaná lokácia nepatrí tomuto skladu.');
                header('Location: ' . surl('task', ['line' => $itemId, 'pickloc' => 1]));
                exit;
            }
        }

        $planned   = (float)$item['quantity'];
        $remaining = max(0, $planned - (float)$item['picked_quantity']);

        /* --------------------------------------------------------------
         * ROZDELENIE NA VIAC LOKÁCIÍ – automaticky
         *
         * Skladník nič neprepína: zadá množstvo a systém si odvodí, čo sa deje.
         *   · zadané >= zostáva            → riadok je hotový
         *   · zadané <  zostáva, iná lokácia → časť sa uloží ako samostatný
         *     riadok na zvolenú lokáciu a zvyšok zostane na pôvodnom
         *   · zadané <  zostáva, tá istá lokácia → len čiastočný odpis,
         *     riadok sa nedelí (delenie by nemalo zmysel)
         * -------------------------------------------------------------- */
        $splitNeeded = $qty > 0
            && $qty < $remaining - 0.0000001
            && $newLoc !== (int)$item['location_id'];

        if ($splitNeeded) {
            DB::begin();
            try {
                $lineNo = (int)DB::val('SELECT COALESCE(MAX(line_no),0)+1 FROM document_items WHERE document_id = :d',
                                       ['d' => $docId], 1);
                DB::insert('document_items', [
                    'document_id'     => $docId,
                    'line_no'         => $lineNo,
                    'product_id'      => (int)$item['product_id'],
                    'location_id'     => $newLoc,
                    'target_location_id' => (int)$item['target_location_id'],
                    'batch_no'        => (string)$item['batch_no'],
                    'expiry_date'     => $item['expiry_date'],
                    'serial_no'       => (string)$item['serial_no'],
                    'quantity'        => round($qty, 3),
                    'unit_id'         => (int)$item['unit_id'],
                    'unit_price'      => (float)$item['unit_price'],
                    'vat_rate'        => (float)$item['vat_rate'],
                    'line_total'      => round($qty * (float)$item['unit_price'], 2),
                    'note'            => 'Rozdelené v termináli',
                    'picked_quantity' => round($qty, 3),
                    'picked_by'       => $uid,
                    'picked_at'       => date('Y-m-d H:i:s'),
                ]);
                $rest = round($planned - $qty, 3);
                DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                      ['q' => $rest, 't' => round($rest * (float)$item['unit_price'], 2), 'i' => $itemId]);
                DB::commit();
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Rozdelenie sa nepodarilo: ' . h($e->getMessage()));
                header('Location: ' . surl('task', ['line' => $itemId]));
                exit;
            }
            Stock::recalcDocument($docId);
            $locCode = $newLoc
                ? (string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $newLoc], '')
                : 'bez lokácie';
            flash('success', fmt_qty($qty, 0) . ' &#8594; <b>' . h($locCode) . '</b> · zostáva '
                . fmt_qty($planned - $qty - (float)$item['picked_quantity'], 0)
                . ' – zadajte ďalšiu lokáciu');
            header('Location: ' . surl('task', ['line' => $itemId]));
            exit;
        }

        /* bežné potvrdenie – uloží množstvo aj lokáciu na tento riadok */
        if ($newLoc !== (int)$item['location_id']) {
            DB::q('UPDATE document_items SET location_id = :l WHERE id = :i',
                  ['l' => $newLoc, 'i' => $itemId]);
        }

        scan_undo_store($itemId, (float)$item['picked_quantity'],
                        (string)$item['product_code'] . ' · ' . fmt_qty($new, 0));

        /* je riadok hotový? potom terminál posunieme na ďalší nevybavený */
        $lineDone = $new >= (float)$item['quantity'] - 0.0000001;
        scan_pos_set($lineDone ? (scan_next_open($docId, $itemId) ?: $itemId) : $itemId);
        DB::q(
            'UPDATE document_items SET picked_quantity = :q, picked_by = :u, picked_at = NOW() WHERE id = :i',
            ['q' => $new, 'u' => $uid, 'i' => $itemId]
        );

        if ($new > $planned + 0.0000001) {
            flash('warning', '<b>' . h((string)$item['product_code']) . '</b>: naskenované '
                . fmt_qty($new) . ' – o ' . fmt_qty($new - $planned) . ' viac, než je na doklade.');
        } elseif (abs($new - $planned) < 0.0000001) {
            flash('success', '<b>' . h((string)$item['product_code']) . '</b> vybavené v plnom množstve ('
                . fmt_qty($new) . ').');
        } else {
            flash('info', '<b>' . h((string)$item['product_code']) . '</b>: ' . fmt_qty($new)
                . ' z ' . fmt_qty($planned) . ' · zostáva ' . fmt_qty($planned - $new));
        }
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- vynulovanie riadku ---------- */
    if ($act === 'reset') {
        $itemId = post_int('item_id');
        $row = DB::one('SELECT * FROM document_items WHERE id = :i AND document_id = :d',
                       ['i' => $itemId, 'd' => $docId]);
        if ($row) {
            /* riadok vzniknutý rozdelením vrátime späť do pôvodného riadku,
               aby sa plánované množstvo nestratilo */
            $sibling = $row['note'] === 'Rozdelené v termináli'
                ? DB::one('SELECT * FROM document_items
                           WHERE document_id = :d AND product_id = :p AND batch_no = :b AND id <> :i
                           ORDER BY (note <> \'Rozdelené v termináli\') DESC, line_no LIMIT 1',
                          ['d' => $docId, 'p' => (int)$row['product_id'],
                           'b' => (string)$row['batch_no'], 'i' => $itemId])
                : null;
            if ($sibling) {
                $sum = (float)$sibling['quantity'] + (float)$row['quantity'];
                DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                      ['q' => round($sum, 3), 't' => round($sum * (float)$sibling['unit_price'], 2),
                       'i' => (int)$sibling['id']]);
                DB::q('DELETE FROM document_items WHERE id = :i', ['i' => $itemId]);
                flash('info', 'Rozdelenie zrušené – množstvo vrátené do pôvodného riadku.');
            } else {
                DB::q('UPDATE document_items SET picked_quantity = 0, picked_by = NULL, picked_at = NULL
                       WHERE id = :i', ['i' => $itemId]);
                flash('info', 'Riadok vynulovaný.');
            }
            Stock::recalcDocument($docId);
        }
        header('Location: ' . surl('task', ['v' => 'lines', 'f' => post_str('back')]));
        exit;
    }

    /* ---------- vykrytie položky (ako keby sa naskenovala) ---------- */
    if ($act === 'cover' || $act === 'coverall') {
        $where = $act === 'cover'
            ? 'id = :i AND document_id = :d'
            : 'document_id = :d AND picked_quantity < quantity';
        $params = $act === 'cover'
            ? ['i' => post_int('item_id'), 'd' => $docId]
            : ['d' => $docId];

        /* Pri výdaji sa nevykrýva naslepo – zapísalo by sa množstvo,
           ktoré na sklade nemusí byť. Nech to radšej prejde skenom. */
        if (doc_type_dir($type) !== 'in') {
            $need = DB::all("SELECT di.id, di.product_id, di.quantity, di.picked_quantity,
                                    p.code AS product_code
                             FROM document_items di JOIN products p ON p.id = di.product_id
                             WHERE $where", $params);
            foreach ($need as $n) {
                $missing = (float)$n['quantity'] - (float)$n['picked_quantity'];
                if ($missing > scan_on_hand((int)$n['product_id'])) {
                    flash('danger', 'Na sklade nie je dosť tovaru <b>' . h((string)$n['product_code'])
                        . '</b> – vykrytie by zapísalo množstvo, ktoré tam nie je.');
                    header('Location: ' . surl('task', ['v' => 'lines', 'f' => get_str('f')]));
                    exit;
                }
            }
        }

        $n = (int)DB::val("SELECT COUNT(*) FROM document_items WHERE $where", $params, 0);
        DB::q("UPDATE document_items
               SET picked_quantity = quantity, picked_by = :u, picked_at = NOW()
               WHERE $where", $params + ['u' => $uid]);
        Stock::recalcDocument($docId);
        Audit::log('DOCUMENT', $docId, 'COVER',
                   'Terminál – vykrytie ' . $n . ' položiek bez skenu');
        flash('success', $n === 1 ? 'Položka vykrytá.' : 'Vykrytých ' . $n . ' položiek.');
        header('Location: ' . surl('task', ['v' => 'lines', 'f' => get_str('f')]));
        exit;
    }

    /* ---------- ukončenie a realizácia ---------- */
    if ($act === 'finish') {
        $lines = DB::all('SELECT * FROM document_items WHERE document_id = :d', ['d' => $docId]);
        if (!$lines) {
            flash('danger', 'Doklad neobsahuje položky.');
            header('Location: ' . $selfUrl);
            exit;
        }
        $adjust = post_int('adjust') === 1;

        DB::begin();
        try {
            if ($adjust) {
                /* prevzatie skutočne naskenovaných množstiev */
                $removed = 0;
                foreach ($lines as $l) {
                    $picked = (float)$l['picked_quantity'];
                    if ($picked <= 0) {
                        /* Čo riadok odložil, musí vrátiť skôr, než zmizne.
                           Inak by na zásobe zostala rezervácia bez
                           dokladu – tovar, ktorý sa už nikdy nedá vydať,
                           kým to niekto neopraví ručne. */
                        Stock::releaseItem($doc, $l);
                        DB::q('DELETE FROM document_items WHERE id = :i', ['i' => (int)$l['id']]);
                        $removed++;
                        continue;
                    }
                    if (abs($picked - (float)$l['quantity']) > 0.0000001) {
                        DB::q('UPDATE document_items SET quantity = :q, line_total = :t WHERE id = :i',
                              ['q' => $picked, 't' => round($picked * (float)$l['unit_price'], 2), 'i' => (int)$l['id']]);
                    }
                }
                /* prečíslovanie riadkov */
                $rest = DB::all('SELECT id FROM document_items WHERE document_id = :d ORDER BY line_no, id',
                                ['d' => $docId]);
                $n = 1;
                foreach ($rest as $row) {
                    DB::q('UPDATE document_items SET line_no = :n WHERE id = :i', ['n' => $n++, 'i' => $row['id']]);
                }
                Stock::recalcDocument($docId);
                Audit::log('DOCUMENT', $docId, 'PICK_ADJUST',
                           'Terminál – prevzatie skutočných množstiev, odstránených riadkov: ' . $removed);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Chyba pri úprave dokladu: ' . h($e->getMessage()));
            header('Location: ' . $selfUrl);
            exit;
        }

        $cnt = (int)DB::val('SELECT COUNT(*) FROM document_items WHERE document_id = :d', ['d' => $docId], 0);
        if ($cnt === 0) {
            flash('warning', 'Doklad zostal bez položiek – nebolo naskenované nič. Vráťte ho kancelárii.');
            header('Location: ' . surl('menu'));
            exit;
        }

        if (!Auth::canDoc($type, 'post')) {
            DB::q("UPDATE documents SET status = 'CONFIRMED', updated_by = :u, updated_at = NOW(),
                          locked_by = NULL, locked_at = NULL
                   WHERE id = :i AND status = 'DRAFT'", ['u' => $uid, 'i' => $docId]);
            try {
                Stock::reserveDocument($docId);
            } catch (Throwable $e) {
                flash('warning', 'Doklad je odovzdaný, ale zásobu sa nepodarilo odložiť: '
                    . h($e->getMessage()));
            }
            Audit::log('DOCUMENT', $docId, 'PICKED', 'Terminál – doklad vyskladaný a odovzdaný na realizáciu');
            scan_task_clear();
            flash('success', 'Doklad <b>' . h((string)$doc['number'])
                . '</b> je vybavený a odovzdaný na realizáciu vedúcemu.');
            header('Location: ' . surl('menu'));
            exit;
        }

        $res = Stock::postDocument($docId, $uid);
        if ($res['ok']) {
            scan_lock_release($docId);
            Audit::log('DOCUMENT', $docId, 'PICKED', 'Terminál – vybavenie a realizácia dokladu');
            scan_task_clear();
            flash('success', 'HOTOVO – doklad <b>' . h((string)$doc['number']) . '</b> bol zaskladnený.');
            header('Location: ' . surl('menu'));
            exit;
        }
        flash('danger', h($res['message']));
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- naskenovanie lokácie pri výbere pre riadok ---------- */
    if ($act === 'scanloc') {
        $lineId = get_int('line');
        $loc = scan_find_location(post_str('code'));
        if (!$loc) {
            flash('danger', 'Lokácia <b>' . h(post_str('code')) . '</b> na tomto sklade neexistuje.');
            header('Location: ' . surl('task', ['line' => $lineId, 'pickloc' => 1]));
            exit;
        }
        header('Location: ' . surl('task', ['line' => $lineId, 'loc' => (int)$loc['id']]));
        exit;
    }

    /* ---------- opakovaný sken položky (tlačidlo +) ---------- */
    if ($act === 'rescan') {
        $itemId = post_int('item_id');
        $line = DB::one('SELECT * FROM document_items WHERE id = :i AND document_id = :d',
                        ['i' => $itemId, 'd' => $docId]);
        if (!$line) {
            flash('danger', 'Riadok neexistuje.');
            header('Location: ' . $selfUrl);
            exit;
        }
        $rem = (float)$line['quantity'] - (float)$line['picked_quantity'];
        if ($rem <= 0.0000001) {
            flash('info', 'Položka je už vybavená v plnom množstve.');
            header('Location: ' . $selfUrl);
            exit;
        }
        if (!scan_fast()) {
            header('Location: ' . surl('task', ['line' => $itemId]));
            exit;
        }
        scan_undo_store($itemId, (float)$line['picked_quantity'], fmt_qty($rem, 0));
        DB::q('UPDATE document_items SET picked_quantity = quantity, picked_by = :u, picked_at = NOW()
               WHERE id = :i', ['u' => $uid, 'i' => $itemId]);
        scan_pos_set(scan_next_open($docId, $itemId) ?: $itemId);
        flash('success', 'Pripočítané ' . fmt_qty($rem, 0));
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- zrušenie skenu na konkrétnom riadku ---------- */
    if ($act === 'clearline') {
        $itemId = post_int('item_id');
        DB::q('UPDATE document_items SET picked_quantity = 0, picked_by = NULL, picked_at = NULL
               WHERE id = :i AND document_id = :d', ['i' => $itemId, 'd' => $docId]);
        Stock::recalcDocument($docId);
        flash('info', 'Sken na položke zrušený.');
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- zrušenie všetkých skenov na doklade ---------- */
    if ($act === 'clearall') {
        DB::q('UPDATE document_items SET picked_quantity = 0, picked_by = NULL, picked_at = NULL
               WHERE document_id = :d', ['d' => $docId]);
        scan_undo_clear();
        scan_pos_set(0);
        Stock::recalcDocument($docId);
        Audit::log('DOCUMENT', $docId, 'CANCEL_SCANS', 'Terminál – zrušenie všetkých skenov');
        flash('info', 'Všetky skeny na doklade boli zrušené.');
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- vrátenie posledného skenu ---------- */
    if ($act === 'undo') {
        $u = scan_undo_get();
        if ($u) {
            DB::q('UPDATE document_items SET picked_quantity = :q WHERE id = :i AND document_id = :d',
                  ['q' => (float)$u['prev'], 'i' => (int)$u['item'], 'd' => $docId]);
            flash('info', 'Vrátené: ' . h((string)$u['label']));
            scan_undo_clear();
        }
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- zrušenie pracovnej lokácie ---------- */
    if ($act === 'clearloc') {
        scan_ctx_loc_set(0);
        header('Location: ' . $selfUrl);
        exit;
    }

    /* ---------- odloženie úlohy ---------- */
    if ($act === 'park') {
        scan_undo_clear();
        scan_lock_release($docId);
        scan_task_clear();
        flash('info', 'Úloha odložená – naskenované množstvá zostali uložené.');
        header('Location: ' . surl('tasks'));
        exit;
    }
}

/* ===================================================================
 * ZOBRAZENIE
 * =================================================================== */
$SC_COLOR = scan_type_class($type);

$items = DB::all(
    'SELECT di.*, p.code AS product_code, p.name AS product_name, p.ean AS product_ean,
            u.code AS unit_code, l.code AS loc_code
     FROM document_items di
     JOIN products p ON p.id = di.product_id
     JOIN units u ON u.id = di.unit_id
     LEFT JOIN locations l ON l.id = di.location_id
     WHERE di.document_id = :d
     ORDER BY (di.picked_quantity >= di.quantity), l.code, di.line_no',
    ['d' => $docId]
);
$pg = scan_progress($docId);

/* Po otvorení dokladu sa ide rovno skenovať – menu dokladu je pod tlačidlom
   Funkcie, aby skladník nemusel po každom doklade preklikávať navyše. */
if (get_str('v') === '' && !get_int('line') && !get_int('notfound') && !get_int('choose')) {
    header('Location: ' . surl('task', ['v' => 'scan']));
    exit;
}

/* ---------- tovar nie je na doklade ---------- */
if (get_int('notfound')) {
    $prod = DB::one('SELECT p.*, u.code AS unit_code FROM products p JOIN units u ON u.id = p.unit_id
                     WHERE p.id = :i AND p.company_id = :c', ['i' => get_int('notfound'), 'c' => $cid]);
    $SC_TITLE = 'Nie je na doklade';
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-flash sc-err" data-flash="err">Tento tovar na doklade nie je.</div>
    <?php if ($prod): ?>
      <div class="sc-card acc">
        <div class="sc-code"><?= h((string)$prod['code']) ?></div>
        <div class="sc-name"><?= h((string)$prod['name']) ?></div>
        <div class="sc-kv"><span class="lbl">Na sklade</span>
          <b><?= fmt_qty(scan_on_hand((int)$prod['id']), 0) ?> <?= h((string)$prod['unit_code']) ?></b></div>
      </div>
    <?php endif; ?>
    <div class="sc-card">
      <div class="sc-code" style="line-height:1.55">
        Doklad <strong><?= h((string)$doc['number']) ?></strong> tento tovar neobsahuje.
        Položku musí doplniť kancelária v plnej verzii systému.
      </div>
    </div>
    <div class="sc-bar">
      <a class="sc-btn grow" href="<?= surl('task', ['v' => 'scan']) ?>">Skenovať</a>
      <a class="sc-btn fix" href="<?= surl('task', ['v' => 'scan']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- výber riadku (tovar je na doklade viackrát) ---------- */
if (get_int('choose')) {
    $pid = get_int('choose');
    $rows = DB::all(
        'SELECT di.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code, l.code AS loc_code
         FROM document_items di
         JOIN products p ON p.id = di.product_id
         JOIN units u ON u.id = di.unit_id
         LEFT JOIN locations l ON l.id = di.location_id
         WHERE di.document_id = :d AND di.product_id = :p AND di.picked_quantity < di.quantity
         ORDER BY di.line_no',
        ['d' => $docId, 'p' => $pid]
    );
    $SC_TITLE = 'Vyberte riadok';
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-flash sc-info">Tovar je na doklade viackrát – vyberte lokáciu.</div>
    <?php
    $grid = [];
    foreach ($rows as $r) {
        $remR = (float)$r['quantity'] - (float)$r['picked_quantity'];
        $grid[] = [
            'url'   => surl('task', ['line' => (int)$r['id']]),
            'cells' => [
                (string)(int)$r['line_no'],
                h((string)($r['loc_code'] ?? 'bez lokácie')),
                h((string)$r['batch_no']) ?: '<span class="m-txt">–</span>',
                fmt_qty($remR, 0),
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '50px'], ['label' => 'Lokácia'],
         ['label' => 'Šarža'], ['label' => 'Zostáva', 'class' => 'num', 'width' => '90px']],
        $grid,
        ['bar' => true, 'back' => surl('task', ['v' => 'scan']), 'confirm' => 'OK']
    );
    ?>

    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- výber lokácie pre riadok ---------- */
if (get_int('line') && get_int('pickloc')) {
    $lineId = get_int('line');
    $item = DB::one(
        'SELECT di.*, p.code AS product_code, p.name AS product_name
         FROM document_items di JOIN products p ON p.id = di.product_id
         WHERE di.id = :i AND di.document_id = :d',
        ['i' => $lineId, 'd' => $docId]
    );
    if (!$item) {
        flash('danger', 'Riadok neexistuje.');
        header('Location: ' . surl('task', ['v' => 'scan']));
        exit;
    }
    $q = get_str('q');
    $params = ['w' => scan_wh()];
    $sql = 'SELECT l.id, l.code, l.name, l.zone,
                   (SELECT COALESCE(SUM(si.quantity),0) FROM stock_items si
                     WHERE si.location_id = l.id AND si.product_id = :p) AS on_loc
            FROM locations l WHERE l.warehouse_id = :w AND l.is_active = 1';
    $params['p'] = (int)$item['product_id'];
    if ($q !== '') {
        $sql .= ' AND (l.code LIKE :q1 OR l.name LIKE :q2 OR l.zone LIKE :q3)';
        $params['q1'] = $params['q2'] = $params['q3'] = '%' . $q . '%';
    }
    /* zástupný kód „-" znamená „bez umiestnenia" – pri príjme sa neponúka */
    if (doc_type_dir($type) === 'in') {
        $sql .= " AND l.code <> '-'";
    }
    /* Predvolene sa ponúkajú všetky regály skladu – pri príjme ide tovar
       najčastejšie tam, kde ešte nie je. Prepínač zúži zoznam na regály,
       kde tovar naozaj leží. */
    if (get_int('live') === 1) {
        $sql .= ' HAVING on_loc > 0 OR l.id = :cur';
        $params['cur'] = (int)$item['location_id'];
    }
    $sql .= ' ORDER BY on_loc DESC, l.code LIMIT 200';
    $locs = DB::all($sql, $params);

    $SC_TITLE  = 'Výber umiestnenia';
    $SC_CAMERA = true;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-card acc">
      <div class="sc-code"><?= h((string)$item['product_code']) ?></div>
      <div class="sc-name" style="font-size:18px"><?= h((string)$item['product_name']) ?></div>
    </div>

    <?php scan_box([
        'label'  => 'Naskenujte etiketu lokácie',
        'hint'   => 'alebo vyberte zo zoznamu nižšie',
        'act'    => 'scanloc',
        'action' => surl('task', ['line' => $lineId, 'pickloc' => 1]),
    ]); ?>

    <form method="get" action="index.php">
      <input type="hidden" name="p" value="task">
      <input type="hidden" name="line" value="<?= $lineId ?>">
      <input type="hidden" name="pickloc" value="1">
      <input type="text" name="q" class="sc-search" value="<?= h($q) ?>"
             placeholder="Hľadať lokáciu…" autocomplete="off">
    </form>

    <?php
    $rows = [];
    if (doc_type_dir($type) !== 'in') {
        $rows[] = ['url' => surl('task', ['line' => $lineId, 'loc' => 0]),
                   'sel' => (int)$item['location_id'] === 0,
                   'cells' => ['—', 'bez lokácie', '']];
    }

    /* Riadené zakladanie – pri príjme idú navrchu návrhy, kam tovar
       patrí. Sú to len návrhy: zoznam všetkých regálov zostáva pod nimi,
       takže skladník môže uložiť kam potrebuje. */
    $sugIds = [];
    if (doc_type_dir($type) === 'in' && $q === '') {
        foreach (Putaway::suggest(Auth::companyId(), scan_wh(), (int)$item['product_id'],
                                  max(0.0, (float)$item['quantity']), 3) as $sg) {
            $sugIds[(int)$sg['location_id']] = true;
            $rows[] = [
                'url'   => surl('task', ['line' => $lineId, 'loc' => (int)$sg['location_id']]),
                'sel'   => (int)$item['location_id'] === (int)$sg['location_id'],
                'class' => 'ok',
                'cells' => [
                    h((string)$sg['code']),
                    '<b>návrh</b> · ' . h((string)$sg['reason']),
                    (float)$sg['quantity'] > 0 ? fmt_qty($sg['quantity'], 0) : '<span class="m-txt">–</span>',
                ],
            ];
        }
    }

    foreach ($locs as $l) {
        if (isset($sugIds[(int)$l['id']])) {
            continue;
        }
        $rows[] = [
            'url'   => surl('task', ['line' => $lineId, 'loc' => (int)$l['id']]),
            'sel'   => (int)$item['location_id'] === (int)$l['id'],
            'cells' => [
                h((string)$l['code']),
                h((string)($l['name'] ?: ($l['zone'] ? 'zóna ' . $l['zone'] : ''))),
                (float)$l['on_loc'] > 0 ? fmt_qty($l['on_loc'], 0) : '<span class="m-txt">–</span>',
            ],
        ];
    }
    $live = get_int('live') === 1;   /* živé = regály, kde tovar naozaj leží */
    scan_grid(
        [['label' => 'Kód', 'width' => '130px'], ['label' => 'Názov'],
         ['label' => 'Množ. eviď.', 'class' => 'num', 'width' => '110px']],
        $rows,
        ['empty' => $live
            ? 'Tovar nie je na žiadnom regáli – prepnite na všetky umiestnenia.'
            : 'Nič nezodpovedá hľadaniu.',
         'head' => ['title' => 'Výber umiestnenia', 'count' => '[' . count($rows) . ']'],
         'buttons' => [
             ['label' => 'OK', 'sel' => true, 'class' => 'third green'],
             ['label' => $live ? 'Zobraziť všetky<br>umiestnenia' : 'Zobraziť len živé<br>umiestnenia',
              'class' => 'third light',
              'url' => surl('task', ['line' => $lineId, 'pickloc' => 1,
                                     'live' => $live ? 0 : 1, 'q' => $q])],
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('task', ['line' => $lineId])],
         ]]
    );
    ?>

    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- zadanie množstva pre riadok ---------- */
if (get_int('line')) {
    $item = DB::one(
        'SELECT di.*, p.code AS product_code, p.name AS product_name, p.ean AS product_ean,
                u.code AS unit_code, l.code AS loc_code
         FROM document_items di
         JOIN products p ON p.id = di.product_id
         JOIN units u ON u.id = di.unit_id
         LEFT JOIN locations l ON l.id = di.location_id
         WHERE di.id = :i AND di.document_id = :d',
        ['i' => get_int('line'), 'd' => $docId]
    );
    if (!$item) {
        flash('danger', 'Riadok neexistuje.');
        header('Location: ' . surl('task', ['v' => 'scan']));
        exit;
    }
    $planned = (float)$item['quantity'];
    $picked  = (float)$item['picked_quantity'];
    $rem     = max(0, $planned - $picked);
    $onHand  = scan_on_hand((int)$item['product_id']);

    /* zvolená lokácia: z výberu (?loc=) alebo z dokladu */
    $selLoc = isset($_GET['loc']) ? get_int('loc') : (int)$item['location_id'];
    $selLocRow = $selLoc > 0
        ? DB::one('SELECT code, name FROM locations WHERE id = :i AND warehouse_id = :w',
                  ['i' => $selLoc, 'w' => scan_wh()])
        : null;
    if ($selLoc > 0 && !$selLocRow) {
        $selLoc = 0;
    }

    /* balenie a FEFO návrh (najstaršia expirácia na sklade) */
    $prodInfo = DB::one('SELECT batch_tracked FROM products WHERE id = :i',
                        ['i' => (int)$item['product_id']]) ?: ['batch_tracked' => 0];
    $fefo = [];
    if ((int)$prodInfo['batch_tracked'] === 1 && doc_type_dir($type) !== 'in') {
        /* Poradie výdaja:
           1. šarže s expiráciou – od najskôr expirujúcej (FEFO)
           2. šarže bez expirácie – od najskôr prijatej (FIFO)
           Dátum prvého príjmu sa berie z histórie pohybov. */
        $fefo = DB::all(
            'SELECT si.batch_no, si.quantity, si.expiry_date, l.code AS loc_code,
                    (SELECT MIN(m.movement_date) FROM stock_movements m
                      WHERE m.company_id = si.company_id AND m.warehouse_id = si.warehouse_id
                        AND m.product_id = si.product_id AND m.batch_no = si.batch_no
                        AND m.movement_type = \'IN\') AS first_in
             FROM stock_items si
             LEFT JOIN locations l ON l.id = si.location_id
             WHERE si.company_id = :c AND si.warehouse_id = :w AND si.product_id = :p
               AND si.quantity > 0 AND si.batch_no <> \'\'
             ORDER BY (si.expiry_date IS NULL), si.expiry_date, first_in, si.batch_no LIMIT 5',
            ['c' => $cid, 'w' => scan_wh(), 'p' => (int)$item['product_id']]
        );
    }

    /* už rozmiestnené kusy toho istého tovaru na iných lokáciách */
    $placed = DB::all(
        'SELECT di.id, di.picked_quantity, di.quantity, l.code AS loc_code
         FROM document_items di
         LEFT JOIN locations l ON l.id = di.location_id
         WHERE di.document_id = :d AND di.product_id = :p AND di.batch_no = :b
           AND di.id <> :i AND di.picked_quantity > 0
         ORDER BY di.line_no',
        ['d' => $docId, 'p' => (int)$item['product_id'], 'b' => (string)$item['batch_no'], 'i' => (int)$item['id']]
    );
    $placedSum = 0.0;
    foreach ($placed as $pl) {
        $placedSum += (float)$pl['picked_quantity'];
    }
    $defQty = $rem > 0 ? $rem : $planned;

    $SC_TITLE  = scan_type_label($type);
    $SC_INFO   = ['Doklad č. ' . h((string)$doc['number'])];
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-item">
      <div class="tx">
        <div class="c1"><?= h((string)$item['product_code']) ?></div>
        <div class="c2"><?= h((string)$item['product_name']) ?></div>
        <div class="c3">Mn.: <?= fmt_qty($item['quantity'], 0) ?> <?= h((string)$item['unit_code']) ?></div>
      </div>
    </div>

    <form method="post" data-queue>
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="pick">
      <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
      <input type="hidden" name="mode" value="set">
      <input type="hidden" name="location_id" value="<?= (int)$selLoc ?>">
      <input type="hidden" name="doc_id" value="<?= $docId ?>">
      <input type="hidden" name="scan_token" value="<?= h(scan_token_new()) ?>">

      <?php if ($item['batch_no'] !== ''): ?>
        <div class="sc-label">Šarža</div>
        <div class="sc-field">
          <input type="text" class="sc-input" value="<?= h((string)$item['batch_no']) ?>" readonly>
        </div>
      <?php endif; ?>

      <div class="sc-label">Umiestnenie</div>
      <div class="sc-field">
        <input type="text" class="sc-input" readonly
               value="<?= $selLocRow ? h((string)$selLocRow['code']) : '' ?>"
               placeholder="bez lokácie">
        <a class="sc-sq" href="<?= surl('task', ['line' => (int)$item['id'], 'pickloc' => 1]) ?>"
           title="Vybrať lokáciu"><?= scan_icon('dots') ?></a>
      </div>

      <div class="sc-label" style="display:flex;align-items:baseline;gap:14px">
        <span>Množstvo</span>
        <span class="sc-req">Požiadavka: <?= fmt_qty($rem, 0) ?> <?= h((string)$item['unit_code']) ?></span>
      </div>
      <?php if ($rem > 0): ?>
        <div class="sc-hint" style="margin:0 0 6px">
          Zadajte, koľko beriete z tejto lokácie. Ak je to menej, systém si
          zvyšok odloží a vráti vás sem na ďalšiu lokáciu.
        </div>
      <?php endif; ?>
      <div class="sc-qty">
        <button type="button" data-qty-minus>&minus;</button>
        <input type="text" inputmode="decimal" name="qty" data-qty data-step="1" autocomplete="off"
               value="<?= h(rtrim(rtrim(number_format($defQty, 3, '.', ''), '0'), '.')) ?>">
        <span class="sc-unit"><?= h((string)$item['unit_code']) ?></span>
        <button type="button" data-qty-plus>+</button>
      </div>

      <details class="sc-more"<?= ($placed || $fefo) ? ' open' : '' ?>>
        <summary>Viac možností</summary>
        <div class="body">
          <?php if ($placed): ?>
            <div class="sc-label">Už uložené (<?= fmt_qty($placedSum, 0) ?>)</div>
            <ul class="sc-list">
              <?php foreach ($placed as $pl): ?>
                <li class="sc-li done">
                  <span class="mark ok">&#10003;</span>
                  <span class="tx"><span class="n"><?= h((string)($pl['loc_code'] ?? 'bez lokácie')) ?></span></span>
                  <span class="q"><b><?= fmt_qty($pl['picked_quantity'], 0) ?></b></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if ($fefo && $item['batch_no'] === ''): ?>
            <div class="sc-label">Odporúčané šarže (FEFO)</div>
            <ul class="sc-list">
              <?php foreach ($fefo as $i => $f): ?>
                <li class="sc-li">
                  <span class="mark"><?= $i + 1 ?>.</span>
                  <span class="tx">
                    <span class="c"><?= h((string)($f['loc_code'] ?? 'bez lokácie')) ?></span>
                    <span class="n"><?= h((string)$f['batch_no']) ?><?php
                      if ($f['expiry_date']) {
                          echo ' · exp. ' . h(fmt_date((string)$f['expiry_date']));
                      } elseif ($f['first_in']) {
                          echo ' · prijaté ' . h(fmt_date((string)$f['first_in']));
                      } ?></span>
                  </span>
                  <span class="q"><b><?= fmt_qty($f['quantity'], 0) ?></b></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if (doc_type_dir($type) !== 'in'): ?>
            <div class="sc-card" style="margin:0">
              <div class="sc-kv" style="border:none;padding:0">
                <span class="lbl">Fyzicky na sklade</span>
                <b class="<?= $onHand >= $rem ? '' : 'r-txt' ?>"><?= fmt_qty($onHand, 0) ?></b>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </details>

      <div class="sc-bar">
        <button class="sc-btn green fix"><?= scan_icon('ok') ?>OK</button>
        <span class="sc-btn light fix off" title="Fotodokumentácia zatiaľ nie je k dispozícii">
          <?= scan_icon('camera') ?>OK<br>Foto</span>
        <a class="sc-btn orange fix" style="margin-left:auto"
           href="<?= surl('task', ['v' => 'scan']) ?>"><?= scan_icon('back') ?>Späť</a>
      </div>
    </form>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- INFORMÁCIE HLAVIČKY ---------- */
if (get_str('v') === 'info') {
    $SC_TITLE  = 'Informácie hlavičky';
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-card">
      <div class="sc-kv"><span class="lbl">Doklad</span><b><?= h((string)$doc['number']) ?></b></div>
      <div class="sc-kv"><span class="lbl">Typ</span><b><?= h(doc_type_name($type)) ?></b></div>
      <div class="sc-kv"><span class="lbl">Stav</span><b><?= h(status_name((string)$doc['status'])) ?></b></div>
      <div class="sc-kv"><span class="lbl">Dátum</span><b><?= h(fmt_date($doc['doc_date'])) ?></b></div>
      <div class="sc-kv"><span class="lbl">Sklad</span>
        <b><?= h((string)$doc['wh_code']) ?> – <?= h((string)$doc['wh_name']) ?></b></div>
      <?php if ($doc['target_wh_code']): ?>
        <div class="sc-kv"><span class="lbl">Cieľový sklad</span>
          <b><?= h((string)$doc['target_wh_code']) ?> – <?= h((string)$doc['target_wh_name']) ?></b></div>
      <?php endif; ?>
      <div class="sc-kv"><span class="lbl">Organizácia</span>
        <b><?= h((string)($doc['partner_name'] ?? '—')) ?></b></div>
      <?php if ($doc['external_number']): ?>
        <div class="sc-kv"><span class="lbl">Externé číslo</span><b><?= h((string)$doc['external_number']) ?></b></div>
      <?php endif; ?>
      <?php if ($doc['reference']): ?>
        <div class="sc-kv"><span class="lbl">Referencia</span><b><?= h((string)$doc['reference']) ?></b></div>
      <?php endif; ?>
      <div class="sc-kv"><span class="lbl">Vytvoril</span><b><?= h((string)$doc['creator']) ?></b></div>
      <div class="sc-kv"><span class="lbl">Položiek</span>
        <b><?= (int)$pg['line_count'] ?> · vybavených <?= (int)$pg['done_lines'] ?></b></div>
    </div>

    <?php if ($doc['note']): ?>
      <div class="sc-label">Poznámka</div>
      <div class="sc-card"><?= nl2br(h((string)$doc['note'])) ?></div>
    <?php endif; ?>

    <div class="sc-bar">
      <a class="sc-btn fix" style="margin-left:auto" href="<?= surl('task', ['v' => 'scan']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- zoznam riadkov ---------- */
if (get_str('v') === 'lines') {
    $filter = get_str('f');
    if ($filter === 'done') {
        $items = array_values(array_filter($items,
            static fn($i) => (float)$i['picked_quantity'] >= (float)$i['quantity']));
    } elseif ($filter === 'open') {
        $items = array_values(array_filter($items,
            static fn($i) => (float)$i['picked_quantity'] < (float)$i['quantity']));
    }
    $allCount = (int)$pg['line_count'];
    $sel = get_int('sel') ?: ($items ? (int)$items[0]['id'] : 0);
    $titles = ['PR' => 'Položky príjemky', 'VY' => 'Položky výdajky', 'PP' => 'Položky prevodky',
               'VO' => 'Položky vratky', 'VD' => 'Položky vratky'];
    $title  = $titles[$type] ?? 'Položky dokladu';

    /* ---------- NASNÍMANÉ POLOŽKY ----------
       Samostatný pohľad na to, čo sa už naskenovalo: množstvo, šarža
       a regál. Pod zoznamom sa dá zápis zrušiť alebo opraviť. */
    if ($filter === 'done') {
        $SC_TITLE = 'Nasnímané položky';
        $SC_INFO  = ['Doklad č. ' . h((string)$doc['number'])];
        include __DIR__ . '/../../views/scan_header.php';

        $grid = [];
        foreach ($items as $i => $it) {
            $grid[] = [
                'url'   => surl('task', ['line' => (int)$it['id']]),
                'id'    => (int)$it['id'],
                'sel'   => (int)$it['id'] === $sel,
                'cells' => [
                    (string)($i + 1),
                    fmt_qty($it['picked_quantity'], 0),
                    h((string)$it['unit_code']),
                    h((string)($it['batch_no'] !== '' ? $it['batch_no'] : '—')),
                    h((string)($it['loc_code'] ?? '—')),
                    h((string)$it['product_code']),
                ],
            ];
        }
        scan_grid(
            [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
             ['label' => 'Množstvo', 'class' => 'num', 'width' => '104px'],
             ['label' => 'MJ', 'class' => 'ctr', 'width' => '60px'],
             ['label' => 'Šarža', 'width' => '110px'],
             ['label' => 'Umiestnenie', 'width' => '140px'],
             ['label' => 'Reg. číslo', 'width' => '130px']],
            $grid,
            ['empty' => 'Zatiaľ nie je nič nasnímané.',
             'head'  => ['title' => 'Nasnímané položky', 'count' => '[' . count($items) . ']'],
             'hint'  => 'Dvojitým ťuknutím položku opravíte.',
             'buttons' => [
                 ['label' => 'Zrušiť', 'post' => 'reset', 'class' => 'third red',
                  'hidden' => ['item_id' => '__SEL__', 'back' => 'done'], 'off' => !$sel,
                  'confirm' => 'Zrušiť zápis na vybranej položke?'],
                 ['label' => 'Oprava', 'selurl' => 'index.php?p=task&line=__SEL__',
                  'class' => 'third', 'off' => !$sel],
                 ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('task', ['v' => 'func'])],
             ]]
        );
        include __DIR__ . '/../../views/scan_footer.php';
        return;
    }

    $SC_TITLE = $title;
    $SC_INFO  = ['Doklad č. ' . h((string)$doc['number'])];
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($items as $i => $it) {
        $planned = (float)$it['quantity'];
        $picked  = (float)$it['picked_quantity'];
        $rest    = max(0, $planned - $picked);
        $done    = $picked >= $planned;
        $over    = $picked > $planned + 0.0000001;
        $grid[] = [
            'url'   => surl('task', ['line' => (int)$it['id']]),
            'id'    => (int)$it['id'],
            'sel'   => (int)$it['id'] === $sel,
            'class' => $over ? 'warn' : ($done ? 'done' : ''),
            'cells' => [
                (string)($i + 1),
                fmt_qty($planned, 0),
                '<span class="' . ($over ? 'a-txt' : ($done ? 'g-txt' : '')) . '">'
                    . fmt_qty($picked, 0) . '</span>',
                $rest > 0 ? fmt_qty($rest, 0) : '<span class="g-txt">0</span>',
                h((string)$it['unit_code']),
                h((string)$it['product_code'])
                    . ($it['note'] === 'Rozdelené v termináli' ? ' <span class="m-txt">&#8623;</span>' : ''),
                h(mb_strimwidth((string)$it['product_name'], 0, 20, '…')),
                h((string)($it['loc_code'] ?? '–')),
            ],
        ];
    }

    $buttons = [
        ['label' => 'Vykryť', 'post' => 'cover', 'class' => 'third green',
         'hidden' => ['item_id' => '__SEL__', 'f' => $filter], 'off' => !$sel,
         'confirm' => 'Vykryť označenú položku bez skenovania?'],
        ['label' => 'Vykryť všetky<br>nenasnímané', 'post' => 'coverall', 'class' => 'third light',
         'hidden' => ['f' => $filter], 'off' => (int)$pg['line_count'] === (int)$pg['done_lines'],
         'confirm' => 'Vykryť VŠETKY nenasnímané položky bez skenovania?'],
        ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('task', ['v' => 'scan'])],
    ];

    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Množstvo', 'class' => 'num', 'width' => '104px'],
         ['label' => 'Nasnímané', 'class' => 'num', 'width' => '110px'],
         ['label' => 'Zostáva', 'class' => 'num', 'width' => '96px'],
         ['label' => 'MJ', 'class' => 'ctr', 'width' => '60px'],
         ['label' => 'Reg. číslo', 'width' => '130px'],
         ['label' => 'Názov'],
         ['label' => 'Lokácia', 'width' => '110px']],
        $grid,
        ['empty' => $filter === 'open'
            ? 'Všetko je nasnímané.'
            : ($filter === 'done' ? 'Zatiaľ nie je nič nasnímané.' : 'Doklad neobsahuje položky.'),
         'head' => [
             'title'     => $title,
             'count'     => '(' . $allCount . ')  [' . count($items) . ']',
             'filter'    => surl('task', ['v' => 'lines', 'f' => $filter === 'open' ? '' : 'open']),
             'filter_on' => $filter === 'open',
         ],
         'hint' => ($filter === 'open'
             ? 'Zobrazené sú len nenasnímané položky – F zruší filter. '
             : 'F zobrazí len nenasnímané položky. ')
             . 'Dvojitým ťuknutím riadok opravíte, rozdelené sú označené &#8623;.',
         'buttons' => $buttons]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- NASNÍMANÉ POLOŽKY Σ ---------- */
if (get_str('v') === 'sum') {
    $rows = DB::all(
        'SELECT p.code AS product_code, p.name AS product_name, u.code AS unit_code,
                SUM(di.picked_quantity) AS picked, SUM(di.quantity) AS planned,
                COUNT(*) AS line_cnt
         FROM document_items di
         JOIN products p ON p.id = di.product_id
         JOIN units u ON u.id = di.unit_id
         WHERE di.document_id = :d AND di.picked_quantity > 0
         GROUP BY p.id, p.code, p.name, u.code
         ORDER BY p.code',
        ['d' => $docId]
    );
    $SC_TITLE = 'Nasnímané položky &Sigma;';
    $SC_INFO  = ['Doklad č. ' . h((string)$doc['number'])];
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($rows as $i => $r) {
        $grid[] = [
            'url'   => '#',
            'cells' => [
                (string)($i + 1),
                h((string)$r['product_code']),
                h(mb_strimwidth((string)$r['product_name'], 0, 20, '…')),
                fmt_qty($r['picked'], 0),
                fmt_qty($r['planned'], 0),
                h((string)$r['unit_code']),
                (string)(int)$r['line_cnt'],
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Reg. číslo', 'width' => '130px'],
         ['label' => 'Názov'],
         ['label' => 'Nasnímané', 'class' => 'num', 'width' => '110px'],
         ['label' => 'Požiadavka', 'class' => 'num', 'width' => '112px'],
         ['label' => 'MJ', 'class' => 'ctr', 'width' => '60px'],
         ['label' => 'Riadkov', 'class' => 'num', 'width' => '88px']],
        $grid,
        ['empty' => 'Zatiaľ nie je nič nasnímané.',
         'head'  => ['title' => 'Nasnímané položky Σ', 'count' => '[' . count($rows) . ']'],
         'hint'  => 'Súčet za celý doklad – jeden tovar môže byť na viacerých riadkoch a lokáciách.',
         'buttons' => [
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('task', ['v' => 'func'])],
         ]]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- potvrdenie ukončenia ---------- */
if (get_str('v') === 'finish') {
    $diffs = [];
    foreach ($items as $it) {
        if (abs((float)$it['picked_quantity'] - (float)$it['quantity']) > 0.0000001) {
            $diffs[] = $it;
        }
    }
    $SC_TITLE = 'Ukončiť doklad';
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-doc">
      <div><div class="num"><?= h((string)$doc['number']) ?></div>
        <div class="meta"><?= h(scan_type_label($type)) ?> · <?= h((string)$doc['wh_code']) ?></div></div>
      <div class="cnt"><b><?= (int)$pg['pct'] ?>%</b><small>vybavené</small></div>
    </div>

    <?php if (!$diffs): ?>
      <div class="sc-flash sc-ok" data-flash="ok">Všetko sedí s dokladom.</div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="finish">
        <input type="hidden" name="adjust" value="0">
        <button class="sc-btn" style="min-height:66px;font-size:20px"
                data-confirm="Ukončiť a zaskladniť doklad?">&#10003; UKONČIŤ A ZASKLADNIŤ</button>
      </form>
    <?php else: ?>
      <div class="sc-flash sc-warn" data-flash="warn">
        <?= count($diffs) ?> položiek nesedí s dokladom – skontrolujte ich.
      </div>
      <ul class="sc-list">
      <?php foreach ($diffs as $d):
          $planned = (float)$d['quantity'];
          $picked  = (float)$d['picked_quantity'];
          $delta   = $picked - $planned; ?>
        <li class="sc-li <?= $delta > 0 ? 'over' : 'open' ?>">
          <span class="tx">
            <span class="c"><?= h((string)$d['product_code']) ?></span>
            <span class="n"><?= h((string)$d['product_name']) ?></span>
          </span>
          <span class="q">
            <b class="<?= $delta > 0 ? 'a-txt' : 'r-txt' ?>"><?= $delta > 0 ? '+' : '−' ?><?= fmt_qty(abs($delta), 0) ?></b>
            <small><?= fmt_qty($picked, 0) ?> z <?= fmt_qty($planned, 0) ?></small>
          </span>
        </li>
      <?php endforeach; ?>
      </ul>

      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="finish">
        <input type="hidden" name="adjust" value="1">
        <button class="sc-btn" style="min-height:66px;font-size:19px"
                data-confirm="Doklad sa upraví na skutočne naskenované množstvá. Pokračovať?">
          &#10003; PREVZIAŤ SKUTOČNÉ A UKONČIŤ</button>
      </form>
      <div class="sc-hint" style="margin-bottom:12px">
        Doklad sa upraví na naskenované množstvá. Riadky bez naskenovania sa odstránia.
        Ak to nie je správne, úlohu odložte a nahláste rozdiel kancelárii.
      </div>
    <?php endif; ?>

    <div class="sc-bar">
      <a class="sc-btn fix" style="margin-left:auto" href="<?= surl('task', ['v' => 'scan']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- FUNKCIE = menu dokladu ---------- */
if (get_str('v') === 'func') {
    $cur = scan_pos()
        ? DB::one('SELECT di.*, p.code AS product_code, p.name AS product_name
                   FROM document_items di JOIN products p ON p.id = di.product_id
                   WHERE di.id = :i AND di.document_id = :d', ['i' => scan_pos(), 'd' => $docId])
        : null;
    $pending = 0;
    foreach ($items as $it) {
        if ((float)$it['picked_quantity'] < (float)$it['quantity']) {
            $pending++;
        }
    }

    $SC_TITLE  = 'Funkcie';
    $SC_INFO   = ['Doklad č. ' . h((string)$doc['number']),
                  $doc['target_wh_code']
                      ? 'Sklad: ' . h((string)$doc['wh_code']) . ' &rarr; ' . h((string)$doc['target_wh_code'])
                      : 'Org.: ' . h((string)($doc['partner_name'] ?? '—'))];
    $SC_CAMERA = false;
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-prog <?= $pg['complete'] ? 'done' : '' ?>">
      <div style="width:<?= (int)$pg['pct'] ?>%"></div>
    </div>

    <?php
    $titles = ['PR' => 'Položky<br>príjemky', 'VY' => 'Položky<br>výdajky', 'PP' => 'Položky<br>prevodky',
               'VO' => 'Položky<br>vratky', 'VD' => 'Položky<br>vratky'];
    $delMsg = $cur
        ? 'Zmazať položku? ' . (string)$cur['product_code']
            . ', množstvo: ' . fmt_qty($cur['picked_quantity'], 0)
        : 'Zrušiť sken na tejto položke?';
    ?>
    <div class="sc-grid">
      <a class="sc-tile low" href="<?= surl('task', ['v' => 'info']) ?>">
        <span class="lb">Informácie<br>hlavičky</span></a>
      <a class="sc-tile low" href="<?= surl('task', ['v' => 'lines']) ?>">
        <span class="lb"><?= $titles[$type] ?? 'Položky<br>dokladu' ?></span></a>

      <a class="sc-tile low" href="<?= surl('task', ['v' => 'lines', 'f' => 'done']) ?>">
        <span class="lb">Nasnímané<br>položky(<?= (int)$pg['done_lines'] ?>)</span></a>
      <a class="sc-tile low<?= Auth::canDoc('PP', 'edit') ? '' : ' off' ?>" href="<?= surl('move') ?>">
        <span class="lb">Korekcia<br>umiestnenia</span></a>

      <a class="sc-tile low" href="<?= surl('task', ['v' => 'sum']) ?>">
        <span class="lb">Nasnímané<br>položky &Sigma;</span></a>
      <a class="sc-tile low" href="<?= surl('task', ['v' => 'lines', 'f' => 'open']) ?>">
        <span class="lb">Nenasnímané<br>(<?= $pending ?>)</span></a>

      <a class="sc-tile low<?= $cur ? '' : ' off' ?>"
         href="<?= $cur ? surl('task', ['line' => (int)$cur['id']]) : '#' ?>">
        <span class="lb">Oprava<br>položky</span></a>
      <form method="post" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="clearline">
        <input type="hidden" name="item_id" value="<?= $cur ? (int)$cur['id'] : 0 ?>">
        <button class="sc-tile low light" style="width:100%" <?= $cur ? '' : 'disabled' ?>
                data-confirm="<?= h($delMsg) ?>">
          <span class="lb">Zrušiť sken<br>položky</span></button>
      </form>

      <form method="post" style="margin:0;grid-column:1 / -1">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="clearall">
        <button class="sc-tile low light" style="width:100%"
                data-confirm="Zrušiť VŠETKY skeny na tomto doklade?">
          <span class="lb">Zrušiť všetky skeny</span></button>
      </form>
    </div>

    <?php if ($cur): ?>
      <div class="sc-hint">Opravy sa týkajú položky <b><?= h((string)$cur['product_code']) ?></b>
        (naskenované <?= fmt_qty($cur['picked_quantity'], 0) ?> z <?= fmt_qty($cur['quantity'], 0) ?>).</div>
    <?php endif; ?>

    <div class="sc-bar">
      <a class="sc-btn green third<?= $pg['line_count'] ? '' : ' off' ?>"
         href="<?= surl('task', ['v' => 'finish']) ?>"><?= scan_icon('gen') ?>Generuj</a>
      <form method="post" style="flex:1 1 0;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="park">
        <button class="sc-btn light" style="margin:0">Odložiť<br>doklad</button>
      </form>
      <a class="sc-btn third" href="<?= surl('task', ['v' => 'scan']) ?>">Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- SKENOVANIE ---------- */
if (get_str('v') === 'scan') {
    /* pos=0 je návrat k riadenému výberu, preto isset, nie get_int */
    if (isset($_GET['pos'])) {
        scan_pos_set(get_int('pos'));
        scan_guided_set(get_int('pos') === 0);
        header('Location: ' . surl('task', ['v' => 'scan']));
        exit;
    }
    if (isset($_GET['auto'])) {
        scan_fast_set(get_int('auto') === 1);
        header('Location: ' . surl('task', ['v' => 'scan']));
        exit;
    }

    /* Šípky listujú medzi všetkými položkami dokladu. Po otvorení sa terminál
       postaví na prvú nevybavenú, aby skladník videl, čo ho čaká. */
    $lines = array_values($items);
    $idx = -1;
    foreach ($lines as $k => $x) {
        if ((int)$x['id'] === scan_pos()) {
            $idx = $k;
            break;
        }
    }
    if ($idx < 0) {
        foreach ($lines as $k => $x) {
            if ((float)$x['picked_quantity'] < (float)$x['quantity']) {
                $idx = $k;
                break;
            }
        }
    }
    if ($idx < 0 && $lines) {
        $idx = 0;
    }
    $cur = $idx >= 0 ? $lines[$idx] : null;
    $prevId = ($idx > 0) ? (int)$lines[$idx - 1]['id'] : 0;
    $nextId = ($idx >= 0 && $idx < count($lines) - 1) ? (int)$lines[$idx + 1]['id'] : 0;

    /* Pri výdaji a prevode terminál vedie skladníka po regáloch sám –
       spočíta mapu skladu a povie, kam ísť a čo odtiaľ vziať. */
    $plan = null;
    $step = null;
    if (doc_type_dir($type) !== 'in' && scan_guided()) {
        $plan = scan_pick_plan($docId);
        if ($plan['cur'] >= 0) {
            $step = $plan['steps'][$plan['cur']];
        }
    }

    $SC_TITLE  = match ($type) {
        'PR' => 'Kontrola príjmu',
        'VY' => 'Kontrola výdeja',
        'PP' => 'Kontrola prevodu',
        'VO' => 'Vratka od odberateľa',
        'VD' => 'Vratka dodávateľovi',
        default => 'Kontrola dokladu',
    };
    $SC_INFO   = ['Doklad č. ' . h((string)$doc['number']),
                  'Org.: ' . h((string)($doc['partner_name'] ?? $doc['wh_name']))];
    $SC_CAMERA = true;
    include __DIR__ . '/../../views/scan_header.php';
    ?>

    <?php if ($step): /* ---------- riadený výber ---------- */ ?>
      <div class="sc-det pick">
        <div class="row1"><span class="lbl">Umiestnenie:</span>
          <b class="loc"><?= h($step['loc_code'] !== '' ? $step['loc_code'] : 'bez lokácie') ?></b></div>
        <div class="nm"><?= h($step['code']) ?><br><?= h($step['name']) ?></div>
        <div class="qt">
          <span class="lbl">Množ.:</span>
          <b><?= fmt_qty($step['qty'], 0) ?> <?= h($step['unit']) ?></b>
          <span class="pos">(<?= $plan['done'] + 1 ?>/<?= $plan['total'] ?>)</span>
        </div>
        <?php if ($step['batch'] !== ''): ?>
          <div class="qt"><span class="lbl">Šarža:</span> <b><?= h($step['batch']) ?></b>
            <?php if ($step['expiry']): ?>
              <span class="lbl">exp. <?= h(fmt_date((string)$step['expiry'])) ?></span>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="sc-nav4">
          <a href="<?= surl('task', ['v' => 'plan']) ?>" title="Celá trasa výberu"><?= scan_icon('check') ?></a>
          <form method="post" style="margin:0;display:contents">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="rescan">
            <input type="hidden" name="item_id" value="<?= (int)$step['item_id'] ?>">
            <button title="Pripočítať, ako keby som naskenoval">+</button>
          </form>
          <a href="<?= surl('task', ['line' => (int)$step['item_id'], 'pickloc' => 1]) ?>"
             title="Vybrať inú lokáciu">&hellip;</a>
          <a href="<?= surl('task', ['v' => 'scan', 'pos' => (int)$step['item_id']]) ?>"
             title="Listovať položkami dokladu">-&gt;</a>
        </div>
      </div>

      <?php if ($plan['short']): ?>
        <div class="sc-flash sc-warn" data-flash="warn">
          Na sklade chýba:
          <?php foreach (array_slice($plan['short'], 0, 3) as $s): ?>
            <b><?= h($s['code']) ?></b> <?= fmt_qty($s['missing'], 0) ?> <?= h($s['unit']) ?>&nbsp;
          <?php endforeach; ?>
          <?= count($plan['short']) > 3 ? '…' : '' ?>
        </div>
      <?php endif; ?>

    <?php elseif ($plan && $plan['total'] > 0 && $plan['cur'] < 0): ?>
      <div class="sc-det pick done">
        <div class="nm">Celý doklad je vybraný.</div>
        <div class="qt"><span class="lbl">Krokov:</span> <b><?= $plan['total'] ?></b>
          <span class="pos">(<?= $plan['done'] ?>/<?= $plan['total'] ?>)</span></div>
      </div>

    <?php elseif ($cur): /* ---------- bežné listovanie položkami ---------- */ ?>
      <div class="sc-det">
        <div class="row1"><span class="lbl">Umiestnenie:</span>
          <b><?= h((string)($cur['loc_code'] ?? '—')) ?></b></div>
        <div class="nm"><?= h((string)$cur['product_code']) ?><br><?= h((string)$cur['product_name']) ?></div>
        <div class="qt">
          <span class="lbl">Množ.:</span>
          <b class="<?= (float)$cur['picked_quantity'] >= (float)$cur['quantity'] ? 'g-txt' : '' ?>">
            <?= fmt_qty($cur['picked_quantity'], 0) ?> / <?= fmt_qty($cur['quantity'], 0) ?>
            <?= h((string)$cur['unit_code']) ?></b>
          <span class="pos">(<?= $idx + 1 ?>/<?= count($lines) ?>)</span>
        </div>
        <?php if ($cur['batch_no']): ?>
          <div class="qt"><span class="lbl">Šarža:</span> <b><?= h((string)$cur['batch_no']) ?></b></div>
        <?php endif; ?>

        <div class="sc-nav4">
          <a class="<?= $prevId ? '' : 'off' ?>"
             href="<?= $prevId ? surl('task', ['v' => 'scan', 'pos' => $prevId]) : '#' ?>">&lt;-</a>
          <form method="post" style="margin:0;display:contents">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="rescan">
            <input type="hidden" name="item_id" value="<?= (int)$cur['id'] ?>">
            <button title="Pripočítať, ako keby som naskenoval">+</button>
          </form>
          <a href="<?= surl('task', ['line' => (int)$cur['id'], 'pickloc' => 1]) ?>"
             title="Vybrať lokáciu">&hellip;</a>
          <a class="<?= $nextId ? '' : 'off' ?>"
             href="<?= $nextId ? surl('task', ['v' => 'scan', 'pos' => $nextId]) : '#' ?>">-&gt;</a>
        </div>
      </div>
      <?php if (doc_type_dir($type) !== 'in'): ?>
        <a class="sc-btn light sm" href="<?= surl('task', ['v' => 'scan', 'pos' => 0]) ?>">
          Späť na riadený výber</a>
      <?php endif; ?>
    <?php else: ?>
      <div class="sc-empty">Doklad neobsahuje položky.</div>
    <?php endif; ?>

    <?php scan_box([
        'label'  => 'Čiarový kód',
        'queue'  => true,
        'hidden' => ['doc_id' => $docId],
        'auto'   => surl('task', ['v' => 'scan', 'auto' => scan_fast() ? 0 : 1]),
    ]); ?>

    <div class="sc-bar">
      <a class="sc-btn third" href="<?= surl('task', ['v' => 'func']) ?>"
         title="Funkcie dokladu"><?= scan_icon('menu') ?>Funkcie</a>
      <a class="sc-btn light third" href="<?= surl('warehouse') ?>">
        <?= scan_icon('wh') ?><?= h((string)($doc['wh_name'] ?? 'Sklad')) ?></a>
      <a class="sc-btn orange third" href="<?= surl('tasks', ['t' => $type]) ?>">
        <?= scan_icon('back') ?>Späť</a>
    </div>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ---------- CELÁ TRASA VÝBERU ---------- */
if (get_str('v') === 'plan') {
    $plan = scan_pick_plan($docId);
    $SC_TITLE = 'Trasa výberu';
    $SC_INFO  = ['Doklad č. ' . h((string)$doc['number'])];
    include __DIR__ . '/../../views/scan_header.php';

    $grid = [];
    foreach ($plan['steps'] as $i => $s) {
        $grid[] = [
            'url'   => surl('task', ['line' => $s['item_id']]),
            'class' => $s['done'] ? 'done' : '',
            'cells' => [
                (string)($i + 1),
                h($s['loc_code'] !== '' ? $s['loc_code'] : '—'),
                h($s['code']),
                h(mb_strimwidth($s['name'], 0, 18, '…')),
                fmt_qty($s['qty'], 0),
                h($s['batch'] !== '' ? $s['batch'] : '—'),
            ],
        ];
    }
    scan_grid(
        [['label' => '#', 'class' => 'ctr', 'width' => '46px'],
         ['label' => 'Umiestnenie', 'width' => '140px'],
         ['label' => 'Reg. číslo', 'width' => '120px'],
         ['label' => 'Názov'],
         ['label' => 'Množstvo', 'class' => 'num', 'width' => '100px'],
         ['label' => 'Šarža', 'width' => '100px']],
        $grid,
        ['empty' => 'Pre tento doklad sa nedá zostaviť trasa – chýbajú zásoby.',
         'head'  => ['title' => 'Trasa výberu',
                     'count' => '(' . $plan['total'] . ')  [' . $plan['done'] . ' hotových]'],
         'hint'  => 'Kroky sú zoradené podľa regálov, aby sa hala prešla jedným ťahom.',
         'buttons' => [
             ['label' => 'Skenovať', 'url' => surl('task', ['v' => 'scan', 'pos' => 0]),
              'class' => 'third green'],
             ['label' => 'Späť', 'class' => 'third orange', 'url' => surl('task', ['v' => 'func'])],
         ]]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* Sem sa už nedá dostať – doklad sa otvára rovno na skenovaní
   a menu je pod tlačidlom Funkcie. Ponechané ako poistka. */
header('Location: ' . surl('task', ['v' => 'scan']));
exit;
