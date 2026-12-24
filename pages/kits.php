<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Montáž a rozobranie sád.
 *
 * Obrazovka má tri časti v poradí, v akom sa pracuje:
 *   1. čo sa montuje a koľko sa toho dá zmontovať
 *   2. zloženie vybranej sady so stavom komponentov
 *   3. história – čo sa kedy zmontovalo a za akú hodnotu
 *
 * Zloženie sady sa upravuje na karte tovaru, nie tu. Tu sa montuje.
 */
Auth::require('stock.view');
$cid = Auth::companyId();
$uid = Auth::id();
/* Montáž zakladá a realizuje výdajku aj príjemku – kto nesmie jedno
   z toho, nesmie montovať. Právo kit.edit je nad tým ako poistka. */
$canRun = Auth::can('kit.edit')
       && Auth::canDoc('VY', 'edit') && Auth::canDoc('PR', 'edit');

$kits = Kits::kitProducts($cid);
$sel  = get_int('product');
if ($sel <= 0 && $kits) {
    $sel = (int)$kits[0]['id'];
}
$wh = Context::warehouseId();   /* montuje sa na sklade z pätičky */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canRun) {
        flash('danger', 'Na montáž sád nemáte oprávnenie. Treba aj právo na príjemky a výdajky.');
        redirect(url('kits', ['product' => $sel]));
    }
    $act  = post_str('act');
    $pid  = post_int('product_id');
    $qty  = post_num('quantity');
    $loc  = post_int('location_id');
    $note = post_str('note');
    $w    = require_context_wh(url('kits', ['product' => $sel]));

    if ($act === 'assemble') {
        $r = Kits::assemble($cid, $w, $pid, $qty, $loc, $uid, $note);
    } elseif ($act === 'disassemble') {
        $r = Kits::disassemble($cid, $w, $pid, $qty, $loc, $uid, $note);
    } else {
        $r = ['ok' => false, 'message' => 'Neznáma akcia.'];
    }
    flash($r['ok'] ? 'success' : 'danger', $r['message']);
    redirect(url('kits', ['product' => $pid ?: $sel]));
}

