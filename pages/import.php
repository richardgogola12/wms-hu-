<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Import z Excelu / CSV – trojkrokový sprievodca:
 *   1. výber typu + nahranie súboru
 *   2. priradenie stĺpcov a nastavenia
 *   3. kontrola (náhľad + chyby) a zápis
 */
$cid  = Auth::companyId();
$defs = Importer::definitions();

/* dostupné typy podľa práv */
$allowed = [];
foreach ($defs as $k => $d) {
    if ($k === 'docitems') {
        if (Auth::canAny(['doc.in.edit', 'doc.out.edit', 'doc.transfer.edit'])) {
            $allowed[$k] = $d;
        }
    } elseif ($d['perm'] === null || Auth::can($d['perm'])) {
        $allowed[$k] = $d;
    }
}
if (!$allowed) {
    http_response_code(403);
    $PAGE_TITLE = 'Prístup zamietnutý';
    include __DIR__ . '/../views/header.php';
    include __DIR__ . '/../views/403.php';
    include __DIR__ . '/../views/footer.php';
    return;
}

$STORE = __DIR__ . '/../storage/imports';
if (!is_dir($STORE)) {
    @mkdir($STORE, 0770, true);
}

/* ---------- stiahnutie vzorovej šablóny ---------- */
if (get_str('tpl') !== '' && isset($allowed[get_str('tpl')])) {
    $t = get_str('tpl');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sablona_' . $t . '.csv"');
    echo Importer::template($t);
    exit;
}

/* ---------- zrušenie rozpracovaného importu ---------- */
if (get_str('back') === '1' && !empty($_SESSION['import'])) {
    $_SESSION['import']['step'] = 2;
    redirect(url('import'));
}

if (get_str('reset') === '1') {
    if (!empty($_SESSION['import']['path']) && is_file($_SESSION['import']['path'])) {
        @unlink($_SESSION['import']['path']);
    }
    unset($_SESSION['import']);
    redirect(url('import'));
}

$step = 1;
$imp  = $_SESSION['import'] ?? null;
if ($imp && is_file($imp['path'])) {
    $step = (int)($imp['step'] ?? 2);
} else {
    unset($_SESSION['import']);
    $imp = null;
}

