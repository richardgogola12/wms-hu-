<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Terminál – paleta a jej SSCC.
 *
 * Pri balení skladník načíta alebo založí paletu a potom na ňu sníma
 * tovar. Paleta je zoznam toho, čo je fyzicky naskladané spolu – zásobu
 * nemení, tú odpíše až výdajka. Vďaka tomu sa dá paleta rozobrať bez
 * toho, aby sa čokoľvek dialo so skladom.
 *
 * SSCC je 18-miestne číslo. Načíta sa aj s predponou `00`, ktorú nesie
 * etiketa v kóde 128 – skladník nemá riešiť, čo je súčasť kódu a čo nie.
 */
Auth::require('pallet.edit');
$cid = Auth::companyId();
$uid = Auth::id();

if (!scan_wh()) {
    flash('danger', 'Najprv zvoľte sklad.');
    header('Location: ' . surl('warehouse'));
    exit;
}

$palId = (int)($_SESSION['scan_pallet'] ?? 0);

/** Overí, že otvorená paleta stále existuje a patrí sem. */
$palRow = null;
if ($palId > 0) {
    $palRow = DB::one(
        'SELECT * FROM pallets WHERE id = :i AND company_id = :c',
        ['i' => $palId, 'c' => $cid]
    );
    if (!$palRow || (string)$palRow['status'] !== 'OPEN') {
        unset($_SESSION['scan_pallet']);
        $palId  = 0;
        $palRow = null;
    }
}

/* ===================================================================
 * POST
 * =================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = post_str('act');

    /* ---------- načítanie alebo založenie palety ---------- */
    if ($act === 'open') {
        $code = preg_replace('/\D/', '', post_str('code')) ?? '';
        /* Etiketa nesie SSCC s predponou 00; v databáze je bez nej. */
        if (strlen($code) === 20 && str_starts_with($code, '00')) {
            $code = substr($code, 2);
        }
        if ($code === '') {
            flash('danger', 'Načítajte SSCC palety.');
        } else {
            $pal = DB::one('SELECT * FROM pallets WHERE company_id = :c AND sscc = :s',
                           ['c' => $cid, 's' => $code]);
            if ($pal && (string)$pal['status'] !== 'OPEN') {
                flash('warning', 'Paleta je už ' . h(mb_strtolower(
                    ['CLOSED' => 'uzavretá', 'SHIPPED' => 'expedovaná'][(string)$pal['status']] ?? '')) . '.');
            } elseif ($pal) {
                $_SESSION['scan_pallet'] = (int)$pal['id'];
                flash('success', 'Paleta <b>' . h(Barcode::ssccHuman($code)) . '</b> otvorená.');
            } else {
                flash('danger', 'Paleta s týmto kódom neexistuje. Založte novú tlačidlom Nová.');
            }
        }
        header('Location: ' . surl('pallet'));
        exit;
    }

    if ($act === 'new') {
        $sscc = Barcode::nextSscc($cid);
        $id = DB::insert('pallets', [
            'company_id'   => $cid,
            'sscc'         => $sscc,
            'warehouse_id' => scan_wh(),
            'location_id'  => null,
            'status'       => 'OPEN',
            'note'         => 'Založená v termináli',
            'created_by'   => $uid,
        ]);
        Audit::log('PALLET', $id, 'CREATE', 'Paleta ' . $sscc . ' založená v termináli');
        $_SESSION['scan_pallet'] = $id;
        flash('success', 'Nová paleta <b>' . h(Barcode::ssccHuman($sscc)) . '</b>.');
        header('Location: ' . surl('pallet'));
        exit;
    }

    /* ---------- tovar na paletu ---------- */
    if ($act === 'add' && $palId > 0) {
        $code = post_str('code');
        $prod = scan_find_product($code);
        if (!$prod) {
            flash('danger', 'Kód <b>' . h($code) . '</b> nebol nájdený.');
            header('Location: ' . surl('pallet'));
            exit;
        }
        $qty = (float)($prod['scanned_factor'] ?? 0) ?: 1.0;

        /* Rovnaký tovar sa nehromadí do riadkov, ale pripočíta –
           paleta má ukazovať, koľko je na nej, nie koľkokrát sa snímalo. */
        $line = DB::one(
            "SELECT id, quantity FROM pallet_items
              WHERE pallet_id = :p AND product_id = :pr AND batch_no = ''
              LIMIT 1",
            ['p' => $palId, 'pr' => (int)$prod['id']]
        );
        if ($line) {
            DB::q('UPDATE pallet_items SET quantity = quantity + :q WHERE id = :i',
                  ['q' => $qty, 'i' => (int)$line['id']]);
        } else {
            DB::insert('pallet_items', [
                'pallet_id'  => $palId,
                'product_id' => (int)$prod['id'],
                'batch_no'   => '',
                'quantity'   => $qty,
            ]);
        }
        pallet_recalc($palId);
        flash('success', '<b>' . h((string)$prod['code']) . '</b> · +'
            . fmt_qty($qty, 0) . ' ' . h((string)$prod['unit_code'])
            . (($prod['scanned_factor'] ?? 0) ? ' (1× ' . h((string)($prod['scanned_unit'] ?? 'balenie')) . ')' : ''));
        header('Location: ' . surl('pallet'));
        exit;
    }

    /* ---------- odobratie riadku ---------- */
    if ($act === 'del' && $palId > 0) {
        DB::q('DELETE FROM pallet_items WHERE id = :i AND pallet_id = :p',
              ['i' => post_int('item'), 'p' => $palId]);
        pallet_recalc($palId);
        flash('success', 'Položka odobraná.');
        header('Location: ' . surl('pallet'));
        exit;
    }

    /* ---------- uzavretie ---------- */
    if ($act === 'close' && $palId > 0) {
        DB::q("UPDATE pallets SET status = 'CLOSED' WHERE id = :i", ['i' => $palId]);
        Audit::log('PALLET', $palId, 'STATUS', 'Paleta uzavretá v termináli');
        unset($_SESSION['scan_pallet']);
        flash('success', 'Paleta je uzavretá. Etiketu vytlačíte z kancelárie.');
        header('Location: ' . surl('pallet'));
        exit;
    }

    if ($act === 'leave') {
        unset($_SESSION['scan_pallet']);
        header('Location: ' . surl('pallet'));
        exit;
    }
}

