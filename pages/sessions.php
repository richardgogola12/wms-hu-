<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Kto je prihlásený – všetky živé prihlásenia používateľov spoločnosti
 * (počítač, skener v prehliadači, aplikácia pre Android) s tým, odkiaľ
 * a kedy boli naposledy aktívni. Správca ich môže odhlásiť.
 * Správca systému vidí prihlásenia zo všetkých spoločností.
 */
Auth::require('admin.users');
$cid   = Auth::companyId();
$super = Auth::isSuperadmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'revoke') {
    csrf_verify();
    $sid = post_int('sid');
    $row = DB::one('SELECT s.id, s.user_id, u.full_name FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE s.id = :i',
                   ['i' => $sid]);
    $mine = $row && ($super || (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE user_id = :u AND company_id = :c',
                                            ['u' => (int)$row['user_id'], 'c' => $cid], 0) > 0);
    if (!$row || !$mine) {
        flash('danger', 'Prihlásenie neexistuje alebo nepatrí vašej spoločnosti.');
    } elseif ($sid === Sessions::currentId()) {
        flash('warning', 'Toto je vaše aktuálne prihlásenie – odhláste sa cez menu.');
    } else {
        DB::q('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :i AND revoked_at IS NULL', ['i' => $sid]);
        Audit::log('USER', (int)$row['user_id'], 'SESSION_REVOKE', 'Správca odhlásil zariadenie používateľa ' . $row['full_name']);
        flash('success', 'Zariadenie používateľa <b>' . h((string)$row['full_name']) . '</b> je odhlásené.');
    }
    redirect(url('sessions', ['all' => get_str('all')]));
}

Sessions::expireIdle();
$all  = get_str('all') === '1';          // aj neaktívne (do 30 dní)
$rows = Sessions::ready() ? DB::all(
    'SELECT s.id, s.user_id, s.kind, s.ip_address, s.user_agent, s.created_at, s.last_seen_at,
            (s.seat_until > NOW()) AS live, u.full_name, u.username, u.is_active
       FROM user_sessions s JOIN users u ON u.id = s.user_id
      WHERE s.revoked_at IS NULL
        AND s.last_seen_at >= ' . ($all ? 'DATE_SUB(NOW(), INTERVAL 30 DAY)' : 'DATE_SUB(NOW(), INTERVAL 8 HOUR)') . '
        ' . ($super ? '' : 'AND s.user_id IN (SELECT user_id FROM user_companies WHERE company_id = :c)') . '
      ORDER BY s.last_seen_at DESC LIMIT 500',
    $super ? [] : ['c' => $cid]) : [];

/* skener z aplikácie: zariadenie podľa ID v hlavičke aplikácie */
$devices = [];
foreach (DB::all('SELECT d.device_uid, d.name, w.code AS wh FROM scanner_devices d
                    LEFT JOIN warehouses w ON w.id = d.warehouse_id' . ($super ? '' : ' WHERE d.company_id = :c'),
                 $super ? [] : ['c' => $cid]) as $d) {
    $devices[(string)$d['device_uid']][] = $d['name'] . ($d['wh'] ? ' (' . $d['wh'] . ')' : '');
}
$me = Sessions::currentId();

$now = time();
$state = static function (string $seen, bool $live) use ($now): array {
    $age = $now - strtotime($seen);
    if ($live) {
        return ['online', 'teraz pracuje', 'st-posted'];
    }
    if ($age < 30 * 60) {
        return ['idle', 'pred ' . max(1, (int)round($age / 60)) . ' min', 'st-confirmed'];
    }
    return ['away', $age < 86400 ? 'pred ' . (int)round($age / 3600) . ' h' : 'pred ' . (int)round($age / 86400) . ' d', 'st-draft'];
};
$what = static function (array $r) use ($devices): array {
    $ua = (string)$r['user_agent'];
    if (preg_match('#(?:WMSAPP|RGAWMS)/([0-9.]+) \(dev:([a-f0-9]{32})#', $ua, $m)) {
        $dev = $devices[$m[2]] ?? [];
        return ['mobile-screen-button', 'Aplikácia Skener ' . $m[1], $dev ? implode(', ', $dev) : ''];
    }
    $b = Sessions::describe($ua);
    if ($r['kind'] === 'TERMINAL') {
        return ['barcode', 'Skener v prehliadači', $b];
    }
    return [preg_match('/Android|iPhone|iPad/', $ua) ? 'mobile-screen' : 'desktop', 'Počítač', $b];
};

/* miesta v licencii: jeden človek = jedno miesto, nech je prihlásený z koľkých zariadení chce */
$seatPc   = Sessions::liveUsers('PC');
$seatScan = Sessions::liveUsers('TERMINAL');
$limPc    = (int)(License::current()['limits']['users'] ?? 0);
$limScan  = (int)(License::current()['limits']['scanners'] ?? 0);
$online = 0;
foreach ($rows as $r) {
    if ((int)$r['live'] === 1) {
        $online++;
    }
}