/* =====================================================================
 * POST
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* ---------- 1. nahranie súboru ---------- */
    if ($act === 'upload') {
        $type = post_str('type');
        if (!isset($allowed[$type])) {
            flash('danger', 'Neplatný typ importu alebo nemáte oprávnenie.');
            redirect(url('import'));
        }
        if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            $err = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
            $msg = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
                ? 'Súbor je príliš veľký (limit servera: ' . h(ini_get('upload_max_filesize')) . ').'
                : 'Nebol nahraný žiadny súbor.';
            flash('danger', $msg);
            redirect(url('import'));
        }
        $orig = (string)$_FILES['file']['name'];
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xlsm', 'csv', 'txt'], true)) {
            flash('danger', 'Podporované sú súbory .xlsx a .csv (nahrané: .' . h($ext) . ').');
            redirect(url('import'));
        }
        $dest = $STORE . '/imp_' . Auth::id() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $dest)) {
            flash('danger', 'Súbor sa nepodarilo uložiť. Overte práva na zápis do adresára storage/imports.');
            redirect(url('import'));
        }
        @chmod($dest, 0640);

        try {
            $peek = SpreadsheetReader::read($dest, $ext, 30, 0);
        } catch (Throwable $e) {
            @unlink($dest);
            flash('danger', h($e->getMessage()));
            redirect(url('import'));
        }
        if (!$peek['rows']) {
            @unlink($dest);
            flash('danger', 'Súbor neobsahuje žiadne údaje.');
            redirect(url('import'));
        }

        $_SESSION['import'] = [
            'type'      => $type,
            'path'      => $dest,
            'ext'       => $ext,
            'name'      => $orig,
            'sheets'    => $peek['sheets'],
            'sheet'     => 0,
            'header_row' => 1,
            'step'      => 2,
            'map'       => Importer::autoMap($type, $peek['rows'][0]),
            'opt'       => [],
        ];
        redirect(url('import'));
    }

    /* ---------- zmena hárku / riadku hlavičky ---------- */
    if ($act === 'resheet' && $imp) {
        $_SESSION['import']['sheet'] = post_int('sheet');
        $_SESSION['import']['header_row'] = max(0, post_int('header_row', 1));
        try {
            $peek = SpreadsheetReader::read($imp['path'], $imp['ext'], 30, post_int('sheet'));
            $hIdx = max(0, post_int('header_row', 1) - 1);
            if (isset($peek['rows'][$hIdx])) {
                $_SESSION['import']['map'] = Importer::autoMap($imp['type'], $peek['rows'][$hIdx]);
            }
        } catch (Throwable $e) {
            flash('danger', h($e->getMessage()));
        }
        redirect(url('import'));
    }

    /* ---------- 2. uloženie mapovania → kontrola ---------- */
    if ($act === 'map' && $imp) {
        $map = [];
        foreach (array_keys($defs[$imp['type']]['fields']) as $key) {
            $map[$key] = post_int('col_' . $key, -1);
        }
        $_SESSION['import']['map'] = $map;
        $_SESSION['import']['opt'] = [
            'update_existing'  => post_int('update_existing'),
            'create_categories' => post_int('create_categories'),
            'auto_post'        => post_int('auto_post'),
            'add_missing'      => post_int('add_missing'),
            /* Počiatočný stav sa naskladňuje na sklad z pätičky. */
            'warehouse_id'     => $imp['type'] === 'stock_init' ? require_context_wh(url('import')) : 0,
            'document_id'      => post_int('document_id'),
            'inventory_id'     => post_int('inventory_id'),
            'doc_date'         => post_str('doc_date') ?: date('Y-m-d'),
            'file_name'        => $imp['name'],
        ];
        /* lokácie sa viažu na sklad – odvodíme ho z cieľového dokladu / inventúry */
        if ($imp['type'] === 'docitems' && !$_SESSION['import']['opt']['warehouse_id']) {
            $w = DB::val('SELECT warehouse_id FROM documents WHERE id = :i AND company_id = :c',
                         ['i' => (int)$_SESSION['import']['opt']['document_id'], 'c' => $cid], 0);
            $_SESSION['import']['opt']['warehouse_id'] = (int)$w;
        }
        if ($imp['type'] === 'inventory') {
            $w = DB::val('SELECT warehouse_id FROM inventories WHERE id = :i AND company_id = :c',
                         ['i' => (int)$_SESSION['import']['opt']['inventory_id'], 'c' => $cid], 0);
            $_SESSION['import']['opt']['warehouse_id'] = (int)$w;
        }
        $_SESSION['import']['step'] = 3;
        redirect(url('import'));
    }

    /* ---------- 3. zápis ---------- */
    if ($act === 'commit' && $imp) {
        $type = $imp['type'];
        $d = $defs[$type];
        if ($type !== 'docitems' && $d['perm'] !== null && !Auth::can($d['perm'])) {
            flash('danger', 'Nemáte oprávnenie na tento import.');
            redirect(url('import'));
        }
        try {
            $data = SpreadsheetReader::read($imp['path'], $imp['ext'], 0, (int)$imp['sheet']);
        } catch (Throwable $e) {
            flash('danger', h($e->getMessage()));
            redirect(url('import'));
        }
        $rows = $data['rows'];
        $hRow = (int)($imp['header_row'] ?? 1);
        if ($hRow > 0) {
            $rows = array_slice($rows, $hRow);
        }
        $opt = $imp['opt'];
        $opt['first_data_row'] = $hRow + 1;

        $res = Importer::validate($type, $rows, $imp['map'], $opt);
        if (!$res['ok']) {
            flash('warning', 'Nie je čo importovať – všetky riadky boli preskočené alebo chybné.');
            redirect(url('import'));
        }
        if ($res['errors'] && !post_int('ignore_errors')) {
            flash('danger', 'Import zastavený – súbor obsahuje ' . count($res['errors'])
                . ' chybných riadkov. Opravte ich alebo zvoľte preskočenie chybných riadkov.');
            redirect(url('import'));
        }

        $out = Importer::commit($type, $res['ok'], $opt);
        if (!empty($imp['path']) && is_file($imp['path'])) {
            @unlink($imp['path']);
        }
        unset($_SESSION['import']);
        flash($out['ok'] ? 'success' : 'danger', $out['message']);

        if ($out['ok'] && !empty($out['doc_id'])) {
            redirect(url('document_view', ['id' => $out['doc_id']]));
        }
        if ($out['ok'] && !empty($out['inventory_id'])) {
            redirect(url('inventory_form', ['id' => $out['inventory_id']]));
        }
        if ($out['ok'] && $type === 'products') {
            redirect(url('products'));
        }
        if ($out['ok'] && $type === 'partners') {
            redirect(url('partners'));
        }
        redirect(url('import'));
    }
}

