<?php defined('WMS_BOOTSTRAPPED') || exit; ?><?php if (is_fragment()): ?>
  </div><?php /* .hx-frag */ ?>
<?php return; endif; ?>
  </main>
</div>

<!-- ================= VÝBER PRACOVNÉHO SKLADU ================= -->
<?php
/* Okno sa plní až po otvorení (cez api&act=warehouses), aby sa zoznam
   skladov aj so stavmi nepočítal na každej stránke nanovo. */
?>
<div class="hx-modal" id="hxWarehouseModal" hidden>
  <div class="hx-modal-box" style="width:min(820px,94vw)">
    <div class="hx-modal-head">
      <i class="fa-solid fa-warehouse"></i> Výber pracovného skladu
      <button type="button" class="hx-modal-x" data-modal-close title="Zavrieť (Esc)">&times;</button>
    </div>
    <div class="hx-modal-body">
      <p class="text-muted" style="font-size:12px;margin:0 0 8px">
        Zvolený sklad platí pre celý systém – stav, doklady, inventúry aj objednávky
        sa ním zúžia. Voľba sa zapamätá aj na ďalšie prihlásenie.
      </p>
      <div id="hxWhList">
        <div class="text-muted" style="padding:12px">Načítavam sklady…</div>
      </div>
    </div>
  </div>
</div>

<script src="<?= asset('assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('assets/js/app.js') ?>"></script>
<script src="<?= asset('assets/js/select.js') ?>"></script>
<script src="<?= asset('assets/js/sheet.js') ?>"></script>
<script src="<?= asset('assets/js/warehouse.js') ?>"></script>
<script src="<?= asset('assets/js/modal.js') ?>"></script>
<script src="<?= asset('assets/js/gridfilter.js') ?>"></script>
<script src="<?= asset('assets/js/grid.js') ?>"></script>
<script src="<?= asset('assets/js/search.js') ?>"></script>
<?= Legal::banner() ?>
<script>
/* Znamenie „stránka je otvorená" každú minútu – drží miesto v licencii.
   Po zatvorení prehliadača sa miesto uvoľní do 3 minút. Nečinnosť nepredlžuje. */
(function () {
  if (window.hxPing) { return; }
  window.hxPing = setInterval(function () {
    fetch('index.php?p=api&act=ping', { credentials: 'same-origin', cache: 'no-store' }).catch(function () {});
  }, 60000);
}());
</script>
</body>
</html>
