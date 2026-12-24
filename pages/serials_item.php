<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Sériové čísla jedného riadku dokladu.
 *
 * Otvára sa v okne z formulára dokladu. Obsluha ich buď naskenuje jedno
 * za druhým, alebo nalepí celý zoznam z e-mailu dodávateľa – oddeľovač
 * nie je jej problém, text sa rozoberie sám.
 *
 * Políčko na zadanie zostáva po uložení zamerané, aby sa dalo skenovať
 * bez siahnutia na myš.
 */
$cid = Auth::companyId();
$uid = Auth::id();
$itemId = get_int('item');

$item = DB::one(
    'SELECT di.*, d.id AS doc_id, d.number, d.doc_type, d.status AS doc_status,
            d.warehouse_id, d.company_id,
            p.code AS product_code, p.name AS product_name, p.serial_tracked,
            u.code AS unit_code
       FROM document_items di
       JOIN documents d ON d.id = di.document_id
       JOIN products  p ON p.id = di.product_id
       LEFT JOIN units u ON u.id = di.unit_id
      WHERE di.id = :i',
    ['i' => $itemId]
);
if (!$item || (int)$item['company_id'] !== $cid) {
    flash('danger', 'Riadok dokladu nebol nájdený.');
    redirect(url('documents'));
}
if (!Auth::canDoc((string)$item['doc_type'], 'view')) {
    flash('danger', 'Na tento typ dokladu nemáte oprávnenie.');
    redirect(url('documents'));
}
$canEdit = Auth::canDoc((string)$item['doc_type'], 'edit')
        && (string)$item['doc_status'] === 'DRAFT';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!$canEdit) {
        flash('danger', 'Sériové čísla sa menia len na rozpracovanom doklade.');
        redirect(url('serials_item', ['item' => $itemId]));
    }
    $act = post_str('act');
    if ($act === 'add') {
        $r = Serials::attach($itemId, post_str('serials'), $cid);
        flash($r['ok'] ? 'success' : 'warning', $r['message']);
    } elseif ($act === 'del') {
        $r = Serials::detach($itemId, post_str('serial'), $cid);
        flash($r['ok'] ? 'success' : 'danger', $r['message']);
    } elseif ($act === 'clear') {
        foreach (Serials::forItem($itemId) as $s) {
            Serials::detach($itemId, (string)$s['serial_no'], $cid);
        }
        flash('success', 'Všetky čísla z riadku boli odobrané.');
    }
    redirect(url('serials_item', ['item' => $itemId]));
}

$list = Serials::forItem($itemId);
$need = (int)round((float)$item['quantity']);
$have = count($list);

$PAGE_TITLE    = 'Sériové čísla';
$PAGE_ICON     = 'barcode';
$PAGE_SUBTITLE = (string)$item['product_code'] . ' · doklad ' . (string)$item['number'];
include __DIR__ . '/../views/header.php';
?>
<div data-frag>