$PAGE_TITLE = 'Import z Excelu';
$PAGE_ICON  = 'file-arrow-up';
$PAGE_SUBTITLE = 'hromadné načítanie údajov zo súboru';
if ($imp && $step >= 2 && isset($defs[$imp['type']])) {
    $PAGE_SUBTITLE = $defs[$imp['type']]['title'] . ' · súbor ' . $imp['name'];
    $RIBBON['actions'] = [['Import', [
        ['xmark', "Zrušiť\nimport", url('import', ['reset' => 1]), 'big', null],
    ]]];
}
include __DIR__ . '/../views/header.php';

/* =====================================================================
 * KROK 1 – výber typu a nahranie
 * ===================================================================== */
if ($step === 1):
?>
<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-1"></i> Krok 1 – čo chcete importovať</div>
  <div class="hx-panel-body">
    <form method="post" enctype="multipart/form-data" class="hx-form">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="upload">

      <div class="row g-2 mb-3">
        <?php foreach ($allowed as $k => $d): ?>
          <div class="col-md-6">
            <label class="w-100" style="cursor:pointer">
              <input type="radio" name="type" value="<?= h($k) ?>" class="form-check-input me-2"
                     <?= $k === 'products' ? 'checked' : '' ?> required>
              <span style="font-weight:600"><i class="fa-solid fa-<?= h($d['icon']) ?>"></i> <?= h($d['title']) ?></span>
              <div class="text-muted" style="font-size:11.5px;padding-left:22px"><?= h($d['desc']) ?></div>
              <div style="padding-left:22px;margin-top:2px">
                <a href="<?= url('import', ['tpl' => $k]) ?>" style="font-size:11px">
                  <i class="fa-solid fa-download"></i> stiahnuť vzorovú šablónu</a>
              </div>
            </label>
          </div>
        <?php endforeach; ?>
      </div>

      <fieldset class="hx-fieldset">
        <legend>Zdrojový súbor</legend>
        <input type="file" name="file" class="form-control" accept=".xlsx,.xlsm,.csv,.txt" required>
        <div class="text-muted mt-2" style="font-size:11.5px">
          Podporované: <strong>.xlsx</strong> (Excel 2007+) a <strong>.csv</strong>.
          Prvý riadok má obsahovať názvy stĺpcov – systém ich priradí automaticky.
          Maximálna veľkosť podľa nastavenia servera: <?= h(ini_get('upload_max_filesize')) ?>.
        </div>
      </fieldset>

      <button class="btn btn-sm btn-primary"><i class="fa-solid fa-upload"></i> Nahrať a pokračovať</button>
    </form>
  </div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-circle-info"></i> Ako pripraviť súbor</div>
  <div class="hx-panel-body" style="font-size:12.5px">
    <ol class="mb-0">
      <li>Stiahnite si vzorovú šablónu pre zvolený typ (odkaz pri každej možnosti).</li>
      <li>V Exceli doplňte riadky – <strong>prvý riadok nechajte ako hlavičku</strong>.</li>
      <li>Uložte ako <em>Zošit programu Excel (.xlsx)</em> alebo <em>CSV UTF-8</em>.</li>
      <li>Nahrajte súbor sem. V ďalšom kroku skontrolujete priradenie stĺpcov a uvidíte náhľad
          aj zoznam prípadných chýb ešte pred zápisom do databázy.</li>
    </ol>
  </div>
</div>

<?php
/* =====================================================================
 * KROK 2 – mapovanie stĺpcov
 * ===================================================================== */
