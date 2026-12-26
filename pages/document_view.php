<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();
$id  = get_int('id');

$doc = DB::one(
    'SELECT d.*, w.code AS wh_code, w.name AS wh_name,
            tw.code AS target_wh_code, tw.name AS target_wh_name,
            pa.name AS partner_name, pa.code AS partner_code, pa.city AS partner_city, pa.ico AS partner_ico,
            s.code AS series_code,
            uc.full_name AS creator, up.full_name AS poster, ux.full_name AS canceller
     FROM documents d
     JOIN warehouses w ON w.id = d.warehouse_id
     LEFT JOIN warehouses tw ON tw.id = d.target_warehouse_id
     LEFT JOIN partners pa ON pa.id = d.partner_id
     JOIN document_series s ON s.id = d.series_id
     JOIN users uc ON uc.id = d.created_by
     LEFT JOIN users up ON up.id = d.posted_by
     LEFT JOIN users ux ON ux.id = d.cancelled_by
     WHERE d.id = :id AND d.company_id = :c',
    ['id' => $id, 'c' => $cid]
);
if (!$doc) {
    flash('danger', 'Doklad nebol nájdený.');
    redirect(url('documents'));
}
Auth::requireWarehouse((int)$doc['warehouse_id']);

$type = (string)$doc['doc_type'];
if (!Auth::canDoc($type, 'view')) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    $DENY_PERM = $DENY_PERM ?? Auth::docPerm($type ?? 'PR', 'view');
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ===================== AKCIE ===================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* ---- súvisiace náklady: doprava, clo, balné ---- */
    if ($act === 'addcost') {
        Auth::require('cost.edit');
        $r = LandedCosts::add($id, [
            'kind'        => post_str('kind'),
            'description' => post_str('description'),
            'partner_id'  => post_int('cost_partner_id'),
            'amount'      => post_num('amount'),
            'currency_id' => post_int('cost_currency_id'),
            'split_by'    => post_str('split_by'),
        ], $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'delcost') {
        Auth::require('cost.edit');
        $r = LandedCosts::remove(post_int('cost_id'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect(url('document_view', ['id' => $id]));
    }

    /* ---- kópia dokladu ---- */
    if ($act === 'copy') {
        if (!Auth::canDoc($type, 'edit')) {
            flash('danger', 'Nemáte právo vytvárať tento typ dokladu.');
            redirect(url('document_view', ['id' => $id]));
        }
        $r = Stock::copyDocument($id, $uid, post_int('with_prices') === 1);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        redirect($r['ok'] ? url('document_form', ['id' => $r['doc_id']])
                          : url('document_view', ['id' => $id]));
    }

    if ($act === 'post') {
        if (!Auth::canDoc($type, 'post')) {
            flash('danger', 'Nemáte právo realizovať tento typ dokladu.');
        } else {
            $res = Stock::postDocument($id, $uid);
            flash($res['ok'] ? (!empty($res['negative']) ? 'warning' : 'success') : 'danger', h($res['message']));
        }
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'confirm') {
        if (!Auth::canDoc($type, 'edit')) {
            flash('danger', 'Nemáte právo meniť tento doklad.');
        } elseif ($doc['status'] !== 'DRAFT') {
            flash('warning', 'Potvrdiť je možné iba rozpracovaný doklad.');
        } else {
            /* Potvrdenie a odloženie zásoby patria k sebe: keď sa
                zásobu nepodarí odložiť, doklad nesmie zostať potvrdený. */
            try {
                DB::begin();
                /* Podmienka na stav: keby dve okná potvrdili naraz, druhé
                   nič nezmení a zásoba sa neodloží dvakrát. */
                $done = DB::q("UPDATE documents SET status = 'CONFIRMED', updated_by = :u, updated_at = NOW()
                                WHERE id = :id AND status = 'DRAFT'", ['u' => $uid, 'id' => $id])->rowCount();
                if ($done !== 1) {
                    throw new RuntimeException('doklad medzitým potvrdil niekto iný.');
                }
                Stock::reserveDocument($id);
                DB::commit();
                Audit::log('DOCUMENT', $id, 'CONFIRM', 'Potvrdenie dokladu ' . $doc['number']);
                flash('success', in_array($type, ['VY', 'PP'], true)
                    ? 'Doklad bol potvrdený a zásoba rezervovaná.'
                    : 'Doklad bol potvrdený.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Doklad sa nepodarilo potvrdiť: ' . h($e->getMessage()));
            }
        }
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'cancel') {
        if (!Auth::canDoc($type, 'cancel')) {
            flash('danger', 'Nemáte právo stornovať tento typ dokladu.');
        } else {
            $res = Stock::cancelDocument($id, $uid, post_str('reason'));
            flash($res['ok'] ? 'success' : 'danger', h($res['message']));
        }
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'reopen') {
        if (!Auth::canDoc($type, 'edit')) {
            flash('danger', 'Nemáte právo meniť tento doklad.');
        } elseif ($doc['status'] !== 'CONFIRMED') {
            flash('warning', 'Vrátiť do rozpracovania možno len potvrdený doklad.');
        } else {
            try {
                DB::begin();
                Stock::releaseDocument($id);
                DB::q("UPDATE documents SET status = 'DRAFT', updated_by = :u, updated_at = NOW() WHERE id = :id", ['u' => $uid, 'id' => $id]);
                DB::commit();
                Audit::log('DOCUMENT', $id, 'REOPEN', 'Vrátenie dokladu ' . $doc['number'] . ' do rozpracovania');
                flash('info', 'Doklad bol vrátený do rozpracovaného stavu.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Doklad sa nepodarilo vrátiť: ' . h($e->getMessage()));
            }
        }
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'multiply') {
        if (!Auth::can('doc.multiply')) {
            flash('danger', 'Nemáte právo na multiplikáciu dokladov.');
            redirect(url('document_view', ['id' => $id]));
        }
        $newType = post_str('new_type') ?: $type;
        if (!Auth::canDoc($newType, 'edit')) {
            flash('danger', 'Nemáte právo vytvárať doklady typu ' . h(doc_type_name($newType)) . '.');
            redirect(url('document_view', ['id' => $id]));
        }
        $res = Stock::multiplyDocument(
            $id,
            $uid,
            post_int('copies', 1),
            $newType,
            post_int('new_warehouse_id') ?: null,
            post_str('new_date') ?: null,
            post_int('copy_prices') === 1
        );
        flash($res['ok'] ? 'success' : 'danger', h($res['message']));
        if ($res['ok'] && count($res['created']) === 1) {
            redirect(url('document_form', ['id' => $res['created'][0]['id']]));
        }
        redirect(url('document_view', ['id' => $id]));
    }

    if ($act === 'delete') {
        if (!Auth::can('doc.delete')) {
            flash('danger', 'Nemáte právo mazať doklady.');
        } elseif ($doc['status'] !== 'DRAFT') {
            flash('danger', 'Zmazať je možné iba rozpracovaný doklad. Realizovaný doklad je nutné stornovať.');
        } else {
            try {
                Stock::releaseDocument($id);
            } catch (Throwable $e) {
                flash('danger', 'Zásobu sa nepodarilo uvoľniť: ' . h($e->getMessage()));
                redirect(url('document_view', ['id' => $id]));
            }
            /* Stav musí byť v podmienke, nielen v kontrole vyššie. Tá
               beží nad kópiou načítanou bez zámku: dva taby nad tým
               istým dokladom – jeden realizuje, druhý maže – a zmazal
               by sa realizovaný doklad aj s väzbou na jeho pohyby. */
            $zmazane = DB::q(
                "DELETE FROM documents WHERE id = :id AND company_id = :c AND status = 'DRAFT'",
                ['id' => $id, 'c' => $cid]
            )->rowCount();
            if ($zmazane === 0) {
                flash('warning', 'Doklad sa medzitým zmenil a nebol zmazaný. Obnovte stránku.');
                redirect(url('document_view', ['id' => $id]));
            }
            Audit::log('DOCUMENT', $id, 'DELETE', 'Zmazanie dokladu ' . $doc['number']);
            flash('success', 'Doklad ' . h((string)$doc['number']) . ' bol zmazaný.');
            redirect(url('documents', ['type' => $type]));
        }
        redirect(url('document_view', ['id' => $id]));
    }
}

/* ===================== DÁTA ===================== */
$items = DB::all(
    'SELECT di.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code, l.code AS loc_code,
            pu.full_name AS picker_name
     FROM document_items di
     LEFT JOIN users pu ON pu.id = di.picked_by
     JOIN products p ON p.id = di.product_id
     JOIN units u ON u.id = di.unit_id
     LEFT JOIN locations l ON l.id = di.location_id
     WHERE di.document_id = :d ORDER BY di.line_no, di.id',
    ['d' => $id]
);

$movs = DB::all(
    'SELECT m.*, p.code AS product_code, p.name AS product_name, w.code AS wh_code, us.full_name AS user_name
     FROM stock_movements m
     JOIN products p ON p.id = m.product_id
     JOIN warehouses w ON w.id = m.warehouse_id
     JOIN users us ON us.id = m.created_by
     WHERE m.document_id = :d ORDER BY m.id',
    ['d' => $id]
);

$pickedTotal = (float)DB::val(
    'SELECT COALESCE(SUM(picked_quantity),0) FROM document_items WHERE document_id = :d', ['d' => $id], 0.0);
$hasPicking = $pickedTotal > 0;

/* Sériové čísla dokladu naraz – jedným dotazom, nie po riadkoch. */
$dvSerials = Serials::forDocument($id);

$history = DB::all(
    'SELECT * FROM audit_log WHERE entity_type = :e AND entity_id = :i ORDER BY id DESC LIMIT 50',
    ['e' => 'DOCUMENT', 'i' => $id]
);

$children = DB::all(
    'SELECT id, number, doc_type, status FROM documents WHERE source_document_id = :d ORDER BY id',
    ['d' => $id]
);
$parent = $doc['source_document_id']
    ? DB::one('SELECT id, number, doc_type FROM documents WHERE id = :i', ['i' => $doc['source_document_id']])
    : null;

$warehouses = wh_list();

$PAGE_TITLE = doc_type_name($type) . ' ' . $doc['number'];
$PAGE_ICON  = doc_type_icon($type);
$PAGE_SUBTITLE = status_name((string)$doc['status']);

/* Všetko, čo sa s dokladom dá urobiť, je v páse kariet. */
$dvSt   = (string)$doc['status'];
$dvEdit = Auth::canDoc($type, 'edit');
$dvStav = [];
if ($dvSt === 'DRAFT' && $dvEdit) {
    $dvStav[] = ['pen', 'Upraviť', url('document_form', ['id' => $id]), 'big', null];
    $dvStav[] = ['check', 'Potvrdiť', '#', 'small', null, 'post' => ['act' => 'confirm']];
}
if ($dvSt === 'CONFIRMED' && $dvEdit) {
    $dvStav[] = ['arrow-rotate-left', 'Vrátiť do rozpracovania', '#', 'small', null, 'post' => ['act' => 'reopen']];
}
if (in_array($dvSt, ['DRAFT', 'CONFIRMED'], true) && Auth::canDoc($type, 'post')) {
    $dvStav[] = ['circle-check', "Realizovať\nna sklad", '#', 'big', null, 'post' => ['act' => 'post'],
                 'confirm' => 'Realizovať doklad na sklad? Táto operácia zmení stav zásob.'];
}
if ($dvSt !== 'CANCELLED' && Auth::canDoc($type, 'cancel')) {
    $dvStav[] = ['ban', 'Storno', '#', 'small', null, 'bsmodal' => 'cancelModal', 'danger' => true];
}
if ($dvSt === 'DRAFT' && Auth::can('doc.delete')) {
    $dvStav[] = ['trash', 'Zmazať', '#', 'small', null, 'post' => ['act' => 'delete'], 'danger' => true,
                 'confirm' => 'Naozaj nenávratne zmazať tento rozpracovaný doklad?'];
}
$dvKopia = [];
if ($dvEdit) {
    $dvKopia[] = ['copy', "Kópia\ndokladu", '#', 'big', null, 'post' => ['act' => 'copy', 'with_prices' => 1]];
}
if (Auth::can('doc.multiply')) {
    $dvKopia[] = ['clone', 'Multiplikácia', '#', 'small', null, 'bsmodal' => 'mulModal'];
}
$dvKopia[] = ['arrow-left', 'Späť na zoznam', url('documents', ['type' => $type]), 'small', null];
$RIBBON['actions'] = array_values(array_filter([
    $dvStav ? ['Spracovanie', $dvStav] : null,
    ['Kópia', $dvKopia],
]));
$RIBBON['print']    = url('document_print', ['id' => $id]);
$RIBBON['delivery'] = url('document_print', ['id' => $id, 'prices' => 0]);
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2">
  <div class="col-lg-9">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-file-lines"></i> Hlavička dokladu</div>
      <div class="hx-panel-body">
        <div class="row" style="font-size:12.5px">
          <div class="col-md-3"><div class="text-muted">Číslo dokladu</div><strong style="font-size:14px"><?= h($doc['number']) ?></strong></div>
          <div class="col-md-2"><div class="text-muted">Typ</div><?= h(doc_type_name($type)) ?></div>
          <div class="col-md-2"><div class="text-muted">Dátum</div><?= h(fmt_date($doc['doc_date'])) ?></div>
          <div class="col-md-2"><div class="text-muted">Stav</div><?= status_badge((string)$doc['status']) ?></div>
          <div class="col-md-3"><div class="text-muted">Číselný rad</div><?= h((string)$doc['series_code']) ?></div>

          <div class="col-md-3 mt-2"><div class="text-muted"><?= $type === 'PP' ? 'Zdrojový sklad' : 'Sklad' ?></div>
            <strong><?= h($doc['wh_code']) ?></strong> – <?= h($doc['wh_name']) ?></div>
          <?php if ($doc['target_wh_code']): ?>
            <div class="col-md-3 mt-2"><div class="text-muted">Cieľový sklad</div>
              <strong><?= h((string)$doc['target_wh_code']) ?></strong> – <?= h((string)$doc['target_wh_name']) ?></div>
          <?php endif; ?>
          <div class="col-md-3 mt-2"><div class="text-muted">Partner</div>
            <?= $doc['partner_name'] ? h((string)$doc['partner_code']) . ' – ' . h((string)$doc['partner_name']) : '—' ?></div>
          <div class="col-md-3 mt-2"><div class="text-muted">Externé číslo</div><?= h((string)$doc['external_number']) ?: '—' ?></div>

          <div class="col-md-3 mt-2"><div class="text-muted">Vytvoril</div><?= h((string)$doc['creator']) ?><br>
            <small class="text-muted"><?= h(fmt_datetime($doc['created_at'])) ?></small></div>
          <?php if ($doc['posted_at']): ?>
            <div class="col-md-3 mt-2"><div class="text-muted">Realizoval</div><?= h((string)$doc['poster']) ?><br>
              <small class="text-muted"><?= h(fmt_datetime($doc['posted_at'])) ?></small></div>
          <?php endif; ?>
          <?php if ($doc['cancelled_at']): ?>
            <div class="col-md-3 mt-2"><div class="text-muted">Stornoval</div><?= h((string)$doc['canceller']) ?><br>
              <small class="text-muted"><?= h(fmt_datetime($doc['cancelled_at'])) ?></small></div>
          <?php endif; ?>
          <?php if ($doc['reference']): ?>
            <div class="col-md-3 mt-2"><div class="text-muted">Referencia</div><?= h((string)$doc['reference']) ?></div>
          <?php endif; ?>
          <?php if ($doc['note']): ?>
            <div class="col-12 mt-2"><div class="text-muted">Poznámka</div><?= nl2br(h((string)$doc['note'])) ?></div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ((int)$doc['is_reserved'] === 1): ?>
      <div class="alert alert-secondary hx-alert">
        <i class="fa-solid fa-lock"></i> Zásoba pre tento doklad je <strong>rezervovaná</strong> –
        v stave skladu je uvedená ako nedostupná, kým sa doklad nezrealizuje alebo nevráti do rozpracovania.
      </div>
    <?php endif; ?>
    <?php if (!empty($doc['locked_by']) && $doc['status'] !== 'POSTED'):
      $lockUser = DB::val('SELECT full_name FROM users WHERE id = :i', ['i' => (int)$doc['locked_by']], ''); ?>
      <div class="alert alert-warning hx-alert">
        <i class="fa-solid fa-barcode"></i> Doklad práve vybavuje v termináli
        <strong><?= h((string)$lockUser) ?></strong> (<?= h(fmt_datetime($doc['locked_at'])) ?>).
      </div>
    <?php endif; ?>

    <?php if ($hasPicking && $doc['status'] !== 'POSTED'): ?>
      <?php
      $doneLines = 0;
      foreach ($items as $it) { if ((float)$it['picked_quantity'] >= (float)$it['quantity']) { $doneLines++; } }
      $pctDone = $doc['total_quantity'] > 0 ? min(100, (int)round($pickedTotal / (float)$doc['total_quantity'] * 100)) : 0;
      ?>
      <div class="alert alert-info hx-alert">
        <i class="fa-solid fa-barcode"></i> <strong>Vybavuje sa v termináli</strong> –
        hotových položiek <?= $doneLines ?> z <?= count($items) ?>,
        naskenované <?= fmt_qty($pickedTotal) ?> z <?= fmt_qty($doc['total_quantity']) ?> MJ (<?= $pctDone ?> %).
      </div>
    <?php endif; ?>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-list-ol"></i> Položky dokladu (<?= count($items) ?>)</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:35px">#</th><th style="width:110px">Kód</th><th>Názov tovaru</th>
            <th style="width:45px">MJ</th><th style="width:100px" class="hx-num">Množstvo</th>
            <?php if ($hasPicking): ?><th style="width:110px" class="hx-num">Naskenované</th><?php endif; ?>
            <th style="width:100px" class="hx-num">Cena / MJ</th><th style="width:60px" class="hx-num">DPH %</th>
            <th style="width:105px" class="hx-num">Spolu bez DPH</th>
            <th style="width:100px">Lokácia</th><th style="width:90px">Šarža</th><th>Poznámka</th>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="<?= $hasPicking ? 12 : 11 ?>" class="hx-empty">Doklad neobsahuje položky.</td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= (int)$it['line_no'] ?></td>
              <td><a href="<?= url('product_card', ['id' => $it['product_id']]) ?>"><?= h($it['product_code']) ?></a></td>
              <td><?= h($it['product_name']) ?></td>
              <td><?= h($it['unit_code']) ?></td>
              <td class="hx-num"><strong><?= fmt_qty($it['quantity']) ?></strong></td>
              <?php if ($hasPicking):
                $pq = (float)$it['picked_quantity']; $qq = (float)$it['quantity'];
                $cls = $pq >= $qq ? 'text-success' : ($pq > 0 ? 'text-warning' : 'text-muted'); ?>
                <td class="hx-num <?= $cls ?>" title="<?= h((string)($it['picker_name'] ?? '')) ?> <?= h(fmt_datetime($it['picked_at'])) ?>">
                  <strong><?= fmt_qty($pq) ?></strong></td>
              <?php endif; ?>
              <td class="hx-num"><?= fmt_money($it['unit_price'], 4) ?></td>
              <td class="hx-num"><?= fmt_money($it['vat_rate']) ?></td>
              <td class="hx-num"><?= fmt_money($it['line_total']) ?></td>
              <td><?= h((string)($it['loc_code'] ?? '—')) ?><?php
                if ($it['note'] === 'Rozdelené v termináli'): ?>
                <i class="fa-solid fa-signs-post text-warning" title="Rozdelené v termináli na viac lokácií"></i>
              <?php endif; ?></td>
              <td><?= h((string)$it['batch_no']) ?: '—' ?></td>
              <td><?= h((string)$it['note']) ?>
                <?php
                /* Sériové čísla riadku – pri záruke a reklamácii je to
                   prvá vec, ktorú treba z dokladu vyčítať. */
                $dvSn = $dvSerials[(int)$it['id']] ?? [];
                if ($dvSn): ?>
                  <div style="font-size:11px;color:#4a5a68;margin-top:2px">
                    <i class="fa-solid fa-barcode"></i>
                    <?php foreach (array_slice($dvSn, 0, 6) as $dvS): ?>
                      <a href="<?= url('serials', ['q' => (string)$dvS]) ?>"><?= h((string)$dvS) ?></a><?php
                    endforeach; ?>
                    <?php if (count($dvSn) > 6): ?>
                      <span>… a ďalších <?= count($dvSn) - 6 ?></span>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr>
            <td colspan="4">SPOLU</td>
            <td class="hx-num"><?= fmt_qty($doc['total_quantity']) ?></td>
            <?php if ($hasPicking): ?><td class="hx-num"><?= fmt_qty($pickedTotal) ?></td><?php endif; ?>
            <td colspan="2"></td>
            <td class="hx-num"><?= fmt_money($doc['total_value']) ?> EUR</td>
            <td colspan="3"></td>
          </tr></tfoot>
        </table>
      </div>
    </div>

    <?php if ($movs): ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-arrows-up-down"></i> Vygenerované skladové pohyby (<?= count($movs) ?>)</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Dátum</th><th>Sklad</th><th>Kód</th><th>Tovar</th><th>Smer</th>
            <th class="hx-num">Množstvo</th><th class="hx-num">Pred</th><th class="hx-num">Po</th>
            <th class="hx-num">Cena</th><th class="hx-num">Hodnota</th><th>Poznámka</th>
          </tr></thead>
          <tbody>
          <?php foreach ($movs as $m): $in = $m['movement_type'] === 'IN'; ?>
            <tr>
              <td><?= h(fmt_date($m['movement_date'])) ?></td>
              <td><?= h($m['wh_code']) ?></td>
              <td><?= h($m['product_code']) ?></td>
              <td><?= h(mb_strimwidth((string)$m['product_name'], 0, 34, '…')) ?></td>
              <td style="color:<?= $in ? '#2e7d32' : '#b3261e' ?>"><strong><?= $in ? 'PRÍJEM' : 'VÝDAJ' ?></strong></td>
              <td class="hx-num"><?= $in ? '+' : '−' ?><?= fmt_qty($m['quantity']) ?></td>
              <td class="hx-num text-muted"><?= fmt_qty($m['quantity_before']) ?></td>
              <td class="hx-num"><?= fmt_qty($m['quantity_after']) ?></td>
              <td class="hx-num"><?= fmt_money($m['unit_price'], 4) ?></td>
              <td class="hx-num"><?= fmt_money($m['total_value']) ?></td>
              <td><?= h(mb_strimwidth((string)$m['note'], 0, 40, '…')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="col-lg-3">
    <?php if ($parent || $children): ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-sitemap"></i> Väzby dokladov</div>
      <div class="hx-panel-body" style="font-size:12px">
        <?php if ($parent): ?>
          <div class="mb-2"><span class="text-muted">Zdrojový doklad:</span><br>
            <a href="<?= url('document_view', ['id' => $parent['id']]) ?>"><?= h((string)$parent['number']) ?></a>
            <small>(<?= h(doc_type_name((string)$parent['doc_type'])) ?>)</small></div>
        <?php endif; ?>
        <?php if ($children): ?>
          <div class="text-muted">Odvodené doklady:</div>
          <?php foreach ($children as $ch): ?>
            <div><a href="<?= url('document_view', ['id' => $ch['id']]) ?>"><?= h((string)$ch['number']) ?></a>
              <?= status_badge((string)$ch['status']) ?></div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-clock-rotate-left"></i> História dokladu</div>
      <div class="hx-panel-body" style="font-size:11.5px;max-height:480px;overflow-y:auto">
        <?php if (!$history): ?><div class="text-muted">Žiadne záznamy.</div><?php endif; ?>
        <?php foreach ($history as $hh): ?>
          <div style="border-left:3px solid #12557f;padding:2px 0 6px 8px;margin-bottom:6px">
            <strong><?= h((string)$hh['action']) ?></strong>
            <div><?= h((string)$hh['description']) ?></div>
            <small class="text-muted"><?= h(fmt_datetime($hh['created_at'])) ?> &middot; <?= h((string)$hh['username']) ?></small>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<!-- ============ MODAL: MULTIPLIKÁCIA ============ -->
<?php if (Auth::can('doc.multiply')): ?>
<div class="modal fade" id="mulModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="multiply">
      <div class="modal-header py-2"><h6 class="modal-title"><i class="fa-solid fa-copy"></i> Multiplikácia dokladu <?= h($doc['number']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <p class="text-muted" style="font-size:12px">
          Vytvoria sa nové rozpracované doklady s rovnakými položkami. Využijete pri opakovaných príjmoch/výdajoch
          alebo na vytvorenie výdajky zo vzoru príjemky.
        </p>
        <div class="row">
          <div class="col-6 mb-r"><label>Počet kópií</label>
            <input type="number" name="copies" class="form-control" value="1" min="1" max="50"></div>
          <div class="col-6 mb-r"><label>Dátum nových dokladov</label>
            <input type="date" name="new_date" class="form-control" value="<?= h(date('Y-m-d')) ?>"></div>
          <div class="col-6 mb-r"><label>Typ nového dokladu</label>
            <select name="new_type" class="form-select">
              <?php foreach (doc_type_manual() as $t): if (!Auth::canDoc($t, 'edit')) { continue; } ?>
                <option value="<?= $t ?>" <?= $t === $type ? 'selected' : '' ?>><?= h(doc_type_name($t)) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="col-6 mb-r"><label>Sklad</label>
            <select name="new_warehouse_id" class="form-select">
              <?php foreach ($warehouses as $w): ?>
                <option value="<?= (int)$w['id'] ?>" <?= (int)$doc['warehouse_id'] === (int)$w['id'] ? 'selected' : '' ?>>
                  <?= h($w['code']) ?> – <?= h($w['name']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="copy_prices" value="1" id="cp" checked>
              <label class="form-check-label" for="cp">Prevziať jednotkové ceny zo zdrojového dokladu</label>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
        <button class="btn btn-sm btn-primary"><i class="fa-solid fa-copy"></i> Vytvoriť kópie</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- ============ MODAL: STORNO ============ -->
<?php if ($doc['status'] !== 'CANCELLED' && Auth::canDoc($type, 'cancel')): ?>
<div class="modal fade" id="cancelModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="cancel">
      <div class="modal-header py-2"><h6 class="modal-title text-danger"><i class="fa-solid fa-ban"></i> Storno dokladu <?= h($doc['number']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <?php if ($doc['status'] === 'POSTED'): ?>
          <div class="alert alert-warning py-2" style="font-size:12px">
            <i class="fa-solid fa-triangle-exclamation"></i> Doklad je realizovaný. Storno vytvorí protipohyby,
            ktoré vrátia zásoby do pôvodného stavu. Pôvodné pohyby zostanú v histórii.
          </div>
        <?php endif; ?>
        <label class="hx-req">Dôvod storna</label>
        <textarea name="reason" class="form-control" rows="3" required placeholder="napr. chybne zadané množstvo"></textarea>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Zrušiť</button>
        <button class="btn btn-sm btn-danger"><i class="fa-solid fa-ban"></i> Stornovať doklad</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>


<?php if ($type === 'PR' && Auth::can('cost.edit')):
    $lcList  = LandedCosts::forDocument($id);
    $lcTotal = LandedCosts::total($id);
    $lcOpen  = (string)$doc['status'] === 'DRAFT';
    $lcPartners = DB::all(
        "SELECT id, code, name FROM partners WHERE company_id = :c AND is_active = 1 ORDER BY name",
        ['c' => $cid]
    );
?>
<div class="hx-panel mt-2">
  <div class="hx-panel-head">
    <i class="fa-solid fa-truck-ramp-box"></i> Súvisiace náklady
    <?php if ($lcTotal > 0): ?>
      <span class="badge bg-secondary ms-1"><?= h(fmt_money($lcTotal)) ?></span>
    <?php endif; ?>
  </div>
  <div class="hx-panel-body">
    <div class="text-muted mb-2" style="font-size:12px">
      Doprava, clo, balné a poistenie patria do ceny tovaru. Systém ich rozpustí
      medzi riadky príjemky a pri realizácii pripočíta k obstarávacej cene –
      premietnu sa teda do váženého priemeru aj do vrstiev FIFO.
    </div>

    <?php if ($lcList): ?>
      <table class="hx-grid mb-2">
        <thead><tr>
          <th style="width:110px">Druh</th><th>Popis</th>
          <th style="width:170px">Dodávateľ</th>
          <th style="width:180px">Rozpustiť</th>
          <th style="width:110px" class="hx-num">Suma</th>
          <th style="width:34px"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($lcList as $lc): ?>
          <tr>
            <td><?= h(LandedCosts::kinds()[(string)$lc['kind']] ?? (string)$lc['kind']) ?></td>
            <td><?= h((string)$lc['description']) ?: '—' ?></td>
            <td><?= h((string)($lc['partner_name'] ?? '—')) ?></td>
            <td style="font-size:11.5px"><?= h(LandedCosts::splits()[(string)$lc['split_by']] ?? '') ?></td>
            <td class="hx-num"><?= h(fmt_money((float)$lc['amount'] * (float)$lc['exchange_rate'])) ?></td>
            <td>
              <?php if ($lcOpen): ?>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="act" value="delcost">
                  <input type="hidden" name="cost_id" value="<?= (int)$lc['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať náklad">
                    <i class="fa-solid fa-xmark"></i></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
          <th colspan="4" class="text-end">Spolu rozpustené</th>
          <th class="hx-num"><?= h(fmt_money($lcTotal)) ?></th><th></th>
        </tr></tfoot>
      </table>
    <?php endif; ?>

    <?php if ($lcOpen): ?>
      <form method="post" class="row g-1 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="addcost">
        <div class="col-md-2"><label>Druh</label>
          <select name="kind" class="form-select">
            <?php foreach (LandedCosts::kinds() as $k => $v): ?>
              <option value="<?= h($k) ?>"><?= h($v) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label>Popis</label>
          <input name="description" class="form-control" maxlength="120"
                 placeholder="napr. faktúra dopravcu 2026/118"></div>
        <div class="col-md-2"><label>Dodávateľ</label>
          <select name="cost_partner_id" class="hx-sel form-select">
            <option value="">—</option>
            <?php foreach ($lcPartners as $lp): ?>
              <option value="<?= (int)$lp['id'] ?>"><?= h(mb_strimwidth((string)$lp['name'], 0, 24, '…')) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-2"><label>Rozpustiť</label>
          <select name="split_by" class="form-select">
            <?php foreach (LandedCosts::splits() as $k => $v): ?>
              <option value="<?= h($k) ?>"><?= h($v) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-1"><label>Suma</label>
          <input name="amount" class="form-control text-end" inputmode="decimal" required></div>
        <div class="col-md-1"><label>Mena</label>
          <select name="cost_currency_id" class="hx-sel form-select">
            <?php foreach (Money::all() as $mc): ?>
              <option value="<?= (int)$mc['id'] ?>" <?= Money::homeId() === (int)$mc['id'] ? 'selected' : '' ?>>
                <?= h((string)$mc['code']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-1">
          <button class="btn btn-outline-primary w-100"><i class="fa-solid fa-plus"></i></button>
        </div>
      </form>
    <?php else: ?>
      <div class="text-muted" style="font-size:12px">
        Príjemka je už realizovaná – náklady sa k nej doplniť nedajú.
        Oprava ocenenia patrí do samostatného dokladu, nie do tichej zmeny histórie.
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php
/* Prílohy a komentáre – ten istý panel ako na ostatných detailoch. */
$NOTES_ENTITY = 'DOCUMENT';
$NOTES_ID = (int)($id ?? 0);
include __DIR__ . '/../views/notes.php';
?>

<?php include __DIR__ . '/../views/footer.php'; ?>
