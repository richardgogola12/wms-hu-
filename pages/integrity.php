<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** Kontrola integrity skladových dát */
Auth::require('admin.company');
$cid = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (post_str('act') === 'repair') {
        $res = Integrity::repair($cid);
        flash($res['ok'] ? 'success' : 'danger', h($res['message']));
        redirect(url('integrity'));
    }
}

$run = get_str('run') === '1';
$res = $run ? Integrity::run($cid) : null;
if ($run) {
    Audit::log('SYSTEM', 0, 'INTEGRITY', 'Kontrola integrity: ' . $res['problems'] . ' zistení');
}

$PAGE_TITLE = 'Kontrola integrity';
$PAGE_ICON  = 'shield-halved';
$PAGE_SUBTITLE = 'sedia zásoby s históriou pohybov?';
$RIBBON['actions'] = [['Kontrola', array_values(array_filter([
    ['play', "Spustiť\nkontrolu", url('integrity', ['run' => 1]), 'big', null],
    ($res && $res['problems'] > 0)
        ? ['wrench', "Opraviť\nopraviteľné", '#', 'big', null, 'post' => ['act' => 'repair'],
           'confirm' => 'Opraviť nájdené rozdiely? Stav zásob sa prepočíta z histórie pohybov. Odporúčame najprv zálohu.']
        : null,
]))]];
$PAGE_SUBTITLE = 'kontrola len číta – bez tlačidla Opraviť nič nemení';
include __DIR__ . '/../views/header.php';
?>

<?php if (!$run): ?>
  <div class="hx-panel">
    <div class="hx-panel-body" style="font-size:13px;line-height:1.7">
      <p>Kontrola prejde skladové dáta a overí šesť vecí:</p>
      <ol>
        <li><strong>Stav zásob vs. história pohybov</strong> – množstvo na karte musí sedieť
            so súčtom všetkých príjmov a výdajov. Toto je hlavná poistka: ak sa niekedy
            nedokončí transakcia, sklad sa ticho rozíde s pohybmi a bez kontroly by sa to
            zistilo až pri inventúre.</li>
        <li><strong>Súčty v hlavičkách dokladov</strong> proti riadkom.</li>
        <li><strong>Záporné zásoby</strong> – systém ich nepovoľuje, výskyt značí zásah mimo aplikácie.</li>
        <li><strong>Rezervácie</strong> proti potvrdeným výdajkám a prevodkám.</li>
        <li><strong>Plnenie objednávok</strong> proti zrealizovaným príjemkám.</li>
        <li><strong>Osirené záznamy</strong> a doklady bez pohybov.</li>
      </ol>
      <p class="text-muted">Pri veľkom sklade môže kontrola trvať desiatky sekúnd.
        Rovnakú kontrolu spustíte aj z príkazového riadka:
        <code>php tools/check_integrity.php</code> (vhodné do cronu).</p>
    </div>
  </div>
<?php else: ?>

  <div class="row g-2 mb-2">
    <div class="col-md-4"><div class="hx-kpi <?= $res['problems'] === 0 ? 'k-green' : 'k-red' ?>">
      <span class="k-label">Výsledok</span>
      <span class="k-value" style="font-size:20px">
        <?= $res['problems'] === 0 ? 'Všetko sedí' : $res['problems'] . ' zistení' ?></span>
      <span class="k-sub"><?= h(date('d.m.Y H:i')) ?></span></div></div>
    <div class="col-md-4"><div class="hx-kpi"><span class="k-label">Vykonaných kontrol</span>
      <span class="k-value"><?= count($res['checks']) ?></span></div></div>
  </div>

  <?php foreach ($res['checks'] as $c):
      $ok = count($c['issues']) === 0; ?>
    <div class="hx-panel">
      <div class="hx-panel-head">
        <i class="fa-solid fa-<?= $ok ? 'circle-check text-success' : 'triangle-exclamation text-danger' ?>"></i>
        <?= h($c['title']) ?>
        <?= $ok ? '<span class="text-success">– v poriadku</span>'
                : '<span class="text-danger">– ' . count($c['issues']) . ' zistení</span>' ?>
      </div>
      <?php if ($ok): ?>
        <div class="hx-panel-body text-muted" style="font-size:12px">
          <?= h($c['desc']) ?> Preverených záznamov: <?= (int)$c['count'] ?>.
        </div>
      <?php else: ?>
        <div class="hx-panel-body text-muted" style="font-size:12px;padding-bottom:0">
          <?= h($c['desc']) ?>
          <?= empty($c['fixable']) ? ' <strong>Túto vec systém neopraví sám – vyžaduje posúdenie.</strong>' : '' ?>
        </div>
        <div class="hx-grid-wrap" style="max-height:320px;overflow-y:auto">
          <table class="hx-grid">
            <thead><tr><th style="width:280px">Čoho sa týka</th><th>Zistenie</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($c['issues'], 0, 200) as $iss): ?>
              <tr>
                <td><strong><?= h((string)$iss['what']) ?></strong></td>
                <td style="white-space:normal"><?= h((string)$iss['detail']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if (count($c['issues']) > 200): ?>
          <div class="hx-panel-body text-muted" style="font-size:12px">
            Zobrazených prvých 200 z <?= count($c['issues']) ?>.</div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php if ($res['problems'] > 0): ?>
    <div class="alert alert-warning hx-alert">
      <i class="fa-solid fa-circle-info"></i>
      <strong>Čo ďalej.</strong> Tlačidlo <em>Opraviť opraviteľné</em> prepočíta stav zásob
      z histórie pohybov, prepočíta súčty dokladov, rezervácie aj plnenie objednávok.
      História pohybov sa nemení – je zdrojom pravdy. <strong>Pred opravou spravte zálohu</strong>
      (<code>php tools/backup.php</code>). Záporné zásoby a osirené záznamy systém neopravuje,
      lebo môžu mať legitímnu príčinu, ktorú treba najprv objasniť.
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
