<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Cenové úrovne a cenník.
 *
 * Úroveň hovorí, ako sa k cene dospeje – pevná cena, marža z nákupnej
 * alebo zľava zo základnej. Konkrétne ceny kariet sa zadávajú na karte
 * tovaru; tu sa nastavuje predpis a dá sa spustiť hromadný prepočet.
 */
Auth::require('price.view');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('price.edit');
    $act = post_str('act');
    $id  = post_int('id');

    if ($act === 'save') {
        $code = strtoupper(trim(post_str('code')));
        $name = post_str('name');
        $kind = post_str('kind');
        if ($code === '' || $name === '') {
            flash('danger', 'Kód a názov sú povinné.');
        } elseif (!in_array($kind, ['FIXED', 'MARGIN', 'DISCOUNT'], true)) {
            flash('danger', 'Neznámy druh cenotvorby.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM price_levels WHERE company_id = :c AND code = :k AND id <> :i',
                               ['c' => $cid, 'k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Cenová úroveň s kódom ' . h($code) . ' už existuje.');
        } else {
            $data = [
                'code'        => $code,
                'name'        => $name,
                'kind'        => $kind,
                'value'       => post_num('value'),
                'currency_id' => post_int('currency_id') ?: null,
                'with_vat'    => post_int('with_vat') ? 1 : 0,
                'rounding'    => post_num('rounding'),
                'is_active'   => post_int('is_active') ? 1 : 0,
                'sort_order'  => post_int('sort_order'),
            ];
            if ($id > 0) {
                DB::update('price_levels', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
                Audit::log('PRICE_LEVEL', $id, 'UPDATE', 'Úprava cenovej úrovne ' . $code);
                flash('success', 'Cenová úroveň bola uložená.');
            } else {
                $id = DB::insert('price_levels', $data + ['company_id' => $cid, 'is_default' => 0]);
                Audit::log('PRICE_LEVEL', $id, 'CREATE', 'Vytvorenie cenovej úrovne ' . $code);
                flash('success', 'Cenová úroveň bola vytvorená.');
            }
            Pricing::forget();
        }
        redirect(url('pricelevels'));
    }

    if ($act === 'default') {
        DB::q('UPDATE price_levels SET is_default = 0 WHERE company_id = :c', ['c' => $cid]);
        DB::q('UPDATE price_levels SET is_default = 1 WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        Pricing::forget();
        flash('success', 'Východzia cenová úroveň bola zmenená.');
        redirect(url('pricelevels'));
    }

    if ($act === 'delete') {
        $used = (int)DB::val('SELECT COUNT(*) FROM product_prices WHERE price_level_id = :i', ['i' => $id])
              + (int)DB::val('SELECT COUNT(*) FROM partners WHERE price_level_id = :i', ['i' => $id]);
        if ($used > 0) {
            flash('warning', 'Úroveň má ' . $used . ' naviazaných záznamov – namiesto mazania ju zneaktívnite.');
        } else {
            DB::q('DELETE FROM price_levels WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            Audit::log('PRICE_LEVEL', $id, 'DELETE', 'Zmazanie cenovej úrovne');
            flash('success', 'Cenová úroveň bola zmazaná.');
            Pricing::forget();
        }
        redirect(url('pricelevels'));
    }

    if ($act === 'recalc') {
        $lvl = Pricing::level($id);
        if (!$lvl) {
            flash('danger', 'Taká cenová úroveň neexistuje.');
        } elseif ($lvl['kind'] === 'FIXED') {
            flash('warning', 'Úroveň s pevnými cenami sa prepočítať nedá – ceny sa zadávajú ručne.');
        } else {
            try {
                DB::begin();
                $n = Pricing::recalcLevel($id, post_int('category_id') ?: null);
                DB::commit();
                Audit::log('PRICE_LEVEL', $id, 'UPDATE',
                           'Prepočet cien úrovne ' . $lvl['code'] . ': ' . $n . ' kariet');
                flash('success', 'Prepočítaných ' . $n . ' ' . zaznamy($n) . '.');
            } catch (Throwable $e) {
                DB::rollback();
                flash('danger', 'Prepočet sa nepodaril: ' . h($e->getMessage()));
            }
        }
        redirect(url('pricelevels'));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM price_levels WHERE id = :i AND company_id = :c',
                            ['i' => $editId, 'c' => $cid]) : null;

$rows = DB::all(
    'SELECT l.*, c.code AS currency_code,
            (SELECT COUNT(*) FROM product_prices p WHERE p.price_level_id = l.id) AS price_count,
            (SELECT COUNT(*) FROM product_prices p WHERE p.price_level_id = l.id AND p.is_action = 1
                AND (p.valid_to IS NULL OR p.valid_to >= CURDATE())) AS action_count,
            (SELECT COUNT(*) FROM partners pa WHERE pa.price_level_id = l.id) AS partner_count
       FROM price_levels l
       LEFT JOIN currencies c ON c.id = l.currency_id
      WHERE l.company_id = :c
      ORDER BY l.sort_order, l.code',
    ['c' => $cid]
);

$categories = DB::all('SELECT id, code, name FROM product_categories WHERE company_id = :c ORDER BY code',
                      ['c' => $cid]);

$KINDS = [
    'FIXED'    => 'Pevná cena – zadáva sa ručne na karte',
    'MARGIN'   => 'Marža % z nákupnej ceny',
    'DISCOUNT' => 'Zľava % zo základnej predajnej ceny',
];

$PAGE_TITLE    = 'Cenové úrovne';
$PAGE_SUBTITLE = 'cenotvorba, zľavy a akcie';
$PAGE_ICON     = 'tags';
$RIBBON        = ['new' => Auth::can('price.edit') ? url('pricelevels', ['edit' => -1]) : null];
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:90px">Kód</th>
          <th>Názov</th>
          <th style="width:200px">Druh cenotvorby</th>
          <th style="width:90px" class="hx-num">Hodnota</th>
          <th style="width:80px" class="hx-num">Cien</th>
          <th style="width:80px" class="hx-num">Akcií</th>
          <th style="width:110px">Akcie</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="7" class="hx-empty">Zatiaľ žiadna cenová úroveň.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><strong><?= h($r['code']) ?></strong>
              <?php if ((int)$r['is_default']): ?><span class="hx-status st-posted">východzia</span><?php endif; ?></td>
            <td><?= h($r['name']) ?>
              <?php if ($r['currency_code']): ?><small class="text-muted">(<?= h($r['currency_code']) ?>)</small><?php endif; ?>
              <?php if ((int)$r['with_vat']): ?><small class="text-muted">s DPH</small><?php endif; ?></td>
            <td><?= h($KINDS[$r['kind']] ?? $r['kind']) ?></td>
            <td class="hx-num"><?= $r['kind'] === 'FIXED' ? '—'
                  : h(number_format((float)$r['value'], 2, ',', ' ')) . ' %' ?></td>
            <td class="hx-num"><?= (int)$r['price_count'] ?></td>
            <td class="hx-num"><?= (int)$r['action_count'] ?: '—' ?></td>
            <td>
              <?php if (Auth::can('price.edit')): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" title="Opraviť"
                   href="<?= url('pricelevels', ['edit' => $r['id']]) ?>" data-modal="Cenová úroveň"><i class="fa-solid fa-pen"></i></a>
                <?php if ($r['kind'] !== 'FIXED'): ?>
                  <button type="submit" form="recalc<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-success py-0 px-1"
                          title="Prepočítať ceny všetkých kariet"
                          data-confirm="Prepočítať ceny v úrovni <?= h($r['code']) ?> pre všetky karty?">
                    <i class="fa-solid fa-calculator"></i></button>
                <?php endif; ?>
                <?php if (!(int)$r['is_default']): ?>
                  <button type="submit" form="defL<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-secondary py-0 px-1"
                          title="Nastaviť ako východziu"><i class="fa-solid fa-star"></i></button>
                  <button type="submit" form="delL<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                          data-confirm="Zmazať úroveň <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="hx-panel mt-2">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Ako sa cena hľadá</div>
      <div class="hx-panel-body">
        <ol class="small mb-0 ps-3">
          <li>Akcia platná v daný deň pre danú úroveň a množstvo.</li>
          <li>Bežná cena úrovne z cenníka karty, platná v daný deň.</li>
          <li>Výpočet podľa druhu úrovne – marža alebo zľava.</li>
          <li>Základná predajná cena z karty.</li>
        </ol>
        <p class="small mb-0 mt-2">
          Nakoniec sa odpočíta individuálna zľava partnera. Pri doklade je vždy
          vidieť, z čoho cena vyšla – netreba hádať.
        </p>
      </div>
    </div>
  </div>

  <?php if (Auth::can('price.edit')): ?>
  <div class="col-lg-5" data-frag>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava cenovej úrovne' : 'Nová cenová úroveň' ?></div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-5 mb-r"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase"
                     placeholder="VELKO" value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
            <div class="col-7 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="80"
                     placeholder="Veľkoobchod" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
            <div class="col-12 mb-r"><label class="hx-req">Druh cenotvorby</label>
              <select name="kind" class="form-select" required>
                <?php foreach ($KINDS as $k => $lbl): ?>
                  <option value="<?= $k ?>" <?= ($edit['kind'] ?? 'FIXED') === $k ? 'selected' : '' ?>><?= h($lbl) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-6 mb-r"><label>Marža / zľava %</label>
              <input name="value" type="number" step="0.01" class="form-control text-end"
                     value="<?= h((string)($edit['value'] ?? 0)) ?>"></div>
            <div class="col-6 mb-r"><label>Zaokrúhliť na</label>
              <input name="rounding" type="number" step="0.01" class="form-control text-end"
                     value="<?= h((string)($edit['rounding'] ?? 0)) ?>"
                     title="0 = nezaokrúhľovať, 0,05 = na päť centov, 1 = na celé"></div>
            <div class="col-6 mb-r"><label>Mena</label>
              <select name="currency_id" class="hx-sel form-select">
                <option value="">— domáca —</option>
                <?php foreach (Money::all() as $c): ?>
                  <option value="<?= (int)$c['id'] ?>" <?= (int)($edit['currency_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>>
                    <?= h($c['code']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-6 mb-r"><label>Poradie</label>
              <input name="sort_order" type="number" class="form-control text-end"
                     value="<?= (int)($edit['sort_order'] ?? 0) ?>"></div>
            <div class="col-12">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="with_vat" value="1" id="pwv"
                       <?= (int)($edit['with_vat'] ?? 0) ? 'checked' : '' ?>>
                <label class="form-check-label" for="pwv">Ceny sú vrátane DPH</label></div>
              <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="pla"
                       <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
                <label class="form-check-label" for="pla">Aktívna</label></div>
            </div>
          </div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('pricelevels') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="defL<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="default"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
  <form method="post" id="delL<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
  <form method="post" id="recalc<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="recalc"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
