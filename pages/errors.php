<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Chyby aplikácie.
 *
 * Rovnaká chyba na rovnakom mieste je jeden riadok s počítadlom – inak
 * by jedna chyba v cykle zoznam zavalila. Pri každej je vidieť, kedy sa
 * stala prvý a posledný raz, koľkokrát, na ktorej obrazovke a komu.
 *
 * „Vyriešené" nie je zmazanie: keď sa chyba stane znova, záznam sa
 * sám vráti medzi otvorené. Vďaka tomu sa dá spoľahlivo odlíšiť
 * „opravili sme to" od „už sa to nestalo, lebo to nikto nepoužíva".
 */
Auth::require('admin.errors');
$uid = Auth::id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    if ($act === 'resolve') {
        AppErrors::resolve(post_int('id'), $uid, post_str('note'));
        flash('success', 'Chyba je označená ako vyriešená. Keď sa stane znova, vráti sa sem.');
    } elseif ($act === 'reopen') {
        DB::q('UPDATE app_errors SET is_resolved = 0, resolved_by = NULL,
                      resolved_at = NULL, resolve_note = \'\' WHERE id = :i',
              ['i' => post_int('id')]);
        flash('info', 'Chyba je znova otvorená.');
    } elseif ($act === 'purge') {
        $n = AppErrors::purge(90);
        flash('success', 'Zmazaných starých vyriešených záznamov: ' . $n . '.');
    } elseif ($act === 'test') {
        /* Skúška, že evidencia naozaj funguje – bez nej sa prázdny
           zoznam nedá odlíšiť od „zapisovanie je rozbité". */
        AppErrors::note('Skúšobný záznam z obrazovky Chyby aplikácie – '
            . 'overenie, že zapisovanie funguje.', 'pages/errors.php');
        flash('success', 'Skúšobný záznam bol zapísaný – mal by byť v zozname.');
    }
    redirect(url('errors'));
}

$grid = new GridQuery([
    'kind'    => ['sql' => 'e.kind', 'type' => 'enum',
                  'enum' => ['EXCEPTION' => 'Výnimka', 'DB' => 'Databáza',
                             'MAIL' => 'Pošta', 'WARNING' => 'Upozornenie']],
    'message' => ['sql' => 'e.message',   'type' => 'text'],
    'file'    => ['sql' => 'e.file_path', 'type' => 'text'],
    'page'    => ['sql' => 'e.last_page', 'type' => 'text'],
    'hits'    => ['sql' => 'e.hit_count', 'type' => 'number'],
    'user'    => ['sql' => 'u.full_name', 'type' => 'text'],
    'first'   => ['sql' => 'e.first_seen', 'type' => 'date'],
    'last'    => ['sql' => 'e.last_seen',  'type' => 'date'],
    'state'   => ['sql' => 'e.is_resolved', 'type' => 'enum',
                  'enum' => ['0' => 'Otvorená', '1' => 'Vyriešená']],
]);

$erArg   = [];
$erWhere = '1 = 1';
/* Vyriešené sa v základnom pohľade neukazujú – filtrom stavu sa k nim
   dá dostať kedykoľvek. */
if (!$grid->hasFilter('state')) {
    $erWhere .= ' AND e.is_resolved = 0';
}

$rows = DB::all(
    'SELECT e.*, u.full_name AS user_name, ru.full_name AS resolver,
            c.name AS company_name
       FROM app_errors e
       LEFT JOIN users ru ON ru.id = e.resolved_by
       LEFT JOIN users u  ON u.id = e.last_user_id
       LEFT JOIN companies c ON c.id = e.company_id
      WHERE ' . $erWhere . $grid->whereSql($erArg) . '
      ORDER BY ' . $grid->orderSql('e.last_seen DESC') . $grid->limitSql(),
    $erArg
);

$erStat = DB::one(
    'SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN is_resolved = 0 THEN 1 ELSE 0 END),0) AS open_cnt,
            COALESCE(SUM(CASE WHEN is_resolved = 0
                               AND last_seen >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                         THEN 1 ELSE 0 END),0) AS today_cnt,
            COALESCE(SUM(hit_count),0) AS hits
       FROM app_errors'
) ?: ['total' => 0, 'open_cnt' => 0, 'today_cnt' => 0, 'hits' => 0];

$PAGE_TITLE    = 'Chyby aplikácie';
$PAGE_ICON     = 'triangle-exclamation';
$PAGE_SUBTITLE = 'čo sa v systéme nepodarilo a kedy';
$RIBBON['actions'] = [['Denník chýb', [
    ['vial', "Skúška\nzapisovania", '#', 'big', null, 'post' => ['act' => 'test']],
    ['broom', 'Upratať staré', '#', 'small', null, 'post' => ['act' => 'purge'],
     'confirm' => 'Zmazať vyriešené záznamy staršie ako 90 dní?'],
]]];
include __DIR__ . '/../views/header.php';
?>

