<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – menu Príjem.
 *
 * Rozloženie je prevzaté zo SD Clienta vrátane volieb, ktoré tento systém
 * zatiaľ nerobí. Zostávajú viditeľné a zošednuté, aby skladník videl
 * rovnaké menu ako na inom termináli a nehľadal, kam sa voľba stratila.
 */
/* Bránou je právo na príjmové doklady, nie prihlásenie – inak by sa do
   menu Príjem dostal aj ten, kto nesmie vidieť ani jednu z volieb. */
Auth::require('doc.in.view');


$items = [
    ['Kontrola príjmu', surl('tasks', ['t' => 'PR']), Auth::canDoc('PR', 'view'), 'wide'],
    /* Vratky od odberateľov prijíma tá istá obsluha tým istým postupom,
       len doklad je iného typu. Bez tejto voľby by sa reklamovaný tovar
       musel prevzať v kancelárii. */
    ['Vratky od odberateľov', surl('tasks', ['t' => 'VO']),
     Auth::canDoc('VO', 'view'), 'wide'],
];

$SC_TITLE  = 'Príjem';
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
