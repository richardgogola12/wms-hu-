<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('admin.series');
    $act = post_str('act');
    $id  = post_int('id');

    if ($act === 'save') {
        $docType = post_str('doc_type');
        $code    = strtoupper(post_str('code'));
        $name    = post_str('name');
        $year    = post_int('year_part', (int)date('Y'));
        if (!in_array($docType, doc_type_codes(), true) || $code === '' || $name === '') {
            flash('danger', 'Vyplňte typ dokladu, kód a názov.');
            redirect(url('series'));
        }
        if ((int)DB::val('SELECT COUNT(*) FROM document_series WHERE company_id = :c AND code = :k AND year_part = :y AND id <> :i',
                         ['c' => $cid, 'k' => $code, 'y' => $year, 'i' => $id]) > 0) {
            flash('danger', 'Číselný rad s týmto kódom a rokom už existuje.');
            redirect(url('series'));
        }
        $data = [
            'doc_type'      => $docType,
            'code'          => $code,
            'name'          => $name,
            'prefix'        => strtoupper(post_str('prefix')),
            'year_part'     => $year,
            'number_length' => max(1, min(10, post_int('number_length', 5))),
            'is_default'    => post_int('is_default') ? 1 : 0,
            'is_active'     => post_int('is_active') ? 1 : 0,
        ];
        if ($data['is_default'] === 1) {
            DB::q('UPDATE document_series SET is_default = 0 WHERE company_id = :c AND doc_type = :t',
                  ['c' => $cid, 't' => $docType]);
        }
        if ($id > 0) {
            /* next_number možno meniť len smerom hore */
            $cur = (int)DB::val('SELECT next_number FROM document_series WHERE id = :i AND company_id = :c',
                                ['i' => $id, 'c' => $cid], 1);
            $new = post_int('next_number', $cur);
            if ($new > $cur) {
                $data['next_number'] = $new;
            }
            DB::update('document_series', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
            flash('success', 'Číselný rad bol uložený.');
        } else {
            $data['next_number'] = max(1, post_int('next_number', 1));
            $id = DB::insert('document_series', $data + ['company_id' => $cid]);
            flash('success', 'Číselný rad bol vytvorený.');
        }
        Audit::log('SERIES', $id, 'SAVE', 'Uloženie číselného radu ' . $code);
        redirect(url('series'));
    }

    if ($act === 'delete') {
        $used = (int)DB::val('SELECT COUNT(*) FROM documents WHERE series_id = :i', ['i' => $id]);
        if ($used > 0) {
            DB::q('UPDATE document_series SET is_active = 0 WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('warning', 'Rad je použitý pri ' . $used . ' dokladoch – bol iba deaktivovaný.');
        } else {
            DB::q('DELETE FROM document_series WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
            flash('success', 'Číselný rad bol zmazaný.');
        }
        Audit::log('SERIES', $id, 'DELETE', 'Mazanie / deaktivácia číselného radu');
        redirect(url('series'));
    }
}

$editId = get_int('edit');
$edit   = $editId ? DB::one('SELECT * FROM document_series WHERE id = :i AND company_id = :c', ['i' => $editId, 'c' => $cid]) : null;

$rows = DB::all(
    'SELECT ds.*, (SELECT COUNT(*) FROM documents d WHERE d.series_id = ds.id) AS doc_count
     FROM document_series ds WHERE ds.company_id = :c
     ORDER BY ds.doc_type, ds.year_part DESC, ds.code',
    ['c' => $cid]
);

$PAGE_TITLE = 'Číselné rady';
$PAGE_ICON  = 'hashtag';
$PAGE_SUBTITLE = 'automatické číslovanie dokladov';
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-8">
    <div class="hx-grid-wrap">
      <table class="hx-grid">
        <thead><tr>
          <th style="width:150px">Typ dokladu</th><th style="width:100px">Kód</th><th>Názov</th>
          <th style="width:70px">Prefix</th><th style="width:60px">Rok</th>
          <th style="width:60px" class="hx-num">Dĺžka</th><th style="width:90px" class="hx-num">Ďalšie č.</th>
          <th style="width:130px">Vzor</th><th style="width:80px" class="hx-num">Dokladov</th>
          <th style="width:130px">Stav</th><th style="width:80px">Akcie</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="11" class="hx-empty">Nie sú definované žiadne číselné rady.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r):
          $sample = $r['prefix'] . $r['year_part'] . '-' . str_pad((string)$r['next_number'], (int)$r['number_length'], '0', STR_PAD_LEFT); ?>
          <tr>
            <td><i class="fa-solid fa-<?= h(doc_type_icon((string)$r['doc_type'])) ?>"></i> <?= h(doc_type_name((string)$r['doc_type'])) ?></td>
            <td><strong><?= h($r['code']) ?></strong></td>
            <td><?= h($r['name']) ?></td>
            <td><?= h((string)$r['prefix']) ?></td>
            <td><?= (int)$r['year_part'] ?></td>
            <td class="hx-num"><?= (int)$r['number_length'] ?></td>
            <td class="hx-num"><?= (int)$r['next_number'] ?></td>
            <td><code><?= h($sample) ?></code></td>
            <td class="hx-num"><?= (int)$r['doc_count'] ?></td>
            <td>
              <?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívny</span>' : '<span class="hx-status st-cancelled">Neaktívny</span>' ?>
              <?php if ((int)$r['is_default']): ?><span class="hx-status st-confirmed">Predvolený</span><?php endif; ?>
            </td>
            <td>
              <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('series', ['edit' => $r['id']]) ?>" data-modal="Číselný rad"><i class="fa-solid fa-pen"></i></a>
              <button type="submit" form="delSer<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger py-0 px-1"
                      data-confirm="Zmazať rad <?= h($r['code']) ?>?"><i class="fa-solid fa-trash"></i></button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="alert alert-info hx-alert mt-2" style="font-size:12px">
      <i class="fa-solid fa-circle-info"></i> Poradové číslo je možné iba zvýšiť – zníženie by spôsobilo kolíziu s už
      existujúcimi dokladmi. Systém navyše pri každom vytvorení dokladu overuje, či číslo nie je obsadené.
    </div>
  </div>

  <div class="col-lg-4" data-frag>
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-<?= $edit ? 'pen' : 'plus' ?>"></i>
          <?= $edit ? 'Úprava číselného radu' : 'Nový číselný rad' ?></div>
        <div class="hx-panel-body">
          <div class="mb-r"><label class="hx-req">Typ dokladu</label>
            <select name="doc_type" class="form-select" required>
              <?php foreach (doc_type_codes() as $t): ?>
                <option value="<?= $t ?>" <?= ($edit['doc_type'] ?? '') === $t ? 'selected' : '' ?>><?= h(doc_type_name($t)) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="row">
            <div class="col-6 mb-r"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase"
                     value="<?= h((string)($edit['code'] ?? '')) ?>"></div>
            <div class="col-6 mb-r"><label>Prefix</label>
              <input name="prefix" class="form-control" maxlength="10" style="text-transform:uppercase"
                     value="<?= h((string)($edit['prefix'] ?? '')) ?>"></div>
          </div>
          <div class="mb-r"><label class="hx-req">Názov</label>
            <input name="name" class="form-control" required maxlength="100" value="<?= h((string)($edit['name'] ?? '')) ?>"></div>
          <div class="row">
            <div class="col-4 mb-r"><label>Rok</label>
              <input type="number" name="year_part" class="form-control text-end" value="<?= (int)($edit['year_part'] ?? date('Y')) ?>"></div>
            <div class="col-4 mb-r"><label>Dĺžka čísla</label>
              <input type="number" name="number_length" class="form-control text-end" min="1" max="10"
                     value="<?= (int)($edit['number_length'] ?? 5) ?>"></div>
            <div class="col-4 mb-r"><label>Ďalšie číslo</label>
              <input type="number" name="next_number" class="form-control text-end" min="1"
                     value="<?= (int)($edit['next_number'] ?? 1) ?>"></div>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_default" value="1" id="sd" <?= (int)($edit['is_default'] ?? 0) ? 'checked' : '' ?>>
            <label class="form-check-label" for="sd">Predvolený pre daný typ dokladu</label></div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="sa" <?= (int)($edit['is_active'] ?? 1) ? 'checked' : '' ?>>
            <label class="form-check-label" for="sa">Aktívny</label></div>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť</button>
          <?php if ($edit): ?><a class="btn btn-sm btn-secondary" href="<?= url('series') ?>">Zrušiť</a><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
</div>

<?php foreach ($rows as $r): ?>
  <form method="post" id="delSer<?= (int)$r['id'] ?>" class="d-none">
    <?= csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
  </form>
<?php endforeach; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
