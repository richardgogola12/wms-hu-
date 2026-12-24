<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Aktualizácia systému z GitHubu – len pre správcu systému.
 * Logika je v src/updater.php, tu je len obrazovka.
 */
if (!Auth::isSuperadmin()) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    return;
}

$bdir = Updater::root() . '/storage/backups';

/* Po aktualizácii zo staršej verzie (ktorá ešte nevedela upratať) zmaže
   súbory kódu, ktoré nová verzia už nemá. */
Updater::cleanupObsolete();

/* ---------- stiahnutie zálohy ---------- */
if (get_str('download') !== '') {
    $name = basename(get_str('download'));
    $file = $bdir . '/' . $name;
    if (!preg_match('/^(subory|databaza)_[\w.\-]+\.(zip|sql\.gz)$/', $name) || !is_file($file)) {
        flash('danger', 'Záloha sa nenašla.');
        redirect(url('update'));
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

/* ---------- zmazanie zálohy ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'delbackup') {
    csrf_verify();
    $name = basename(post_str('name'));
    $file = $bdir . '/' . $name;
    if (preg_match('/^(subory|databaza)_[\w.\-]+\.(zip|sql\.gz)$/', $name) && is_file($file) && @unlink($file)) {
        Audit::log('SYSTEM', 0, 'BACKUP_DELETE', 'Zmazaná záloha ' . $name);
        flash('success', 'Záloha ' . h($name) . ' bola zmazaná.');
    } else {
        flash('danger', 'Zálohu sa nepodarilo zmazať.');
    }
    redirect(url('update'));
}

/* ---------- inštalácia ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'install') {
    csrf_verify();
    $res = Updater::install(post_str('sha'), post_str('db_backup') === '1');
    $_SESSION['update_result'] = $res;
    unset($_SESSION['update_remote']);
    flash($res['ok'] ? 'success' : 'danger', $res['ok']
        ? 'Aktualizácia prebehla. Systém beží na verzii <b>' . h((string)(Updater::state()['version'] ?? '')) . '</b>.'
        : 'Aktualizácia sa nepodarila – podrobnosti sú nižšie.');
    redirect(url('update'));
}

/* ---------- čo je na GitHube (na 10 minút si to pamätáme) ---------- */
$cache = $_SESSION['update_remote'] ?? null;
if (get_str('check') === '1' || !is_array($cache) || time() - (int)($cache['at'] ?? 0) > 600) {
    $cache = ['at' => time(), 'data' => Updater::remote()];
    $_SESSION['update_remote'] = $cache;
    if (get_str('check') === '1') {
        redirect(url('update'));
    }
}
$remote  = $cache['data'];
$state   = Updater::state();
$newer   = Updater::hasUpdate($remote);
$checks  = Updater::checks();
$ready   = !in_array(false, array_column($checks, 1), true);
$result  = $_SESSION['update_result'] ?? null;
unset($_SESSION['update_result']);

$backups = [];
foreach (glob($bdir . '/{subory,databaza}_*', GLOB_BRACE) ?: [] as $f) {
    $backups[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
}
usort($backups, static fn($a, $b) => $b['time'] <=> $a['time']);
$backups = array_slice($backups, 0, 12);

$fmtWhen = static function (string $iso): string {
    $t = strtotime($iso);
    return $t ? date('d.m.Y H:i', $t) : '—';
};

$PAGE_TITLE    = 'Aktualizácia systému';
$PAGE_ICON     = 'cloud-arrow-down';
$PAGE_SUBTITLE = 'zdroj: github.com/' . Updater::repo() . ' · vetva ' . Updater::branch();
$upA = [['arrows-rotate', 'Skontrolovať znova', url('update', ['check' => 1]), 'big', null]];
$RIBBON['actions'] = [['Aktualizácia', $upA]];
include __DIR__ . '/../views/header.php';
?>

<?php if ($result): ?>
  <div class="hx-panel mb-3">
    <div class="hx-panel-head"><i class="fa-solid fa-list-check"></i> Priebeh poslednej aktualizácie</div>
    <div class="hx-panel-body">
      <?php foreach ($result['steps'] as [$what, $ok, $note]): ?>
        <div class="hx-kv">
          <span><i class="fa-solid fa-<?= $ok ? 'check text-success' : 'xmark text-danger' ?>"></i> <?= h($what) ?></span>
          <b><?= h($note) ?></b>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-7">
    <?php if (empty($remote['ok'])): ?>
      <div class="alert alert-warning">
        <b>Na GitHub sa nepodarilo pripojiť.</b> <?= $remote['message'] ?? '' ?>
        Skúste to o chvíľu tlačidlom Skontrolovať znova.
      </div>
    <?php elseif ($newer): ?>
      <div class="hx-panel hx-update-new">
        <div class="hx-panel-body">
          <div class="hx-update-ver">
            <div>
              <div class="text-muted">K dispozícii je nová verzia</div>
              <div class="hx-update-num"><?= h((string)($remote['version'] ?: substr((string)$remote['sha'], 0, 7))) ?></div>
              <div class="text-muted small">zverejnená <?= h($fmtWhen((string)$remote['date'])) ?>
                · commit <?= h(substr((string)$remote['sha'], 0, 7)) ?></div>
            </div>
          </div>

          <?php if (!empty($remote['commits'])): ?>
            <div class="mt-3 mb-1 fw-semibold">Čo sa zmenilo</div>
            <ul class="hx-changes">
              <?php foreach (array_slice($remote['commits'], 0, 30) as $cm): ?>
                <li><?= h((string)$cm['message']) ?> <span class="text-muted small"><?= h($fmtWhen((string)$cm['date'])) ?></span></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <form method="post" action="<?= url('update') ?>" class="mt-3"
                onsubmit="return confirm('Nainštalovať novú verziu? Počas inštalácie (zvyčajne do 2 minút) ostatní používatelia nemôžu pracovať.') && (this.querySelector('button').disabled = true, this.querySelector('button').innerHTML = '<i class=\'fa-solid fa-spinner fa-spin\'></i> Inštalujem… nezatvárajte stránku', true);">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="install">
            <input type="hidden" name="sha" value="<?= h((string)$remote['sha']) ?>">
            <label class="d-flex align-items-center gap-2 mb-3">
              <input type="hidden" name="db_backup" value="0">
              <input type="checkbox" name="db_backup" value="1" checked>
              Pred inštaláciou zálohovať aj databázu (odporúčané)
            </label>
            <button class="hx-btn hx-btn-main" <?= $ready ? '' : 'disabled' ?>>
              <i class="fa-solid fa-cloud-arrow-down"></i> Nainštalovať verziu <?= h((string)($remote['version'] ?: '')) ?>
            </button>
            <?php if (!$ready): ?>
              <div class="text-danger small mt-2">Najprv treba vyriešiť body v Predpokladoch vpravo.</div>
            <?php endif; ?>
          </form>
        </div>
      </div>
    <?php else: ?>
      <div class="hx-panel">
        <div class="hx-panel-body d-flex align-items-center gap-3">
          <i class="fa-solid fa-circle-check text-success" style="font-size:28px"></i>
          <div>
            <div class="fw-semibold">Systém je aktuálny</div>
            <div class="text-muted">Na GitHube nie je nič novšie ako nainštalovaná verzia <?= h(app_version()) ?>.</div>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <div class="hx-panel mt-3">
      <div class="hx-panel-head"><i class="fa-solid fa-box-archive"></i> Zálohy</div>
      <div class="hx-panel-body">
        <?php if (!$backups): ?>
          <div class="text-muted">Zatiaľ žiadne. Vytvoria sa samy pri každej aktualizácii.</div>
        <?php endif; ?>
        <?php foreach ($backups as $b): ?>
          <div class="hx-kv">
            <span><i class="fa-solid fa-<?= str_starts_with($b['name'], 'databaza') ? 'database' : 'file-zipper' ?>"></i>
              <?= h($b['name']) ?></span>
            <b class="d-flex align-items-center gap-2"><?= h(Updater::size((float)$b['size'])) ?> ·
              <a href="<?= url('update', ['download' => $b['name']]) ?>">stiahnuť</a> ·
              <form method="post" action="<?= url('update') ?>" class="d-inline"
                    onsubmit="return confirm('Natrvalo zmazať zálohu <?= h($b['name']) ?>?');">
                <?= csrf_field() ?><input type="hidden" name="act" value="delbackup">
                <input type="hidden" name="name" value="<?= h($b['name']) ?>">
                <button class="btn btn-link btn-sm p-0 text-danger">zmazať</button>
              </form></b>
          </div>
        <?php endforeach; ?>
        <div class="text-muted small mt-2">
          Návrat k predchádzajúcej verzii: súbory rozbaľte zo zálohy <i>subory_…zip</i> do priečinka aplikácie,
          databázu obnovte zo zálohy <i>databaza_…sql.gz</i> (phpMyAdmin → Import).
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="hx-panel">
      <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Nainštalované</div>
      <div class="hx-panel-body">
        <div class="hx-kv"><span>Verzia</span><b><?= h(app_version()) ?></b></div>
        <div class="hx-kv"><span>Commit</span><b><?= h($state['sha'] !== '' ? substr((string)$state['sha'], 0, 7) : 'neznámy (inštalácia z archívu)') ?></b></div>
        <div class="hx-kv"><span>Nainštalované</span><b><?= h(!empty($state['installed_at']) ? $fmtWhen((string)$state['installed_at']) : '—') ?></b></div>
      </div>
    </div>

    <div class="hx-panel mt-3">
      <div class="hx-panel-head"><i class="fa-solid fa-stethoscope"></i> Predpoklady</div>
      <div class="hx-panel-body">
        <?php foreach ($checks as [$what, $ok, $note]): ?>
          <div class="hx-kv" title="<?= h($note) ?>">
            <span><?= h($what) ?></span>
            <b class="<?= $ok ? 'text-success' : 'text-danger' ?>"><?= $ok ? 'v poriadku' : h($note) ?></b>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="text-muted small mt-3">
      Aktualizácia nikdy neprepíše <b>config.php</b> ani priečinok <b>storage/</b> (prílohy, zálohy, importy).
      Databáza sa len dopĺňa – nič sa nemaže.
    </div>
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