$comps = $sel > 0 ? Kits::components($sel, $wh) : [];
$chk   = $sel > 0 ? Kits::canAssemble($cid, $wh, $sel, 1) : ['max' => 0, 'missing' => []];
$onHand = $sel > 0 ? Stock::available($cid, $wh, $sel) : 0.0;
$kitRow = $sel > 0
    ? DB::one('SELECT p.id, p.code, p.name, u.code AS unit_code
                 FROM products p LEFT JOIN units u ON u.id = p.unit_id
                WHERE p.id = :p AND p.company_id = :c', ['p' => $sel, 'c' => $cid])
    : null;
$locations = $wh > 0
    ? DB::all('SELECT id, code FROM locations WHERE warehouse_id = :w AND is_active = 1 ORDER BY code',
              ['w' => $wh])
    : [];
$ops = Kits::operations($cid, $wh, 60);

$PAGE_TITLE    = 'Montáž sád';
$PAGE_ICON     = 'boxes-packing';
$PAGE_SUBTITLE = 'z komponentov na sadu a späť';
include __DIR__ . '/../views/header.php';
?>

<?php if (!$kits): ?>
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-boxes-packing"></i> Montáž sád</div>
    <div class="hx-panel-body">
      <p>Zatiaľ nie je zadaná ani jedna sada.</p>
      <p style="font-size:12.5px;color:#6f726e">
        Sada je karta, ktorá sa skladá z iných kariet – darčekové balenie,
        zostava náradia, stroj s príslušenstvom. Zloženie sa zadáva na
        <b>karte tovaru</b> v časti <i>Zloženie sady</i>. Keď ho karta má,
        objaví sa tu a dá sa montovať aj rozoberať.
      </p>
      <a class="btn btn-primary" href="<?= url('products') ?>">
        <i class="fa-solid fa-boxes-stacked"></i> Skladové karty</a>
    </div>
  </div>
<?php else: ?>

<form method="get" action="index.php" class="hx-toolbar">
  <input type="hidden" name="p" value="kits">
  <label style="align-self:center">Sada</label>
  <select name="product" class="hx-sel form-select" style="max-width:420px"
          onchange="this.form.submit()">
    <?php foreach ($kits as $k): ?>
      <option value="<?= (int)$k['id'] ?>" <?= $sel === (int)$k['id'] ? 'selected' : '' ?>>
        <?= h((string)$k['code']) ?> – <?= h((string)$k['name']) ?>
        (<?= (int)$k['component_count'] ?> <?= h(zaznamy((int)$k['component_count'])) ?>)
      </option>
    <?php endforeach; ?>
  </select>
  <div class="sep"></div>
  <span style="align-self:center;font-size:11.5px;color:#4a5a68">
    Sklad <b><?= $wh > 0 ? h((string)DB::val('SELECT code FROM warehouses WHERE id = :w',
                                   ['w' => $wh], '—')) : 'nie je vybraný – zvoľte ho v pätičke' ?></b>
    · na sklade <b><?= fmt_qty($onHand) ?></b> sád
    · zmontovať sa dá <b><?= fmt_qty($chk['max']) ?></b>
  </span>
</form>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head">
        <i class="fa-solid fa-list"></i> Zloženie
        <?= $kitRow ? h((string)$kitRow['code']) : '' ?>
      </div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:110px">Karta</th><th>Komponent</th>
            <th class="hx-num" style="width:110px">Na sadu</th>
            <th class="hx-num" style="width:110px">Voľné</th>
            <th class="hx-num" style="width:110px">Stačí na</th>
            <th>Poznámka</th>
          </tr></thead>
          <tbody>
          <?php if (!$comps): ?>
            <tr><td colspan="6" class="hx-empty">Sada nemá zadané zloženie.</td></tr>
          <?php endif; ?>
          <?php foreach ($comps as $c):
              $per  = (float)$c['quantity'];
              $free = (float)$c['available'];
              $can  = $per > 0 ? floor($free / $per) : 0;
              $tight = $can <= 0; ?>
            <tr>
              <td><a href="<?= url('product_card', ['id' => (int)$c['component_product_id']]) ?>">
                <?= h((string)$c['component_code']) ?></a></td>
              <td><?= h((string)$c['component_name']) ?></td>
              <td class="hx-num"><?= fmt_qty($per) ?>
                <?= h((string)($c['unit_code'] ?? '')) ?></td>
              <td class="hx-num <?= $tight ? 'text-danger fw-bold' : '' ?>">
                <?= fmt_qty($free) ?></td>
              <td class="hx-num <?= $tight ? 'text-danger fw-bold' : '' ?>">
                <?= fmt_qty($can, 0) ?> sád</td>
              <td><?= h((string)$c['note']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
        Voľné množstvo je stav mínus rezervované mínus blokované – teda to,
        čo sa naozaj dá použiť. Zloženie sa upravuje na
        <a href="<?= url('product_card', ['id' => $sel]) ?>">karte sady</a>.
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <?php if ($canRun): ?>
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-screwdriver-wrench"></i> Zmontovať</div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="assemble">
        <input type="hidden" name="product_id" value="<?= (int)$sel ?>">
                <div class="hx-panel-body">
          <div class="row g-2">
            <div class="col-5">
              <label>Počet sád</label>
              <input name="quantity" class="form-control text-end" inputmode="decimal"
                     value="1" required>
              <div class="text-muted" style="font-size:11px">
                najviac <?= fmt_qty($chk['max'], 0) ?></div>
            </div>
            <div class="col-7">
              <label>Kam uložiť</label>
              <select name="location_id" class="hx-sel form-select">
                <option value="0">— navrhne systém —</option>
                <?php foreach ($locations as $l): ?>
                  <option value="<?= (int)$l['id'] ?>"><?= h((string)$l['code']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12">
              <label>Poznámka na doklady</label>
              <input name="note" class="form-control" maxlength="200"
                     placeholder="napr. objednávka 2026/412">
            </div>
          </div>
        </div>
        <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
          <button class="btn btn-success" <?= $comps && $chk['max'] > 0 ? '' : 'disabled' ?>>
            <i class="fa-solid fa-screwdriver-wrench"></i> Zmontovať</button>
        </div>
      </form>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-dolly"></i> Rozobrať</div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="disassemble">
        <input type="hidden" name="product_id" value="<?= (int)$sel ?>">
                <div class="hx-panel-body">
          <div class="row g-2">
            <div class="col-5">
              <label>Počet sád</label>
              <input name="quantity" class="form-control text-end" inputmode="decimal"
                     value="1" required>
              <div class="text-muted" style="font-size:11px">
                voľných <?= fmt_qty($onHand) ?></div>
            </div>
            <div class="col-7">
              <label>Poznámka na doklady</label>
              <input name="note" class="form-control" maxlength="200">
            </div>
          </div>
        </div>
        <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
          <button class="btn btn-warning" <?= $onHand > 0 ? '' : 'disabled' ?>>
            <i class="fa-solid fa-dolly"></i> Rozobrať na komponenty</button>
        </div>
      </form>
    </div>
    <?php endif; ?>

    <div class="hx-note">
      Montáž vždy urobí dva doklady: výdajku na komponenty a príjemku na
      sadu. Cena sa nezadáva – sada sa prijme presne za to, čo komponenty
      pri výdaji stáli, takže montážou nevznikne ani nezmizne hodnota.
      Keď príjem neprejde, výdaj sa automaticky stornuje.
    </div>
  </div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-clock-rotate-left"></i> História montáží</div>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th style="width:130px">Kedy</th><th style="width:120px">Operácia</th>
        <th style="width:110px">Karta</th><th>Sada</th>
        <th class="hx-num" style="width:90px">Počet</th>
        <th class="hx-num" style="width:110px">Hodnota</th>
        <th style="width:220px">Doklady</th><th style="width:130px">Kto</th>
      </tr></thead>
      <tbody>
      <?php if (!$ops): ?>
        <tr><td colspan="8" class="hx-empty">Zatiaľ sa nič nemontovalo.</td></tr>
      <?php endif; ?>
      <?php foreach ($ops as $o): ?>
        <tr>
          <td><?= h(fmt_datetime($o['created_at'])) ?></td>
          <td><?= (string)$o['direction'] === 'ASSEMBLE'
                  ? '<span class="hx-st st-posted">Montáž</span>'
                  : '<span class="hx-st st-confirmed">Rozobranie</span>' ?></td>
          <td><a href="<?= url('product_card', ['id' => (int)$o['product_id']]) ?>">
            <?= h((string)$o['product_code']) ?></a></td>
          <td><?= h((string)$o['product_name']) ?></td>
          <td class="hx-num"><?= fmt_qty($o['quantity']) ?></td>
          <td class="hx-num"><?= fmt_cost($o['total_value']) ?></td>
          <td>
            <?php if ($o['out_number']): ?>
              <a href="<?= url('document_view', ['id' => (int)$o['out_document_id']]) ?>"
                 title="Výdajka"><?= h((string)$o['out_number']) ?></a>
              <?= (string)$o['out_status'] === 'CANCELLED'
                  ? '<span class="text-danger" style="font-size:11px">(storno)</span>' : '' ?>
            <?php endif; ?>
            <?php if ($o['in_number']): ?>
              → <a href="<?= url('document_view', ['id' => (int)$o['in_document_id']]) ?>"
                   title="Príjemka"><?= h((string)$o['in_number']) ?></a>
              <?= (string)$o['in_status'] === 'CANCELLED'
                  ? '<span class="text-danger" style="font-size:11px">(storno)</span>' : '' ?>
            <?php endif; ?>
          </td>
          <td><?= h((string)($o['author'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php endif; ?>
<?php include __DIR__ . '/../views/footer.php'; ?>
