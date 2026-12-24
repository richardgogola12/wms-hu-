<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – vlnové vychystávanie.
 *
 * Vlna je jedna obchôdzka skladom pre viac výdajok naraz. Kancelária ju
 * zostaví, terminál ju odkrokuje: krok po kroku hovorí, kam ísť, čo
 * zobrať a koľko. Obsluha potvrdí načítaním tovaru alebo tlačidlom.
 *
 * Množstvo sa zapisuje do `picked_quantity` na riadkoch výdajok – vlna
 * sama nič neodpisuje. Zásobu odpíše až realizácia tých výdajok, presne
 * ako pri bežnej kontrole výdaja. Vďaka tomu sa vlna dá kedykoľvek
 * prerušiť a dokončiť inokedy alebo niekým iným.
 *
 * Pohľady:
 *   (bez v)   zoznam vĺn pre tento sklad
 *   v=step    aktuálny krok obchôdzky
 *   v=qty     zadanie množstva, keď sa nezhoduje s očakávaným
 *   v=sum     prehľad, čo zostáva
 */
Auth::require('wave.view');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

$waveId = scan_wave_id();
$view   = get_str('v');

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* ---------- otvorenie vlny ---------- */
    if ($act === 'openwave') {
        $id = post_int('wave');
        $w  = Waves::get($id);
        if (!$w || (int)$w['company_id'] !== $cid) {
            flash('danger', 'Vlna neexistuje.');
        } elseif ((int)$w['warehouse_id'] !== scan_wh()) {
            flash('warning', 'Vlna patrí do iného skladu.');
        } elseif (!in_array((string)$w['status'], ['OPEN', 'PICKING'], true)) {
            flash('warning', 'Vlna je už ' . h(mb_strtolower(Waves::statusName((string)$w['status']))) . '.');
        } else {
            if ((string)$w['status'] === 'OPEN' && Auth::can('wave.edit')) {
                Waves::start($id, $uid, $uid);
            }
            scan_wave_set($id);
            header('Location: ' . surl('wave', ['v' => 'step']));
            exit;
        }
        header('Location: ' . surl('wave'));
        exit;
    }

    /* ---------- opustenie vlny ---------- */
    if ($act === 'leave') {
        scan_wave_set(0);
        header('Location: ' . surl('wave'));
        exit;
    }

    /* ---------- načítanie tovaru v kroku ---------- */
    if ($act === 'scan' && $waveId > 0) {
        $step = scan_wave_step($waveId);
        if (!$step) {
            header('Location: ' . surl('wave', ['v' => 'sum']));
            exit;
        }
        $code = post_str('code');
        $prod = scan_find_product($code);
        if (!$prod) {
            flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
            header('Location: ' . surl('wave', ['v' => 'step']));
            exit;
        }
        if ((int)$prod['id'] !== (int)$step['product_id']) {
            flash('warning', 'Toto nie je tovar, ktorý sa má brať. '
                . 'Očakáva sa <b>' . h((string)$step['product_code']) . '</b>.');
            header('Location: ' . surl('wave', ['v' => 'step']));
            exit;
        }

        /* Kód balenia pripíše celé balenie, obyčajný kód jeden kus.
           Ostatné prípady rieši obrazovka s množstvom. */
        $add = (float)($prod['scanned_factor'] ?? 0) ?: 1.0;
        scan_wave_pick($step, $add, $uid);
        header('Location: ' . surl('wave', ['v' => 'step']));
        exit;
    }

    /* ---------- zadané množstvo ---------- */
    if ($act === 'qty' && $waveId > 0) {
        $step = scan_wave_step($waveId);
        $qty  = post_num('qty');
        if (!$step) {
            header('Location: ' . surl('wave', ['v' => 'sum']));
            exit;
        }
        if ($qty < 0) {
            flash('danger', 'Množstvo nesmie byť záporné.');
        } else {
            scan_wave_pick($step, $qty, $uid, true);
        }
        header('Location: ' . surl('wave', ['v' => 'step']));
        exit;
    }

    /* ---------- krok sa preskočí (tovar na mieste nie je) ---------- */
    if ($act === 'skip' && $waveId > 0) {
        $step = scan_wave_step($waveId);
        if ($step) {
            scan_wave_skip((int)$step['id']);
            flash('warning', 'Krok preskočený – zostáva nevybavený.');
        }
        header('Location: ' . surl('wave', ['v' => 'step']));
        exit;
    }

    /* ---------- ukončenie obchôdzky ---------- */
    if ($act === 'finish' && $waveId > 0) {
        scan_wave_skip_clear();
        scan_wave_set(0);
        flash('success', 'Obchôdzka ukončená. Výdajky čakajú na realizáciu.');
        header('Location: ' . surl('menu'));
        exit;
    }
}

