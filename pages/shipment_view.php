<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Detail zásielky – balenie a odoslanie.
 *
 * Postupnosť, ktorú obrazovka vedie, je postupnosť práce v expedícii:
 *   1. pridať výdajky, ktoré idú spolu
 *   2. vytlačiť baliaci list a zabaliť
 *   3. zadať počet balíkov a hmotnosť
 *   4. odoslať a doplniť číslo od prepravcu
 *
 * Tlačidlá sa ponúkajú v tomto poradí a vždy len to, čo je na rade.
 */
Auth::require('shipment.view');
$cid     = Auth::companyId();
$uid     = Auth::id();
$id      = get_int('id');
$canEdit = Auth::can('shipment.edit');

$ship = Shipments::get($id);
if (!$ship || (int)$ship['company_id'] !== $cid) {
    flash('danger', 'Zásielka nebola nájdená.');
    redirect(url('shipments'));
}
if (!Auth::canWarehouse((int)$ship['warehouse_id'])) {
    flash('danger', 'Na sklad tejto zásielky nemáte prístup.');
    redirect(url('shipments'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Na expedíciu nemáte oprávnenie.');
        redirect(url('shipment_view', ['id' => $id]));
    }
    $act = post_str('act');

    if ($act === 'adddoc') {
        $r = Shipments::addDocument($id, post_int('document'), $cid);
    } elseif ($act === 'deldoc') {
        $r = Shipments::removeDocument($id, post_int('document'), $cid);
    } elseif ($act === 'pack') {
        $r = Shipments::pack($id, post_int('packages'), post_num('weight'), $uid, post_str('note'));
    } elseif ($act === 'ship') {
        $r = Shipments::ship($id, post_str('tracking'), $uid, post_str('ship_date'));
    } elseif ($act === 'tracking') {
        $r = Shipments::setTracking($id, post_str('tracking'), $uid);
    } elseif ($act === 'carrier') {
        $carId = post_int('carrier_id');
        if ($carId > 0 && !(int)DB::val('SELECT COUNT(*) FROM carriers WHERE id = :k AND company_id = :c',
                                        ['k' => $carId, 'c' => $cid], 0)) {
            $r = ['ok' => false, 'message' => 'Vyberte prepravcu zo zoznamu.'];
        } else {
            DB::q('UPDATE shipments SET carrier_id = :c WHERE id = :i',
                  ['c' => $carId ?: null, 'i' => $id]);
            $r = ['ok' => true, 'message' => 'Prepravca uložený.'];
        }
    } elseif ($act === 'cancel') {
        $r = Shipments::cancel($id, $uid, post_str('note'));
        if ($r['ok']) {
            flash('success', $r['message']);
            redirect(url('shipments'));
        }
    } else {
        $r = ['ok' => false, 'message' => 'Neznáma akcia.'];
    }
    flash($r['ok'] ? 'success' : 'danger', $r['message']);
    redirect(url('shipment_view', ['id' => $id]));
}

$docs  = Shipments::documents($id);
$items = Shipments::items($id);
$st    = (string)$ship['status'];
$open  = $st !== 'SHIPPED' && $st !== 'CANCELLED';
$cands = $canEdit && $open
    ? Shipments::candidates($cid, (int)$ship['warehouse_id'], (int)$ship['partner_id'])
    : [];
$carriers = DB::all('SELECT id, code, name FROM carriers
                      WHERE company_id = :c AND is_active = 1 ORDER BY name',
                    ['c' => $cid]);
$trk = Shipments::trackingUrl($ship);

/* Výdajky, ktoré ešte nie sú zrealizované – zásielka s nimi nemôže odísť. */
$notPosted = [];
foreach ($docs as $d) {
    if ((string)$d['status'] !== 'POSTED') {
        $notPosted[] = (string)$d['number'];
    }
}

$PAGE_TITLE    = 'Zásielka ' . (string)$ship['number'];
$PAGE_ICON     = 'truck';
$PAGE_SUBTITLE = (string)($ship['partner_name'] ?? '');
$svA = [];
if ($canEdit && $open && $st === 'NEW') {
    $svA[] = ['box', 'Zabalené', '#', 'big', null, 'toggle' => 'shPack', 'off' => !$docs];
}
if ($canEdit && $open && $st === 'PACKED') {
    $svA[] = ['truck-fast', 'Odoslať', '#', 'big', null, 'toggle' => 'shShip'];
    $svA[] = ['box', 'Opraviť balenie', '#', 'small', null, 'toggle' => 'shPack'];
}
if ($canEdit && $st === 'SHIPPED') {
    $svA[] = ['barcode', "Doplniť číslo\nzásielky", '#', 'big', null, 'toggle' => 'shTrack'];
}
if ($canEdit && $open) {
    $svA[] = ['xmark', 'Zrušiť zásielku', '#', 'small', null, 'post' => ['act' => 'cancel'], 'danger' => true,
              'confirm' => 'Zrušiť zásielku? Doklady v nej zostanú a dajú sa dať do inej.'];
}
$svA[] = ['arrow-left', 'Späť na zoznam', url('shipments'), 'small', null];
$RIBBON['actions'] = [['Zásielka', $svA]];
include __DIR__ . '/../views/header.php';
?>

<?php if ($notPosted && $open): ?>
  <div class="alert alert-warning" style="font-size:12.5px">
    <i class="fa-solid fa-triangle-exclamation"></i>
    Zásielka obsahuje nezrealizované výdajky: <b><?= h(implode(', ', $notPosted)) ?></b>.
    Odoslať sa dá až po ich realizácii – inak by tovar odišiel a v systéme
    by stále bol na sklade.
  </div>
<?php endif; ?>

<?php if ($canEdit && $open): ?>
<div id="shPack" class="hx-panel" hidden>
  <div class="hx-panel-head"><i class="fa-solid fa-box"></i> Balenie</div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="act" value="pack">
    <div class="hx-panel-body">
      <div class="row g-2">
        <div class="col-md-3">
          <label>Počet balíkov</label>
          <input name="packages" class="form-control text-end" inputmode="numeric"
                 value="<?= (int)$ship['package_count'] ?: 1 ?>" required>
        </div>
        <div class="col-md-3">
          <label>Hmotnosť (kg)</label>
          <input name="weight" class="form-control text-end" inputmode="decimal"
                 value="<?= h((string)((float)$ship['weight_kg'] > 0
                        ? $ship['weight_kg'] : $ship['calc_weight_kg'])) ?>">
          <div class="text-muted" style="font-size:11px">
            z kariet <?= fmt_qty($ship['calc_weight_kg']) ?> kg</div>
        </div>
        <div class="col-md-6">
          <label>Poznámka pre prepravcu</label>
          <input name="note" class="form-control" maxlength="300"
                 value="<?= h((string)$ship['note']) ?>">
        </div>
      </div>
    </div>
    <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
      <button class="btn btn-success"><i class="fa-solid fa-check"></i> Uložiť balenie</button>
      <button type="button" class="btn btn-secondary" data-toggle-box="shPack">Zavrieť</button>
    </div>
  </form>
