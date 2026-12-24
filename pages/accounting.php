<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Export dokladov do účtovníctva.
 *
 * Vyberie sa obdobie a typy dokladov, systém ukáže, čo do výberu spadá,
 * a až potom sa súbor stiahne. Bez tohto náhľadu by účtovník dostal
 * súbor a až u seba zistil, že tam polovica dokladov chýba.
 */
Auth::require('export.accounting');
$cid = Auth::companyId();

$from   = get_str('from') ?: date('Y-m-01', strtotime('first day of last month'));
$to     = get_str('to')   ?: date('Y-m-t', strtotime('last day of last month'));
$format = get_str('format') ?: 'isdoc';
$types  = array_values(array_filter((array)($_GET['types'] ?? ['PR', 'VY', 'VO', 'VD'])));

$hasXml = class_exists('XMLWriter');
if (!$hasXml && $format !== 'csv') {
    $format = 'csv';
}

$docs = Accounting::documents($cid, $from, $to, $types);

/* stiahnutie – až po potvrdení tlačidlom, nie pri obyčajnom otvorení */
if (get_str('download') === '1') {
    if (!$docs) {
        flash('warning', 'Za zvolené obdobie nie je čo exportovať.');
        redirect(url('accounting', ['from' => $from, 'to' => $to, 'format' => $format]));
    }
    Audit::log('EXPORT', 0, 'ACCOUNTING',
               'Export do účtovníctva (' . $format . ') za ' . $from . ' – ' . $to
               . ', ' . count($docs) . ' dokladov');
    Accounting::send($format, $docs, $from, $to);
}

/* súhrn za výber */
$sumNet = 0.0;
$sumVat = 0.0;
$lines  = 0;
foreach ($docs as $d) {
    foreach (Accounting::items((int)$d['id']) as $it) {
        $net = (float)$it['line_total'];
        $sumNet += $net;
        $sumVat += round($net * (float)$it['vat_rate'] / 100, 2);
        $lines++;
    }
}

/* Zoznam sa berie z registra typov dokladov – nový typ tak nemôže
   z exportu do účtovníctva vypadnúť bez toho, aby si to niekto
   všimol až pri uzávierke. */
$allTypes = [];
foreach (doc_types() as $tCode => $tInfo) {
    $allTypes[$tCode] = $tInfo['plural'];
}

$PAGE_TITLE    = 'Export do účtovníctva';
$PAGE_ICON     = 'file-export';
$PAGE_SUBTITLE = 'podklady pre účtovníka';
include __DIR__ . '/../views/header.php';
?>

<?php if (!$hasXml): ?>
  <div class="hx-alert alert alert-warning">
    <i class="fa-solid fa-triangle-exclamation"></i>
    Na serveri chýba rozšírenie PHP <code>xmlwriter</code>, takže ISDOC ani XML
    sa tu zostaviť nedajú – k dispozícii je iba CSV. Rozšírenie býva súčasťou
    bežnej inštalácie PHP; doplní ho správca servera.
  </div>
<?php endif; ?>

<div class="hx-panel mb-2">
  <div class="hx-panel-head"><i class="fa-solid fa-sliders"></i> Čo exportovať</div>
  <div class="hx-panel-body">
    <form method="get" action="index.php" class="row g-2 align-items-end">
      <input type="hidden" name="p" value="accounting">
      <div class="col-md-2"><label>Od dátumu</label>
        <input type="date" name="from" class="form-control" value="<?= h($from) ?>"></div>
      <div class="col-md-2"><label>Do dátumu</label>
        <input type="date" name="to" class="form-control" value="<?= h($to) ?>"></div>
      <div class="col-md-4"><label>Formát</label>
        <select name="format" class="form-select">
          <?php foreach (Accounting::formats() as $fk => $fv): ?>
            <option value="<?= h($fk) ?>" <?= $format === $fk ? 'selected' : '' ?>
              <?= !$hasXml && $fk !== 'csv' ? 'disabled' : '' ?>>
              <?= h($fv) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-4"><label>Typy dokladov</label>
        <div class="d-flex gap-2 flex-wrap" style="padding-top:4px">
          <?php foreach ($allTypes as $tk => $tv): ?>
            <label style="font-size:12px">
              <input type="checkbox" name="types[]" value="<?= h($tk) ?>"
                     <?= in_array($tk, $types, true) ? 'checked' : '' ?>>
              <?= h($tv) ?></label>
          <?php endforeach; ?>
        </div></div>
      <div class="col-12 d-flex gap-2 mt-2">
        <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Zobraziť výber</button>
        <?php if ($docs): ?>
          <a class="btn btn-success"
             href="<?= url('accounting', ['from' => $from, 'to' => $to, 'format' => $format,
                                          'types' => $types, 'download' => 1]) ?>">
            <i class="fa-solid fa-download"></i> Stiahnuť <?= h(strtoupper($format)) ?></a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>

