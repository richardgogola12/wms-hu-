<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Formulár, do ktorého patria políčka filtra z `grid_filters.php`.
 *
 * Políčka sú vnútri tabuľky a formulár nesmie byť rodičom `<table>` –
 * HTML to nedovoľuje a prehliadač by ho vytiahol von. Preto stojí
 * formulár samostatne a políčka sa k nemu hlásia atribútom `form`.
 *
 * Vkladá sa hneď pred `<div class="hx-panel">` s mriežkou:
 *
 *   $GRID_PAGE = 'products';
 *   $GRID_KEEP = ['type' => $type];
 *   include __DIR__ . '/../views/grid_form.php';
 */
$gfFormPage = $GRID_PAGE ?? ($CURRENT_PAGE ?? '');
$gfFormKeep = $GRID_KEEP ?? [];
?>
<form method="get" action="index.php" id="hxGridFilter" class="hx-grid-filter-form">
  <input type="hidden" name="p" value="<?= h($gfFormPage) ?>">
  <?php foreach ($gfFormKeep as $gfFk => $gfFv): ?>
    <input type="hidden" name="<?= h((string)$gfFk) ?>" value="<?= h((string)$gfFv) ?>">
  <?php endforeach; ?>
  <?php if (!empty($GRID_Q) && $GRID_Q instanceof GridQuery && $GRID_Q->sortColumn() !== ''): ?>
    <input type="hidden" name="sc" value="<?= h($GRID_Q->sortColumn()) ?>">
    <input type="hidden" name="sd" value="<?= h($GRID_Q->sortDir()) ?>">
  <?php endif; ?>
  <?php if (!empty($GRID_Q) && $GRID_Q instanceof GridQuery && $GRID_Q->perPage() !== 50): ?>
    <input type="hidden" name="per" value="<?= (int)$GRID_Q->perPage() ?>">
  <?php endif; ?>
</form>
