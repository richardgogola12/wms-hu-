<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
$cid = Auth::companyId();
$uid = Auth::id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('admin.company');
    $act = post_str('act');

    if ($act === 'save') {
        $name = post_str('name');
        if ($name === '') {
            flash('danger', 'Názov spoločnosti je povinný.');
            redirect(url('company'));
        }
        DB::update('companies', [
            'name'       => $name,
            'ico'        => post_str('ico') ?: null,
            'dic'        => post_str('dic') ?: null,
            'ic_dph'     => post_str('ic_dph') ?: null,
            'street'     => post_str('street') ?: null,
            'city'       => post_str('city') ?: null,
            'zip'        => post_str('zip') ?: null,
            'country'    => post_str('country') ?: 'Slovensko',
            'phone'      => post_str('phone') ?: null,
            'email'      => post_str('email') ?: null,
            'currency'   => post_str('currency') ?: 'EUR',
            'valuation_method' => post_str('valuation_method') === 'FIFO' ? 'FIFO' : 'AVG',
            'home_currency_id' => post_int('home_currency_id') ?: null,
            'locked_until' => post_str('locked_until') ?: null,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $cid]);
        $_SESSION['company_name'] = $name;
        Audit::log('COMPANY', $cid, 'UPDATE', 'Úprava údajov spoločnosti');
        flash('success', 'Údaje spoločnosti boli uložené.');
        redirect(url('company'));
    }

    if ($act === 'create') {
        $code = strtoupper(post_str('code'));
        $name = post_str('name');
        if (!preg_match('/^[A-Z0-9_-]{2,20}$/', $code) || $name === '') {
            flash('danger', 'Zadajte platný kód (2–20 znakov) a názov spoločnosti.');
            redirect(url('company'));
        }
        if ((int)DB::val('SELECT COUNT(*) FROM companies WHERE code = :c', ['c' => $code]) > 0) {
            flash('danger', 'Spoločnosť s týmto kódom už existuje.');
            redirect(url('company'));
        }
        foreach (['companies', 'warehouses'] as $lk) {      // nová firma má aj hlavný sklad
            if (($licErr = License::canAdd($lk)) !== '') {
                flash('danger', h($licErr));
                redirect(url('company'));
            }
        }
        DB::begin();
        try {
            $newId = Auth::createCompany([
                'code' => $code,
                'name' => $name,
                'ico'  => post_str('ico'),
                'dic'  => post_str('dic'),
                'city' => post_str('city'),
            ]);
            $adminRoleId = (int)DB::val("SELECT id FROM roles WHERE code = 'ADMIN' AND company_id IS NULL");
            DB::insert('user_companies', [
                'user_id' => $uid, 'company_id' => $newId, 'role_id' => $adminRoleId, 'is_default' => 0,
            ]);
            DB::commit();
            Audit::log('COMPANY', $newId, 'CREATE', 'Vytvorenie novej spoločnosti ' . $name);
            flash('success', 'Spoločnosť <strong>' . h($name) . '</strong> bola vytvorená vrátane hlavného skladu a číselných radov.');
        } catch (Throwable $e) {
            DB::rollback();
            flash('danger', 'Chyba pri vytváraní: ' . h($e->getMessage()));
        }
        redirect(url('company'));
    }
}

$co = Auth::company();
$myCompanies = DB::all(
    'SELECT c.id, c.code, c.name, c.city, c.is_active, r.name AS role_name,
            (SELECT COUNT(*) FROM warehouses w WHERE w.company_id = c.id) AS wh_count,
            (SELECT COUNT(*) FROM products p WHERE p.company_id = c.id) AS prod_count,
            (SELECT COUNT(*) FROM documents d WHERE d.company_id = c.id) AS doc_count
     FROM user_companies uc
     JOIN companies c ON c.id = uc.company_id
     JOIN roles r ON r.id = uc.role_id
     WHERE uc.user_id = :u ORDER BY c.name',
    ['u' => $uid]
);