</div>

<div id="shShip" class="hx-panel" hidden>
  <div class="hx-panel-head"><i class="fa-solid fa-truck-fast"></i> Odoslanie</div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="act" value="ship">
    <div class="hx-panel-body">
      <div class="row g-2">
        <div class="col-md-4">
          <label>Číslo zásielky od prepravcu</label>
          <input name="tracking" class="form-control" maxlength="60"
                 value="<?= h((string)$ship['tracking_no']) ?>"
                 placeholder="nepovinné – dá sa doplniť neskôr">
        </div>
        <div class="col-md-3">
          <label>Dátum odvozu</label>
          <input type="date" name="ship_date" class="form-control"
                 value="<?= h((string)($ship['ship_date'] ?? date('Y-m-d'))) ?>">
        </div>
      </div>
      <div class="text-muted" style="font-size:11.5px;margin-top:6px">
        Číslo od prepravcu príde niekedy až na druhý deň – zásielku sa dá
        odoslať aj bez neho a číslo doplniť potom.
      </div>
    </div>
    <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
      <button class="btn btn-success"><i class="fa-solid fa-truck-fast"></i> Odoslať</button>
      <button type="button" class="btn btn-secondary" data-toggle-box="shShip">Zavrieť</button>
    </div>
  </form>
</div>
<?php endif; ?>