$SC_TITLE  = 'Vlna';
$SC_CAMERA = false;

/* ===================================================================
 * KROK OBCHÔDZKY
 * =================================================================== */
if ($waveId > 0 && ($view === 'step' || $view === '')) {
    $wave = Waves::get($waveId);
    if (!$wave) {
        scan_wave_set(0);
        header('Location: ' . surl('wave'));
        exit;
    }
    $step = scan_wave_step($waveId);
    $prog = scan_wave_progress($waveId);

    if (!$step) {
        header('Location: ' . surl('wave', ['v' => 'sum']));
        exit;
    }

    $SC_TITLE = (string)$wave['number'];
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-det pick">
      <div class="row1"><span class="lbl">Umiestnenie:</span>
        <b class="loc"><?= h((string)$step['location_code'] !== ''
            ? (string)$step['location_code'] : 'bez lokácie') ?></b></div>
      <div class="nm"><?= h((string)$step['product_code']) ?><br><?= h((string)$step['product_name']) ?></div>
      <div class="qt">
        <span class="lbl">Množ.:</span>
        <b><?= fmt_qty((float)$step['quantity'] - (float)$step['picked_quantity'], 0) ?>
           <?= h((string)$step['unit_code']) ?></b>
        <span class="pos">(<?= (int)$prog['done'] + 1 ?>/<?= (int)$prog['total'] ?>)</span>
      </div>
      <?php if ((string)$step['batch_no'] !== ''): ?>
        <div class="qt"><span class="lbl">Šarža:</span> <b><?= h((string)$step['batch_no']) ?></b></div>
      <?php endif; ?>
      <div class="qt"><span class="lbl">Výdajka:</span> <b><?= h((string)$step['doc_number']) ?></b></div>
    </div>

    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="scan">
      <input type="text" name="code" class="sc-input" placeholder="Načítajte tovar"
             autofocus autocomplete="off">
    </form>

    <form method="post" id="waveStepForm">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="">
    </form>
    <?php scan_buttons([
        ['label' => 'Množstvo',  'url'  => surl('wave', ['v' => 'qty'])],
        ['label' => 'Preskočiť', 'post' => 'skip',   'form' => 'waveStepForm', 'color' => 'orange'],
        ['label' => 'Prehľad',   'url'  => surl('wave', ['v' => 'sum'])],
        ['label' => 'Koniec',    'post' => 'leave',  'form' => 'waveStepForm', 'color' => 'orange'],
    ], '', true, ''); ?>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * ZADANIE MNOŽSTVA
 * =================================================================== */
if ($waveId > 0 && $view === 'qty') {
    $step = scan_wave_step($waveId);
    if (!$step) {
        header('Location: ' . surl('wave', ['v' => 'sum']));
        exit;
    }
    $rem = (float)$step['quantity'] - (float)$step['picked_quantity'];
    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-det pick">
      <div class="row1"><span class="lbl">Umiestnenie:</span>
        <b class="loc"><?= h((string)$step['location_code'] !== ''
            ? (string)$step['location_code'] : 'bez lokácie') ?></b></div>
      <div class="nm"><?= h((string)$step['product_code']) ?><br><?= h((string)$step['product_name']) ?></div>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="qty">
      <div class="sc-lbl-row"><span class="lb">Koľko ste zobrali
        (<?= h((string)$step['unit_code']) ?>)</span></div>
      <div class="sc-qty">
        <input type="text" name="qty" inputmode="decimal"
               value="<?= h(fmt_qty($rem, 0)) ?>" autofocus>
      </div>
      <div class="sc-hint">Očakáva sa <?= fmt_qty($rem, 0) ?> <?= h((string)$step['unit_code']) ?>.
        Keď na mieste toľko nie je, zadajte skutočný počet – zvyšok zostane nevybavený.</div>
      <div class="sc-bar">
        <button class="sc-btn green grow"><?= scan_icon('ok') ?>Potvrdiť</button>
        <a class="sc-btn orange fix" href="<?= surl('wave', ['v' => 'step']) ?>">
          <?= scan_icon('back') ?>Späť</a>
      </div>
    </form>
    <?php
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * PREHĽAD OBCHÔDZKY
 * =================================================================== */
if ($waveId > 0 && $view === 'sum') {
    $wave = Waves::get($waveId);
    $prog = scan_wave_progress($waveId);
    $rows = [];
    foreach (scan_wave_steps($waveId) as $s) {
        $rem = (float)$s['quantity'] - (float)$s['picked_quantity'];
        $rows[] = [
            'url'   => surl('wave', ['v' => 'step']),
            'id'    => (string)$s['id'],
            'class' => $rem <= 0 ? 'ok' : '',
            'cells' => [
                h((string)$s['location_code']),
                h((string)$s['product_code']),
                fmt_qty((float)$s['picked_quantity'], 0) . ' / ' . fmt_qty((float)$s['quantity'], 0),
                h((string)$s['doc_number']),
            ],
        ];
    }

    $SC_TITLE = (string)($wave['number'] ?? 'Vlna');
    include __DIR__ . '/../../views/scan_header.php';
    scan_grid(
        [
            ['label' => 'Lokácia', 'width' => '28%'],
            ['label' => 'Tovar',   'width' => '26%'],
            ['label' => 'Zobraté', 'width' => '24%', 'class' => 'r'],
            ['label' => 'Výdajka', 'width' => '22%'],
        ],
        $rows,
        [
            'head'     => ['title' => 'Obchôdzka',
                           'count' => $prog['done'] . ' / ' . $prog['total']],
            'sortable' => false,
            'empty'    => 'Vlna nemá čo vychystávať.',
            'buttons'  => [
                ['label' => 'Pokračovať', 'url' => surl('wave', ['v' => 'step']), 'color' => 'green'],
                ['label' => 'Ukončiť',    'post' => 'finish', 'color' => 'orange',
                 'confirm' => 'Ukončiť obchôdzku? Nevybavené kroky zostanú na výdajkách.'],
                ['label' => 'Späť',       'url' => surl('wave', ['v' => 'step']), 'color' => 'blue'],
            ],
        ]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * ZOZNAM VĹN
 * =================================================================== */
$waves = DB::all(
    "SELECT pw.*, u.full_name AS picker
       FROM pick_waves pw
       LEFT JOIN users u ON u.id = pw.assigned_to
      WHERE pw.company_id = :c AND pw.warehouse_id = :w
        AND pw.status IN ('OPEN','PICKING')
      ORDER BY (pw.assigned_to = :u) DESC, pw.id",
    ['c' => $cid, 'w' => scan_wh(), 'u' => $uid]
);

$rows = [];
foreach ($waves as $w) {
    $p = scan_wave_progress((int)$w['id']);
    $rows[] = [
        'url'   => '#',
        'id'    => (string)$w['id'],
        'class' => (string)$w['status'] === 'PICKING' ? 'warn' : '',
        'cells' => [
            h((string)$w['number']),
            h(Waves::statusName((string)$w['status'])),
            (int)$w['doc_count'],
            $p['done'] . ' / ' . $p['total'],
        ],
    ];
}

include __DIR__ . '/../../views/scan_header.php';
?>
<form method="post" id="waveForm">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="openwave">
  <input type="hidden" name="wave" value="" data-sel-input>
</form>
<?php
scan_grid(
    [
        ['label' => 'Vlna',     'width' => '32%'],
        ['label' => 'Stav',     'width' => '30%'],
        ['label' => 'Výdajok',  'width' => '18%', 'class' => 'r'],
        ['label' => 'Hotovo',   'width' => '20%', 'class' => 'r'],
    ],
    $rows,
    [
        'head'     => ['title' => 'Vlny na vychystanie', 'count' => count($rows)],
        'sortable' => false,
        'empty'    => 'Pre tento sklad nie je otvorená žiadna vlna.',
        'hint'     => 'Ťuknutím vlnu označíte, tlačidlom Otvoriť začnete obchôdzku.',
        'buttons'  => [
            ['label' => 'Otvoriť', 'post' => 'openwave', 'form' => 'waveForm',
             'color' => 'green', 'needsel' => true],
            ['label' => 'Späť',    'url' => surl('issue'), 'color' => 'orange'],
        ],
    ]
);
include __DIR__ . '/../../views/scan_footer.php';
