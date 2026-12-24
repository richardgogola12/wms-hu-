<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Číselník prepravcov.
 *
 * Vzor adresy na sledovanie obsahuje `{t}` namiesto čísla zásielky.
 * Vďaka tomu sa nový prepravca pridá bez zásahu do kódu – systém len
 * doplní číslo do adresy a odkaz funguje.
 */
Auth::require('shipment.view');
$cid     = Auth::companyId();
$canEdit = Auth::can('shipment.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Na úpravu prepravcov nemáte oprávnenie.');
        redirect(url('carriers'));
    }
    $act = post_str('act');

    if ($act === 'save') {
        $id   = post_int('id');
        $code = mb_strtoupper(trim(post_str('code')));
        $name = trim(post_str('name'));
        $url  = trim(post_str('tracking_url'));

        if ($code === '' || $name === '') {
            flash('warning', 'Kód aj názov sú povinné.');
            redirect(url('carriers'));
        }
        if ($url !== '' && !str_contains($url, '{t}')) {
            flash('warning', 'Vzor adresy musí obsahovať {t} – tam sa doplní číslo zásielky. '
                . 'Bez toho by odkaz viedol na prázdne vyhľadávanie.');
            redirect(url('carriers'));
        }
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            flash('warning', 'Adresa musí začínať na http:// alebo https://');
            redirect(url('carriers'));
        }

        $dup = (int)DB::val('SELECT COUNT(*) FROM carriers
                              WHERE company_id = :c AND code = :k AND id <> :i',
                            ['c' => $cid, 'k' => $code, 'i' => $id], 0);
        if ($dup > 0) {
            flash('danger', 'Prepravca s kódom ' . h($code) . ' už existuje.');
            redirect(url('carriers'));
        }

        $data = [
            'code'         => mb_substr($code, 0, 20),
            'name'         => mb_substr($name, 0, 120),
            'tracking_url' => mb_substr($url, 0, 255),
            'phone'        => mb_substr(trim(post_str('phone')), 0, 40),
            'note'         => mb_substr(trim(post_str('note')), 0, 200),
            'is_active'    => post_int('is_active') ? 1 : 0,
        ];
        if ($id > 0) {
            DB::update('carriers', $data, 'id = :i AND company_id = :c',
                       ['i' => $id, 'c' => $cid]);
            flash('success', 'Prepravca uložený.');
        } else {
            DB::insert('carriers', $data + ['company_id' => $cid]);
            flash('success', 'Prepravca pridaný.');
        }
    } elseif ($act === 'del') {
        $id = post_int('id');
        $used = (int)DB::val('SELECT COUNT(*) FROM shipments WHERE carrier_id = :i',
                             ['i' => $id], 0);
        if ($used > 0) {
            /* Zmazanie by vytrhlo prepravcu z histórie zásielok – radšej
               sa len vypne, aby sa nedal vybrať na novú zásielku. */
            DB::q('UPDATE carriers SET is_active = 0 WHERE id = :i AND company_id = :c',
                  ['i' => $id, 'c' => $cid]);
            flash('info', 'Prepravca je použitý na ' . $used . ' zásielkach, '
                . 'preto sa nezmazal, len vypol. V histórii zostáva.');
        } else {
            DB::q('DELETE FROM carriers WHERE id = :i AND company_id = :c',
                  ['i' => $id, 'c' => $cid]);
            flash('success', 'Prepravca zmazaný.');
        }
    }
    redirect(url('carriers'));
}

$edit = null;
if (get_int('id') > 0) {
    $edit = DB::one('SELECT * FROM carriers WHERE id = :i AND company_id = :c',
                    ['i' => get_int('id'), 'c' => $cid]);
}

$rows = DB::all(
    'SELECT c.*,
            (SELECT COUNT(*) FROM shipments s WHERE s.carrier_id = c.id) AS ship_count
       FROM carriers c
      WHERE c.company_id = :c
      ORDER BY c.is_active DESC, c.name',
    ['c' => $cid]
);

$PAGE_TITLE    = 'Prepravcovia';
$PAGE_ICON     = 'truck-fast';
$PAGE_SUBTITLE = 'kto vozí a kde sa zásielka sleduje';

include __DIR__ . '/../views/header.php';
?>

