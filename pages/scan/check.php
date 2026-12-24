<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – Kontrola.
 *
 * Štyri otázky, na ktoré skladník v hale potrebuje odpoveď:
 *   1 čo je to za tovar a koľko ho je
 *   2 kde všade ten tovar leží (naprieč skladmi)
 *   3 čo leží na tomto regáli
 *   4 čo mám rozpracované
 */
Auth::require('stock.view');

$SC_TITLE  = 'Kontrola';
$SC_CAMERA = false;
$whRow = scan_wh_row();
include __DIR__ . '/../../views/scan_header.php';

$items = [
    ['Kontrola čiarového kódu tovaru', surl('stock')],
    ['Kontrola umiestnenia tovaru',    surl('find')],
    ['Kontrola tovaru na umiestnení',  surl('loc')],
    ['Rozpracované doklady',           surl('open')],
];
?>

<div class="sc-menu1" data-menu>
  <?php foreach ($items as $i => [$label, $url]): $n = $i + 1; ?>
    <a class="sc-tile wide" href="<?= h($url) ?>" data-menu-key="<?= $n ?>">
      <span class="lb"><?= $n ?>-<?= h($label) ?></span>
    </a>
  <?php endforeach; ?>
</div>

<div class="sc-bar">
  <span class="grow" style="text-align:center;align-self:center">
    <?= h((string)($whRow['name'] ?? 'Sklad')) ?>
  </span>
  <a class="sc-btn fix" href="<?= surl('menu') ?>" data-menu-key="5">5-Späť</a>
</div>

<?php include __DIR__ . '/../../views/scan_footer.php'; ?>
