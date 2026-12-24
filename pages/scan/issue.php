<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – menu Výdaj.
 *
 * Rovnaké rozloženie ako menu Príjem. Voľby, ktoré systém nerobí,
 * zostávajú zošednuté, nie skryté.
 */
/* Bránou je právo na výdajové doklady, nie prihlásenie – inak by sa do
   menu Výdaj dostal aj ten, kto nesmie vidieť ani jednu z volieb. */
Auth::require('doc.out.view');


$items = [
    ['Kontrola výdaja',      surl('tasks', ['t' => 'VY']), Auth::canDoc('VY', 'view'), 'wide'],
    ['Vlna vychystávania',   surl('wave'),                 Auth::can('wave.view'),     'wide'],
    ['Objednávky odberateľov', surl('sorders'),            Auth::can('sales.view'),    'wide'],
    ['Paleta (SSCC)',        surl('pallet'),               Auth::can('pallet.edit'),   'wide'],
];

$SC_TITLE  = 'Výdaj';
$SC_CAMERA = false;
$whRow = scan_wh_row();
include __DIR__ . '/../../views/scan_header.php';
?>

<div class="sc-grid" data-menu>
  <?php $n = 0; foreach ($items as [$label, $url, $allowed, $wide]):
      $cls = 'sc-tile low' . ($wide === 'wide' ? ' wide' : '');
      if ($allowed) {
          $n++; ?>
        <a class="<?= $cls ?>" href="<?= h((string)$url) ?>" data-menu-key="<?= $n ?>">
          <span class="lb"><?= $n ?>-<?= h($label) ?></span></a>
      <?php } else { ?>
        <span class="<?= $cls ?> off"><span class="lb"><?= h($label) ?></span></span>
      <?php }
  endforeach; ?>
</div>

<div class="sc-bar">
  <span class="grow" style="text-align:center;align-self:center">
    <?= h((string)($whRow['name'] ?? 'Sklad')) ?>
  </span>
  <a class="sc-btn orange fix" href="<?= surl('menu') ?>"><?= scan_icon('back') ?>Späť</a>
</div>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
