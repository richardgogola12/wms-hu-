<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Sprievodca systémom.
 *
 * Nie je to statický text – stránka sa pozrie do databázy a ukáže, čo už
 * je hotové a čo ešte chýba. Nový používateľ tak vidí svoj skutočný stav,
 * nie všeobecný návod.
 */
$cid = Auth::companyId();
$co  = DB::one('SELECT * FROM companies WHERE id = :c', ['c' => $cid]);

/* ---------- čo je pripravené ---------- */
$n = [
    'warehouses' => (int)DB::val('SELECT COUNT(*) FROM warehouses WHERE company_id = :c AND is_active = 1', ['c' => $cid], 0),
    'locations'  => (int)DB::val('SELECT COUNT(*) FROM locations l JOIN warehouses w ON w.id = l.warehouse_id
                                  WHERE w.company_id = :c AND l.is_active = 1', ['c' => $cid], 0),
    'products'   => (int)DB::val('SELECT COUNT(*) FROM products WHERE company_id = :c AND is_active = 1', ['c' => $cid], 0),
    'partners'   => (int)DB::val('SELECT COUNT(*) FROM partners WHERE company_id = :c AND is_active = 1', ['c' => $cid], 0),
    'series'     => (int)DB::val('SELECT COUNT(*) FROM document_series WHERE company_id = :c', ['c' => $cid], 0),
    'users'      => (int)DB::val('SELECT COUNT(*) FROM user_companies WHERE company_id = :c', ['c' => $cid], 0),
    'docs'       => (int)DB::val('SELECT COUNT(*) FROM documents WHERE company_id = :c', ['c' => $cid], 0),
    'posted'     => (int)DB::val("SELECT COUNT(*) FROM documents WHERE company_id = :c AND status = 'POSTED'", ['c' => $cid], 0),
    'stock'      => (int)DB::val('SELECT COUNT(*) FROM stock_items WHERE company_id = :c AND quantity <> 0', ['c' => $cid], 0),
];

/* ---------- kontrolný zoznam prvých krokov ---------- */
$steps = [
    [
        'done'  => $n['warehouses'] > 0,
        'title' => 'Založte sklad',
        'text'  => 'Sklad je miesto, kde tovar fyzicky leží. Väčšine firiem stačí jeden; '
                 . 'viac ich má zmysel pri oddelených prevádzkach alebo pri sklade reklamácií.',
        'link'  => Auth::can('warehouse.edit') ? url('warehouses') : null,
        'cta'   => 'Prejsť na sklady',
        'count' => $n['warehouses'] . '×',
    ],
    [
        'done'  => $n['locations'] > 0,
        'title' => 'Rozdeľte sklad na lokácie',
        'text'  => 'Lokácia je konkrétny regál či paleta – bez nej systém vie len to, že tovar '
                 . '„je na sklade", nie kde ho hľadať. Rozsahy ako A1.01.01–A2.05.05 sa zakladajú naraz.',
        'link'  => Auth::can('warehouse.edit') ? url('locations') : null,
        'cta'   => 'Založiť lokácie',
        'count' => $n['locations'] . '×',
    ],
    [
        'done'  => $n['products'] > 0,
        'title' => 'Naplňte skladové karty',
        'text'  => 'Karta je tovar so svojím kódom, jednotkou a cenou. Pri stovkách položiek '
                 . 'ich neťukajte ručne – import z Excelu zvládne celý zoznam naraz.',
        'link'  => Auth::can('product.edit') ? url('import') : (Auth::can('product.view') ? url('products') : null),
        'cta'   => 'Importovať z Excelu',
        'count' => number_format($n['products'], 0, ',', ' ') . '×',
    ],
    [
        'done'  => $n['partners'] > 0,
        'title' => 'Doplňte partnerov',
        'text'  => 'Dodávatelia a odberatelia, ktorí sa objavia na dokladoch. Dodávateľom sa dá '
                 . 'nastaviť cenník a hlavný dodávateľ na karte tovaru zrýchli objednávanie.',
        'link'  => Auth::can('partner.edit') ? url('partners') : null,
        'cta'   => 'Prejsť na partnerov',
        'count' => $n['partners'] . '×',
    ],
    [
        'done'  => $n['users'] > 1,
        'title' => 'Pridajte kolegov',
        'text'  => 'Každý má vlastnú rolu – skladník nepotrebuje vidieť ceny ani nastavenia. '
                 . 'Voliteľne sa dá obmedziť aj na konkrétne sklady.',
        'link'  => Auth::can('admin.users') ? url('users') : null,
        'cta'   => 'Správa používateľov',
        'count' => $n['users'] . '×',
    ],
    [
        'done'  => $n['stock'] > 0,
        'title' => 'Zadajte počiatočné stavy',
        'text'  => 'To, čo na sklade leží dnes. Najrýchlejšie importom, prípadne prvou príjemkou. '
                 . 'Od tejto chvíle systém pozná stav a začne ho strážiť.',
        'link'  => Auth::can('product.edit') ? url('import') : null,
        'cta'   => 'Importovať stavy',
        'count' => $n['stock'] . ' kariet',
    ],
    [
        'done'  => $n['posted'] > 0,
        'title' => 'Vybavte prvý doklad',
        'text'  => 'Vytvorte príjemku, potvrďte ju a zrealizujte. Uvidíte, ako sa mení stav zásob '
                 . 'a čo sa zapíše do histórie pohybov.',
        'link'  => Auth::canDoc('PR', 'edit') ? url('document_form', ['type' => 'PR']) : null,
        'cta'   => 'Nová príjemka',
        'count' => $n['posted'] . '×',
    ],
];
$doneCount = 0;
foreach ($steps as $s) {
    if ($s['done']) {
        $doneCount++;
    }
}
$pct = (int)round($doneCount / count($steps) * 100);

$PAGE_TITLE = 'Sprievodca systémom';
$PAGE_ICON  = 'compass';
$PAGE_SUBTITLE = 'čo systém vie a kde začať';
include __DIR__ . '/../views/header.php';
?>

<style>
.gd-hero{background:linear-gradient(135deg,#1b4f72 0%,#2874a6 55%,#3498db 100%);
         color:#fff;border-radius:6px;padding:26px 30px;margin-bottom:14px;position:relative;overflow:hidden}
.gd-hero::after{content:'';position:absolute;right:-40px;top:-40px;width:220px;height:220px;
         border-radius:50%;background:rgba(255,255,255,.07)}
.gd-hero h1{margin:0 0 6px;font-size:26px;font-weight:600;letter-spacing:-.3px}
.gd-hero p{margin:0;font-size:14.5px;line-height:1.6;opacity:.94;max-width:760px}
.gd-hero .co{font-size:12px;text-transform:uppercase;letter-spacing:1.4px;opacity:.8;margin-bottom:10px}
.gd-bar{margin-top:18px;background:rgba(255,255,255,.22);height:8px;border-radius:4px;overflow:hidden;max-width:420px}
.gd-bar>div{height:100%;background:#a9e08d;transition:width .4s}
.gd-bar-txt{font-size:12.5px;margin-top:7px;opacity:.92}

.gd-steps{counter-reset:gd}
.gd-step{display:flex;gap:16px;padding:16px 18px;border:1px solid var(--hx-border);
         border-left:4px solid var(--hx-border);background:#fff;margin-bottom:8px;border-radius:4px}
.gd-step.is-done{border-left-color:#43a047;background:#fbfefb}
.gd-step.is-next{border-left-color:#f39c12;box-shadow:0 1px 8px rgba(243,156,18,.16)}
.gd-num{flex:0 0 34px;height:34px;border-radius:17px;background:#eef2f6;color:#5c636a;
        display:flex;align-items:center;justify-content:center;font-weight:700;font-size:15px}
.gd-step.is-done .gd-num{background:#43a047;color:#fff}
.gd-step.is-next .gd-num{background:#f39c12;color:#fff}
.gd-body{flex:1;min-width:0}
.gd-body h3{margin:0 0 4px;font-size:15.5px;font-weight:600}
.gd-body p{margin:0;font-size:13px;color:#5c636a;line-height:1.6}
.gd-side{flex:0 0 auto;text-align:right;padding-left:10px}
.gd-cnt{font-size:12px;color:#8a9199;display:block;margin-bottom:6px}

.gd-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px;margin-bottom:14px}
.gd-card{border:1px solid var(--hx-border);border-radius:4px;background:#fff;padding:15px 17px}
.gd-card h4{margin:0 0 7px;font-size:14.5px;font-weight:600;display:flex;align-items:center;gap:8px}
.gd-card h4 i{color:var(--hx-blue);font-size:17px}
.gd-card p{margin:0 0 8px;font-size:12.8px;color:#5c636a;line-height:1.62}
.gd-card a{font-size:12.5px}

.gd-flow{display:flex;flex-wrap:wrap;align-items:stretch;gap:8px;margin:10px 0 4px}
.gd-flow .s{flex:1 1 150px;border:1px solid var(--hx-border);border-radius:4px;padding:11px 13px;background:#fff}
.gd-flow .s b{display:block;font-size:13.5px;margin-bottom:3px}
.gd-flow .s span{font-size:12px;color:#5c636a;line-height:1.5}
.gd-flow .arr{align-self:center;color:#b3bcc4;font-size:18px}
</style>

<div class="gd-hero">
  <div class="co"><?= h((string)($co['name'] ?? '')) ?></div>
  <h1>Vitajte v skladovom systéme</h1>
  <p>
    Systém stráži, čo máte na sklade, kde to leží a kto s tým hýbal. Kancelária pripraví
    doklady, skladník ich vybaví čítačkou v hale a stav zásob sa prepočíta sám –
    aj s cenami, šaržami a expiráciami.
  </p>
  <div class="gd-bar"><div style="width:<?= $pct ?>%"></div></div>
  <div class="gd-bar-txt">Príprava systému: <strong><?= $doneCount ?> zo <?= count($steps) ?></strong> krokov hotových</div>
</div>

<!-- ============ PRVÉ KROKY ============ -->
<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-square-check"></i> Prvé kroky</div>
  <div class="hx-panel-body">
    <p class="text-muted" style="font-size:12.5px;margin-bottom:12px">
      Zoznam sa sám odškrtáva podľa toho, čo už v systéme je. Poradie je odporúčané,
      nie povinné – tovar sa dá importovať aj skôr než založíte lokácie.
    </p>
    <div class="gd-steps">
      <?php $nextShown = false; ?>
      <?php foreach ($steps as $i => $st):
          $isNext = !$st['done'] && !$nextShown;
          if ($isNext) { $nextShown = true; } ?>
        <div class="gd-step <?= $st['done'] ? 'is-done' : ($isNext ? 'is-next' : '') ?>">
          <div class="gd-num"><?= $st['done'] ? '<i class="fa-solid fa-check"></i>' : ($i + 1) ?></div>
          <div class="gd-body">
            <h3><?= h($st['title']) ?></h3>
            <p><?= h($st['text']) ?></p>
          </div>
          <div class="gd-side">
            <span class="gd-cnt"><?= h((string)$st['count']) ?></span>
            <?php if ($st['link']): ?>
              <a class="btn btn-sm <?= $isNext ? 'btn-warning' : 'btn-outline-secondary' ?>"
                 href="<?= $st['link'] ?>"><?= h($st['cta']) ?></a>
            <?php else: ?>
              <span class="text-muted" style="font-size:11.5px">bez oprávnenia</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- ============ AKO TO CHODÍ ============ -->
<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-sitemap"></i> Ako tovar prechádza systémom</div>
  <div class="hx-panel-body">
    <div class="gd-flow">
      <div class="s"><b>1 · Objednávka</b><span>Kancelária objedná u dodávateľa. Systém navrhne,
        čo je pod minimom, a rozdelí to podľa dodávateľov.</span></div>
      <div class="arr"><i class="fa-solid fa-arrow-right"></i></div>
      <div class="s"><b>2 · Príjemka</b><span>Tovar dorazí. Príjemka sa vytvorí z objednávky
        s predvyplnenými množstvami.</span></div>
      <div class="arr"><i class="fa-solid fa-arrow-right"></i></div>
      <div class="s"><b>3 · Naskladnenie</b><span>Skladník naskenuje tovar a regál.
        Terminál stráži, aby nič neskončilo „bez lokácie".</span></div>
      <div class="arr"><i class="fa-solid fa-arrow-right"></i></div>
      <div class="s"><b>4 · Výdaj</b><span>Pri vyskladnení terminál navrhne najstaršiu šaržu
        a nedovolí siahnuť na rezervovaný tovar.</span></div>
      <div class="arr"><i class="fa-solid fa-arrow-right"></i></div>
      <div class="s"><b>5 · Inventúra</b><span>Slepé počítanie – skladník nevidí systémový stav,
        takže naozaj počíta.</span></div>
    </div>
    <p class="text-muted" style="font-size:12.5px;margin:12px 0 0">
      Každý krok zanechá stopu v histórii pohybov: kto, kedy, koľko a odkiaľ kam.
      Nič sa nemaže – aj storno je len protipohyb.
    </p>
  </div>
</div>

<!-- ============ MODULY ============ -->
<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-table-cells"></i> Čo kde nájdete</div>
  <div class="hx-panel-body">
    <div class="gd-cards">

      <div class="gd-card">
        <h4><i class="fa-solid fa-file-lines"></i> Doklady</h4>
        <p>Príjemky, výdajky, prevodky a inventúrne doklady. Rozpracovaný doklad sa dá
          upravovať, potvrdený rezervuje zásobu a zrealizovaný už mení stav skladu.</p>
        <?php if (Auth::canAny(['doc.in.view', 'doc.out.view'])): ?>
          <a href="<?= url('documents') ?>">Otvoriť doklady <i class="fa-solid fa-arrow-right"></i></a>
        <?php endif; ?>
      </div>

      <div class="gd-card">
        <h4><i class="fa-solid fa-boxes-stacked"></i> Zásoby a pohyby</h4>
        <p>Aktuálny stav po skladoch, lokáciách a šaržách – s rozlíšením, čo je voľné
          a čo rezervované. História pohybov ukáže cestu každého kusa.</p>
        <?php if (Auth::can('stock.view')): ?>
          <a href="<?= url('stock') ?>">Zobraziť zásoby <i class="fa-solid fa-arrow-right"></i></a>
        <?php endif; ?>
      </div>

      <div class="gd-card">
        <h4><i class="fa-solid fa-barcode"></i> Terminál pre čítačku</h4>
        <p>Zjednodušené rozhranie pre prácu v hale. Beží v prehliadači telefónu či ručnej
          čítačky, dá sa nainštalovať na plochu a skeny prežijú aj výpadok signálu.</p>
        <a href="scan/" target="_blank">Spustiť terminál <i class="fa-solid fa-arrow-up-right-from-square"></i></a>
      </div>

      <div class="gd-card">
        <h4><i class="fa-solid fa-chart-line"></i> Prehľady</h4>
        <p>Podlimitné zásoby, ležiaky, obrátkovosť, hodnota skladu aj výkon obsluhy.
          Všetko sa dá vyexportovať do Excelu (.xlsx).</p>
        <?php if (Auth::can('report.view')): ?>
          <a href="<?= url('reports') ?>">Otvoriť prehľady <i class="fa-solid fa-arrow-right"></i></a>
        <?php endif; ?>
      </div>

      <div class="gd-card">
        <h4><i class="fa-solid fa-shield-halved"></i> Poistky</h4>
        <p>Kontrola integrity porovná zásoby s históriou pohybov, zálohovanie beží z cronu
          a testovacia sada overí, že skladová logika počíta správne.</p>
        <?php if (Auth::can('admin.company')): ?>
          <a href="<?= url('integrity') ?>">Kontrola integrity <i class="fa-solid fa-arrow-right"></i></a>
        <?php endif; ?>
      </div>

      <div class="gd-card">
        <h4><i class="fa-solid fa-users"></i> Používatelia a práva</h4>
        <p>Každý má rolu v rámci spoločnosti a voliteľne prístup len na určité sklady.
          Zmena práv platí okamžite, netreba sa odhlasovať.</p>
        <?php if (Auth::can('admin.users')): ?>
          <a href="<?= url('users') ?>">Správa používateľov <i class="fa-solid fa-arrow-right"></i></a>
        <?php endif; ?>
      </div>

    </div>
  </div>
</div>

<!-- ============ DOBRÉ VEDIEŤ ============ -->
<div class="hx-panel">
  <div class="hx-panel-head"><i class="fa-solid fa-lightbulb"></i> Dobré vedieť hneď na začiatku</div>
  <div class="hx-panel-body" style="font-size:13px;line-height:1.7">
    <ul style="margin:0;padding-left:20px">
      <li><strong>Doklad má tri stavy.</strong> Rozpracovaný sa dá ľubovoľne meniť.
        Potvrdený rezervuje zásobu, aby ju medzitým nikto nevydal. Zrealizovaný mení stav
        skladu a opraviť sa dá už len stornom – to je zámerné, história musí sedieť.</li>
      <li><strong>Ceny počíta systém sám</strong> váženým priemerom. Do nákupnej ceny nezasahujte
        ručne, pokiaľ presne neviete, čo robíte.</li>
      <li><strong>Uzávierka obdobia</strong> zamkne doklady staršie než zvolený dátum. Používajte ju
        po odovzdaní podkladov účtovníčke, inak sa vám môžu meniť už uzavreté mesiace.</li>
      <li><strong>Zálohujte skôr, než budete potrebovať.</strong> Príkaz
        <code>php tools/backup.php</code> patrí do cronu hneď v prvý deň prevádzky.</li>
    </ul>
  </div>
</div>

<div class="hx-toolbar" style="margin-top:10px">
  <a class="btn btn-primary" href="<?= url('dashboard') ?>">
    <i class="fa-solid fa-gauge-high"></i> Prejsť na nástenku</a>
  <div class="sep"></div>
  <span class="text-muted" style="font-size:12px">
    Sprievodcu nájdete kedykoľvek v ľavom paneli.
  </span>
</div>

<?php include __DIR__ . '/../views/footer.php'; ?>
