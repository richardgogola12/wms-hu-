<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Licencia, názov a logo systému (právo admin.license).
 *
 * Licenčný kód vydáva licenčný portál predajcu; tu sa zadá a overí.
 * Názov a logo sa ukazujú v hlavičke, na prihlásení, na tlačových
 * dokladoch a v skeneri (aj v aplikácii pre Android).
 */
Auth::require('admin.license');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'license') {
        $res = License::install(post_str('code'));
        flash($res['ok'] ? 'success' : 'danger', h($res['message']));
    }

    if ($act === 'checkin') {
        $res = License::checkin(true);
        flash($res['ok'] ? 'success' : 'warning', h($res['message']));
    }

    if ($act === 'portal') {
        $u = trim(post_str('portal'));
        if ($u !== '' && !preg_match('#^https?://[^\s]+$#i', $u)) {
            flash('danger', 'Adresa portálu musí začínať https://');
        } else {
            SysConf::set('license.portal', $u !== '' ? rtrim($u, '/') : null);
            flash('success', 'Adresa licenčného portálu bola uložená.');
        }
    }

    if ($act === 'brand') {
        $name = trim(post_str('brand_name'));
        if (mb_strlen($name) > 40) {
            flash('danger', 'Názov môže mať najviac 40 znakov.');
            redirect(url('license'));
        }
        SysConf::set('brand.name', $name !== '' ? $name : null);
        $f = $_FILES['logo'] ?? null;
        if ($f && (int)$f['error'] === UPLOAD_ERR_OK && (int)$f['size'] > 0) {
            $err = brand_logo_store((string)$f['tmp_name'], (int)$f['size']);
            if ($err !== '') {
                flash('danger', h($err));
                redirect(url('license'));
            }
        }
        if (post_int('logo_remove')) {
            SysConf::set('brand.logo', null);
        }
        Audit::log('SYSTEM', 0, 'BRAND', 'Názov systému: ' . ($name !== '' ? $name : 'WMS (predvolený)'));
        flash('success', 'Názov a logo boli uložené.');
    }
    redirect(url('license'));
}

$lic   = License::current();
$usage = License::usage();

$PAGE_TITLE    = 'Licencia a značka';
$PAGE_ICON     = 'key';
$PAGE_SUBTITLE = 'licenčný kód, moduly, limity, názov a logo systému';
include __DIR__ . '/../views/header.php';

$badge = ['trial' => 'st-confirmed', 'licensed' => 'st-posted', 'expired' => 'st-cancelled', 'invalid' => 'st-cancelled'][$lic['mode']] ?? '';
?>

