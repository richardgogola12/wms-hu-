<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Príručka priamo v aplikácii.
 *
 * Text sa nedrží v tejto stránke – vkladá sa hotový z docs/prirucka-web.html,
 * ktorý zostavuje tools/build_docs.py zo zdroja docs/prirucka.md. Keď príručku
 * doplníte, stačí skript spustiť znova a stránka ukáže novú verziu.
 *
 * Priečinok docs/ je mimo web rootu, takže PDF sa nedá stiahnuť priamo –
 * posiela ho táto stránka (?download=pdf).
 */

$docsDir = dirname(__DIR__) . '/docs';
$frag    = $docsDir . '/prirucka-web.html';
$pdf     = $docsDir . '/prirucka.pdf';

/* ---------- stiahnutie PDF ---------- */
if (($_GET['download'] ?? '') === 'pdf') {
    if (!is_file($pdf)) {
        flash('danger', 'PDF príručky nie je vytvorené. Spustite: python3 tools/build_docs.py');
        redirect(url('prirucka'));
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($pdf));
    header('Content-Disposition: attachment; filename="prirucka-wms.pdf"');
    header('X-Content-Type-Options: nosniff');
    readfile($pdf);
    exit;
}

$hasFrag = is_file($frag);
$built   = $hasFrag ? date('d.m.Y H:i', (int)filemtime($frag)) : '';
?>
<link rel="stylesheet" href="assets/prirucka.css?v=<?= $hasFrag ? (int)filemtime($frag) : 0 ?>">

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 mn-noprint">
  <div>
    <h4 class="mb-0"><i class="fa-solid fa-book"></i> Príručka</h4>
    <?php if ($built !== ''): ?>
      <small class="text-muted">Kompletná používateľská a správcovská príručka · zostavená <?= h($built) ?></small>
    <?php endif; ?>
  </div>
  <div class="d-flex gap-2">
    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">
      <i class="fa-solid fa-print"></i> Vytlačiť
    </button>
    <?php if (is_file($pdf)): ?>
      <a class="btn btn-sm btn-outline-secondary" href="<?= url('prirucka', ['download' => 'pdf']) ?>">
        <i class="fa-solid fa-file-pdf"></i> Stiahnuť PDF
      </a>
    <?php endif; ?>
    <a class="btn btn-sm btn-outline-primary" href="<?= url('guide') ?>">
      <i class="fa-solid fa-compass"></i> Sprievodca
    </a>
  </div>
</div>

<?php if (!$hasFrag): ?>
  <div class="alert alert-warning">
    <p class="mb-2"><strong>Príručka ešte nie je zostavená.</strong></p>
    <p class="mb-2">Text je v súbore <code>docs/prirucka.md</code>. Stránku z neho vytvoríte príkazom:</p>
    <pre class="mb-0">python3 tools/build_docs.py</pre>
  </div>
<?php else: ?>
  <?php readfile($frag); ?>

  <script>
  (function () {
    var toc  = document.querySelector('.mn-toc');
    var find = document.getElementById('mnFind');
    if (!toc) { return; }
    var links = Array.prototype.slice.call(toc.querySelectorAll('a'));

    /* filtrovanie obsahu podľa napísaného textu */
    if (find) {
      find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase();
        links.forEach(function (a) {
          var hit = q === '' || a.textContent.toLowerCase().indexOf(q) !== -1;
          a.parentNode.classList.toggle('hid', !hit);
        });
      });
    }

    /* zvýraznenie kapitoly, v ktorej sa práve čítanie nachádza */
    var targets = links.map(function (a) {
      return document.getElementById(decodeURIComponent(a.getAttribute('href').slice(1)));
    });
    function mark() {
      var best = -1;
      for (var i = 0; i < targets.length; i++) {
        if (targets[i] && targets[i].getBoundingClientRect().top <= 90) { best = i; }
      }
      links.forEach(function (a, i) { a.classList.toggle('on', i === best); });
      if (best >= 0) {
        var a = links[best], box = toc;
        var top = a.offsetTop - box.offsetTop;
        if (top < box.scrollTop || top > box.scrollTop + box.clientHeight - 40) {
          box.scrollTop = top - box.clientHeight / 2;
        }
      }
    }
    var tick = false;
    window.addEventListener('scroll', function () {
      if (tick) { return; }
      tick = true;
      window.requestAnimationFrame(function () { mark(); tick = false; });
    });
    mark();
  }());
  </script>
<?php endif; ?>