<div class="hx-panel">
  <div class="hx-panel-head">
    <i class="fa-solid fa-barcode"></i>
    <?= h((string)$item['product_code']) ?> – <?= h((string)$item['product_name']) ?>
  </div>
  <div class="hx-panel-body">
    <div class="d-flex gap-3 flex-wrap" style="font-size:12.5px">
      <div>Množstvo na riadku: <b><?= fmt_qty($item['quantity']) ?>
        <?= h((string)($item['unit_code'] ?? '')) ?></b></div>
      <div>Zadaných čísel:
        <b class="<?= $have === $need ? 'text-success' : 'text-danger' ?>">
          <?= $have ?> z <?= $need ?></b></div>
      <?php if ((int)$item['serial_tracked'] !== 1): ?>
        <div class="text-muted">Karta sériové čísla nesleduje – zápis je nepovinný.</div>
      <?php endif; ?>
    </div>

    <?php if ($have !== $need && (int)$item['serial_tracked'] === 1): ?>
      <div class="alert alert-warning mt-2 mb-0" style="font-size:12.5px">
        <?php if ($have < $need): ?>
          Chýba <?= $need - $have ?> <?= h(zaznamy($need - $have)) ?>.
          Doklad sa bez nich nedá zrealizovať.
        <?php else: ?>
          Čísel je viac než kusov. Odoberte prebytočné alebo zväčšite množstvo na riadku.
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($canEdit): ?>
  <form method="post" class="hx-panel-body" style="border-top:1px solid var(--hx-border)">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="add">
    <label>Naskenujte alebo nalepte sériové čísla</label>
    <textarea name="serials" class="form-control" rows="3" autofocus
              placeholder="Jedno za druhým, alebo zlepené z e-mailu – oddelené čímkoľvek:&#10;SN00123 SN00124, SN00125&#10;SN00126"></textarea>
    <div class="text-muted" style="font-size:11px;margin-top:3px">
      Oddeľovač je medzera, nový riadok, čiarka, bodkočiarka aj tabulátor.
      Rovnaké číslo dvakrát sa pridá raz.
      <?php if (doc_type_dir((string)$item['doc_type']) !== 'in'): ?>
        Kus, ktorý už odišiel alebo je na inom sklade, systém nepustí.
      <?php endif; ?>
    </div>
    <div style="margin-top:8px">
      <button class="btn btn-success"><i class="fa-solid fa-plus"></i> Pridať</button>
      <?php if ($list): ?>
        <button class="btn btn-outline-danger" name="act" value="clear"
                onclick="return confirm('Odobrať všetky čísla z riadku?')">
          <i class="fa-solid fa-eraser"></i> Odobrať všetky</button>
      <?php endif; ?>
    </div>
  </form>
  <?php endif; ?>

  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th>Sériové číslo</th>
        <th style="width:130px">Stav v evidencii</th>
        <th style="width:120px">Umiestnenie</th>
        <?php if ($canEdit): ?><th style="width:40px"></th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php if (!$list): ?>
        <tr><td colspan="4" class="hx-empty">Zatiaľ žiadne sériové čísla.</td></tr>
      <?php endif; ?>
      <?php foreach ($list as $s):
          $st = (string)($s['status'] ?? ''); ?>
        <tr>
          <td><a href="<?= url('serials', ['q' => (string)$s['serial_no']]) ?>" target="_blank">
            <strong><?= h((string)$s['serial_no']) ?></strong></a></td>
          <td>
            <?php if ($st === ''): ?>
              <span class="text-muted" style="font-size:11.5px">nové číslo</span>
            <?php else: ?>
              <span class="hx-st <?= h(Serials::statusBadge($st)) ?>">
                <?= h(Serials::statusName($st)) ?></span>
            <?php endif; ?>
          </td>
          <td><?php
              $lc = (int)($s['location_id'] ?? 0);
              echo $lc > 0
                  ? h((string)DB::val('SELECT code FROM locations WHERE id = :i', ['i' => $lc], ''))
                  : '—';
          ?></td>
          <?php if ($canEdit): ?>
            <td>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="del">
                <input type="hidden" name="serial" value="<?= h((string)$s['serial_no']) ?>">
                <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať">
                  <i class="fa-solid fa-xmark"></i></button>
              </form>
            </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="hx-panel-body" style="font-size:11.5px;color:#6f726e">
    <?php if (doc_type_dir((string)$item['doc_type']) === 'in'): ?>
      Po realizácii dokladu budú tieto kusy na sklade a každý z nich sa dá
      vyhľadať v <a href="<?= url('serials') ?>">evidencii sériových čísel</a>.
    <?php else: ?>
      Po realizácii dokladu budú tieto kusy označené ako odídené a v evidencii
      zostane, komu a kedy odišli.
    <?php endif; ?>
    <?php if (!$canEdit): ?>
      Doklad už nie je rozpracovaný, preto sa čísla nedajú meniť.
    <?php endif; ?>
  </div>
</div>

</div>
<?php include __DIR__ . '/../views/footer.php'; ?>
