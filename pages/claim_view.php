<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Detail reklamácie.
 *
 * Postupnosť, ktorú obrazovka vedie, je tá istá ako v sklade:
 *   1. položky – čo presne sa reklamuje
 *   2. prevzatie – vratka od odberateľa prinesie tovar na sklad
 *   3. blokovanie – tovar čaká na posúdenie a nedá sa vydať
 *   4. vybavenie – podľa výsledku sa s tovarom naozaj niečo stane
 *
 * Tlačidlá sa ponúkajú v tomto poradí a vždy len to, čo je na rade.
 * Obsluha tak nemusí vedieť, čo má kedy stlačiť.
 */
Auth::require('claim.view');
$cid  = Auth::companyId();
$uid  = Auth::id();
$id   = get_int('id');
$canEdit = Auth::can('claim.edit');

$claim = Claims::get($id);
if (!$claim || (int)$claim['company_id'] !== $cid) {
    flash('danger', 'Reklamácia nebola nájdená.');
    redirect(url('claims'));
}
if (!Auth::canWarehouse((int)$claim['warehouse_id'])) {
    flash('danger', 'Na sklad tejto reklamácie nemáte prístup.');
    redirect(url('claims'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Na úpravu reklamácií nemáte oprávnenie.');
        redirect(url('claim_view', ['id' => $id]));
    }
    $act = post_str('act');

    if ($act === 'additem') {
        $r = Claims::addItem($id, [
            'product_id'  => post_int('product_id'),
            'location_id' => post_int('location_id'),
            'batch_no'    => post_str('batch_no'),
            'quantity'    => post_num('quantity'),
            'unit_price'  => post_num('unit_price'),
            'defect'      => post_str('defect'),
        ]);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    } elseif ($act === 'delitem') {
        $r = Claims::delItem($id, post_int('item'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    } elseif ($act === 'return') {
        $r = Claims::createReturn($id, $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        if ($r['ok']) {
            redirect(url('document_view', ['id' => (int)$r['doc_id']]));
        }
    } elseif ($act === 'block') {
        $r = Claims::blockReceived($id, $uid);
        flash($r['ok'] ? 'success' : 'warning', $r['message']);
    } elseif ($act === 'supplier') {
        $r = Claims::createSupplierReturn($id, $uid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        if ($r['ok']) {
            redirect(url('document_view', ['id' => (int)$r['doc_id']]));
        }
    } elseif ($act === 'close') {
        $r = Claims::close($id, post_str('resolution'), $uid, post_str('close_note'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    } elseif ($act === 'cancel') {
        $r = Claims::cancel($id, $uid, post_str('close_note'));
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
        if ($r['ok']) {
            redirect(url('claims'));
        }
    }
    redirect(url('claim_view', ['id' => $id]));
}

$items = Claims::items($id);
$docs  = Claims::documents($id);
$open  = !in_array((string)$claim['status'], ['CLOSED', 'CANCELLED', 'REJECTED'], true);

/* Čo je na rade – obsluha nemá hádať. */
$hasReturn   = false;
$returnPosted = false;
$hasSupplier = false;
foreach ($docs as $d) {
    if ((string)$d['doc_type'] === 'VO' && (string)$d['status'] !== 'CANCELLED') {
        $hasReturn = true;
        if ((string)$d['status'] === 'POSTED') {
            $returnPosted = true;
        }
    }
    if ((string)$d['doc_type'] === 'VD' && (string)$d['status'] !== 'CANCELLED') {
        $hasSupplier = true;
    }
}
$blocks = DB::all(
    "SELECT sb.*, l.code AS location_code, p.code AS product_code, p.name AS product_name
       FROM stock_blocks sb
       JOIN products p ON p.id = sb.product_id
       LEFT JOIN locations l ON l.id = sb.location_id
      WHERE sb.company_id = :c AND sb.reason = :r
      ORDER BY sb.id",
    ['c' => $cid, 'r' => 'Reklamácia ' . (string)$claim['number']]
);
$activeBlocks = 0;
foreach ($blocks as $b) {
    if ((string)$b['status'] === 'ACTIVE') {
        $activeBlocks++;
    }
}

$clProducts = $canEdit && $open ? DB::all(
    'SELECT id, code, name FROM products
      WHERE company_id = :c AND is_active = 1 ORDER BY code LIMIT 2000',
    ['c' => $cid]
) : [];
$clLocations = $canEdit && $open ? DB::all(
    'SELECT id, code FROM locations WHERE warehouse_id = :w AND is_active = 1 ORDER BY code',
    ['w' => (int)$claim['warehouse_id']]
) : [];

$PAGE_TITLE    = 'Reklamácia ' . (string)$claim['number'];
$PAGE_ICON     = 'rotate-left';
$PAGE_SUBTITLE = (string)$claim['reason'];
$cvA = [];
$cvKind = (string)$claim['kind'];
if ($canEdit && $open && $cvKind === 'CUSTOMER' && !$hasReturn) {
    $cvA[] = ['inbox', "Prevziať tovar\n(vratka)", '#', 'big', null, 'post' => ['act' => 'return'], 'off' => !$items];
}
if ($canEdit && $open && $returnPosted && $activeBlocks === 0) {
    $cvA[] = ['ban', "Zablokovať\ndo posúdenia", '#', 'big', null, 'post' => ['act' => 'block']];
}
if ($canEdit && $open && $cvKind === 'SUPPLIER' && !$hasSupplier) {
    $cvA[] = ['rotate-right', "Poslať\ndodávateľovi", '#', 'big', null, 'post' => ['act' => 'supplier'], 'off' => !$items];
}
if ($canEdit && $open) {
    $cvA[] = ['flag-checkered', 'Vybaviť', '#', 'big', null, 'toggle' => 'clClose'];
    $cvA[] = ['xmark', 'Zrušiť reklamáciu', '#', 'small', null, 'post' => ['act' => 'cancel'], 'danger' => true,
              'confirm' => 'Zrušiť reklamáciu? Blokovaný tovar sa uvoľní.'];
}
$cvA[] = ['arrow-left', 'Späť na zoznam', url('claims'), 'small', null];
$RIBBON['actions'] = [['Reklamácia', $cvA]];
include __DIR__ . '/../views/header.php';
?>

<?php if ($canEdit && $open): ?>
<div id="clClose" class="hx-panel" hidden>
  <div class="hx-panel-head"><i class="fa-solid fa-flag-checkered"></i> Vybavenie reklamácie</div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="close">
    <div class="hx-panel-body">
      <div class="row g-2">
        <div class="col-md-4">
          <label>Ako sa vybavila</label>
          <select name="resolution" class="form-select" required>
            <?php foreach (Claims::resolutions() as $k => $n): if ($k === '') { continue; } ?>
              <option value="<?= h($k) ?>"><?= h($n) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-8">
          <label>Poznámka k vybaveniu</label>
          <input name="close_note" class="form-control" maxlength="500"
                 placeholder="napr. dodávateľ uznal, dobropis 2026/58">
        </div>
      </div>
      <div class="hx-note" style="margin-top:8px">
        Výsledok nie je len poznámka – podľa neho sa s tovarom naozaj niečo stane:
        <b>Vrátené do zásoby</b> uvoľní blokovanie,
        <b>Odpísané</b> pripraví výdajku na odpis,
        <b>Poslané dodávateľovi</b> založí vratku dodávateľovi,
        <b>Vrátené odberateľovi</b> uvoľní tovar, aby sa dal vydať.
        Dobropis, oprava a výmena so zásobou nehýbu.
      </div>
    </div>
    <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
      <button class="btn btn-primary"><i class="fa-solid fa-check"></i> Vybaviť</button>
      <button type="button" class="btn btn-secondary" data-toggle-box="clClose">Zavrieť</button>
    </div>
  </form>
</div>
<?php endif; ?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-list"></i> Reklamované položky</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:110px">Karta</th><th>Názov</th>
            <th style="width:100px">Lokácia</th><th style="width:90px">Šarža</th>
            <th class="hx-num" style="width:90px">Množstvo</th>
            <th class="hx-num" style="width:90px">Cena</th>
            <th>Závada</th>
            <?php if ($canEdit && $open): ?><th style="width:40px"></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="8" class="hx-empty">
              Reklamácia nemá žiadne položky. Pridajte, čo sa presne reklamuje.
            </td></tr>
          <?php endif; ?>
          <?php foreach ($items as $it): ?>
            <tr>
              <td><a href="<?= url('product_card', ['id' => (int)$it['product_id']]) ?>">
                <?= h((string)$it['product_code']) ?></a></td>
              <td><?= h((string)$it['product_name']) ?></td>
              <td><?= h((string)($it['location_code'] ?? '—')) ?></td>
              <td><?= h((string)$it['batch_no']) ?: '—' ?></td>
              <td class="hx-num"><?= fmt_qty($it['quantity']) ?>
                <?= h((string)($it['unit_code'] ?? '')) ?></td>
              <td class="hx-num"><?= fmt_money($it['unit_price'], 2) ?></td>
              <td><?= h((string)$it['defect']) ?></td>
              <?php if ($canEdit && $open): ?>
                <td>
                  <form method="post" onsubmit="return confirm('Zmazať položku?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="delitem">
                    <input type="hidden" name="item" value="<?= (int)$it['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger" title="Zmazať">
                      <i class="fa-solid fa-trash"></i></button>
                  </form>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <?php if ($items): ?>
          <tfoot><tr>
            <th colspan="4">Spolu</th>
            <th class="hx-num"><?= fmt_qty($claim['total_quantity']) ?></th>
            <th class="hx-num"><?= fmt_money($claim['total_value']) ?></th>
            <th colspan="<?= $canEdit && $open ? 2 : 1 ?>"></th>
          </tr></tfoot>
          <?php endif; ?>
        </table>
      </div>

      <?php if ($canEdit && $open): ?>
      <form method="post" class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="additem">
        <div class="row g-2">
          <div class="col-md-5">
            <label>Tovar</label>
            <select name="product_id" class="hx-sel form-select" required>
              <option value="">— vyberte —</option>
              <?php foreach ($clProducts as $p): ?>
                <option value="<?= (int)$p['id'] ?>">
                  <?= h((string)$p['code']) ?> – <?= h((string)$p['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3">
            <label>Lokácia</label>
            <select name="location_id" class="hx-sel form-select">
              <option value="0">— doplní sa pri prevzatí —</option>
              <?php foreach ($clLocations as $l): ?>
                <option value="<?= (int)$l['id'] ?>"><?= h((string)$l['code']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <label>Šarža</label>
            <input name="batch_no" class="form-control" maxlength="50">
          </div>
          <div class="col-md-1">
            <label>Počet</label>
            <input name="quantity" class="form-control text-end" inputmode="decimal" required>
          </div>
          <div class="col-md-1">
            <label>Cena</label>
            <input name="unit_price" class="form-control text-end" inputmode="decimal">
          </div>
          <div class="col-md-10">
            <label>Závada</label>
            <input name="defect" class="form-control" maxlength="200"
                   placeholder="napr. prasknutý kryt, nefunkčné tlačidlo">
          </div>
          <div class="col-md-2 d-flex align-items-end">
            <button class="btn btn-success w-100"><i class="fa-solid fa-plus"></i> Pridať</button>
          </div>
        </div>
      </form>
      <?php endif; ?>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Reklamácia</div>
      <div class="hx-panel-body">
        <table class="hx-kv">
          <tr><td class="text-muted">Číslo</td>
              <td><strong><?= h((string)$claim['number']) ?></strong></td></tr>
          <tr><td class="text-muted">Stav</td>
              <td><span class="hx-st <?= h(Claims::statusBadge((string)$claim['status'])) ?>">
                <?= h(Claims::statusName((string)$claim['status'])) ?></span></td></tr>
          <tr><td class="text-muted">Druh</td>
              <td><?= h(Claims::kinds()[(string)$claim['kind']] ?? '') ?></td></tr>
          <tr><td class="text-muted">Partner</td>
              <td><?= h((string)($claim['partner_name'] ?? '—')) ?></td></tr>
          <tr><td class="text-muted">Sklad</td>
              <td><?= h((string)($claim['warehouse_code'] ?? '')) ?>
                  <?= h((string)($claim['warehouse_name'] ?? '')) ?></td></tr>
          <tr><td class="text-muted">Dátum</td>
              <td><?= h(fmt_date($claim['claim_date'])) ?></td></tr>
          <?php if ((string)$claim['ext_number'] !== ''): ?>
            <tr><td class="text-muted">Číslo u partnera</td>
                <td><?= h((string)$claim['ext_number']) ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Čo sa vytýka</td>
              <td><?= h((string)$claim['reason']) ?></td></tr>
          <?php if ((string)$claim['note'] !== ''): ?>
            <tr><td class="text-muted">Poznámka</td>
                <td><?= nl2br(h((string)$claim['note'])) ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Zadal</td>
              <td><?= h((string)($claim['author'] ?? '')) ?>
                  <?= h(fmt_datetime($claim['created_at'])) ?></td></tr>
          <?php if ((string)$claim['resolution'] !== ''): ?>
            <tr><td class="text-muted">Vybavenie</td>
                <td><strong><?= h(Claims::resolutions()[(string)$claim['resolution']] ?? '') ?></strong>
                  <?php if ((string)$claim['close_note'] !== ''): ?>
                    <div class="text-muted" style="font-size:11.5px">
                      <?= h((string)$claim['close_note']) ?></div>
                  <?php endif; ?>
                  <?php if ($claim['closed_at']): ?>
                    <div class="text-muted" style="font-size:11px">
                      <?= h((string)($claim['closer'] ?? '')) ?>
                      <?= h(fmt_datetime($claim['closed_at'])) ?></div>
                  <?php endif; ?>
                </td></tr>
          <?php endif; ?>
        </table>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-file-lines"></i> Doklady k reklamácii</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:120px">Typ</th><th>Číslo</th>
            <th style="width:100px">Dátum</th><th style="width:110px">Stav</th>
            <th class="hx-num" style="width:90px">Hodnota</th>
          </tr></thead>
          <tbody>
          <?php if (!$docs): ?>
            <tr><td colspan="5" class="hx-empty">Zatiaľ žiadne doklady.</td></tr>
          <?php endif; ?>
          <?php foreach ($docs as $d): ?>
            <tr>
              <td><i class="fa-solid fa-<?= h(doc_type_icon((string)$d['doc_type'])) ?>"></i>
                  <?= h(doc_type_name((string)$d['doc_type'])) ?></td>
              <td><a href="<?= url('document_view', ['id' => (int)$d['id']]) ?>">
                <?= h((string)$d['number']) ?></a></td>
              <td><?= h(fmt_date($d['doc_date'])) ?></td>
              <td><span class="hx-st st-<?= h(mb_strtolower((string)$d['status'])) ?>">
                <?= h(status_name((string)$d['status'])) ?></span></td>
              <td class="hx-num"><?= fmt_money($d['total_value']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($blocks): ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-ban"></i> Blokovaný tovar</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th>Karta</th><th style="width:100px">Lokácia</th>
            <th class="hx-num" style="width:90px">Množstvo</th><th style="width:110px">Stav</th>
          </tr></thead>
          <tbody>
          <?php foreach ($blocks as $b): ?>
            <tr>
              <td><?= h((string)$b['product_code']) ?>
                <div class="text-muted" style="font-size:11px">
                  <?= h(mb_strimwidth((string)$b['product_name'], 0, 34, '…')) ?></div></td>
              <td><?= h((string)($b['location_code'] ?? '—')) ?></td>
              <td class="hx-num"><?= fmt_qty($b['quantity']) ?></td>
              <td><span class="hx-st <?= h(Blocking::statusBadge((string)$b['status'])) ?>">
                <?= h(Blocking::statusName((string)$b['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
        Kým je tovar blokovaný, nedostane sa do výdaja ani vychystávania.
        Vybavením reklamácie sa blokovanie uvoľní alebo tovar odíde dokladom.
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