$PAGE_TITLE = 'Spoločnosti';
$PAGE_ICON  = 'building';
include __DIR__ . '/../views/header.php';
?>
<div class="row g-2">
  <div class="col-lg-7">
    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="save">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-building-shield"></i> Údaje aktuálnej spoločnosti
          <span class="ms-auto text-muted" style="font-weight:400">kód: <?= h((string)$co['code']) ?></span></div>
        <div class="hx-panel-body">
          <div class="row">
            <div class="col-12 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="150" value="<?= h((string)$co['name']) ?>"></div>
            <div class="col-md-4 mb-r"><label>IČO</label><input name="ico" class="form-control" value="<?= h((string)$co['ico']) ?>"></div>
            <div class="col-md-4 mb-r"><label>DIČ</label><input name="dic" class="form-control" value="<?= h((string)$co['dic']) ?>"></div>
            <div class="col-md-4 mb-r"><label>IČ DPH</label><input name="ic_dph" class="form-control" value="<?= h((string)$co['ic_dph']) ?>"></div>
            <div class="col-12 mb-r"><label>Ulica</label><input name="street" class="form-control" value="<?= h((string)$co['street']) ?>"></div>
            <div class="col-md-3 mb-r"><label>PSČ</label><input name="zip" class="form-control" value="<?= h((string)$co['zip']) ?>"></div>
            <div class="col-md-5 mb-r"><label>Mesto</label><input name="city" class="form-control" value="<?= h((string)$co['city']) ?>"></div>
            <div class="col-md-4 mb-r"><label>Štát</label><input name="country" class="form-control" value="<?= h((string)$co['country']) ?>"></div>
            <div class="col-md-4 mb-r"><label>Telefón</label><input name="phone" class="form-control" value="<?= h((string)$co['phone']) ?>"></div>
            <div class="col-md-5 mb-r"><label>E-mail</label><input type="email" name="email" class="form-control" value="<?= h((string)$co['email']) ?>"></div>
            <div class="col-md-3 mb-r"><label>Domáca mena</label>
              <select name="home_currency_id" class="hx-sel form-select">
                <?php foreach (Money::all() as $cur): ?>
                  <option value="<?= (int)$cur['id'] ?>"
                    <?= (int)($co['home_currency_id'] ?? 0) === (int)$cur['id'] ? 'selected' : '' ?>>
                    <?= h($cur['code']) ?> – <?= h($cur['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <input type="hidden" name="currency" value="<?= h((string)$co['currency']) ?>">
              <div class="text-muted" style="font-size:11px">Číselník mien upravíte v
                <a href="<?= url('currencies') ?>">Číselníky → Meny</a>.</div>
            </div>
          </div>

          <fieldset class="hx-fieldset">
            <legend>Ocenenie zásob</legend>
            <div class="row align-items-start">
              <div class="col-md-4 mb-r">
                <label>Metóda ocenenia výdaja</label>
                <select name="valuation_method" class="form-select">
                  <option value="AVG"  <?= ($co['valuation_method'] ?? 'AVG') === 'AVG'  ? 'selected' : '' ?>>Vážený priemer</option>
                  <option value="FIFO" <?= ($co['valuation_method'] ?? 'AVG') === 'FIFO' ? 'selected' : '' ?>>FIFO – prvý dnu, prvý von</option>
                </select>
              </div>
              <div class="col-md-8 mb-r">
                <div class="text-muted" style="font-size:12px">
                  <strong>Vážený priemer</strong> prepočíta cenu zásoby pri každom príjme a výdaj
                  oceňuje touto priemernou cenou. <strong>FIFO</strong> vydáva v cenách
                  jednotlivých príjmov od najstaršieho – v období rastúcich cien vychádza
                  nižší náklad a vyšší zisk.
                  <br>Vrstvy príjmov systém vedie vždy, takže prepnutie
                  platí <strong>od najbližšieho výdaja</strong>; už zaúčtované doklady
                  sa spätne neprepočítavajú.
                </div>
              </div>
            </div>
          </fieldset>

          <fieldset class="hx-fieldset">
            <legend>Uzávierka obdobia</legend>
            <div class="row align-items-end">
              <div class="col-md-4 mb-r">
                <label>Uzavreté do dátumu</label>
                <input type="date" name="locked_until" class="form-control"
                       value="<?= h((string)($co['locked_until'] ?? '')) ?>">
              </div>
              <div class="col-md-8 mb-r">
                <div class="text-muted" style="font-size:12px">
                  Doklady s dátumom do tohto dňa <strong>nebude možné zaúčtovať ani stornovať</strong>.
                  Nastavte po odovzdaní podkladov účtovníkovi, aby sa už uzavretý mesiac nedal spätne meniť.
                  Prázdne pole = bez obmedzenia.
                  <?php if (!empty($co['locked_until'])): ?>
                    <div class="mt-1 text-danger"><i class="fa-solid fa-lock"></i>
                      Aktuálne uzavreté do <strong><?= h(fmt_date($co['locked_until'])) ?></strong>.</div>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </fieldset>
          <button class="btn btn-sm btn-success" data-hotkey-save><i class="fa-solid fa-check"></i> Uložiť údaje</button>
        </div>
      </div>
    </form>
  </div>

  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-city"></i> Moje spoločnosti</div>
      <div class="hx-grid-wrap">
        <table class="hx-grid">
          <thead><tr><th style="width:80px">Kód</th><th>Názov</th><th style="width:130px">Rola</th>
            <th style="width:60px" class="hx-num">Skl.</th><th style="width:70px" class="hx-num">Kariet</th>
            <th style="width:70px" class="hx-num">Dokl.</th><th style="width:70px"></th></tr></thead>
          <tbody>
          <?php foreach ($myCompanies as $c): ?>
            <tr <?= (int)$c['id'] === $cid ? 'style="background:#cfe3f5"' : '' ?>>
              <td><strong><?= h($c['code']) ?></strong></td>
              <td><?= h($c['name']) ?></td>
              <td><?= h((string)$c['role_name']) ?></td>
              <td class="hx-num"><?= (int)$c['wh_count'] ?></td>
              <td class="hx-num"><?= (int)$c['prod_count'] ?></td>
              <td class="hx-num"><?= (int)$c['doc_count'] ?></td>
              <td><?php if ((int)$c['id'] !== $cid): ?>
                <a class="btn btn-sm btn-outline-primary py-0 px-1" href="<?= h(switch_company_url((int)$c['id'])) ?>"
                   title="Prepnúť"><i class="fa-solid fa-right-left"></i></a>
              <?php else: ?><span class="hx-status st-posted">Aktuálna</span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <form method="post" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="create">
      <div class="hx-panel">
        <div class="hx-panel-head"><i class="fa-solid fa-building-circle-arrow-right"></i> Založiť novú spoločnosť</div>
        <div class="hx-panel-body">
          <p class="text-muted" style="font-size:12px">
            Vytvorí sa samostatná spoločnosť s vlastným hlavným skladom, lokáciami, číselnými radmi
            a kategóriami. Vy budete jej administrátorom.
          </p>
          <div class="row">
            <div class="col-4 mb-r"><label class="hx-req">Kód</label>
              <input name="code" class="form-control" required maxlength="20" style="text-transform:uppercase"></div>
            <div class="col-8 mb-r"><label class="hx-req">Názov</label>
              <input name="name" class="form-control" required maxlength="150"></div>
            <div class="col-4 mb-r"><label>IČO</label><input name="ico" class="form-control"></div>
            <div class="col-4 mb-r"><label>DIČ</label><input name="dic" class="form-control"></div>
            <div class="col-4 mb-r"><label>Mesto</label><input name="city" class="form-control"></div>
          </div>
          <button class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> Vytvoriť spoločnosť</button>
        </div>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
