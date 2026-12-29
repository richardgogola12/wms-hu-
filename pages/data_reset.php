<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Vymazanie a reset dát skladu (právo data.reset – predvolene len rola Administrátor).
 * Pred každou zmenou sa uloží záloha databázy; všetko beží v jednej transakcii.
 */
Auth::require('data.reset');
$cid = Auth::companyId();

$whs = DB::all('SELECT id, code, name FROM warehouses WHERE company_id = :c ORDER BY code', ['c' => $cid]);
$allowed = Auth::warehouseIds();            // null = všetky sklady spoločnosti
if ($allowed !== null) {
    $whs = array_values(array_filter($whs, static fn($w) => in_array((int)$w['id'], array_map('intval', $allowed), true)));
}
$whIds = array_map(static fn($w) => (int)$w['id'], $whs);
$wid = get_int('w') ?: (int)(Context::warehouseId() ?: ($whs[0]['id'] ?? 0));
$wh = null;
foreach ($whs as $w) {
    if ((int)$w['id'] === $wid) {
        $wh = $w;
    }
}

/* ukážkové dáta – len správca systému; pridajú dve vymyslené spoločnosti */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'demo') {
    csrf_verify();
    if (!Auth::isSuperadmin()) {
        flash('danger', 'Ukážkové dáta môže nahrať len správca systému.');
    } else {
        $res = DemoData::load(Auth::id());
        Audit::log('SYSTEM', 0, 'DEMO', 'Nahrané ukážkové dáta');
        $_SESSION['demo_report'] = DemoData::reportHtml($res);
    }
    redirect(url('data_reset') . '#demo');
}

/* úplný reset – len správca systému, s heslom a opísaním textu */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'factory') {
    csrf_verify();
    if (!Auth::isSuperadmin()) {
        flash('danger', 'Úplný reset môže spustiť len správca systému.');
    } elseif (mb_strtoupper(trim(post_str('word'))) !== FactoryReset::WORD) {
        flash('danger', 'Na potvrdenie opíšte presne <b>' . FactoryReset::WORD . '</b>. Nič sa nezmazalo.');
    } elseif (!password_verify((string)($_POST['password'] ?? ''),
                               (string)DB::val('SELECT password_hash FROM users WHERE id = :i', ['i' => Auth::id()], ''))) {
        usleep(700000);
        Audit::log('SYSTEM', 0, 'FACTORY_RESET', 'Úplný reset odmietnutý – nesprávne heslo');
        flash('danger', 'Heslo nesedí. Nič sa nezmazalo.');
    } else {
        $res = FactoryReset::run(post_str('drop_config') === '1');
        if ($res['ok']) {
            $_SESSION = [];
            session_destroy();
            header('Location: install.php');
            exit;
        }
        die('<meta charset="utf-8"><div style="font-family:sans-serif;padding:30px">' . h($res['message']) . '</div>');
    }
    redirect(url('data_reset') . '#factory');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('act') === 'run') {
    csrf_verify();
    $wid = post_int('w');
    $wh = DB::one('SELECT id, code, name FROM warehouses WHERE id = :w AND company_id = :c', ['w' => $wid, 'c' => $cid]);
    $scopes = array_map('strval', (array)($_POST['scope'] ?? []));
    if (!$wh || !in_array((int)$wh['id'], $whIds, true)) {
        flash('danger', 'Vyberte sklad, ku ktorému máte prístup.');
    } elseif (!$scopes) {
        flash('danger', 'Vyberte, čo sa má vymazať.');
    } elseif (mb_strtoupper(trim(post_str('confirm_code'))) !== mb_strtoupper((string)$wh['code'])) {
        flash('danger', 'Na potvrdenie opíšte presne kód skladu <b>' . h($wh['code']) . '</b>. Nič sa nevymazalo.');
    } elseif (post_str('understand') !== '1') {
        flash('danger', 'Potvrďte, že rozumiete, že sa to nedá vrátiť. Nič sa nevymazalo.');
    } else {
        @set_time_limit(0);
        $res = DataReset::run($cid, (int)$wh['id'], $scopes, (int)Auth::id());
        flash($res['ok'] ? 'success' : 'danger', h($res['message'])
            . (!empty($res['backup']) ? '<br><small>Záloha pred zmenou: <b>' . h($res['backup']) . '</b>'
                . (Auth::isSuperadmin() ? ' – na stiahnutie v <a href="' . url('update') . '">Aktualizácii systému</a>' : ' (uložená na serveri)')
                . '</small>' : ''));
    }
    redirect(url('data_reset', ['w' => $wid]));
}

$pv = $wh ? DataReset::preview($cid, (int)$wh['id']) : null;

$PAGE_TITLE = 'Vymazanie a reset dát';
$PAGE_ICON = 'eraser';
$PAGE_SUBTITLE = 'vynulovanie zásob alebo čistý štart skladu – číselníky zostanú';
include __DIR__ . '/../views/header.php';
?>

