<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Terminál – menej časté úkony a nastavenia, mimo hlavného toku */
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (post_str('act') === 'fast') {
        scan_fast_set(post_int('on') === 1);
        flash('success', scan_fast()
            ? 'Rýchly režim zapnutý – sken rovno odpíše celé zostávajúce množstvo.'
            : 'Rýchly režim vypnutý – po každom skene sa opýtame na množstvo.');
    }
    header('Location: ' . surl('more'));
    exit;
}

$SC_TITLE  = 'Nastavenia';
$SC_CAMERA = false;
include __DIR__ . '/../../views/scan_header.php';
?>

<div class="sc-label">Skenovanie</div>
<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="fast">
  <input type="hidden" name="on" value="<?= scan_fast() ? 0 : 1 ?>">
  <button class="sc-tile low" style="width:100%;min-height:76px">
    <span class="ic"><?= scan_fast() ? '&#10003;' : '&#9744;' ?></span>
    <span class="tx" style="text-align:left">
      RÝCHLY REŽIM
      <span class="t2"><?= scan_fast()
          ? 'zapnutý – sken odpíše celé zostávajúce množstvo'
          : 'vypnutý – vždy sa pýtame na množstvo' ?></span>
    </span>
  </button>
</form>

<?php if (Auth::can('product.edit') || Auth::can('warehouse.edit')): ?>
  <div class="sc-label">Zakladanie (bežne sa robí na PC)</div>
  <?php if (Auth::can('product.edit')): ?>
    <a class="sc-tile low" href="<?= surl('newitem') ?>" style="min-height:66px">
      <span class="lb">Nový tovar
        <span class="n">keď príde neznámy tovar</span></span>
    </a>
  <?php endif; ?>
  <?php if (Auth::can('warehouse.edit')): ?>
    <a class="sc-tile low" href="<?= surl('newloc') ?>" style="min-height:66px">
      <span class="lb">Nová lokácia
        <span class="n">založenie regálu priamo pri ňom</span></span>
    </a>
  <?php endif; ?>
<?php endif; ?>

<div class="sc-actions right"><a class="sc-btn narrow" href="<?= surl('menu') ?>">Späť</a></div>

<?php ?>
 <div class="sc-bar">
   <a class="sc-btn third" style="margin-left:auto" href="<?= surl('menu') ?>">Späť</a>
 </div>
 <?php
 include __DIR__ . '/../../views/scan_footer.php'; ?>