<?php if ($lic['warn'] !== ''): ?>
  <div class="alert <?= $lic['blocked'] ? 'alert-danger' : 'alert-warning' ?> hx-alert">
    <i class="fa-solid fa-<?= $lic['blocked'] ? 'lock' : 'triangle-exclamation' ?>"></i> <?= h($lic['warn']) ?>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-xl-7">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-key"></i> Stav licencie
        <span class="hx-status <?= $badge ?> ms-2"><?= h(License::modeLabel($lic['mode'])) ?></span></div>
      <div class="hx-panel-body">
        <table class="table table-sm mb-3" style="max-width:640px">
          <?php if ($lic['lic'] !== ''): ?>
            <tr><td class="text-muted" style="width:200px">Číslo licencie</td><td><b><?= h($lic['lic']) ?></b></td></tr>
            <tr><td class="text-muted">Zákazník</td><td><?= h($lic['cust']) ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Platnosť</td>
              <td><?= $lic['until'] ? 'do ' . h(fmt_date($lic['until'])) . ($lic['days_left'] !== null && $lic['days_left'] >= 0
                     ? ' <span class="text-muted">(' . (int)$lic['days_left'] . ' dní)</span>' : '') : 'trvalá' ?></td></tr>
          <?php if ($lic['domain'] !== ''): ?>
            <tr><td class="text-muted">Doména</td><td><?= h($lic['domain']) ?></td></tr>
          <?php endif; ?>
          <tr><td class="text-muted">Odtlačok kľúča predajcu</td><td><code><?= h(License::keyFingerprint()) ?></code>
            <span class="text-muted small">– musí sa zhodovať s odtlačkom v licenčnom portáli</span></td></tr>
          <tr><td class="text-muted">ID inštalácie</td><td><code><?= h(SysConf::installId()) ?></code>
              <span class="text-muted" style="font-size:12px">– pošlite predajcovi pri objednávke</span></td></tr>
          <tr><td class="text-muted">Doména systému</td><td><?= h(License::host()) ?></td></tr>
          <tr><td class="text-muted">Posledné hlásenie portálu</td>
              <td><?= h(SysConf::get('license.last_checkin') ?: '—') ?>
                <?= SysConf::get('license.remote_status') !== '' ? ' · stav <b>' . h(SysConf::get('license.remote_status')) . '</b>' : '' ?></td></tr>
        </table>

        <h6 class="mb-2">Moduly</h6>
        <div class="row g-2 mb-3">
          <?php foreach (License::MODULES as $k => [$nm, $desc]): $on = License::has($k); ?>
            <div class="col-md-6"><div class="d-flex gap-2 align-items-start" style="opacity:<?= $on ? '1' : '.5' ?>">
              <i class="fa-solid <?= $on ? 'fa-circle-check text-success' : 'fa-circle-xmark text-muted' ?>" style="margin-top:3px"></i>
              <div><b><?= h($nm) ?></b><div class="text-muted" style="font-size:12px"><?= h($desc) ?></div></div>
            </div></div>
          <?php endforeach; ?>
        </div>

        <h6 class="mb-2">Limity a využitie</h6>
        <table class="table table-sm" style="max-width:520px">
          <thead><tr><th></th><th class="text-end">Využité</th><th class="text-end">Licencia</th></tr></thead>
          <?php foreach (['users' => 'Aktívni používatelia', 'scanners' => 'Skenery (zariadenia)',
                          'warehouses' => 'Aktívne sklady', 'companies' => 'Spoločnosti'] as $k => $nm):
              $lim = (int)($lic['limits'][$k] ?? 0); $u = (int)($usage[$k] ?? 0); ?>
            <tr><td><?= h($nm) ?></td>
                <td class="text-end <?= $lim > 0 && $u > $lim ? 'text-danger fw-bold' : '' ?>"><?= $u ?></td>
                <td class="text-end"><?= $lim > 0 ? $lim : 'bez obmedzenia' ?></td></tr>
          <?php endforeach; ?>
        </table>
        <?php if ($licOver = License::overLimits()): ?>
          <div class="alert alert-warning py-2 small">
            <b>Prekročený limit:</b> <?= h(implode(' ', $licOver)) ?><br>
            Prihlásiť sa môže len toľko používateľov, koľko licencia dovoľuje (správcovia systému vždy, ostatní
            v poradí, ako boli založení); skenery nad limit nedostanú prístup. Deaktivujte nepoužívané účty
            (<a href="<?= url('users') ?>">Používatelia</a>) a zariadenia (<a href="<?= url('scanners') ?>">Skenery</a>),
            alebo rozšírte licenciu.
          </div>
        <?php endif; ?>
        <p class="text-muted small mb-2">Zmenu licencie v licenčnom portáli systém prevezme hneď (portál ju sem pošle);
          inak pri hlásení portálu, ktoré prebieha každú hodinu.</p>

        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="act" value="checkin">
          <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-arrows-rotate"></i> Nahlásiť sa portálu teraz</button>
        </form>
      </div>
    </div>

    <div class="hx-panel mt-3">
      <div class="hx-panel-head"><i class="fa-solid fa-unlock-keyhole"></i> Zadať licenčný kód</div>
      <div class="hx-panel-body">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="license">
          <textarea name="code" class="form-control mb-2" rows="5" required spellcheck="false"
                    style="font-family:monospace;font-size:12px" placeholder="WMS1.eyJ…"></textarea>
          <button class="btn btn-primary"><i class="fa-solid fa-check"></i> Aktivovať licenciu</button>
          <span class="text-muted ms-2" style="font-size:12px">Kód nájdete v PDF dokumente o licencii. Overí sa bez internetu.</span>
        </form>
      </div>
    </div>
  </div>

  <div class="col-xl-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-palette"></i> Názov a logo systému</div>
      <div class="hx-panel-body">
        <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="act" value="brand">
          <label>Názov systému</label>
          <input name="brand_name" class="form-control mb-1" maxlength="40" value="<?= h(SysConf::get('brand.name')) ?>"
                 placeholder="WMS">
          <div class="text-muted mb-3" style="font-size:12px">Ukazuje sa v hlavičke, na prihlásení, na dokladoch a v skeneri.
            Prázdne = WMS.</div>

          <label>Logo</label>
          <div class="d-flex align-items-center gap-3 mb-2">
            <div style="width:72px;height:72px;border:1px solid var(--hx-border);border-radius:12px;display:flex;align-items:center;justify-content:center;background:#fff">
              <?= app_logo_img(60) ?></div>
            <div class="text-muted" style="font-size:12px">PNG, JPG, WEBP alebo SVG, najviac 300 kB.<br>Najlepšie štvorcové, priehľadné pozadie.</div>
          </div>
          <input type="file" name="logo" class="form-control mb-2" accept="image/png,image/jpeg,image/webp,image/svg+xml">
          <?php if (brand_has_logo()): ?>
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="logo_remove" value="1" id="lr">
              <label class="form-check-label" for="lr">Odstrániť vlastné logo (vráti sa predvolená ikona)</label></div>
          <?php endif; ?>
          <button class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Uložiť názov a logo</button>
        </form>
      </div>
    </div>

    <div class="hx-panel mt-3">
      <div class="hx-panel-head"><i class="fa-solid fa-satellite-dish"></i> Licenčný portál</div>
      <div class="hx-panel-body">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="portal">
          <input name="portal" class="form-control mb-2" value="<?= h(SysConf::get('license.portal')) ?>"
                 placeholder="<?= h($lic['srv'] !== '' ? $lic['srv'] . ' (z licencie)' : 'https://licencie.vasafirma.sk') ?>">
          <button class="btn btn-sm btn-outline-primary">Uložiť adresu</button>
          <?php if ($lic['srv'] !== ''): ?>
            <div class="mt-2" style="font-size:12px">Adresa v licencii: <code><?= h($lic['srv']) ?></code>
              <?= SysConf::get('license.portal') !== '' ? ' – používa sa adresa zadaná tu.' : '' ?></div>
          <?php endif; ?>
          <div class="text-muted mt-2" style="font-size:12px">Každú hodinu sa systém nahlási portálu predajcu (počty používateľov,
            skenerov, verzia) a ten mu vráti stav licencie alebo obnovený kód. Bez internetu licencia platí ďalej.
            Adresu netreba vypĺňať, ak je v licencii.</div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
