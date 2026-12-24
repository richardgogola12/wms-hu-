<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Merné jednotky a prepočty medzi nimi.
 *
 * Hore číselník jednotiek (ks, kg, kartón, paleta), dole všeobecné
 * prepočty, ktoré platia pre celý sklad. Prepočet viazaný na konkrétnu
 * kartu sa nastavuje priamo na jej karte – ten má vždy prednosť.
 */
Auth::require('unit.view');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('unit.edit');
    $act = post_str('act');
    $id  = post_int('id');

    /* Číselník jednotiek je spoločný pre všetky firmy v systéme –
       ks, kg, kartón znamenajú všade to isté. Meniť ho preto smie len
       správca celého systému; správca jednej firmy (a pri verejnej
       registrácii hocikto) by inak prepisoval jednotky ostatným.
       Prepočty nižšie sú vlastné každej firme a tie sa meniť dajú. */
    if (in_array($act, ['save', 'delete'], true) && !Auth::isSuperadmin()) {
        flash('danger', 'Merné jednotky sú spoločné pre všetky firmy – upravuje ich len správca systému.');
        redirect(url('units'));
    }

    /* ---------------- jednotka ---------------- */
    if ($act === 'save') {
        $code = trim(post_str('code'));
        $name = post_str('name');
        if ($code === '' || $name === '') {
            flash('danger', 'Kód aj názov jednotky sú povinné.');
        } elseif ((int)DB::val('SELECT COUNT(*) FROM units WHERE code = :k AND id <> :i',
                               ['k' => $code, 'i' => $id]) > 0) {
            flash('danger', 'Jednotka s kódom ' . h($code) . ' už existuje.');
        } else {
            $data = [
                'code'      => $code,
                'name'      => $name,
                'decimals'  => max(0, min(3, post_int('decimals'))),
                'is_active' => post_int('is_active') ? 1 : 0,
            ];
            if ($id > 0) {
                DB::update('units', $data, 'id = :id', ['id' => $id]);
                Audit::log('UNIT', $id, 'UPDATE', 'Úprava jednotky ' . $code);
                flash('success', 'Jednotka bola uložená.');
            } else {
                $id = DB::insert('units', $data);
                Audit::log('UNIT', $id, 'CREATE', 'Pridanie jednotky ' . $code);
                flash('success', 'Jednotka bola pridaná.');
            }
            Units::forget();
        }
        redirect(url('units'));
    }

    if ($act === 'delete') {
        $used = (int)DB::val('SELECT COUNT(*) FROM products WHERE unit_id = :i', ['i' => $id])
              + (int)DB::val('SELECT COUNT(*) FROM unit_conversions WHERE unit_id = :i', ['i' => $id]);
        if ($used > 0) {
            flash('warning', 'Jednotka je použitá na ' . $used . ' miestach – namiesto mazania ju zneaktívnite.');
        } else {
            DB::q('DELETE FROM units WHERE id = :i', ['i' => $id]);
            Audit::log('UNIT', $id, 'DELETE', 'Zmazanie jednotky');
            flash('success', 'Jednotka bola zmazaná.');
            Units::forget();
        }
        redirect(url('units'));
    }

    /* ---------------- všeobecný prepočet ---------------- */
    if ($act === 'conv') {
        $unitId = post_int('unit_id');
        $baseId = post_int('base_unit_id');
        $factor = (float)str_replace(',', '.', post_str('factor'));
        if ($unitId <= 0 || $baseId <= 0) {
            flash('danger', 'Vyberte obe jednotky.');
        } elseif ($unitId === $baseId) {
            flash('danger', 'Prepočet jednotky na seba samú nemá zmysel.');
        } elseif ($factor <= 0) {
            flash('danger', 'Prevodné číslo musí byť väčšie ako nula.');
        } else {
            $convId = Units::save([
                'product_id'   => null,
                'unit_id'      => $unitId,
                'base_unit_id' => $baseId,
                'factor'       => $factor,
                'weight_kg'    => post_num('weight_kg'),
                'volume_m3'    => post_num('volume_m3'),
            ]);
            Audit::log('UNIT', $convId, 'UPDATE',
                       'Prepočet ' . Units::code($unitId) . ' = ' . $factor . ' ' . Units::code($baseId));
            flash('success', 'Prepočet bol uložený.');
        }
        redirect(url('units'));
    }

    if ($act === 'delconv') {
        DB::q('DELETE FROM unit_conversions WHERE id = :i AND company_id = :c AND product_id IS NULL',
              ['i' => $id, 'c' => $cid]);
        Units::forget();
        flash('success', 'Prepočet bol zmazaný.');
        redirect(url('units'));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM units WHERE id = :i', ['i' => $editId]) : null;

$rows = DB::all(
    'SELECT u.*,
            (SELECT COUNT(*) FROM products p WHERE p.unit_id = u.id AND p.company_id = :c) AS product_count
       FROM units u ORDER BY u.code',
    ['c' => $cid]
);

$convs = DB::all(
    'SELECT c.*, u.code AS unit_code, u.name AS unit_name,
            b.code AS base_code
       FROM unit_conversions c
       JOIN units u ON u.id = c.unit_id
       LEFT JOIN units b ON b.id = c.base_unit_id
      WHERE c.company_id = :c AND c.product_id IS NULL
      ORDER BY b.code, c.factor',
    ['c' => $cid]
);

$PAGE_TITLE    = 'Merné jednotky';
$PAGE_SUBTITLE = 'číselník a prepočty medzi jednotkami';
$PAGE_ICON     = 'ruler';
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-ruler"></i> Číselník jednotiek</div>
      <div class="hx-panel-body p-0">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:90px">Kód</th><th>Názov</th>
            <th style="width:90px" class="hx-num">Des. miest</th>
            <th style="width:90px" class="hx-num">Kariet</th>
            <th style="width:90px">Stav</th><th style="width:80px">Akcie</th>
          </tr></thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td><strong><?= h($r['code']) ?></strong></td>
              <td><?= h($r['name']) ?></td>
              <td class="hx-num"><?= (int)$r['decimals'] ?></td>
              <td class="hx-num"><?= (int)$r['product_count'] ?></td>
              <td><?= (int)$r['is_active']
                    ? '<span class="hx-status st-posted">Aktívna</span>'
                    : '<span class="hx-status st-cancelled">Neaktívna</span>' ?></td>
              <td><?php if (Auth::isSuperadmin()): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('units', ['edit' => $r['id']]) ?>" data-modal="Merná jednotka"><i class="fa-solid fa-pen"></i></a>
                <button type="submit" form="delU<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Zmazať jednotku <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
              <?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-right-left"></i> Všeobecné prepočty
        <small class="ms-2 text-muted">platia pre všetky karty s danou evidenčnou jednotkou</small></div>
      <div class="hx-panel-body p-0">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:120px">Jednotka</th>
            <th style="width:60px"></th>
            <th style="width:150px" class="hx-num">Prevodné číslo</th>
            <th style="width:120px">Evidenčná</th>
            <th style="width:110px" class="hx-num">Hmotnosť</th>
            <th style="width:110px" class="hx-num">Objem</th>
            <th style="width:60px">Akcie</th>
          </tr></thead>
          <tbody>
          <?php if (!$convs): ?>
            <tr><td colspan="7" class="hx-empty">
              Zatiaľ žiadny všeobecný prepočet. Napríklad „1 paleta = 48 ks".</td></tr>
          <?php endif; ?>
          <?php foreach ($convs as $c): ?>
            <tr>
              <td><strong>1 <?= h($c['unit_code']) ?></strong></td>
              <td class="text-center">=</td>
              <td class="hx-num"><?= h(number_format((float)$c['factor'], 3, ',', ' ')) ?></td>
              <td><?= h((string)($c['base_code'] ?? '—')) ?></td>
              <td class="hx-num"><?= h(number_format((float)$c['weight_kg'], 3, ',', ' ')) ?> kg</td>
              <td class="hx-num"><?= h(number_format((float)$c['volume_m3'], 4, ',', ' ')) ?> m³</td>
              <td><?php if (Auth::can('unit.edit')): ?>
                <button type="submit" form="delC<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                        data-confirm="Zmazať prepočet?"><i class="fa-solid fa-trash"></i></button>
              <?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php if (Auth::can('unit.edit')): ?>
  <div class="col-lg-5" data-frag>
    <?php if (Auth::isSuperadmin()): ?>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava jednotky' : 'Nová jednotka' ?></div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-5 mb-r"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" required maxlength="10" placeholder="krt"
                     value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
            <div class="col-7 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="60" placeholder="Kartón"
                     value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
            <div class="col-6 mb-r"><label>Desatinné miesta</label>
              <input name="decimals" type="number" min="0" max="3" class="form-control text-end"
                     value="<?= (int)($edit['decimals'] ?? 0) ?>"
                     title="Kusy sa nedelia – 0. Kilogramy áno – 3."></div>
            <div class="col-6 mb-r d-flex align-items-end">
              <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="ua"
                       <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
                <label class="form-check-label" for="ua">Aktívna</label></div>
            </div>
          </div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('units') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
    <?php else: ?>
    <div class="alert alert-info py-2 small">
      Merné jednotky sú spoločné pre všetky firmy v systéme – pridáva a upravuje
      ich správca systému. Prepočty (napr. 1 kartón = 12 ks) si nastavujete sami nižšie.
    </div>
    <?php endif; ?>

    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="conv">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-right-left"></i> Nový prepočet</div>
        <div class="hx-panel-body">
          <div class="row align-items-end">
            <div class="col-12 mb-r"><label class="hx-req">1 jednotka</label>
              <select name="unit_id" class="hx-sel form-select" required>
                <option value="">— vyberte —</option>
                <?php foreach ($rows as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= h($r['code']) ?> – <?= h($r['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-6 mb-r"><label class="hx-req">= koľko</label>
              <input name="factor" class="form-control text-end" required placeholder="48"></div>
            <div class="col-6 mb-r"><label class="hx-req">jednotiek</label>
              <select name="base_unit_id" class="form-select" required>
                <option value="">— vyberte —</option>
                <?php foreach ($rows as $r): ?>
                  <option value="<?= (int)$r['id'] ?>"><?= h($r['code']) ?> – <?= h($r['name']) ?></option>
                <?php endforeach; ?>
              </select></div>
            <div class="col-6 mb-r"><label>Hmotnosť (kg)</label>
              <input name="weight_kg" type="number" step="0.001" class="form-control text-end" value="0"></div>
            <div class="col-6 mb-r"><label>Objem (m³)</label>
              <input name="volume_m3" type="number" step="0.0001" class="form-control text-end" value="0"></div>
          </div>
          <button class="btn btn-sm btn-primary"><i class="fa-solid fa-check"></i> Uložiť prepočet</button>
          <p class="text-muted small mb-0 mt-2">
            Prepočty platia pre všetky karty, ktoré sa evidujú v danej jednotke.
            Keď má jedna karta iné balenie než ostatné, nastavte jej vlastný
            prepočet priamo na karte – ten tento všeobecný prebije.
          </p>
        </div>
      </div>
    </form>

    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Ako to funguje</div>
      <div class="hx-panel-body">
        <p class="small mb-2">
          Karta sa vedie v jednej jednotke – <strong>evidenčnej</strong>. V nej je
          všetko na sklade, všetky pohyby aj ocenenie. Prepočty sú len pre
          pohodlie pri zadávaní: na doklade si vyberiete kartón, zadáte 3 a systém
          zapíše na sklad 36 kusov.
        </p>
        <p class="small mb-0">
          Evidenčnú jednotku karty preto nikdy nemeňte, keď už má pohyby –
          zmenili by ste tým význam všetkých doterajších čísel.
        </p>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="delU<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>
<?php foreach ($convs as $c): ?>
  <form method="post" id="delC<?= (int)$c['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delconv"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