<?php if ($canEdit && $st === 'SHIPPED'): ?>
<div id="shTrack" class="hx-panel" hidden>
  <div class="hx-panel-head"><i class="fa-solid fa-barcode"></i> Číslo zásielky</div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="act" value="tracking">
    <div class="hx-panel-body">
      <label>Číslo od prepravcu</label>
      <input name="tracking" class="form-control" maxlength="60" style="max-width:320px"
             value="<?= h((string)$ship['tracking_no']) ?>" autofocus>
    </div>
    <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
      <button class="btn btn-primary"><i class="fa-solid fa-check"></i> Uložiť</button>
      <button type="button" class="btn btn-secondary" data-toggle-box="shTrack">Zavrieť</button>
    </div>
  </form>
</div>
<?php endif; ?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-file-lines"></i> Výdajky v zásielke</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:130px">Doklad</th><th style="width:100px">Dátum</th>
            <th style="width:110px">Stav</th>
            <th class="hx-num" style="width:100px">Množstvo</th>
            <th class="hx-num" style="width:110px">Hodnota</th>
            <th>Referencia</th>
            <?php if ($canEdit && $st !== 'SHIPPED'): ?><th style="width:40px"></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php if (!$docs): ?>
            <tr><td colspan="7" class="hx-empty">
              Zásielka je prázdna. Pridajte výdajky zo zoznamu nižšie.
            </td></tr>
          <?php endif; ?>
          <?php foreach ($docs as $d): ?>
            <tr>
              <td><a href="<?= url('document_view', ['id' => (int)$d['id']]) ?>">
                <?= h((string)$d['number']) ?></a></td>
              <td><?= h(fmt_date($d['doc_date'])) ?></td>
              <td><span class="hx-st st-<?= h(mb_strtolower((string)$d['status'])) ?>">
                <?= h(status_name((string)$d['status'])) ?></span></td>
              <td class="hx-num"><?= fmt_qty($d['total_quantity']) ?></td>
              <td class="hx-num"><?= fmt_money($d['total_value']) ?></td>
              <td><?= h((string)($d['reference'] ?? '')) ?></td>
              <?php if ($canEdit && $st !== 'SHIPPED'): ?>
                <td>
                  <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="deldoc">
                    <input type="hidden" name="document" value="<?= (int)$d['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať">
                      <i class="fa-solid fa-xmark"></i></button>
                  </form>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($canEdit && $open): ?>
        <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
          <div style="font-size:12px;font-weight:600;margin-bottom:4px">
            Výdajky tohto odberateľa, ktoré ešte v žiadnej zásielke nie sú
          </div>
          <?php if (!$cands): ?>
            <div class="text-muted" style="font-size:12px">
              Žiadne. Výdajka musí byť potvrdená alebo realizovaná, z toho
              istého skladu a toho istého odberateľa.
            </div>
          <?php else: ?>
            <table class="hx-grid">
              <thead><tr>
                <th style="width:130px">Doklad</th><th style="width:100px">Dátum</th>
                <th style="width:110px">Stav</th>
                <th class="hx-num" style="width:100px">Množstvo</th>
                <th style="width:60px"></th>
              </tr></thead>
              <tbody>
              <?php foreach (array_slice($cands, 0, 25) as $c): ?>
                <tr>
                  <td><a href="<?= url('document_view', ['id' => (int)$c['id']]) ?>">
                    <?= h((string)$c['number']) ?></a></td>
                  <td><?= h(fmt_date($c['doc_date'])) ?></td>
                  <td><span class="hx-st st-<?= h(mb_strtolower((string)$c['status'])) ?>">
                    <?= h(status_name((string)$c['status'])) ?></span></td>
                  <td class="hx-num"><?= fmt_qty($c['total_quantity']) ?></td>
                  <td>
                    <form method="post">
                      <?= csrf_field() ?>
                      <input type="hidden" name="act" value="adddoc">
                      <input type="hidden" name="document" value="<?= (int)$c['id'] ?>">
                      <button class="btn btn-sm btn-success py-0 px-1" title="Pridať">
                        <i class="fa-solid fa-plus"></i></button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-boxes-stacked"></i> Obsah zásielky</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:120px">Karta</th><th>Tovar</th>
            <th style="width:140px">Šarže</th>
            <th class="hx-num" style="width:110px">Množstvo</th>
            <th class="hx-num" style="width:100px">Hmotnosť</th>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="5" class="hx-empty">Zásielka neobsahuje žiadne položky.</td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><?= h((string)$it['product_code']) ?></td>
              <td><?= h((string)$it['product_name']) ?></td>
              <td><?= h((string)($it['batches'] ?? '')) ?: '—' ?></td>
              <td class="hx-num"><?= fmt_qty($it['quantity']) ?>
                <?= h((string)($it['unit_code'] ?? '')) ?></td>
              <td class="hx-num"><?= (float)$it['weight_kg'] > 0
                    ? fmt_qty((float)$it['quantity'] * (float)$it['weight_kg']) . ' kg'
                    : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
        Obsah je zoskupený po kartách zo všetkých výdajok zásielky – balič
        skladá krabice, nie doklady.
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Zásielka</div>
      <div class="hx-panel-body">
        <table class="hx-kv">
          <tr><td class="text-muted">Číslo</td>
              <td><strong><?= h((string)$ship['number']) ?></strong></td></tr>
          <tr><td class="text-muted">Stav</td>
              <td><span class="hx-st <?= h(Shipments::statusBadge($st)) ?>">
                <?= h(Shipments::statusName($st)) ?></span></td></tr>
          <tr><td class="text-muted">Odberateľ</td>
              <td><?= h((string)($ship['partner_name'] ?? '—')) ?></td></tr>
          <tr><td class="text-muted">Adresa</td>
              <td><?= h((string)($ship['partner_street'] ?? '')) ?><br>
                  <?= h((string)($ship['partner_zip'] ?? '')) ?>
                  <?= h((string)($ship['partner_city'] ?? '')) ?><br>
                  <?= h((string)($ship['partner_country'] ?? '')) ?></td></tr>
          <?php if ((string)($ship['partner_contact'] ?? '') !== ''
                 || (string)($ship['partner_phone'] ?? '') !== ''): ?>
            <tr><td class="text-muted">Kontakt</td>
                <td><?= h((string)($ship['partner_contact'] ?? '')) ?>
                    <?= (string)($ship['partner_phone'] ?? '') !== ''
                        ? '· ' . h((string)$ship['partner_phone']) : '' ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Sklad</td>
              <td><?= h((string)($ship['warehouse_code'] ?? '')) ?>
                  <?= h((string)($ship['warehouse_name'] ?? '')) ?></td></tr>
          <tr><td class="text-muted">Balíkov</td>
              <td><?= (int)$ship['package_count'] ?: '—' ?></td></tr>
          <tr><td class="text-muted">Hmotnosť</td>
              <td><?= (float)$ship['weight_kg'] > 0
                    ? fmt_qty($ship['weight_kg']) . ' kg'
                    : '<span class="text-muted">z kariet '
                      . fmt_qty($ship['calc_weight_kg']) . ' kg</span>' ?></td></tr>
          <tr><td class="text-muted">Dátum odvozu</td>
              <td><?= $ship['ship_date'] ? h(fmt_date($ship['ship_date'])) : '—' ?></td></tr>
          <tr><td class="text-muted">Číslo zásielky</td>
              <td><?php if ($trk !== ''): ?>
                    <a href="<?= h($trk) ?>" target="_blank" rel="noopener">
                      <?= h((string)$ship['tracking_no']) ?></a>
                  <?php else: ?>
                    <?= h((string)$ship['tracking_no']) ?: '—' ?>
                  <?php endif; ?></td></tr>
          <?php if ((string)$ship['note'] !== ''): ?>
            <tr><td class="text-muted">Poznámka</td>
                <td><?= nl2br(h((string)$ship['note'])) ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Založil</td>
              <td><?= h((string)($ship['author'] ?? '')) ?>
                  <?= h(fmt_datetime($ship['created_at'])) ?></td></tr>
          <?php if ($ship['packed_at']): ?>
            <tr><td class="text-muted">Zabalené</td>
                <td><?= h(fmt_datetime($ship['packed_at'])) ?></td></tr>
          <?php endif; ?>
          <?php if ($ship['shipped_at']): ?>
            <tr><td class="text-muted">Odoslané</td>
                <td><?= h(fmt_datetime($ship['shipped_at'])) ?></td></tr>
          <?php endif; ?>
        </table>
      </div>

      <?php if ($canEdit && $open): ?>
      <form method="post" class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <?= csrf_field() ?><input type="hidden" name="act" value="carrier">
        <label>Prepravca</label>
        <div class="d-flex gap-2">
          <select name="carrier_id" class="hx-sel form-select">
            <option value="0">— nezadaný —</option>
            <?php foreach ($carriers as $c): ?>
              <option value="<?= (int)$c['id'] ?>"
                      <?= (int)($ship['carrier_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>>
                <?= h((string)$c['name']) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-outline-primary">Uložiť</button>
        </div>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