/** Dopočíta hmotnosť palety z toho, čo na nej leží. */
function pallet_recalc(int $palletId): void
{
    $w = (float)DB::val(
        'SELECT COALESCE(SUM(pi.quantity * p.weight_kg),0)
           FROM pallet_items pi JOIN products p ON p.id = pi.product_id
          WHERE pi.pallet_id = :p',
        ['p' => $palletId],
        0
    );
    DB::q('UPDATE pallets SET weight_kg = :w WHERE id = :i',
          ['w' => round($w, 3), 'i' => $palletId]);
}

$SC_TITLE  = 'Paleta';
$SC_CAMERA = false;

/* ===================================================================
 * OTVORENÁ PALETA
 * =================================================================== */
if ($palRow) {
    $items = DB::all(
        'SELECT pi.*, p.code AS product_code, p.name AS product_name, u.code AS unit_code
           FROM pallet_items pi
           JOIN products p ON p.id = pi.product_id
           LEFT JOIN units u ON u.id = p.unit_id
          WHERE pi.pallet_id = :p ORDER BY pi.id DESC',
        ['p' => $palId]
    );
    $rows = [];
    foreach ($items as $it) {
        $rows[] = [
            'url'   => '#',
            'id'    => (string)$it['id'],
            'cells' => [
                h((string)$it['product_code']),
                h(mb_strimwidth((string)$it['product_name'], 0, 20, '…')),
                fmt_qty((float)$it['quantity'], 0) . ' ' . h((string)($it['unit_code'] ?? '')),
            ],
        ];
    }

    include __DIR__ . '/../../views/scan_header.php';
    ?>
    <div class="sc-det">
      <div class="row1"><span class="lbl">Paleta:</span>
        <b class="loc"><?= h(Barcode::ssccHuman((string)$palRow['sscc'])) ?></b></div>
      <div class="qt"><span class="lbl">Hmotnosť:</span>
        <b><?= fmt_qty((float)$palRow['weight_kg']) ?> kg</b>
        <span class="pos">(<?= count($items) ?> položiek)</span></div>
    </div>

    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="add">
      <input type="text" name="code" class="sc-input" placeholder="Načítajte tovar na paletu"
             autofocus autocomplete="off">
    </form>

    <form method="post" id="palForm">
      <?= csrf_field() ?>
      <input type="hidden" name="act" value="">
      <input type="hidden" name="item" value="" data-sel-input>
    </form>
    <?php
    scan_grid(
        [
            ['label' => 'Kód',      'width' => '30%'],
            ['label' => 'Tovar',    'width' => '44%'],
            ['label' => 'Množstvo', 'width' => '26%', 'class' => 'r'],
        ],
        $rows,
        [
            'sortable' => false,
            'empty'    => 'Paleta je zatiaľ prázdna – načítajte prvý tovar.',
            'hint'     => 'Načítanie kódu balenia pripíše celé balenie naraz.',
            'buttons'  => [
                ['label' => 'Odobrať',  'post' => 'del',   'form' => 'palForm',
                 'color' => 'orange', 'needsel' => true],
                ['label' => 'Uzavrieť', 'post' => 'close', 'form' => 'palForm',
                 'color' => 'green', 'confirm' => 'Uzavrieť paletu? Ďalší tovar sa na ňu pridať nedá.'],
                ['label' => 'Odložiť',  'post' => 'leave', 'form' => 'palForm'],
                ['label' => 'Späť',     'url'  => surl('issue'), 'color' => 'orange'],
            ],
        ]
    );
    include __DIR__ . '/../../views/scan_footer.php';
    return;
}

