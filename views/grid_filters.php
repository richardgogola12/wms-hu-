<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Hlavička mriežky s filtrom, ktorý beží na serveri.
 *
 * Vkladá sa namiesto ručne písaného `<thead>`:
 *
 *   $GRID_COLS = [
 *       'code' => ['Kód', 'width' => 120],
 *       'name' => ['Názov tovaru'],
 *       'qty'  => ['Množstvo', 'num' => true],
 *       null   => ['Akcie', 'width' => 90],      // null = nefiltruje sa
 *   ];
 *   $GRID_Q = $grid;          // inštancia GridQuery
 *   include __DIR__ . '/../views/grid_filters.php';
 *
 * Vykreslí tri riadky: názvy stĺpcov (klikacie, triedia), voľbu spôsobu
 * porovnania s ikonou a políčka na hodnoty. Formulár sa odošle sám
 * chvíľu po dopísaní – nie po každom písmene, aby sa server nezahltil.
 *
 * Premenné majú predponu `gf`, lebo šablóna beží v premenných stránky.
 */
$gfQ    = $GRID_Q ?? null;
$gfCols = $GRID_COLS ?? [];
if (!$gfQ instanceof GridQuery || !$gfCols) {
    return;
}
$gfPage = $GRID_PAGE ?? ($CURRENT_PAGE ?? '');
$gfKeep = $GRID_KEEP ?? [];   // čo si niesť ďalej (typ dokladu, zostava…)
?>
<thead>
  <tr>
    <?php foreach ($gfCols as $gfKey => $gfC):
        $gfLabel = (string)($gfC[0] ?? '');
        $gfW     = isset($gfC['width']) ? 'width:' . (int)$gfC['width'] . 'px' : '';
        $gfNum   = !empty($gfC['num']) ? ' hx-num' : '';
        /* Filtruje a triedi sa len to, čo GridQuery naozaj pozná.
           Stĺpce ako „Akcie" alebo políčko na označenie sem nepatria. */
        $gfSort  = in_array((string)$gfKey, $gfQ->columns(), true) ? (string)$gfKey : '';
        $gfOn    = $gfSort !== '' && $gfQ->sortColumn() === $gfSort;
        $gfDir   = $gfOn && $gfQ->sortDir() === 'ASC' ? 'DESC' : 'ASC';
    ?>
      <th class="<?= $gfNum ?><?= $gfSort !== '' ? ' hx-sortable' : '' ?><?= $gfOn ? ' sorted' : '' ?>"
          style="<?= $gfW ?>">
        <?php if ($gfSort !== ''): ?>
          <a href="<?= url($gfPage, $gfKeep + $gfQ->queryArgs() + ['sc' => $gfSort, 'sd' => $gfDir]) ?>">
            <?= h($gfLabel) ?>
            <?php if ($gfOn): ?>
              <i class="fa-solid fa-sort-<?= $gfQ->sortDir() === 'ASC' ? 'up' : 'down' ?>"></i>
            <?php endif; ?>
          </a>
        <?php else: ?>
          <?= h($gfLabel) ?>
        <?php endif; ?>
      </th>
    <?php endforeach; ?>
  </tr>

  <?php /* voľba spôsobu porovnania */ ?>
  <tr class="hx-gx-ops">
    <?php foreach ($gfCols as $gfKey => $gfC):
        if (!in_array((string)$gfKey, $gfQ->columns(), true)) {
            echo '<th></th>';
            continue;
        }
        $gfOp = $gfQ->opOf((string)$gfKey);
    ?>
      <th>
        <select name="o[<?= h((string)$gfKey) ?>]" class="hx-gx-op hx-sel-skip"
                form="hxGridFilter"
                aria-label="Spôsob porovnania v stĺpci <?= h((string)($gfC[0] ?? '')) ?>">
          <?php foreach ($gfQ->opsFor((string)$gfKey) as $gfO): ?>
            <option value="<?= h($gfO) ?>" <?= $gfOp === $gfO ? 'selected' : '' ?>
                    data-icon="<?= h(GridQuery::OP_ICONS[$gfO] ?? 'filter') ?>">
              <?= h(GridQuery::OPS[$gfO]) ?></option>
          <?php endforeach; ?>
        </select>
      </th>
    <?php endforeach; ?>
  </tr>

  <?php /* hodnoty */ ?>
  <tr class="hx-gx-filters">
    <?php foreach ($gfCols as $gfKey => $gfC):
        if (!in_array((string)$gfKey, $gfQ->columns(), true)) {
            echo '<th></th>';
            continue;
        }
        $gfVal  = $gfQ->valueOf((string)$gfKey);
        $gfOp   = $gfQ->opOf((string)$gfKey);
        $gfOff  = in_array($gfOp, ['empty', 'full'], true);
        $gfEnum = $gfQ->enumOf((string)$gfKey);
    ?>
      <th>
        <?php if ($gfEnum !== null): ?>
          <select name="f[<?= h((string)$gfKey) ?>]" class="hx-gx-f hx-sel-skip" form="hxGridFilter">
            <option value="">— všetko —</option>
            <?php foreach ($gfEnum as $gfEk => $gfEv): ?>
              <option value="<?= h((string)$gfEk) ?>" <?= $gfVal === (string)$gfEk ? 'selected' : '' ?>>
                <?= h((string)$gfEv) ?></option>
            <?php endforeach; ?>
          </select>
        <?php else: ?>
          <input type="<?= $gfQ->typeOf((string)$gfKey) === 'date' ? 'date' : 'search' ?>"
                 name="f[<?= h((string)$gfKey) ?>]" class="hx-gx-f" form="hxGridFilter"
                 value="<?= h($gfVal) ?>" <?= $gfOff ? 'disabled' : '' ?>
                 aria-label="Filter stĺpca <?= h((string)($gfC[0] ?? '')) ?>">
        <?php endif; ?>
      </th>
    <?php endforeach; ?>
  </tr>
</thead>
