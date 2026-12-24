<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – hlavné menu.
 *
 * Veľké dlaždice dve vedľa seba, každá s ikonou; číslo je zároveň
 * klávesová skratka pre čítačky s fyzickou klávesnicou. Ukážu sa len
 * činnosti, ktoré obsluha smie – nastavuje ich správca v Používateľoch.
 */
$whRow = scan_wh_row();

/* Dlaždice sa ukážu len tie, ktoré obsluha smie (rola + nastavenie
   skenera v Používateľoch). Inventúra len vtedy, keď na sklade aspoň
   jedna beží – inak by dlaždica viedla do prázdna. */
$invRunning = scan_wh() > 0 && (int)DB::val(
    "SELECT COUNT(*) FROM inventories WHERE company_id = :c AND warehouse_id = :w AND status IN ('OPEN','COUNTING')",
    ['c' => Auth::companyId(), 'w' => scan_wh()], 0) > 0;

$items = array_values(array_filter([
    ['Príjem',            'in',     surl('receipt'),   Scanners::can('PR')],
    ['Výdaj',             'out',    surl('issue'),     Scanners::can('VY')],
    ['Zmena umiestnenia', 'move',   surl('move'),      Scanners::can('PP')],
    ['Kontrola',          'check',  surl('check'),     Scanners::can('KO')],
    ['Inventúra',         'inv',    surl('inv'),       Scanners::can('INV') && $invRunning],
    ['Zmena skladu',      'wh',     surl('warehouse'), true],
    ['Odhlásenie',        'logout', 'logout.php',      true],
], static fn($i) => $i[3]));

$SC_TITLE  = app_name();
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php if (!$whRow): ?>
  <div class="sc-flash sc-err" data-flash="err">Nie je zvolený sklad – vyberte ho cez Zmena skladu.</div>
<?php endif; ?>

<div class="sc-grid sc-home" data-menu>
  <?php foreach ($items as $i => [$label, $icon, $url]):
      $n = $i + 1;
      $logout = $url === 'logout.php'; ?>
    <a class="sc-tile ico<?= $logout ? ' orange' : '' ?>" href="<?= h($url) ?>"
       data-menu-key="<?= $n ?>"
       <?= $logout ? 'data-confirm="Odhlásiť sa z terminálu?"' : '' ?>>
      <?= scan_icon($icon) ?>
      <span class="lb"><span class="kn"><?= $n ?></span><?= h($label) ?></span>
    </a>
  <?php endforeach; ?>
</div>

<button type="button" class="sc-appset" data-app-settings hidden>Nastavenia aplikácie</button>

<button class="sc-btn light sm" id="scInstall" hidden>
  Nainštalovať na plochu
</button>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