<div class="row g-2 mb-2">
  <div class="col-6 col-md-3"><div class="hx-kpi <?= (int)$erStat['open_cnt'] > 0 ? 'k-red' : 'k-green' ?>">
    <span class="k-label">Otvorené</span>
    <span class="k-value"><?= (int)$erStat['open_cnt'] ?></span>
    <span class="k-sub">neopravené chyby</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi <?= (int)$erStat['today_cnt'] > 0 ? 'k-amber' : '' ?>">
    <span class="k-label">Za 24 hodín</span>
    <span class="k-value"><?= (int)$erStat['today_cnt'] ?></span>
    <span class="k-sub">stalo sa dnes</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">Výskytov celkom</span>
    <span class="k-value"><?= (int)$erStat['hits'] ?></span>
    <span class="k-sub">vrátane opakovaní</span></div></div>
  <div class="col-6 col-md-3"><div class="hx-kpi">
    <span class="k-label">Záznamov</span>
    <span class="k-value"><?= (int)$erStat['total'] ?></span>
    <span class="k-sub">rôznych chýb</span></div></div>
</div>

<?php
$GRID_PAGE = 'errors';
$GRID_KEEP = [];
/* Formulár filtra musí stáť mimo tabuľky. */
include __DIR__ . '/../views/grid_form.php';
?>
<div class="hx-grid-wrap">
  <table class="hx-grid" data-server-filter="1">
    <?php
    $GRID_Q    = $grid;
    $GRID_COLS = [
        'kind'    => ['Druh',       'width' => 110],
        'message' => ['Chyba'],
        'page'    => ['Obrazovka',  'width' => 110],
        'hits'    => ['Počet',      'width' => 70, 'num' => true],
        'user'    => ['Naposledy u', 'width' => 130],
        'first'   => ['Prvýkrát',   'width' => 125],
        'last'    => ['Naposledy',  'width' => 125],
        '__act'   => ['',           'width' => 90],
    ];
    include __DIR__ . '/../views/grid_filters.php';
    ?>
    <tbody>
    <?php if (!$rows): ?>
      <tr><td colspan="8" class="hx-empty">
        Žiadne otvorené chyby. Či sa zapisovanie naozaj deje, overíte
        tlačidlom „Skúška zapisovania".
      </td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><span class="hx-st <?= (int)$r['is_resolved'] ? 'st-posted' : 'st-cancelled' ?>">
          <?= h(AppErrors::kindName((string)$r['kind'])) ?></span></td>
        <td>
          <strong><?= h(mb_strimwidth((string)$r['message'], 0, 160, '…')) ?></strong>
          <?php if ((string)$r['file_path'] !== ''): ?>
            <div class="text-muted" style="font-size:11px">
              <?= h(basename((string)$r['file_path'])) ?>:<?= (int)$r['line_no'] ?>
              <?php if ($r['company_name']): ?>
                · <?= h((string)$r['company_name']) ?>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if ((int)$r['is_resolved'] === 1): ?>
            <div class="text-muted" style="font-size:11px">
              Vyriešil <?= h((string)($r['resolver'] ?? '')) ?>
              <?= h(fmt_datetime($r['resolved_at'])) ?>
              <?= (string)$r['resolve_note'] !== '' ? '· ' . h((string)$r['resolve_note']) : '' ?>
            </div>
          <?php endif; ?>
          <?php if ((string)($r['trace'] ?? '') !== ''): ?>
            <details style="margin-top:3px">
              <summary style="font-size:11px;cursor:pointer;color:#2c5f8a">Výpis zásobníka</summary>
              <pre style="font-size:10.5px;white-space:pre-wrap;margin:3px 0 0;
                          max-height:220px;overflow:auto"><?= h((string)$r['trace']) ?></pre>
            </details>
          <?php endif; ?>
        </td>
        <td><?= h((string)$r['last_page']) ?: '—' ?></td>
        <td class="hx-num"><strong><?= (int)$r['hit_count'] ?></strong></td>
        <td><?= h((string)($r['user_name'] ?? '—')) ?></td>
        <td><?= h(fmt_datetime($r['first_seen'])) ?></td>
        <td><?= h(fmt_datetime($r['last_seen'])) ?></td>
        <td>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= (int)$r['is_resolved'] ? 'reopen' : 'resolve' ?>">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <?php if ((int)$r['is_resolved']): ?>
              <button class="btn btn-sm btn-outline-secondary" title="Otvoriť znova">
                <i class="fa-solid fa-rotate-left"></i></button>
            <?php else: ?>
              <button class="btn btn-sm btn-outline-success" title="Označiť ako vyriešenú">
                <i class="fa-solid fa-check"></i></button>
            <?php endif; ?>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="hx-note">
  Zapísanie chyby nikdy nerozbije stránku – keď je nedostupná databáza,
  chyba skončí aspoň v logu servera. Upozornenie e-mailom na nové chyby
  posiela <code>tools/notify_errors.php</code>, ktorý patrí do cronu:
  <code>*/30 * * * * php /cesta/wms/tools/notify_errors.php</code>.
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