<div class="alert alert-warning hx-alert">
  <i class="fa-solid fa-triangle-exclamation"></i>
  <strong>Pozor – zásah do dát.</strong> Pred každým vymazaním sa automaticky uloží záloha celej databázy
  a všetko prebehne naraz (buď všetko, alebo nič). Vymazané údaje sa dajú vrátiť len obnovením zálohy.
  Tovar, partneri, ceny, používatelia a nastavenia sa nemažú.
</div>

<form method="get" class="hx-panel mb-3">
  <input type="hidden" name="p" value="data_reset">
  <div class="hx-panel-head"><i class="fa-solid fa-warehouse"></i> <b>Sklad</b></div>
  <div class="hx-panel-body d-flex gap-2 align-items-end flex-wrap">
    <div style="min-width:260px">
      <label class="form-label">Sklad, ktorého sa to týka</label>
      <select name="w" class="form-select" onchange="this.form.submit()">
        <?php foreach ($whs as $w): ?>
          <option value="<?= (int)$w['id'] ?>" <?= $wh && (int)$w['id'] === (int)$wh['id'] ? 'selected' : '' ?>>
            <?= h($w['code'] . ' – ' . $w['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <noscript><button class="hx-btn hx-btn-line">Zobraziť</button></noscript>
  </div>
</form>

<?php if ($wh && $pv): ?>
<div class="hx-panel mb-3">
  <div class="hx-panel-head"><i class="fa-solid fa-chart-simple"></i> <b>Čo je teraz na sklade <?= h($wh['code']) ?></b></div>
  <div class="hx-panel-body">
    <div class="row g-2">
      <?php foreach ([
          ['Riadky zásoby', fmt_qty($pv['stock_rows'], 0)],
          ['Množstvo spolu', fmt_qty($pv['stock_qty'])],
          ['Hodnota zásoby', fmt_money($pv['stock_value'])],
          ['Doklady', fmt_qty($pv['documents'], 0)],
          ['Pohyby', fmt_qty($pv['movements'], 0)],
          ['Inventúry', fmt_qty($pv['inventories'], 0)],
          ['Objednávky', fmt_qty($pv['orders'], 0)],
          ['Lokácie', fmt_qty($pv['locations'], 0)],
          ['Zariadenia skenerov', fmt_qty($pv['devices'], 0)],
          ['Skladové karty (celá spoločnosť)', fmt_qty($pv['products'], 0)],
          ['Karty bez histórie', fmt_qty($pv['products_free'], 0)],
          ['Kategórie tovaru', fmt_qty($pv['categories'], 0)],
      ] as [$k, $v]): ?>
        <div class="col-6 col-md-4 col-xl-2"><div class="hx-kpi"><span class="k-label"><?= h($k) ?></span>
          <span class="k-value" style="font-size:20px"><?= h((string)$v) ?></span></div></div>
      <?php endforeach; ?>
    </div>
    <?php if ($pv['reserved'] > 0 || $pv['blocked'] > 0): ?>
      <p class="text-muted mt-2 mb-0" style="font-size:13px">
        Odložené pre potvrdené doklady: <b><?= h(fmt_qty($pv['reserved'])) ?></b> ·
        blokované: <b><?= h(fmt_qty($pv['blocked'])) ?></b>. Pri <i>Vynulovať zásoby</i> ich treba najprv uvoľniť;
        <i>Vymazať doklady, pohyby a zásoby</i> ich zmaže spolu s dokladmi.</p>
    <?php endif; ?>
  </div>
</div>

<form method="post" class="hx-panel" id="resetForm">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="run">
  <input type="hidden" name="w" value="<?= (int)$wh['id'] ?>">
  <div class="hx-panel-head"><i class="fa-solid fa-eraser"></i> <b>Čo vymazať</b></div>
  <div class="hx-panel-body">
    <div class="mb-2" style="font-weight:700"><i class="fa-solid fa-warehouse"></i> Sklad <?= h($wh['code']) ?></div>
    <?php foreach (DataReset::SCOPES as $k => [$label, $desc]): ?>
      <?php if ($k === DataReset::COMPANY_SCOPES[0]): ?>
        <div class="mt-3 mb-2" style="font-weight:700"><i class="fa-solid fa-building"></i> Celá spoločnosť
          <span class="text-muted" style="font-weight:400;font-size:13px">– skladové karty sú spoločné pre všetky sklady</span></div>
      <?php endif; ?>
      <label class="d-flex gap-2 align-items-start p-2 mb-2" style="border:1px solid var(--hx-border);border-radius:8px;cursor:pointer">
        <input type="checkbox" class="form-check-input mt-1" name="scope[]" value="<?= h($k) ?>" data-scope="<?= h($k) ?>">
        <span><b><?= h($label) ?></b><?= $k === 'wipe' ? ' <span class="badge text-bg-danger">nedá sa vrátiť</span>' : '' ?><br>
          <span class="text-muted" style="font-size:13px"><?= h($desc) ?></span></span>
      </label>
    <?php endforeach; ?>

    <div class="row g-2 mt-2">
      <div class="col-md-5">
        <label class="form-label">Na potvrdenie opíšte kód skladu <b><?= h($wh['code']) ?></b></label>
        <input type="text" name="confirm_code" class="form-control" autocomplete="off" required>
      </div>
    </div>
    <label class="d-flex gap-2 align-items-center mt-3" style="cursor:pointer">
      <input type="checkbox" class="form-check-input" name="understand" value="1" required>
      <span>Rozumiem, že vymazané údaje sa dajú vrátiť len obnovením zálohy.</span>
    </label>

    <div class="mt-3">
      <button type="submit" class="hx-btn hx-btn-danger" style="background:var(--bad);color:#fff!important;border-color:var(--bad)!important"
              onclick="return confirm('Naozaj vykonať vybrané kroky na sklade <?= h($wh['code']) ?>? Pred zmenou sa uloží záloha databázy.')">
        <i class="fa-solid fa-eraser"></i> Vykonať na sklade <?= h($wh['code']) ?></button>
      <span class="text-muted ms-2" style="font-size:13px">Pri veľkom sklade to môže trvať aj minútu (záloha).</span>
    </div>
  </div>
</form>
<script>
(function () {
  /* Vymazanie dokladov a zásob obsahuje aj vynulovanie – obe naraz nemajú zmysel. */
  var f = document.getElementById('resetForm');
  var z = f.querySelector('[data-scope="zero"]'), w = f.querySelector('[data-scope="wipe"]');
  function syncScopes() { z.disabled = w.checked; if (w.checked) { z.checked = false; } }
  w.addEventListener("change", syncScopes);
  syncScopes();
})();
</script>
<?php else: ?>
  <div class="hx-panel"><div class="hx-panel-body text-muted">Spoločnosť nemá žiadny sklad.</div></div>
<?php endif; ?>

<?php if (Auth::isSuperadmin()): ?>
<form method="post" class="hx-panel mt-3" id="demo" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Nahrávam… (asi minútu)'">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="demo">
  <div class="hx-panel-head"><i class="fa-solid fa-flask"></i> <b>Ukážkové dáta</b></div>
  <div class="hx-panel-body">
    <?php if (!empty($_SESSION['demo_report'])): ?>
      <div class="mb-3 demo-report"><?= $_SESSION['demo_report'] /* zostavené v DemoData::reportHtml (escapované) */ ?></div>
      <?php unset($_SESSION['demo_report']); ?>
    <?php endif; ?>
    <p class="mb-2">Pridá dve <b>vymyslené</b> spoločnosti (Horizont Distribúcia, Techno Servis), tri sklady s lokáciami, 1000 kariet
      tovaru, partnerov, ceny, asi 40 dokladov všetkých typov, objednávky, inventúry, súpravy, reklamáciu, zásielku, vlnu
      vychystávania a ukážkových skladníkov. Vaše existujúce spoločnosti a dáta ostanú nedotknuté.</p>
    <button class="hx-btn hx-btn-line" onclick="return confirm('Nahrať ukážkové dáta? Pridajú sa dve nové spoločnosti.')">
      <i class="fa-solid fa-flask"></i> Nahrať ukážkové dáta</button>
  </div>
</form>
<form method="post" class="hx-panel mt-3" id="factory" style="border:2px solid var(--bad)">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="factory">
  <div class="hx-panel-head"><i class="fa-solid fa-bomb"></i> <b>Úplný reset systému</b>
    <span class="badge text-bg-danger ms-2">zmaže všetko</span></div>
  <div class="hx-panel-body">
    <p>Zmaže <b>všetky tabuľky systému</b> z databázy – všetky spoločnosti, sklady, doklady, tovar aj používateľov – a otvorí
      sprievodcu inštaláciou, ktorý systém nainštaluje odznova do tej istej databázy. Predtým sa uloží záloha databázy
      do <code>storage/backups</code>. Miesto inštalácie v licencii sa uvoľní (ak je licenčný portál dostupný).</p>
    <div class="row g-2" style="max-width:640px">
      <div class="col-md-6"><label class="form-label">Opíšte <b><?= FactoryReset::WORD ?></b></label>
        <input type="text" name="word" class="form-control" autocomplete="off" required></div>
      <div class="col-md-6"><label class="form-label">Vaše heslo</label>
        <input type="password" name="password" class="form-control" autocomplete="current-password" required></div>
    </div>
    <label class="d-flex gap-2 align-items-center mt-3" style="cursor:pointer">
      <input type="checkbox" class="form-check-input" name="drop_config" value="1">
      <span>Začať aj s nastavením databázy (<code>config.php</code> sa odloží k zálohám a sprievodca sa spýta na všetko)</span>
    </label>
    <button class="hx-btn hx-btn-danger mt-3" style="background:var(--bad);color:#fff!important;border-color:var(--bad)!important"
            onclick="return confirm('Naozaj zmazať celý systém a nainštalovať ho odznova?')">
      <i class="fa-solid fa-bomb"></i> Zmazať všetko a začať odznova</button>
  </div>
</form>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