$WATCH_SESSIONS = true;      /* zoznam sa po zmene sám obnoví */
$PAGE_TITLE    = 'Kto je prihlásený';
$PAGE_ICON     = 'user-clock';
$PAGE_SUBTITLE = 'prihlásenia na počítačoch a skeneroch – odkiaľ a kedy naposledy';
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-6 col-md-3"><div class="hx-kpi k-green"><span class="k-label">Pracujú na počítači (licencia)</span>
    <span class="k-value"><?= count($seatPc) ?><?= $limPc > 0 ? ' / ' . $limPc : '' ?></span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi k-green"><span class="k-label">Pracujú v skeneri (licencia)</span>
    <span class="k-value"><?= count($seatScan) ?><?= $limScan > 0 ? ' / ' . $limScan : '' ?></span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi"><span class="k-label">Otvorené zariadenia (teraz)</span>
    <span class="k-value"><?= $online ?></span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi"><span class="k-label">Prihlásené zariadenia <?= $all ? '(30 dní)' : '(8 hodín)' ?></span>
    <span class="k-value"><?= count($rows) ?></span></div></div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-user-clock"></i> Prihlásenia
    <span class="ms-auto">
      <a class="hx-btn hx-btn-line hx-btn-sm<?= $all ? '' : ' active' ?>" href="<?= url('sessions') ?>">Posledných 8 hodín</a>
      <a class="hx-btn hx-btn-line hx-btn-sm<?= $all ? ' active' : '' ?>" href="<?= url('sessions', ['all' => 1]) ?>">Všetky (30 dní)</a>
    </span>
  </div>
  <?php if (!Sessions::ready()): ?>
    <div class="hx-panel-body text-muted">Zoznam sa zobrazí po aktualizácii databázy.</div>
  <?php else: ?>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr><th style="width:120px">Stav</th><th>Používateľ</th><th>Zariadenie</th><th style="width:130px">IP adresa</th>
        <th style="width:140px">Prihlásený od</th><th style="width:140px">Naposledy</th><th style="width:100px" class="hx-gx-noflt"></th></tr></thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="hx-empty">Nikto nie je prihlásený<?= $all ? '' : ' za posledných 8 hodín' ?>.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): [$stk, $stTxt, $stCls] = $state((string)$r['last_seen_at'], (int)$r['live'] === 1); [$ico, $dev, $detail] = $what($r); ?>
        <tr <?= $stk === 'away' ? 'style="opacity:.7"' : '' ?>>
          <td><span class="hx-status <?= $stCls ?>"><?= $stk === 'online' ? '● ' : '' ?><?= h($stTxt) ?></span></td>
          <td><b><?= h((string)$r['full_name']) ?></b> <span class="text-muted">(<?= h((string)$r['username']) ?>)</span>
            <?= (int)$r['is_active'] ? '' : ' <span class="hx-status st-cancelled">blokovaný</span>' ?></td>
          <td><i class="fa-solid fa-<?= $ico ?> text-muted"></i> <?= h($dev) ?>
            <?php if ($detail !== ''): ?><div class="text-muted" style="font-size:12px"><?= h($detail) ?></div><?php endif; ?></td>
          <td><?= h((string)$r['ip_address']) ?></td>
          <td><?= h(fmt_datetime((string)$r['created_at'])) ?></td>
          <td><?= h(fmt_datetime((string)$r['last_seen_at'])) ?></td>
          <td>
            <?php if ((int)$r['id'] === $me): ?>
              <span class="text-muted" style="font-size:12px">toto ste vy</span>
            <?php else: ?>
              <form method="post" onsubmit="return confirm('Odhlásiť toto zariadenie? Používateľ sa bude musieť prihlásiť znova.');">
                <?= csrf_field() ?><input type="hidden" name="act" value="revoke"><input type="hidden" name="sid" value="<?= (int)$r['id'] ?>">
                <button class="hx-btn hx-btn-line hx-btn-sm hx-btn-danger">Odhlásiť</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="hx-panel-body text-muted small">
    Do licencie sa ráta <b>človek, nie zariadenie</b>: kto je prihlásený na troch počítačoch, zaberá jedno miesto.
    <b>Odhlásiť</b> uvoľní miesto hneď a skener sa do 5 sekúnd vráti na prihlásenie. Miesto sa uvoľní hneď aj vtedy,
    keď sa človek odhlási sám alebo zavrie aplikáciu či prehliadač. Keď sa skener odmlčí bez rozlúčky (vybitá batéria,
    výpadok Wi-Fi), miesto sa uvoľní do 20 sekúnd; so zhasnutým displejom ho drží 30 minút. Zoznam sa obnovuje sám.
    Zelené = drží miesto v licencii. Prihlásenie bez práce vyprší
    na počítači po čase z nastavenia (session_timeout), na skeneri po 30 dňoch nečinnosti. Skener z aplikácie sa ukazuje
    s menom zariadenia zo stránky <a href="<?= url('scanners') ?>">Skenery</a>.
  </div>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
