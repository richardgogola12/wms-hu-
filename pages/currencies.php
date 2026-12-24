<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Meny a kurzový lístok.
 *
 * Číselník si napĺňa používateľ sám – nič tu nie je napevno. Domáca
 * mena je práve jedna a nemá kurz (je vždy 1); ostatné majú lístok
 * s platnosťou odo dňa, takže doklad spred roka sa prepočíta kurzom,
 * ktorý vtedy platil.
 */
Auth::require('currency.view');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('currency.edit');
    $act = post_str('act');
    $id  = post_int('id');

    /* ---------------- mena ---------------- */
    if ($act === 'save') {
        $code = strtoupper(trim(post_str('code')));
        $name = post_str('name');
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            flash('danger', 'Kód meny má tri písmená, napríklad EUR alebo CZK.');
        } elseif ($name === '') {
            flash('danger', 'Názov meny je povinný.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM currencies WHERE company_id = :c AND code = :k AND id <> :i',
                               ['c' => $cid, 'k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Mena ' . $code . ' už v číselníku je.');
        } else {
            $data = [
                'code'       => $code,
                'name'       => $name,
                'symbol'     => post_str('symbol'),
                'decimals'   => max(0, min(4, post_int('decimals'))),
                'unit'       => max(0.0001, (float)post_str('unit')),
                'is_active'  => post_int('is_active') ? 1 : 0,
                'sort_order' => post_int('sort_order'),
            ];
            if ($id > 0) {
                DB::update('currencies', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
                Audit::log('CURRENCY', $id, 'UPDATE', 'Úprava meny ' . $code);
                flash('success', 'Mena ' . $code . ' bola uložená.');
            } else {
                $id = DB::insert('currencies', $data + ['company_id' => $cid, 'is_home' => 0]);
                Audit::log('CURRENCY', $id, 'CREATE', 'Pridanie meny ' . $code);
                flash('success', 'Mena ' . $code . ' bola pridaná. Doplňte jej kurz.');
            }
            Money::forget();
        }
        redirect(url('currencies'));
    }

    /* ---------------- domáca mena ---------------- */
    if ($act === 'home') {
        $cur = Money::get($id);
        if (!$cur) {
            flash('danger', 'Taká mena v číselníku nie je.');
            redirect(url('currencies'));
        }
        /* Zmena domácej meny prepočítava celý sklad – to sa nedá urobiť
           potichu z jedného kliknutia. Dovolíme to len dokiaľ v sklade
           nič nie je, inak by sedeli ceny na starú menu a súčty na novú. */
        $moves = (int)DB::val('SELECT COUNT(*) FROM stock_movements WHERE company_id = :c', ['c' => $cid]);
        if ($moves > 0 && (int)$cur['is_home'] !== 1) {
            flash('warning', 'Domácu menu sa už zmeniť nedá – v sklade je ' . $moves
                . ' pohybov ocenených v ' . h(Money::homeCode())
                . '. Zmena by rozhodila ocenenie zásob aj všetky doklady.');
            redirect(url('currencies'));
        }
        Money::setHome($id);
        Audit::log('CURRENCY', $id, 'UPDATE', 'Domáca mena ' . $cur['code']);
        flash('success', 'Domácou menou je ' . h((string)$cur['code']) . '.');
        redirect(url('currencies'));
    }

    if ($act === 'delete') {
        $cur = Money::get($id);
        if ($cur && (int)$cur['is_home'] === 1) {
            flash('warning', 'Domáca mena sa zmazať nedá.');
        } else {
            $used = (int)DB::val('SELECT COUNT(*) FROM documents WHERE currency_id = :i', ['i' => $id])
                  + (int)DB::val('SELECT COUNT(*) FROM orders    WHERE currency_id = :i', ['i' => $id]);
            if ($used > 0) {
                flash('warning', 'Mena je použitá na ' . $used . ' dokladoch – namiesto mazania ju zneaktívnite.');
            } else {
                DB::q('DELETE FROM currencies WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
                Audit::log('CURRENCY', $id, 'DELETE', 'Zmazanie meny');
                flash('success', 'Mena bola zmazaná.');
                Money::forget();
            }
        }
        redirect(url('currencies'));
    }

    /* ---------------- kurz ---------------- */
    if ($act === 'rate') {
        $curId = post_int('currency_id');
        $from  = post_str('valid_from') ?: date('Y-m-d');
        $rate  = (float)str_replace(',', '.', post_str('rate'));
        if ($curId <= 0 || $rate <= 0) {
            flash('danger', 'Zadajte menu a kurz väčší ako nula.');
        } else {
            Money::setRate($curId, $from, $rate, post_str('note'));
            $c = Money::get($curId);
            Audit::log('CURRENCY', $curId, 'UPDATE',
                       'Kurz ' . ($c['code'] ?? '') . ' od ' . $from . ': ' . $rate);
            flash('success', 'Kurz bol uložený.');
        }
        redirect(url('currencies', ['cur' => $curId]));
    }

    if ($act === 'delrate') {
        DB::q('DELETE FROM exchange_rates WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        flash('success', 'Kurz bol zmazaný.');
        redirect(url('currencies', ['cur' => post_int('currency_id')]));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM currencies WHERE id = :i AND company_id = :c',
                            ['i' => $editId, 'c' => $cid]) : null;

$rows = DB::all(
    'SELECT c.*,
            (SELECT r.rate FROM exchange_rates r
              WHERE r.currency_id = c.id AND r.valid_from <= CURDATE()
              ORDER BY r.valid_from DESC LIMIT 1) AS cur_rate,
            (SELECT r.valid_from FROM exchange_rates r
              WHERE r.currency_id = c.id AND r.valid_from <= CURDATE()
              ORDER BY r.valid_from DESC LIMIT 1) AS cur_rate_from,
            (SELECT COUNT(*) FROM exchange_rates r WHERE r.currency_id = c.id) AS rate_count
       FROM currencies c
      WHERE c.company_id = :c
      ORDER BY c.is_home DESC, c.sort_order, c.code',
    ['c' => $cid]
);

/* kurzový lístok vybranej meny */
$showCur = get_int('cur');
$rates   = [];
$showRow = null;
if ($showCur) {
    $showRow = Money::get($showCur);
    $rates   = DB::all(
        'SELECT r.*, u.full_name AS created_name
           FROM exchange_rates r
           LEFT JOIN users u ON u.id = r.created_by
          WHERE r.currency_id = :i AND r.company_id = :c
          ORDER BY r.valid_from DESC LIMIT 200',
        ['i' => $showCur, 'c' => $cid]
    );
}

$home = Money::home();

$PAGE_TITLE    = 'Meny a kurzy';
$PAGE_SUBTITLE = 'číselník, ktorý si napĺňate sami';
$PAGE_ICON     = 'coins';
$RIBBON        = ['new' => Auth::can('currency.edit') ? url('currencies', ['edit' => -1]) : null];
include __DIR__ . '/../views/header.php';
?>

<?php if (!$home): ?>
  <div class="alert alert-warning hx-alert">
    <strong>Nie je nastavená domáca mena.</strong> Doklady sa bez nej nedajú oceniť –
    pridajte menu a označte ju ako domácu.
  </div>
<?php endif; ?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:70px">Kód</th>
          <th>Názov</th>
          <th style="width:60px">Symbol</th>
          <th style="width:70px" class="hx-num">Des. m.</th>
          <th style="width:70px" class="hx-num">Za</th>
          <th style="width:120px" class="hx-num">Kurz dnes</th>
          <th style="width:90px">Stav</th>
          <th style="width:120px">Akcie</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="8" class="hx-empty">Zatiaľ žiadna mena. Pridajte aspoň domácu.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): $isHome = (int)$r['is_home'] === 1; ?>
          <tr>
            <td><strong><?= h($r['code']) ?></strong>
              <?php if ($isHome): ?><span class="hx-status st-posted" title="Domáca mena">domáca</span><?php endif; ?></td>
            <td><?= h($r['name']) ?></td>
            <td><?= h((string)$r['symbol']) ?></td>
            <td class="hx-num"><?= (int)$r['decimals'] ?></td>
            <td class="hx-num"><?= h(number_format((float)$r["unit"], 0, ",", " ")) ?></td>
            <td class="hx-num">
              <?php if ($isHome): ?>
                <span class="text-muted">1,000000</span>
              <?php elseif ($r['cur_rate'] !== null): ?>
                <?= h(number_format((float)$r["cur_rate"], 6, ",", " ")) ?>
                <small class="text-muted d-block">od <?= h(date('d.m.Y', strtotime((string)$r['cur_rate_from']))) ?></small>
              <?php else: ?>
                <span class="hx-status st-cancelled" title="Bez kurzu sa doklad v tejto mene neocení">chýba</span>
              <?php endif; ?>
            </td>
            <td><?= (int)$r['is_active']
                  ? '<span class="hx-status st-posted">Aktívna</span>'
                  : '<span class="hx-status st-cancelled">Neaktívna</span>' ?></td>
            <td>
              <a class="btn btn-sm btn-outline-secondary py-0 px-1" title="Kurzový lístok (<?= (int)$r['rate_count'] ?>)"
                 href="<?= url('currencies', ['cur' => $r['id']]) ?>"><i class="fa-solid fa-chart-line"></i></a>
              <?php if (Auth::can('currency.edit')): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" title="Opraviť"
                   href="<?= url('currencies', ['edit' => $r['id']]) ?>" data-modal="Mena"><i class="fa-solid fa-pen"></i></a>
                <?php if (!$isHome): ?>
                  <button type="submit" form="homeCur<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-success py-0 px-1"
                          title="Označiť ako domácu menu"
                          data-confirm="Nastaviť <?= h($r['code']) ?> ako domácu menu?"><i class="fa-solid fa-house"></i></button>
                  <button type="submit" form="delCur<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                          title="Zmazať"
                          data-confirm="Zmazať menu <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($showRow): ?>
      <div class="hx-panel mt-2">
        <div class="hx-panel-head"><i class="fa-solid fa-chart-line"></i>
          Kurzový lístok <?= h((string)$showRow['code']) ?>
          <small class="ms-2 text-muted">kurz platí odo dňa až do ďalšieho záznamu</small></div>
        <div class="hx-panel-body p-0">
          <table class="hx-grid">
            <thead><tr>
              <th style="width:120px">Platí od</th>
              <th style="width:140px" class="hx-num">Kurz</th>
              <th>Poznámka</th>
              <th style="width:150px">Zadal</th>
              <th style="width:60px"></th>
            </tr></thead>
            <tbody>
            <?php if (!$rates): ?>
              <tr><td colspan="5" class="hx-empty">Pre túto menu zatiaľ nie je zadaný kurz.</td></tr>
            <?php endif; ?>
            <?php foreach ($rates as $rt): ?>
              <tr>
                <td><?= h(date('d.m.Y', strtotime((string)$rt['valid_from']))) ?></td>
                <td class="hx-num"><?= h(number_format((float)$rt["rate"], 6, ",", " ")) ?></td>
                <td><?= h((string)$rt['note']) ?></td>
                <td><?= h((string)($rt['created_name'] ?? '')) ?></td>
                <td><?php if (Auth::can('currency.edit')): ?>
                  <button type="submit" form="delRate<?= (int)$rt['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                          data-confirm="Zmazať kurz z <?= h(date('d.m.Y', strtotime((string)$rt['valid_from']))) ?>?">
                    <i class="fa-solid fa-trash"></i></button>
                <?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <?php if (Auth::can('currency.edit')): ?>
  <div class="col-lg-5" data-frag>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava meny' : 'Nová mena' ?></div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-5 mb-r"><label class="hx-req">Kód (ISO)</label>
              <input name="code" class="form-control" required maxlength="3" style="text-transform:uppercase"
                     placeholder="CZK" value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
            <div class="col-7 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="60"
                     placeholder="Česká koruna" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
            <div class="col-4 mb-r"><label>Symbol</label>
              <input name="symbol" class="form-control" maxlength="6" placeholder="Kč"
                     value="<?= h((string)($edit['symbol'] ?? '')) ?>"></div>
            <div class="col-4 mb-r"><label>Desatinné miesta</label>
              <input name="decimals" type="number" min="0" max="4" class="form-control text-end"
                     value="<?= (int)($edit['decimals'] ?? 2) ?>"></div>
            <div class="col-4 mb-r"><label>Kurz je za</label>
              <input name="unit" type="number" step="0.0001" min="0.0001" class="form-control text-end"
                     value="<?= h((string)($edit['unit'] ?? 1)) ?>"></div>
            <div class="col-12">
              <p class="text-muted small mb-2">
                „Kurz je za" nastavte na 100 pri menách, ktorých kurz sa bežne
                uvádza za sto jednotiek – napríklad HUF alebo JPY. Pri ostatných
                nechajte 1.
              </p>
            </div>
            <div class="col-6 mb-r"><label>Poradie</label>
              <input name="sort_order" type="number" class="form-control text-end"
                     value="<?= (int)($edit['sort_order'] ?? 0) ?>"></div>
            <div class="col-6 mb-r d-flex align-items-end">
              <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="cua"
                       <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
                <label class="form-check-label" for="cua">Aktívna</label></div>
            </div>
          </div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('currencies') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>

    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="rate">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-plus"></i> Nový kurz</div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-6 mb-r"><label class="hx-req">Mena</label>
              <select name="currency_id" class="hx-sel form-select" required>
                <?php foreach ($rows as $r): if ((int)$r['is_home'] === 1) { continue; } ?>
                  <option value="<?= (int)$r['id'] ?>" <?= $showCur === (int)$r['id'] ? 'selected' : '' ?>>
                    <?= h($r['code']) ?> – <?= h($r['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-6 mb-r"><label class="hx-req">Platí od</label>
              <input name="valid_from" type="date" class="form-control" required value="<?= h(date('Y-m-d')) ?>"></div>
            <div class="col-6 mb-r"><label class="hx-req">Kurz</label>
              <input name="rate" class="form-control text-end" required placeholder="25,350"
                     title="Koľko <?= h(Money::homeCode()) ?> stojí uvedený počet jednotiek cudzej meny"></div>
            <div class="col-6 mb-r"><label>Poznámka</label>
              <input name="note" class="form-control" maxlength="100" placeholder="ECB"></div>
          </div>
          <button class="btn btn-sm btn-primary"><i class="fa-solid fa-check"></i> Uložiť kurz</button>
          <p class="text-muted small mb-0 mt-2">
            Kurz zadávajte ako <strong>koľko <?= h(Money::homeCode()) ?></strong> stojí
            toľko cudzej meny, koľko je v stĺpci „Za". Na jeden deň je jeden
            kurz – opakovaný zápis ten pôvodný prepíše.
          </p>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="homeCur<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="home"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
  <form method="post" id="delCur<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>
<?php foreach ($rates as $rt): ?>
  <form method="post" id="delRate<?= (int)$rt['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delrate">
    <input type="hidden" name="id" value="<?= (int)$rt['id'] ?>">
    <input type="hidden" name="currency_id" value="<?= (int)$showCur ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
