<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Terminál – rýchle založenie lokácie priamo pri regáli */
Auth::require('warehouse.edit');
$cid = Auth::companyId();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'scan') {
        $code = post_str('code');
        $exist = scan_find_location($code);
        if ($exist) {
            flash('info', 'Lokácia <b>' . h((string)$exist['code']) . '</b> už existuje.');
            header('Location: ' . surl('loc', ['id' => (int)$exist['id']]));
            exit;
        }
        header('Location: ' . surl('newloc', ['code' => $code]));
        exit;
    }

    if ($act === 'create') {
        $code = mb_strtoupper(post_str('code'));
        if ($code === '') {
            flash('danger', 'Zadajte kód lokácie.');
            header('Location: ' . surl('newloc'));
            exit;
        }
        if ((int)DB::val('SELECT COUNT(*) FROM locations WHERE warehouse_id = :w AND code = :k',
                         ['w' => scan_wh(), 'k' => $code]) > 0) {
            flash('danger', 'Lokácia <b>' . h($code) . '</b> na tomto sklade už existuje.');
            header('Location: ' . surl('newloc'));
            exit;
        }
        $id = DB::insert('locations', [
            'warehouse_id' => scan_wh(),
            'code'         => $code,
            'name'         => post_str('name') ?: null,
            'zone'         => post_str('zone') ?: null,
            'is_active'    => 1,
        ]);
        Audit::log('LOCATION', $id, 'CREATE', 'Terminál – založenie lokácie ' . $code);
        flash('success', 'Lokácia <b>' . h($code) . '</b> bola založená.');
        header('Location: ' . surl('loc', ['id' => $id]));
        exit;
    }
}

$prefill = mb_strtoupper(get_str('code'));

$SC_TITLE  = 'Nová lokácia';
$SC_CAMERA = true;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php scan_box([
    'label' => 'Naskenujte etiketu novej lokácie',
    'hint'  => 'Ak už existuje, zobrazí sa jej obsah',
]); ?>

<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="create">

  <div class="sc-label">Kód lokácie</div>
  <input type="text" name="code" class="sc-input" required autocapitalize="characters"
         autocomplete="off" placeholder="A-01-01" value="<?= h($prefill) ?>">

  <div class="sc-row">
    <div>
      <div class="sc-label">Zóna</div>
      <input type="text" name="zone" class="sc-input" style="height:52px;font-size:19px" autocomplete="off">
    </div>
    <div>
      <div class="sc-label">Popis</div>
      <input type="text" name="name" class="sc-input"
             style="height:52px;font-size:16px;text-align:left" autocomplete="off">
    </div>
  </div>

  <div style="height:10px"></div>
  <button class="sc-btn" style="min-height:62px;font-size:19px">&#10003; ZALOŽIŤ LOKÁCIU</button>
</form>

<div class="sc-card">
  <div class="sc-code" style="line-height:1.55">
    Lokácia vznikne na sklade <strong><?= h((string)(scan_wh_row()['code'] ?? '')) ?></strong>.
    Etiketu s čiarovým kódom si vytlačte v plnej verzii
    (Číselníky → Lokácie → Tlač etikiet). Väčší počet regálov naraz
    vytvoríte tam aj cez Hromadné vytvorenie.
  </div>
</div>

<?php ?>
 <div class="sc-bar">
   <a class="sc-btn third" style="margin-left:auto" href="<?= surl('more') ?>">Späť</a>
 </div>
 <?php
 include __DIR__ . '/../../views/scan_footer.php'; ?>
