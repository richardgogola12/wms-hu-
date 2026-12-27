<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Sklad → Skenery
 *
 * Koľko skenerov smie mať ktorý sklad a ktoré zariadenia sú na ňom
 * zaregistrované. Zariadenie sa zaregistruje samo pri prvom prihlásení
 * na sklad; odstránením sa uvoľní miesto, zablokovaním sa zariadenie
 * na sklad už nedostane. Kto čo smie v skeneri robiť, sa nastavuje
 * v Používateľoch (tlačidlo s čiarovým kódom).
 */
$cid  = Auth::companyId();
$edit = Auth::can('warehouse.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    Auth::require('warehouse.edit');
    $act = post_str('act');
    if ($act === 'scan_pin') {
        if (!Auth::isSuperadmin()) {
            flash('danger', 'Toto nastavenie mení len hlavný správca.');
            redirect(url('scanners'));
        }
        SysConf::set('scan.pin', post_str('on') === '1' ? '1' : '0');
        Audit::log('SYSTEM', 0, 'SCAN_PIN', post_str('on') === '1' ? 'Prihlasovanie PINom do skenera zapnuté' : 'vypnuté');
        flash('success', post_str('on') === '1' ? 'Prihlasovanie PINom je zapnuté.' : 'Prihlasovanie PINom je vypnuté – v skeneri len heslo.');
        redirect(url('scanners'));
    }
    if ($act === 'user_list') {
        if (!Auth::isSuperadmin()) {
            flash('danger', 'Toto nastavenie mení len hlavný správca.');
            redirect(url('scanners'));
        }
        SysConf::set('scan.user_list', post_str('on') === '1' ? '1' : '0');
        Audit::log('SYSTEM', 0, 'SCAN_USER_LIST', post_str('on') === '1' ? 'Zoznam používateľov na prihlásení skenera zapnutý' : 'vypnutý');
        flash('success', post_str('on') === '1' ? 'Skener na prihlásení ponúkne zoznam používateľov.' : 'Zoznam používateľov na prihlásení skenera je vypnutý.');
        redirect(url('scanners'));
    }
    if ($act === 'mirror') {
        flash('info', h(AppRelease::mirror(true)));
        redirect(url('scanners'));
    }
    if ($act === 'limit') {
        $wid = post_int('warehouse_id');
        $raw = trim(post_str('max_scanners'));
        $val = $raw === '' ? null : max(0, (int)$raw);
        DB::q('UPDATE warehouses SET max_scanners = :m WHERE id = :w AND company_id = :c',
              ['m' => $val, 'w' => $wid, 'c' => $cid]);
        Audit::log('WAREHOUSE', $wid, 'SCAN_LIMIT', 'Limit skenerov: ' . ($val === null ? 'bez obmedzenia' : $val));
        flash('success', 'Limit skenerov bol uložený.');
    } elseif (in_array($act, ['rename', 'block', 'unblock', 'remove', 'logout'], true)) {
        $id  = post_int('id');
        $dev = DB::one('SELECT id, name, warehouse_id, device_uid FROM scanner_devices WHERE id = :i AND company_id = :c',
                       ['i' => $id, 'c' => $cid]);
        if (!$dev) {
            flash('danger', 'Zariadenie sa nenašlo.');
        } elseif ($act === 'rename') {
            $name = mb_substr(trim(post_str('name')), 0, 60);
            if ($name !== '') {
                DB::q('UPDATE scanner_devices SET name = :n WHERE id = :i', ['n' => $name, 'i' => $id]);
                flash('success', 'Zariadenie bolo premenované.');
            }
        } elseif ($act === 'logout') {
            $n = Sessions::revokeDevice((string)$dev['device_uid']);
            Audit::log('SCANNER', $id, 'LOGOUT', 'Správca odhlásil skener ' . $dev['name']);
            flash($n ? 'success' : 'info', $n
                ? 'Skener „' . h((string)$dev['name']) . '“ je odhlásený a miesto v licencii je voľné. Na skeneri sa do 5 sekúnd ukáže prihlásenie.'
                : 'Na skeneri „' . h((string)$dev['name']) . '“ nie je nikto prihlásený.');
        } elseif ($act === 'remove') {
            Sessions::revokeDevice((string)$dev['device_uid']);      // inak by sa pri ďalšom skene hneď zaregistroval znova
            DB::q('DELETE FROM scanner_devices WHERE id = :i', ['i' => $id]);
            Audit::log('SCANNER', $id, 'REMOVE', 'Odstránený skener ' . $dev['name']);
            flash('success', 'Zariadenie „' . h((string)$dev['name']) . '“ bolo odhlásené a odstránené – miesto na sklade je voľné.');
        } else {
            if ($act === 'block') {
                Sessions::revokeDevice((string)$dev['device_uid']);
            }
            DB::q('UPDATE scanner_devices SET is_blocked = :b WHERE id = :i', ['b' => $act === 'block' ? 1 : 0, 'i' => $id]);
            Audit::log('SCANNER', $id, strtoupper($act), ($act === 'block' ? 'Zablokovaný' : 'Odblokovaný') . ' skener ' . $dev['name']);
            flash('success', $act === 'block' ? 'Zariadenie bolo odhlásené a zablokované.' : 'Zariadenie bolo odblokované.');
        }
    }
    redirect(url('scanners'));
}