elseif ($step === 2):
    $type = $imp['type'];
    $def  = $defs[$type];
    try {
        $peek = SpreadsheetReader::read($imp['path'], $imp['ext'], 12, (int)$imp['sheet']);
    } catch (Throwable $e) {
        flash('danger', h($e->getMessage()));
        $peek = ['rows' => [], 'sheets' => [], 'truncated' => false];
    }
    $rows   = $peek['rows'];
    $hIdx   = max(0, (int)$imp['header_row'] - 1);
    $header = $rows[$hIdx] ?? ($rows[0] ?? []);
    $colCount = 0;
    foreach ($rows as $r) {
        $colCount = max($colCount, count($r));
    }

    $drafts = DB::all(
        "SELECT id, number, doc_type, doc_date FROM documents
         WHERE company_id = :c AND status = 'DRAFT'" . wh_cond('warehouse_id') . " ORDER BY id DESC LIMIT 40", ['c' => $cid]);
    $invs = DB::all(
        "SELECT id, number, name FROM inventories
         WHERE company_id = :c AND status IN ('OPEN','COUNTING')" . wh_cond('warehouse_id') . " ORDER BY id DESC LIMIT 20", ['c' => $cid]);
?>
<form method="post" class="hx-form">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="map">

  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-2"></i> Krok 2 – priradenie stĺpcov</div>
    <div class="hx-panel-body">
      <?php if (count($imp['sheets']) > 1 || $imp['ext'] !== 'csv'): ?>
        <div class="row g-2 align-items-end mb-3">
          <?php if (count($imp['sheets']) > 1): ?>
            <div class="col-md-4">
              <label>Hárok</label>
              <select name="sheet" class="form-select" form="sheetForm">
                <?php foreach ($imp['sheets'] as $i => $sn): ?>
                  <option value="<?= (int)$i ?>" <?= (int)$imp['sheet'] === $i ? 'selected' : '' ?>><?= h($sn) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endif; ?>
          <div class="col-md-3">
            <label>Riadok s hlavičkou</label>
            <input type="number" name="header_row" class="form-control" min="0" max="20"
                   value="<?= (int)$imp['header_row'] ?>" form="sheetForm">
          </div>
          <div class="col-md-3">
            <button class="btn btn-sm btn-outline-primary" form="sheetForm">
              <i class="fa-solid fa-arrows-rotate"></i> Načítať znova</button>
          </div>
        </div>
      <?php endif; ?>

      <div class="row">
        <?php foreach ($def['fields'] as $key => $f): $sel = $imp['map'][$key] ?? -1; ?>
          <div class="col-md-4 mb-r">
            <label class="<?= $f[1] ? 'hx-req' : '' ?>"><?= h($f[0]) ?></label>
            <select name="col_<?= h($key) ?>" class="form-select <?= $f[1] && $sel < 0 ? 'border-danger' : '' ?>">
              <option value="-1">— neimportovať —</option>
              <?php for ($c = 0; $c < $colCount; $c++):
                $lbl = trim((string)($header[$c] ?? ''));
                $lbl = $lbl !== '' ? $lbl : '(bez názvu)'; ?>
                <option value="<?= $c ?>" <?= $sel === $c ? 'selected' : '' ?>>
                  <?= h(col_letter($c)) ?> · <?= h(mb_strimwidth($lbl, 0, 28, '…')) ?></option>
              <?php endfor; ?>
            </select>
          </div>
        <?php endforeach; ?>
      </div>

      <fieldset class="hx-fieldset">
        <legend>Nastavenia importu</legend>
        <div class="row">
          <?php if (in_array($type, ['products', 'partners'], true)): ?>
            <div class="col-md-6">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="update_existing" value="1" id="ue" checked>
                <label class="form-check-label" for="ue">Aktualizovať existujúce záznamy podľa kódu
                  <small class="text-muted d-block">ak je vypnuté, existujúce sa preskočia</small></label>
              </div>
            </div>
          <?php endif; ?>
          <?php if ($type === 'products'): ?>
            <div class="col-md-6">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="create_categories" value="1" id="cc" checked>
                <label class="form-check-label" for="cc">Vytvárať chýbajúce kategórie</label>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($type === 'stock_init'): ?>
            <div class="col-md-4 mb-r">
              <label class="hx-req">Sklad</label>
              <?= wh_badge() ?>
            </div>
            <div class="col-md-4 mb-r">
              <label>Dátum dokladu</label>
              <input type="date" name="doc_date" class="form-control" value="<?= h(date('Y-m-d')) ?>">
            </div>
            <div class="col-md-4">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" name="auto_post" value="1" id="ap"
                       <?= Auth::can('doc.in.post') ? 'checked' : 'disabled' ?>>
                <label class="form-check-label" for="ap">Rovno zrealizovať na sklad
                  <small class="text-muted d-block">inak zostane rozpracovaná príjemka na kontrolu</small></label>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($type === 'docitems'): ?>
            <div class="col-md-8 mb-r">
              <label class="hx-req">Cieľový rozpracovaný doklad</label>
              <?php if (!$drafts): ?>
                <div class="alert alert-warning py-2 mb-0" style="font-size:12px">
                  Nie je k dispozícii žiadny rozpracovaný doklad. Najprv ho vytvorte.</div>
              <?php else: ?>
                <select name="document_id" class="form-select" required>
                  <?php foreach ($drafts as $dr): ?>
                    <option value="<?= (int)$dr['id'] ?>">
                      <?= h((string)$dr['number']) ?> · <?= h(doc_type_name((string)$dr['doc_type'])) ?>
                      · <?= h(fmt_date($dr['doc_date'])) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </div>
            <div class="col-md-4 mb-r">
              <label>Lokácie</label>
              <div class="text-muted" style="font-size:11.5px;padding-top:6px">
                Kódy lokácií sa vyhodnotia voči skladu zvoleného dokladu.
              </div>
            </div>
          <?php endif; ?>

          <?php if ($type === 'inventory'): ?>
            <div class="col-md-8 mb-r">
              <label class="hx-req">Otvorená inventúra</label>
              <?php if (!$invs): ?>
                <div class="alert alert-warning py-2 mb-0" style="font-size:12px">
                  Nie je otvorená žiadna inventúra.</div>
              <?php else: ?>
                <select name="inventory_id" class="form-select" required>
                  <?php foreach ($invs as $iv): ?>
                    <option value="<?= (int)$iv['id'] ?>"><?= h((string)$iv['number']) ?> – <?= h((string)$iv['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </div>
            <div class="col-md-4">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" name="add_missing" value="1" id="am">
                <label class="form-check-label" for="am">Doplniť položky, ktoré v inventúre nie sú
                  <small class="text-muted d-block">systémový stav 0 = prebytok</small></label>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </fieldset>

      <button class="btn btn-sm btn-primary"><i class="fa-solid fa-check"></i> Skontrolovať údaje</button>
      <a class="btn btn-sm btn-secondary" href="<?= url('import', ['reset' => 1]) ?>">Zrušiť</a>
    </div>
  </div>
</form>

<form method="post" id="sheetForm" class="d-none">
  <?= csrf_field() ?><input type="hidden" name="act" value="resheet">
</form>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-table"></i> Náhľad súboru (prvých <?= count($rows) ?> riadkov)</div>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th style="width:45px">#</th>
        <?php for ($c = 0; $c < $colCount; $c++): ?>
          <th><?= h(col_letter($c)) ?></th>
        <?php endfor; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $ri => $r): ?>
        <tr <?= $ri === $hIdx ? 'style="background:#dde5ee;font-weight:600"' : '' ?>>
          <td class="text-muted"><?= $ri + 1 ?></td>
          <?php for ($c = 0; $c < $colCount; $c++): ?>
            <td><?= h(mb_strimwidth((string)($r[$c] ?? ''), 0, 26, '…')) ?></td>
          <?php endfor; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php
/* =====================================================================
 * KROK 3 – kontrola a zápis
 * ===================================================================== */
else:
    $type = $imp['type'];
    $def  = $defs[$type];
    try {
        $data = SpreadsheetReader::read($imp['path'], $imp['ext'], 0, (int)$imp['sheet']);
    } catch (Throwable $e) {
        flash('danger', h($e->getMessage()));
        $data = ['rows' => []];
    }
    $rows = $data['rows'];
    $hRow = (int)($imp['header_row'] ?? 1);
    if ($hRow > 0) {
        $rows = array_slice($rows, $hRow);
    }
    $opt = $imp['opt'];
    $opt['first_data_row'] = $hRow + 1;
    $res = Importer::validate($type, $rows, $imp['map'], $opt);
    $okCount = count($res['ok']);
    $errCount = count($res['errors']);
?>
<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Riadkov v súbore</span>
    <span class="k-value"><?= count($rows) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-green"><span class="k-label">Pripravených na zápis</span>
    <span class="k-value"><?= $okCount ?></span>
    <span class="k-sub">nových <?= (int)$res['stats']['new'] ?> · úprav <?= (int)$res['stats']['update'] ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-amber"><span class="k-label">Preskočených</span>
    <span class="k-value"><?= (int)$res['stats']['skip'] ?></span>
    <span class="k-sub">už existujú</span></div></div>
  <div class="col-md-3"><div class="hx-kpi k-red"><span class="k-label">Chybných riadkov</span>
    <span class="k-value"><?= $errCount ?></span></div></div>
</div>

<?php if ($errCount): ?>
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-triangle-exclamation text-danger"></i>
      Chybné riadky (<?= $errCount ?>)</div>
    <div class="hx-grid-wrap" style="max-height:300px;overflow-y:auto">
      <table class="hx-grid">
        <thead><tr><th style="width:90px">Riadok</th><th>Popis chyby</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($res['errors'], 0, 300) as $e): ?>
          <tr><td><strong><?= (int)$e['row'] ?></strong></td>
              <td style="white-space:normal" class="text-danger"><?= h($e['msg']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($errCount > 300): ?>
      <div class="hx-panel-body text-muted" style="font-size:12px">Zobrazených prvých 300 chýb.</div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-eye"></i> Náhľad údajov na zápis (prvých 20)</div>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th style="width:60px">Riadok</th>
        <?php if (in_array($type, ['products', 'partners'], true)): ?>
          <th style="width:80px">Akcia</th><th style="width:120px">Kód</th><th>Názov</th>
        <?php else: ?>
          <th style="width:120px">Kód tovaru</th><th>Názov</th>
          <th style="width:110px" class="hx-num">Množstvo</th><th style="width:100px">Lokácia</th>
        <?php endif; ?>
      </tr></thead>
      <tbody>
      <?php if (!$res['ok']): ?>
        <tr><td colspan="5" class="hx-empty">Žiadne riadky na zápis.</td></tr>
      <?php endif; ?>
      <?php foreach (array_slice($res['ok'], 0, 20) as $v): ?>
        <tr>
          <td class="text-muted"><?= (int)$v['line'] ?></td>
          <?php if (in_array($type, ['products', 'partners'], true)): ?>
            <td><?= $v['id'] > 0
                ? '<span class="hx-status st-confirmed">úprava</span>'
                : '<span class="hx-status st-posted">nový</span>' ?></td>
            <td><strong><?= h((string)$v['code']) ?></strong></td>
            <td><?= h((string)$v['raw']['name']) ?></td>
          <?php else: ?>
            <td><strong><?= h((string)$v['product']['code']) ?></strong></td>
            <td><?= h((string)$v['product']['name']) ?></td>
            <td class="hx-num"><?= fmt_qty($v['qty']) ?> <?= h((string)$v['product']['unit_code']) ?></td>
            <td><?= h((string)($v['raw']['location'] ?? '')) ?: '—' ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<form method="post" class="hx-form">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="commit">
  <div class="hx-panel">
    <div class="hx-panel-head"><i class="fa-solid fa-3"></i> Krok 3 – zápis do databázy</div>
    <div class="hx-panel-body">
      <?php if ($errCount): ?>
        <div class="form-check mb-2">
          <input class="form-check-input" type="checkbox" name="ignore_errors" value="1" id="ie">
          <label class="form-check-label" for="ie">
            Preskočiť chybné riadky a zapísať zvyšných <strong><?= $okCount ?></strong></label>
        </div>
      <?php endif; ?>
      <?php if ($type === 'stock_init' || $type === 'docitems'): ?>
        <div class="alert alert-info py-2" style="font-size:12px">
          <i class="fa-solid fa-circle-info"></i>
          <?= $type === 'stock_init'
              ? 'Vytvorí sa príjemka so všetkými položkami' . (!empty($opt['auto_post']) ? ' a hneď sa zrealizuje na sklad.' : ' v stave Rozpracovaný.')
              : 'Položky sa pridajú na koniec zvoleného dokladu.' ?>
        </div>
      <?php endif; ?>
      <button class="btn btn-success" <?= $okCount === 0 ? 'disabled' : '' ?>
              data-confirm="Spustiť zápis <?= $okCount ?> riadkov do databázy?">
        <i class="fa-solid fa-database"></i> Importovať <?= $okCount ?> riadkov
      </button>
      <a class="btn btn-secondary" href="<?= url('import', ['back' => 1]) ?>"><i class="fa-solid fa-arrow-left"></i> Späť na mapovanie</a>
      <a class="btn btn-outline-danger" href="<?= url('import', ['reset' => 1]) ?>">Zrušiť import</a>
    </div>
  </div>
</form>
<?php endif; ?>

<?php include __DIR__ . '/../views/footer.php'; ?>
