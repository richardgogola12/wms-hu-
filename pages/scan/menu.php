<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – hlavné menu.
 *
 * Rozloženie aj poradie zodpovedá SD Clientovi: dve dlaždice vedľa seba,
 * každá s ikonou, číslo je zároveň klávesová skratka pre čítačky
 * s fyzickou klávesnicou. Voľby, na ktoré obsluha nemá právo, zostávajú
 * viditeľné, ale zošednuté – skladník tak vidí rovnaké menu ako kolega
 * a vie sa opýtať, prečo mu niečo nejde.
 */
$whRow = scan_wh_row();

$items = [
    ['Príjem..',            'in',     surl('receipt'),   Auth::canDoc('PR', 'view')],
    ['Výdaj..',             'out',    surl('issue'),     Auth::canDoc('VY', 'view')],
    ['Zmena umiestnenia..', 'move',   surl('move'),      Auth::canDoc('PP', 'edit')],
    ['Kontrola..',          'check',  surl('check'),     Auth::can('stock.view')],
    ['Inventúra',           'inv',    surl('inv'),       Auth::can('inventory.edit')],
    ['Zmena skladu',        'wh',     surl('warehouse'), true],
    ['Odhlásenie',          'logout', 'logout.php',      true],
];

$SC_TITLE  = app_name();
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';
?>

<?php if (!$whRow): ?>
  <div class="sc-flash sc-err" data-flash="err">Nie je zvolený sklad – vyberte ho cez Zmena skladu.</div>
<?php endif; ?>

<div class="sc-grid" data-menu>
  <?php foreach ($items as $i => [$label, $icon, $url, $allowed]):
      $n = $i + 1;
      $logout = $url === 'logout.php'; ?>
    <?php if ($allowed): ?>
      <a class="sc-tile ico<?= $logout ? ' orange' : '' ?>" href="<?= h($url) ?>"
         data-menu-key="<?= $n ?>"
         <?= $logout ? 'data-confirm="Odhlásiť sa z terminálu?"' : '' ?>>
        <?= scan_icon($icon) ?>
        <span class="lb"><?= $n ?>-<?= h($label) ?></span>
      </a>
    <?php else: ?>
      <span class="sc-tile ico off"><?= scan_icon($icon) ?>
        <span class="lb"><?= $n ?>-<?= h($label) ?></span></span>
    <?php endif; ?>
  <?php endforeach; ?>
</div>

<button class="sc-btn light sm" id="scInstall" hidden>
  Nainštalovať na plochu
</button>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