/* hlásenia problémov zo skenerov (Nastavenia → Diagnostika → Nahlásiť problém) */
$repDir = Updater::root() . '/storage/scan_reports';
if (isset($_GET['report_del']) && $edit && link_token_ok()) {
    $f = basename(get_str('report_del'));
    if (preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\.json$/', $f) && is_file($repDir . '/' . $f)) {
        $r = json_decode((string)file_get_contents($repDir . '/' . $f), true);
        if ((int)($r['company_id'] ?? 0) === $cid) {
            @unlink($repDir . '/' . $f);
            flash('success', 'Hlásenie bolo vymazané.');
        }
    }
    redirect(url('scanners') . '#hlasenia');
}
$reports = [];
foreach (array_reverse(glob($repDir . '/*.json') ?: []) as $f) {
    $r = json_decode((string)file_get_contents($f), true);
    if (is_array($r) && (int)($r['company_id'] ?? 0) === $cid) {
        $r['file'] = basename($f);
        $reports[] = $r;
    }
    if (count($reports) >= 30) {
        break;
    }
}

$ready = Scanners::ready();
$whs = $ready ? DB::all(
    'SELECT w.id, w.code, w.name, w.max_scanners,
            (SELECT COUNT(*) FROM scanner_devices d WHERE d.warehouse_id = w.id) AS used
       FROM warehouses w WHERE w.company_id = :c AND w.is_active = 1' . wh_filter('w.id') . '
      ORDER BY w.sort_order, w.code', ['c' => $cid]) : [];
$devs = [];
foreach (Scanners::devices($cid) as $d) {
    $devs[(int)$d['warehouse_id']][] = $d;
}
$apk = AppRelease::latest();
$on  = Sessions::onDevices();       /* kto je na ktorom skeneri prihlásený */

$WATCH_SESSIONS = true;      /* stránka sa po prihlásení či odhlásení sama obnoví */
$PAGE_TITLE    = 'Skenery';
$PAGE_ICON     = 'mobile-screen-button';
$PAGE_SUBTITLE = 'zariadenia terminálu na skladoch';
include __DIR__ . '/../views/header.php';
?>

<?php if ($ready):
    $licLim = (int)(License::current()['limits']['scanners'] ?? 0);
    $licUse = count(Sessions::liveUsers('TERMINAL')); ?>
  <div class="alert alert-light border py-2 small">
    Do licencie sa nerátajú zariadenia, ale <b>ľudia, ktorí práve pracujú v skeneri</b>: teraz
    <b><?= $licUse ?></b><?= $licLim > 0 ? ' z <b>' . $licLim . '</b>' : ' (bez obmedzenia)' ?>
    (<a href="<?= url('sessions') ?>">Kto je prihlásený</a>). Zoznam nižšie slúži na pomenovanie, zablokovanie
    a limit zariadení na sklade.
  </div>
<?php endif; ?>
<?php if (!$ready): ?>
  <div class="alert alert-warning">Najprv treba dorovnať databázu – Správa systému → Aktualizácia systému
    (alebo spustiť install/wms.sql).</div>
<?php endif; ?>

<div class="hx-panel hx-apk">
  <div class="hx-panel-body d-flex align-items-center gap-3 flex-wrap">
    <img src="assets/img/icon.svg" alt="" width="48" height="48" style="border-radius:11px">
    <div class="flex-grow-1">
      <b>Aplikácia WMS Skener pre Android</b>
      <div class="text-muted" style="font-size:14px">
        <?php if ($apk): ?>
          Verzia <?= h($apk['version']) ?> · aktualizuje sa sama. Otvorte túto stránku v telefóne alebo naskenujte
          kód vpravo a nainštalujte ju. Pri prvej inštalácii povoľte „Inštalovať neznáme aplikácie“.
        <?php else: ?>
          Inštalačný súbor sa práve pripravuje na GitHube – skúste o pár minút. Dovtedy funguje skener aj
          v prehliadači: <a href="scan/index.php">Terminál</a>.
        <?php endif; ?>
      </div>
    </div>
    <?php if ($apk): ?>
      <a class="hx-btn hx-btn-main" href="apk.php"><i class="fa-brands fa-android"></i> Stiahnuť aplikáciu</a>
    <?php endif; ?>
    <?php if (Auth::can('warehouse.edit')): $apkLoc = AppRelease::localInfo(); ?>
      <form method="post" class="w-100 small text-muted d-flex align-items-center gap-2 flex-wrap">
        <?= csrf_field() ?><input type="hidden" name="act" value="mirror">
        <span><?= $apkLoc ? 'Na tomto serveri je uložená verzia ' . h((string)$apkLoc['version'])
                             . ' – telefóny ju stiahnu aj bez internetu.'
                           : 'Aplikácia zatiaľ nie je uložená na tomto serveri (pre sklad bez internetu).' ?></span>
        <button class="hx-btn hx-btn-line hx-btn-sm">Stiahnuť najnovšiu na server</button>
      </form>
      <?php if (Auth::isSuperadmin()): $pinOn = SysConf::get('scan.pin', '1') === '1'; ?>
        <form method="post" class="w-100 small text-muted d-flex align-items-center gap-2 flex-wrap">
          <?= csrf_field() ?><input type="hidden" name="act" value="scan_pin"><input type="hidden" name="on" value="<?= $pinOn ? '0' : '1' ?>">
          <span>Prihlasovanie do skenera 4-miestnym PINom: <b><?= $pinOn ? 'zapnuté' : 'vypnuté' ?></b>
            (predvolený PIN <?= ScanPin::DEFAULT ?>, po prvom prihlásení ho človek musí zmeniť; len na zaregistrovanom zariadení;
            po <?= ScanPin::MAX_FAILS ?> chybách sa PIN zablokuje; obnoviť ho dá správca v Používateľoch → skener)</span>
          <button class="hx-btn hx-btn-line hx-btn-sm"><?= $pinOn ? 'Vypnúť' : 'Zapnúť' ?></button>
        </form>
      <?php endif; ?>
      <?php if (Auth::isSuperadmin()): $ulOn = SysConf::get('scan.user_list', '1') === '1'; ?>
        <form method="post" class="w-100 small text-muted d-flex align-items-center gap-2 flex-wrap">
          <?= csrf_field() ?><input type="hidden" name="act" value="user_list"><input type="hidden" name="on" value="<?= $ulOn ? '0' : '1' ?>">
          <span>Zoznam používateľov na prihlásení skenera: <b><?= $ulOn ? 'zapnutý' : 'vypnutý' ?></b>
            (ukáže sa len na zaregistrovanom, nezablokovanom zariadení; bez hlavných správcov a ľudí bez prístupu do skenera)</span>
          <button class="hx-btn hx-btn-line hx-btn-sm"><?= $ulOn ? 'Vypnúť' : 'Zapnúť' ?></button>
        </form>
      <?php endif; ?>
      <?php if (($certFp = AppRelease::serverCertFingerprint()) !== ''): ?>
        <div class="w-100 small text-muted">Odtlačok certifikátu tohto servera (porovnajte ho v aplikácii pri prvom
          pripojení k serveru s vlastným certifikátom):<br><code style="word-break:break-all"><?= h($certFp) ?></code></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php foreach ($whs as $w):
    $list = $devs[(int)$w['id']] ?? [];
    $max  = $w['max_scanners'];
    $full = $max !== null && (int)$w['used'] >= (int)$max; ?>
  <div class="hx-panel mt-3">
    <div class="hx-panel-head d-flex align-items-center gap-2 flex-wrap">
      <span><i class="fa-solid fa-warehouse"></i> <b><?= h($w['code']) ?></b> <?= h($w['name']) ?></span>
      <span class="hx-scn-count<?= $full ? ' full' : '' ?>">
        <?= (int)$w['used'] ?> / <?= $max === null ? '∞' : (int)$max ?> skenerov</span>
      <?php if ($edit): ?>
        <form method="post" class="ms-auto d-flex align-items-center gap-2">
          <?= csrf_field() ?><input type="hidden" name="act" value="limit">
          <input type="hidden" name="warehouse_id" value="<?= (int)$w['id'] ?>">
          <label class="m-0 text-muted" style="font-size:13px" for="lim<?= (int)$w['id'] ?>">Najviac</label>
          <input type="number" min="0" max="999" id="lim<?= (int)$w['id'] ?>" name="max_scanners" class="form-control form-control-sm"
                 style="width:84px" value="<?= $max === null ? '' : (int)$max ?>" placeholder="bez limitu">
          <button class="hx-btn hx-btn-line hx-btn-sm">Uložiť</button>
        </form>
      <?php endif; ?>
    </div>
    <?php if (!$list): ?>
      <div class="hx-panel-body text-muted">Zatiaľ žiadne zariadenie. Zaregistruje sa samo pri prvom prihlásení skenera na tento sklad.</div>
    <?php else: ?>
      <div class="hx-grid-wrap"><table class="hx-grid">
        <thead><tr><th>Názov</th><th>Druh</th><th>Model</th><th>Verzia</th><th>Naposledy</th><th>Prihlásený</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($list as $d): $blocked = (int)$d['is_blocked'] === 1; ?>
          <tr class="<?= $blocked ? 'text-muted' : '' ?>">
            <td>
              <?php if ($edit): ?>
                <form method="post" class="d-flex gap-1"><?= csrf_field() ?>
                  <input type="hidden" name="act" value="rename"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                  <input name="name" class="form-control form-control-sm" style="max-width:170px" value="<?= h($d['name']) ?>" maxlength="60">
                  <button class="btn btn-sm btn-link p-0 px-1" title="Uložiť názov"><i class="fa-solid fa-check"></i></button>
                </form>
              <?php else: ?><?= h($d['name']) ?><?php endif; ?>
              <?php if ($blocked): ?><span class="badge bg-danger">zablokované</span><?php endif; ?>
            </td>
            <td><?= $d['kind'] === 'APP' ? '<i class="fa-brands fa-android"></i> aplikácia' : '<i class="fa-solid fa-globe"></i> prehliadač' ?></td>
            <td><?= h($d['model']) ?></td>
            <td><?= h($d['app_version']) ?></td>
            <td><?= h(fmt_datetime((string)$d['last_seen_at'])) ?></td>
            <?php $who = $on[(string)$d['device_uid']] ?? null; ?>
            <td><?php if ($who): ?><b><?= h($who[0]) ?></b>
                <span class="hx-status <?= $who[1] ? 'st-posted">● pracuje' : 'st-confirmed">neaktívny' ?></span>
              <?php else: ?><span class="text-muted">nikto<?= ($d['user_name'] ?? '') !== '' ? ' (naposledy ' . h((string)$d['user_name']) . ')' : '' ?></span><?php endif; ?></td>
            <td class="text-nowrap">
              <?php if ($edit): ?>
                <?php if ($who): ?>
                <form method="post" class="d-inline"><?= csrf_field() ?>
                  <input type="hidden" name="act" value="logout"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                  <button class="hx-btn hx-btn-main hx-btn-sm">Odhlásiť</button></form>
                <?php endif; ?>
                <form method="post" class="d-inline"><?= csrf_field() ?>
                  <input type="hidden" name="act" value="<?= $blocked ? 'unblock' : 'block' ?>"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                  <button class="hx-btn hx-btn-line hx-btn-sm"><?= $blocked ? 'Odblokovať' : 'Zablokovať' ?></button></form>
                <form method="post" class="d-inline" onsubmit="return confirm('Odstrániť zariadenie <?= h($d['name']) ?>? Uvoľní sa miesto; pri ďalšom prihlásení sa zaregistruje znova, ak bude voľno.');">
                  <?= csrf_field() ?><input type="hidden" name="act" value="remove"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                  <button class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger">Odstrániť</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<div class="hx-panel mt-3" id="hlasenia">
  <div class="hx-panel-head"><i class="fa-solid fa-life-ring"></i> <b>Hlásenia problémov zo skenerov</b>
    <span class="text-muted" style="font-size:13px">– skladník ich pošle zo skenera: Nastavenia → Diagnostika → Nahlásiť problém</span></div>
  <?php if (!$reports): ?>
    <div class="hx-panel-body text-muted">Žiadne hlásenie.</div>
  <?php else: ?>
    <div class="hx-panel-body">
    <?php foreach ($reports as $r): ?>
      <details class="mb-2">
        <summary><b><?= h(fmt_datetime((string)($r['at'] ?? ''))) ?></b> · <?= h((string)($r['user'] ?? '')) ?> ·
          <?= h(mb_strimwidth((string)($r['text'] ?? ''), 0, 120, '…')) ?: '<span class="text-muted">bez popisu</span>' ?></summary>
        <div class="mt-2" style="font-size:13px">
          <?php if (($r['text'] ?? '') !== ''): ?><p style="white-space:pre-line"><?= h((string)$r['text']) ?></p><?php endif; ?>
          <pre style="white-space:pre-wrap;background:#f4f6f8;padding:8px;border-radius:6px;max-height:340px;overflow:auto"><?=
            h(trim((string)($r['info'] ?? '') . "\n\n" . (string)($r['log'] ?? ''))) ?></pre>
          <div class="text-muted">Prehliadač / zariadenie: <?= h((string)($r['ua'] ?? '')) ?></div>
          <?php if ($edit): ?>
            <a class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger mt-1"
               href="<?= url('scanners', ['report_del' => $r['file'], 't' => csrf_token()]) ?>"
               onclick="return confirm('Vymazať toto hlásenie?')">Vymazať</a>
          <?php endif; ?>
        </div>
      </details>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<div class="text-muted small mt-3">
  Čo smie ktorý používateľ v skeneri robiť (Príjem, Výdaj, Zmena umiestnenia, Kontrola, Inventúra), nastavíte
  v <a href="<?= url('users') ?>">Používateľoch</a> – tlačidlo s čiarovým kódom.
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