<div class="row g-2 mb-2">
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Dokladov</span>
    <span class="k-value"><?= count($docs) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Riadkov</span>
    <span class="k-value"><?= $lines ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">Bez DPH</span>
    <span class="k-value"><?= fmt_money($sumNet) ?></span></div></div>
  <div class="col-md-3"><div class="hx-kpi"><span class="k-label">DPH</span>
    <span class="k-value"><?= fmt_money($sumVat) ?></span>
    <span class="k-sub">s DPH <?= fmt_money($sumNet + $sumVat) ?></span></div></div>
</div>

<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-list-ul"></i> Doklady vo výbere</div>
  <div class="hx-grid-wrap">
    <table class="hx-grid">
      <thead><tr>
        <th style="width:70px">Typ</th>
        <th style="width:140px">Číslo</th>
        <th style="width:95px">Dátum</th>
        <th style="width:70px">Sklad</th>
        <th>Partner</th>
        <th style="width:80px">IČO</th>
        <th style="width:70px">Mena</th>
        <th style="width:80px" class="hx-num">Položiek</th>
        <th style="width:120px" class="hx-num">Hodnota</th>
      </tr></thead>
      <tbody>
      <?php if (!$docs): ?>
        <tr><td colspan="9" class="hx-empty">
          Za zvolené obdobie nie je ani jeden zrealizovaný doklad vybraných typov.
          Exportujú sa len doklady v stave <strong>realizovaný</strong> –
          rozpracované a stornované do účtovníctva nepatria.</td></tr>
      <?php endif; ?>
      <?php foreach ($docs as $d): ?>
        <tr>
          <td><?= h(doc_type_name((string)$d['doc_type'])) ?></td>
          <td><a href="<?= url('document_view', ['id' => (int)$d['id']]) ?>">
            <strong><?= h((string)$d['number']) ?></strong></a></td>
          <td><?= h(fmt_date($d['doc_date'])) ?></td>
          <td><?= h((string)($d['wh_code'] ?? '')) ?></td>
          <td><?= h((string)($d['partner_name'] ?? '—')) ?></td>
          <td><?= h((string)($d['partner_ico'] ?? '')) ?></td>
          <td><?= h((string)($d['currency_code'] ?? Money::homeCode())) ?></td>
          <td class="hx-num"><?= (int)$d['item_count'] ?></td>
          <td class="hx-num"><?= fmt_money($d['total_value']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="hx-panel mt-2">
  <div class="hx-panel-body text-muted" style="font-size:12px;line-height:1.6">
    <i class="fa-solid fa-circle-info"></i>
    <strong>Čo treba vedieť.</strong>
    Export doklady nijako neoznačí ani nezamkne – ten istý mesiac sa dá stiahnuť
    znova, keď účtovník vypýta opravu. Čo sa už meniť nemá, zavrite
    <a href="<?= url('company') ?>">uzávierkou obdobia</a>; tá realizáciu aj storno
    starších dokladov skutočne zastaví.
    <br><strong>ISDOC</strong> prečíta Pohoda, Money aj Abra.
    <strong>XML</strong> obsahuje všetko vrátane šarží a zliav, keď si účtovník
    píše prevod na mieru. <strong>CSV</strong> má stredníky a desatinné čiarky,
    takže sa v slovenskom Exceli otvorí rovno do stĺpcov.
  </div>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
