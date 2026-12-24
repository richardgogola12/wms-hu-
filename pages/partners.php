<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$a   = get_str('a', 'list');

/* Osobné údaje partnera – export a anonymizácia (žiadosť dotknutej osoby). */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post_str('act'), ['gdpr_export', 'gdpr_anon'], true)) {
    csrf_verify();
    Auth::require('partner.edit');
    $id = post_int('id');
    if (post_str('act') === 'gdpr_export') {
        $data = Privacy::partnerExport($id);
        if ($data) {
            Audit::log('PARTNER', $id, 'GDPR_EXPORT', 'Export osobných údajov partnera');
            Privacy::download('osobne-udaje-partner-' . $id . '-' . date('Y-m-d') . '.json', $data);
        }
        flash('danger', 'Partner sa nenašiel.');
        redirect(url('partners'));
    }
    $pname = (string)DB::val('SELECT name FROM partners WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid], '');
    if ($pname === '' || mb_strtoupper(trim(post_str('confirm'))) !== 'ANONYMIZOVAŤ') {
        flash('danger', 'Na potvrdenie napíšte ANONYMIZOVAŤ – nič sa nezmenilo.');
    } else {
        try {
            $how = Privacy::partnerAnonymize($id);
            flash('success', $how === 'full'
                ? 'Údaje partnera boli anonymizované.'
                : 'Kontaktné údaje boli vymazané. Názov, adresa a IČO zostali – partner má doklady z posledných '
                  . Privacy::RETENTION_YEARS . ' rokov, ktoré treba podľa zákona o účtovníctve uchovať.');
        } catch (RuntimeException $e) {
            flash('danger', h($e->getMessage()));
        }
    }
    redirect(url('partners', ['a' => 'edit', 'id' => $id]));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('partner.edit');
    $id   = post_int('id');
    $code = strtoupper(post_str('code'));
    $name = post_str('name');
    $type = post_str('partner_type', 'BOTH');
    if (!in_array($type, ['SUPPLIER', 'CUSTOMER', 'BOTH'], true)) {
        $type = 'BOTH';
    }

    if ($code === '' || $name === '') {
        flash('danger', 'Kód a názov sú povinné.');
        redirect(url('partners', ['a' => $id ? 'edit' : 'new', 'id' => $id]));
    }
    if ((int)DB::val('SELECT COUNT(*) FROM partners WHERE company_id = :c AND code = :k AND id <> :i',
                     ['c' => $cid, 'k' => $code, 'i' => $id]) > 0) {
        flash('danger', 'Partner s kódom ' . h($code) . ' už existuje.');
        redirect(url('partners', ['a' => $id ? 'edit' : 'new', 'id' => $id]));
    }

    $data = [
        'code'           => $code,
        'name'           => $name,
        'partner_type'   => $type,
        'ico'            => post_str('ico') ?: null,
        'dic'            => post_str('dic') ?: null,
        'ic_dph'         => post_str('ic_dph') ?: null,
        'street'         => post_str('street') ?: null,
        'city'           => post_str('city') ?: null,
        'zip'            => post_str('zip') ?: null,
        'country'        => post_str('country') ?: 'Slovensko',
        'email'          => post_str('email') ?: null,
        'phone'          => post_str('phone') ?: null,
        'contact_person' => post_str('contact_person') ?: null,
        'note'           => post_str('note') ?: null,
        'is_active'      => post_int('is_active') ? 1 : 0,
    ];
    if ($id > 0) {
        DB::update('partners', $data, 'id = :id AND company_id = :c', ['id' => $id, 'c' => $cid]);
        Audit::log('PARTNER', $id, 'UPDATE', 'Úprava partnera ' . $code);
        flash('success', 'Partner bol uložený.');
    } else {
        $id = DB::insert('partners', $data + ['company_id' => $cid]);
        Audit::log('PARTNER', $id, 'CREATE', 'Vytvorenie partnera ' . $code);
        flash('success', 'Partner bol vytvorený.');
    }
    redirect(url('partners'));
}

if ($a === 'delete') {
    Auth::require('partner.edit');
    /* Mazanie len formulárom s tokenom – odkaz by sa dal podstrčiť. */
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect(url('partners'));
    }
    csrf_verify();
    $id   = post_int('id');
    /* Zmazanie by ticho vymazalo dodávateľa z objednávok a kariet a zmazalo
       celý jeho cenník; pri zásielkach a reklamáciách by skončilo chybou.
       Keď sa na partnera čokoľvek odvoláva, iba sa zneaktívni. */
    $used = (int)DB::val(
        'SELECT (SELECT COUNT(*) FROM documents WHERE partner_id = :i1)
              + (SELECT COUNT(*) FROM orders WHERE partner_id = :i2)
              + (SELECT COUNT(*) FROM shipments WHERE partner_id = :i3)
              + (SELECT COUNT(*) FROM claims WHERE partner_id = :i4)
              + (SELECT COUNT(*) FROM supplier_prices WHERE partner_id = :i5)
              + (SELECT COUNT(*) FROM products WHERE default_supplier_id = :i6)',
        ['i1' => $id, 'i2' => $id, 'i3' => $id, 'i4' => $id, 'i5' => $id, 'i6' => $id], 0);
    if ($used > 0) {
        DB::q('UPDATE partners SET is_active = 0 WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        flash('warning', 'Partner je použitý (doklady, objednávky, cenník…) – bol iba deaktivovaný.');
    } else {
        DB::q('DELETE FROM partners WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]);
        flash('success', 'Partner bol zmazaný.');
    }
    Audit::log('PARTNER', $id, 'DELETE', 'Mazanie / deaktivácia partnera');
    redirect(url('partners'));
}

if ($a === 'new' || $a === 'edit') {
    Auth::require('partner.edit');
    $id = get_int('id');
    $p  = $id ? DB::one('SELECT * FROM partners WHERE id = :i AND company_id = :c', ['i' => $id, 'c' => $cid]) : null;
    if (!$p) {
        $p = ['id' => 0, 'code' => '', 'name' => '', 'partner_type' => 'BOTH', 'ico' => '', 'dic' => '', 'ic_dph' => '',
              'street' => '', 'city' => '', 'zip' => '', 'country' => 'Slovensko', 'email' => '', 'phone' => '',
              'contact_person' => '', 'note' => '', 'is_active' => 1];
    }
    $PAGE_TITLE = $id ? 'Partner – editácia' : 'Nový partner';
    $PAGE_ICON  = 'users';
    $RIBBON['actions'] = [['Partner', [
        ['floppy-disk', 'Uložiť', '#', 'big', null, 'submit' => 'paForm'],
        ['arrow-left', 'Späť na zoznam', url('partners'), 'small', null],
    ]]];
    include __DIR__ . '/../views/header.php';
    ?>
    <form method="post" class="hx-form" action="<?= url('partners') ?>" id="paForm" data-main>
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
      <div class="hx-panel"><div class="hx-panel-body">
        <div class="row">
          <div class="col-md-6">
            <fieldset class="hx-fieldset"><legend>Identifikácia</legend>
              <div class="row">
                <div class="col-md-4 mb-r"><label class="hx-req">Kód</label>
                  <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase" value="<?= h((string)$p['code']) ?>"></div>
                <div class="col-md-8 mb-r"><label class="hx-req">Názov</label>
                  <input name="name" class="form-control" required maxlength="150" value="<?= h((string)$p['name']) ?>"></div>
                <div class="col-md-4 mb-r"><label>Typ</label>
                  <select name="partner_type" class="form-select">
                    <option value="BOTH"     <?= $p['partner_type'] === 'BOTH' ? 'selected' : '' ?>>Dodávateľ aj odberateľ</option>
                    <option value="SUPPLIER" <?= $p['partner_type'] === 'SUPPLIER' ? 'selected' : '' ?>>Dodávateľ</option>
                    <option value="CUSTOMER" <?= $p['partner_type'] === 'CUSTOMER' ? 'selected' : '' ?>>Odberateľ</option>
                  </select></div>
                <div class="col-md-4 mb-r"><label>IČO</label><input name="ico" class="form-control" value="<?= h((string)$p['ico']) ?>"></div>
                <div class="col-md-4 mb-r"><label>DIČ</label><input name="dic" class="form-control" value="<?= h((string)$p['dic']) ?>"></div>
                <div class="col-md-4 mb-r"><label>IČ DPH</label><input name="ic_dph" class="form-control" value="<?= h((string)$p['ic_dph']) ?>"></div>
              </div>
            </fieldset>
          </div>
          <div class="col-md-6">
            <fieldset class="hx-fieldset"><legend>Adresa a kontakt</legend>
              <div class="row">
                <div class="col-12 mb-r"><label>Ulica</label><input name="street" class="form-control" value="<?= h((string)$p['street']) ?>"></div>
                <div class="col-md-3 mb-r"><label>PSČ</label><input name="zip" class="form-control" value="<?= h((string)$p['zip']) ?>"></div>
                <div class="col-md-5 mb-r"><label>Mesto</label><input name="city" class="form-control" value="<?= h((string)$p['city']) ?>"></div>
                <div class="col-md-4 mb-r"><label>Štát</label><input name="country" class="form-control" value="<?= h((string)$p['country']) ?>"></div>
                <div class="col-md-6 mb-r"><label>E-mail</label><input type="email" name="email" class="form-control" value="<?= h((string)$p['email']) ?>"></div>
                <div class="col-md-6 mb-r"><label>Telefón</label><input name="phone" class="form-control" value="<?= h((string)$p['phone']) ?>"></div>
                <div class="col-12 mb-r"><label>Kontaktná osoba</label><input name="contact_person" class="form-control" value="<?= h((string)$p['contact_person']) ?>"></div>
                <div class="col-12 mb-r"><label>Poznámka</label><textarea name="note" class="form-control" rows="2"><?= h((string)$p['note']) ?></textarea></div>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="pa" <?= (int)$p['is_active'] ? 'checked' : '' ?>>
                <label class="form-check-label" for="pa">Aktívny partner</label></div>
            </fieldset>
          </div>
        </div>
      </div></div>
      <?= modal_save_button() ?>
    </form>
    <?php if ((int)$p['id'] > 0): $keepDocs = Privacy::partnerHasRetainedDocs((int)$p['id']); ?>
    <div class="hx-panel mt-3">
      <div class="hx-panel-head"><i class="fa-solid fa-user-shield"></i> Osobné údaje (žiadosť partnera)</div>
      <div class="hx-panel-body">
        <div class="hx-gd-row">
          <div><b>Export údajov</b><span>Údaje partnera, jeho doklady a objednávky v súbore JSON.</span></div>
          <form method="post" action="<?= url('partners') ?>"><?= csrf_field() ?>
            <input type="hidden" name="act" value="gdpr_export"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <button class="hx-btn hx-btn-line hx-btn-sm"><i class="fa-solid fa-download"></i> Stiahnuť</button></form>
        </div>
        <form method="post" action="<?= url('partners') ?>" class="hx-gd-danger">
          <?= csrf_field() ?>
          <input type="hidden" name="act" value="gdpr_anon"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <b>Anonymizovať</b>
          <?php if ($keepDocs): ?>
            <span>Partner má doklady z posledných <?= Privacy::RETENTION_YEARS ?> rokov, ktoré treba uchovať.
              Vymaže sa len kontaktná osoba, e-mail, telefón, poznámka a dodacie adresy na objednávkach.
              Názov, adresa a IČO zostanú. <b>Nedá sa vrátiť.</b></span>
          <?php else: ?>
            <span>Vymaže sa názov, adresa, IČO, DIČ, kontakty a dodacie adresy; partner sa zneaktívni.
              Staré doklady zostanú pod názvom „Anonymizovaný partner“. <b>Nedá sa vrátiť.</b></span>
          <?php endif; ?>
          <label class="mt-2">Na potvrdenie napíšte <code>ANONYMIZOVAŤ</code></label>
          <div class="d-flex gap-2" style="max-width:420px">
            <input type="text" name="confirm" class="form-control form-control-sm" autocomplete="off" required>
            <button class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger">Anonymizovať</button>
          </div>
        </form>
      </div>
    </div>
    <?php endif; ?>
    <?php
    include __DIR__ . '/../views/footer.php';
    return;
}

/* ---------- zoznam ---------- */
$q       = get_str('q');
$ptype   = get_str('ptype');
$grid = new GridQuery([
    'code'   => ['sql' => 'pa.code',  'type' => 'text'],
    'name'   => ['sql' => 'pa.name',  'type' => 'text'],
    'ptype'  => ['sql' => 'pa.partner_type', 'type' => 'enum',
                 'enum' => ['SUPPLIER' => 'Dodávateľ', 'CUSTOMER' => 'Odberateľ',
                            'BOTH' => 'Dodávateľ aj odberateľ']],
    'ico'    => ['sql' => 'pa.ico',   'type' => 'text'],
    'city'   => ['sql' => 'pa.city',  'type' => 'text'],
    'email'  => ['sql' => 'pa.email', 'type' => 'text'],
    'phone'  => ['sql' => 'pa.phone', 'type' => 'text'],
    'docs'   => ['sql' => 'doc_count', 'type' => 'number', 'having' => true],
    'active' => ['sql' => 'pa.is_active', 'type' => 'enum',
                 'enum' => ['1' => 'Aktívny', '0' => 'Neaktívny']],
]);
$perPage = $grid->perPage();
$page    = $grid->page();

$where  = ['pa.company_id = :c'];
$params = ['c' => $cid];
if ($q !== '') {
    $where[] = '(pa.code LIKE :q1 OR pa.name LIKE :q2 OR pa.ico LIKE :q3 OR pa.city LIKE :q4)';
    $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = '%' . $q . '%';
}
if (in_array($ptype, ['SUPPLIER', 'CUSTOMER', 'BOTH'], true)) {
    $where[] = 'pa.partner_type = :pt';
    $params['pt'] = $ptype;
}
$whereSql = implode(' AND ', $where) . $grid->whereSql($params);
$base   = "FROM partners pa WHERE $whereSql";
$having = $grid->havingSql($params, '');

$rows = DB::all(
    "SELECT pa.*, (SELECT COUNT(*) FROM documents d WHERE d.partner_id = pa.id) AS doc_count
     $base $having ORDER BY " . $grid->orderSql('pa.name ASC') . $grid->limitSql(),
    $params
);
$total = $having === ''
    ? (int)DB::val("SELECT COUNT(*) $base", $params, 0)
    : (int)DB::val("SELECT COUNT(*) FROM (SELECT pa.id,
           (SELECT COUNT(*) FROM documents d WHERE d.partner_id = pa.id) AS doc_count
           $base $having) t", $params, 0);

$typeNames = ['SUPPLIER' => 'Dodávateľ', 'CUSTOMER' => 'Odberateľ', 'BOTH' => 'Dodávateľ aj odberateľ'];
$flt = ['q' => $q, 'ptype' => $ptype] + $grid->queryArgs();

$PAGE_TITLE = 'Partneri';
$PAGE_ICON  = 'users';
$PAGE_SUBTITLE = 'dodávatelia a odberatelia';
$paT = [];
foreach (['SUPPLIER' => 'truck-ramp-box', 'CUSTOMER' => 'cart-shopping', 'BOTH' => 'right-left'] as $k => $ic) {
    $paT[] = [$ic, $typeNames[$k], url('partners', ['ptype' => $ptype === $k ? '' : $k, 'q' => $q]), 'small', null,
              'on' => $ptype === $k];
}
$paT[] = ['list', 'Všetci', url('partners'), 'small', null];
$RIBBON['actions'] = [['Zobraziť', $paT]];
include __DIR__ . '/../views/header.php';
?>
<?php
$GRID_Q    = $grid;
$GRID_PAGE = 'partners';
$GRID_KEEP = ['q' => $q, 'ptype' => $ptype];
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_PAGE = 'partners';
    $GRID_KEEP = ['q' => $q, 'ptype' => $ptype];
    $GRID_COLS = [
        'code'   => ['Kód',      'width' => 100],
        'name'   => ['Názov'],
        'ptype'  => ['Typ',      'width' => 170],
        'ico'    => ['IČO',      'width' => 100],
        'city'   => ['Mesto',    'width' => 140],
        'email'  => ['E-mail',   'width' => 170],
        'phone'  => ['Telefón',  'width' => 120],
        'docs'   => ['Dokladov', 'width' => 80, 'num' => true],
        'active' => ['Stav',     'width' => 90],
        '__act'  => ['Akcie',    'width' => 90],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="10" class="hx-empty">Neboli nájdení žiadni partneri.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr <?= (int)$r['is_active'] === 0 ? 'style="opacity:.55"' : '' ?>>
        <td><strong><?= h($r['code']) ?></strong></td>
        <td><?= h($r['name']) ?></td>
        <td><?= h($typeNames[$r['partner_type']] ?? '') ?></td>
        <td><?= h((string)$r['ico']) ?></td>
        <td><?= h((string)$r['city']) ?></td>
        <td><?= h((string)$r['email']) ?></td>
        <td><?= h((string)$r['phone']) ?></td>
        <td class="hx-num"><a href="<?= url('documents', ['partner' => $r['id']]) ?>"><?= (int)$r['doc_count'] ?></a></td>
        <td><?= (int)$r['is_active'] ? '<span class="hx-status st-posted">Aktívny</span>' : '<span class="hx-status st-cancelled">Neaktívny</span>' ?></td>
        <td>
          <?php if (Auth::can('partner.edit')): ?>
            <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= url('partners', ['a' => 'edit', 'id' => $r['id']]) ?>" data-modal="Partner"><i class="fa-solid fa-pen"></i></a>
            <form method="post" action="<?= url('partners', ['a' => 'delete']) ?>" class="d-inline">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1" title="Zmazať"
                      data-confirm="Zmazať partnera <?= h($r['name']) ?>?"><i class="fa-solid fa-trash"></i></button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= paginator($total, $page, $perPage, 'partners', $flt) ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