<div class="row g-2">
  <div class="col-lg-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-truck-fast"></i> Prepravcovia</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr>
            <th style="width:80px">Kód</th><th>Názov</th>
            <th>Sledovanie zásielky</th>
            <th style="width:110px">Telefón</th>
            <th class="hx-num" style="width:90px">Zásielok</th>
            <th style="width:80px">Stav</th>
            <?php if ($canEdit): ?><th style="width:70px"></th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="7" class="hx-empty">
              Zatiaľ žiadny prepravca. Pridajte toho, s ktorým vozíte.
            </td></tr>
          <?php endif; ?>
          <?php foreach ($rows as $r): ?>
            <tr<?= (int)$r['is_active'] ? '' : ' style="opacity:.55"' ?>>
              <td><strong><?= h((string)$r['code']) ?></strong></td>
              <td><?= h((string)$r['name']) ?>
                <?php if ((string)$r['note'] !== ''): ?>
                  <div class="text-muted" style="font-size:11px">
                    <?= h((string)$r['note']) ?></div>
                <?php endif; ?></td>
              <td style="font-size:11px;word-break:break-all">
                <?= h((string)$r['tracking_url']) ?: '<span class="text-muted">nezadané</span>' ?></td>
              <td><?= h((string)$r['phone']) ?: '—' ?></td>
              <td class="hx-num"><?= (int)$r['ship_count'] ?></td>
              <td><?= (int)$r['is_active']
                    ? '<span class="hx-st st-posted">aktívny</span>'
                    : '<span class="hx-st st-cancelled">vypnutý</span>' ?></td>
              <?php if ($canEdit): ?>
                <td class="text-nowrap">
                  <a class="btn btn-sm btn-outline-primary py-0 px-1"
                     href="<?= url('carriers', ['id' => (int)$r['id']]) ?>" title="Upraviť">
                    <i class="fa-solid fa-pen"></i></a>
                  <form method="post" class="d-inline"
                        onsubmit="return confirm('Zmazať prepravcu?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="del">
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Zmazať">
                      <i class="fa-solid fa-trash"></i></button>
                  </form>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php if ($canEdit): ?>
  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head">
        <i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
        <?= $edit ? 'Úprava prepravcu' : 'Nový prepravca' ?>
      </div>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save">
        <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="hx-panel-body">
          <div class="row g-2">
            <div class="col-4">
              <label>Kód</label>
              <input name="code" class="form-control" maxlength="20" required
                     value="<?= h((string)($edit['code'] ?? '')) ?>" placeholder="napr. GLS">
            </div>
            <div class="col-8">
              <label>Názov</label>
              <input name="name" class="form-control" maxlength="120" required
                     value="<?= h((string)($edit['name'] ?? '')) ?>">
            </div>
            <div class="col-12">
              <label>Vzor adresy na sledovanie</label>
              <input name="tracking_url" class="form-control" maxlength="255"
                     value="<?= h((string)($edit['tracking_url'] ?? '')) ?>"
                     placeholder="https://portal-prepravcu.sk/sledovanie?cislo={t}">
              <div class="text-muted" style="font-size:11px">
                <code>{t}</code> sa nahradí číslom zásielky. Adresu nájdete tak,
                že si u prepravcu raz zobrazíte sledovanie ľubovoľnej zásielky a
                číslo v adrese prepíšete na <code>{t}</code>. Keď vzor nezadáte,
                číslo sa bude len zobrazovať ako text.
              </div>
            </div>
            <div class="col-6">
              <label>Telefón</label>
              <input name="phone" class="form-control" maxlength="40"
                     value="<?= h((string)($edit['phone'] ?? '')) ?>">
            </div>
            <div class="col-6">
              <label>Poznámka</label>
              <input name="note" class="form-control" maxlength="200"
                     value="<?= h((string)($edit['note'] ?? '')) ?>">
            </div>
            <div class="col-12">
              <label style="display:flex;gap:6px;align-items:center">
                <input type="checkbox" name="is_active" value="1"
                       <?= !$edit || (int)$edit['is_active'] ? 'checked' : '' ?>>
                Aktívny (dá sa vybrať na novú zásielku)
              </label>
            </div>
          </div>
        </div>
        <div class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
          <button class="btn btn-success"><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?>
            <a class="btn btn-secondary" href="<?= url('carriers') ?>">Nový</a>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
