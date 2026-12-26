<?php
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Layout terminálu – päta s prihláseným používateľom a skladom + prekryv kamery */
$SC_CAMERA = $SC_CAMERA ?? false;
$SC_FOOT   = $SC_FOOT   ?? true;
$whRow     = scan_wh_row();
?>
</main>

<?php if ($SC_FOOT): ?>
  <footer class="sc-foot">
    <div class="u"><?= h((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? '')) ?></div>
    <div class="w"><?= h((string)($whRow['name'] ?? 'bez skladu')) ?></div>
  </footer>
<?php endif; ?>

<?php if ($SC_CAMERA): ?>
<div class="sc-cam" id="scCam" hidden>
  <div class="sc-cam-hd">
    <span class="t">Skenovanie kamerou</span>
    <button type="button" class="sc-cam-x" id="scCamX" aria-label="Zavrieť">&#10005;</button>
  </div>
  <div class="sc-cam-view">
    <div id="scCamView"></div>
    <div class="sc-cam-msg" id="scCamMsg"></div>
  </div>
  <div class="sc-cam-ft">
    <button type="button" id="scTorch" style="display:none">&#128161; Baterka</button>
    <button type="button" id="scSwitch" style="display:none">&#128260; Otočiť</button>
    <button type="button" onclick="document.getElementById('scCamX').click()">Zavrieť</button>
  </div>
</div>
<?php endif; ?>

<?= Legal::banner('../') ?>
<script src="<?= scan_asset('scan.js') ?>"></script>
<script>
/* Znamenie „stránka je otvorená" každú minútu – drží miesto v licencii.
   Po zatvorení prehliadača sa miesto uvoľní do 3 minút. Nečinnosť nepredlžuje. */
(function () {
  if (window.hxPing) { return; }
  window.hxPing = setInterval(function () {
    fetch('index.php?p=ping', { credentials: 'same-origin', cache: 'no-store' }).catch(function () {});
  }, 60000);
}());
</script>
</body>
</html>