/* ===================================================================
 * VÝBER PALETY
 * =================================================================== */
$open = DB::all(
    "SELECT pa.id, pa.sscc, pa.weight_kg, pa.created_at,
            (SELECT COUNT(*) FROM pallet_items pi WHERE pi.pallet_id = pa.id) AS cnt
       FROM pallets pa
      WHERE pa.company_id = :c AND pa.warehouse_id = :w AND pa.status = 'OPEN'
      ORDER BY pa.id DESC LIMIT 30",
    ['c' => $cid, 'w' => scan_wh()]
);
$rows = [];
foreach ($open as $o) {
    $rows[] = [
        'url'   => '#',
        'id'    => (string)$o['id'],
        'cells' => [
            h(Barcode::ssccHuman((string)$o['sscc'])),
            (int)$o['cnt'],
            fmt_qty((float)$o['weight_kg']) . ' kg',
        ],
    ];
}

include __DIR__ . '/../../views/scan_header.php';
?>
<form method="post" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="open">
  <input type="text" name="code" class="sc-input" placeholder="Načítajte SSCC palety"
         autofocus autocomplete="off">
</form>

<form method="post" id="palPick">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="">
  <input type="hidden" name="code" value="" data-sel-input>
</form>
<?php
/* Riadok zo zoznamu otvorí paletu cez jej SSCC – rovnakou cestou ako
   načítanie, takže platia tie isté kontroly. */
foreach ($rows as $i => $r) {
    $rows[$i]['id'] = (string)$open[$i]['sscc'];
}
scan_grid(
    [
        ['label' => 'SSCC',      'width' => '52%'],
        ['label' => 'Položiek',  'width' => '24%', 'class' => 'r'],
        ['label' => 'Hmotnosť',  'width' => '24%', 'class' => 'r'],
    ],
    $rows,
    [
        'head'     => ['title' => 'Otvorené palety', 'count' => count($rows)],
        'sortable' => false,
        'empty'    => 'Žiadna otvorená paleta – založte novú.',
        'buttons'  => [
            ['label' => 'Otvoriť', 'post' => 'open', 'form' => 'palPick',
             'color' => 'green', 'needsel' => true],
            ['label' => 'Nová',    'post' => 'new',  'form' => 'palPick', 'color' => 'blue'],
            ['label' => 'Späť',    'url'  => surl('issue'), 'color' => 'orange'],
        ],
    ]
);
include __DIR__ . '/../../views/scan_footer.php';
