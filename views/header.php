<?php
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/** @var string $PAGE_TITLE */
$PAGE_TITLE   = $PAGE_TITLE ?? 'Prehľad';
$CURRENT_PAGE = $CURRENT_PAGE ?? '';
$hdrCompanies = Auth::companies();
$hdrUser      = Auth::user();

/* Útržok do modálneho okna: žiadna hlavička, strom ani pás kariet –
   len obsah stránky. Hlášky sa vypíšu hneď na začiatku, aby ich bolo
   vidieť v okne a nie až po jeho zavretí. */
if (is_fragment()) {
    foreach (flash_take() as $hdrFlash) {
        echo '<div class="hx-alert alert alert-' . h($hdrFlash['type']) . '">'
           . $hdrFlash['msg'] . '</div>';
    }
    echo '<div class="hx-frag">';
    return;
}
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<?= favicon_tags('') ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($PAGE_TITLE) ?> – <?= h(app_name()) ?></title>
<?php /* Skripty potrebujú token aj na stránkach, kde nie je žiadny formulár. */ ?>
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<meta name="page" content="<?= h($CURRENT_PAGE) ?>">
<?php /* Nastavenie mriežok ide rovno so stránkou – keby si ho skript
         doťahoval až po načítaní, stĺpce by na okamih preblikli. */ ?>
<script>window.HX_GRID_STATE = <?= json_encode(Settings::gridState(), JSON_UNESCAPED_UNICODE) ?>;</script>
<link href="<?= asset('assets/vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fonts/fonts.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/base.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/layout.css') ?>" rel="stylesheet">
</head>
<body data-page="<?= h($CURRENT_PAGE) ?>">
<a class="hx-skip" href="#hxMain">Preskočiť na obsah</a>

<!-- ================= HORNÁ LIŠTA ================= -->
<?php $hdrWh = Context::warehouse(); ?>
<header class="hx-topbar">
  <button type="button" class="hx-tb-icon" data-side-toggle title="Skryť / ukázať menu (Ctrl+B)" aria-label="Menu">
    <i class="fa-solid fa-bars"></i></button>
  <a class="hx-brand" href="<?= url('dashboard') ?>" title="Nástenka">
    <?= app_logo_img(26, '', 'hx-brand-ico') ?> <span><?= h(app_name()) ?></span>
  </a>

  <?php /* Pracovný sklad – podľa neho sa zužuje celý systém, preto je
           na najviditeľnejšom mieste a mení sa jedným klikom. */ ?>
  <button type="button" class="hx-wh<?= $hdrWh ? '' : ' all' ?>" id="hxStatusWarehouse"
          title="Pracovný sklad – klikom zmeníte">
    <i class="fa-solid fa-warehouse"></i>
    <?php if ($hdrWh): ?>
      <span class="hx-wh-label">Sklad</span> <b><?= h((string)$hdrWh['code']) ?></b>
      <span class="hx-wh-name"><?= h((string)$hdrWh['name']) ?></span>
    <?php else: ?>
      <span class="hx-wh-label">Sklad</span> <b>všetky</b>
    <?php endif; ?>
    <i class="fa-solid fa-chevron-down hx-wh-caret"></i>
  </button>

  <?php /* Rýchle hľadanie – jedno políčko pre celý systém (Ctrl+K). */ ?>
  <button type="button" class="hx-find-btn" id="hxFindOpen" title="Hľadať v celom systéme (Ctrl+K)"
          aria-haspopup="dialog" aria-keyshortcuts="Control+K">
    <i class="fa-solid fa-magnifying-glass"></i>
    <span class="hx-find-ph">Hľadať tovar, doklad, partnera…</span>
    <kbd>Ctrl K</kbd>
  </button>

  <div class="hx-tb-right">
    <?php if (count($hdrCompanies) > 1): ?>
    <div class="dropdown">
      <button class="hx-tb-btn dropdown-toggle hx-company-btn" data-bs-toggle="dropdown" title="Spoločnosť">
        <i class="fa-solid fa-building"></i>
        <span class="hx-tb-text"><?= h((string)($_SESSION['company_name'] ?? '')) ?></span>
      </button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><h6 class="dropdown-header">Prepnúť spoločnosť</h6></li>
        <?php foreach ($hdrCompanies as $hdrC): ?>
          <li>
            <a class="dropdown-item <?= (int)$hdrC['id'] === Auth::companyId() ? 'active' : '' ?>"
               href="<?= h(switch_company_url((int)$hdrC['id'])) ?>">
              <strong><?= h($hdrC['code']) ?></strong> – <?= h($hdrC['name']) ?>
              <small class="text-muted d-block"><?= h($hdrC['role_name']) ?></small>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php else: ?>
      <span class="hx-tb-company"><i class="fa-solid fa-building"></i>
        <span class="hx-tb-text"><?= h((string)($_SESSION['company_name'] ?? '')) ?></span></span>
    <?php endif; ?>

    <a class="hx-tb-btn" href="scan/index.php" title="Terminál pre čítačku čiarových kódov">
      <i class="fa-solid fa-barcode"></i><span class="hx-tb-text">Terminál</span></a>

    <div class="dropdown">
      <button class="hx-tb-icon" data-bs-toggle="dropdown" title="Pomoc" aria-label="Pomoc">
        <i class="fa-regular fa-circle-question"></i></button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="<?= url('guide') ?>"><i class="fa-solid fa-compass"></i> Sprievodca systémom</a></li>
        <li><a class="dropdown-item" href="<?= url('prirucka') ?>"><i class="fa-solid fa-book"></i> Príručka</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item" href="scan/"><i class="fa-solid fa-barcode"></i> Skener v prehliadači</a></li>
        <li><a class="dropdown-item" href="apk.php"><i class="fa-brands fa-android"></i> Stiahnuť skener pre Android</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><span class="dropdown-item-text text-muted small">Verzia <?= h(app_version()) ?></span></li>
      </ul>
    </div>

    <div class="dropdown">
      <button class="hx-tb-btn hx-user-btn dropdown-toggle" data-bs-toggle="dropdown">
        <span class="hx-avatar"><?= h(mb_strtoupper(mb_substr((string)($_SESSION['full_name'] ?? '?'), 0, 1))) ?></span>
        <span class="hx-tb-text"><?= h((string)($_SESSION['full_name'] ?? '')) ?></span>
      </button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><h6 class="dropdown-header"><?= h(Auth::roleName()) ?></h6></li>
        <li><a class="dropdown-item" href="<?= url('profile') ?>"><i class="fa-solid fa-user"></i> Môj profil</a></li>
        <?php if (Auth::isSuperadmin()): ?>
          <li><a class="dropdown-item" href="<?= url('update') ?>"><i class="fa-solid fa-cloud-arrow-down"></i> Aktualizácia systému</a></li>
        <?php endif; ?>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item text-danger" href="logout.php"><i class="fa-solid fa-right-from-bracket"></i> Odhlásiť sa</a></li>
      </ul>
    </div>
  </div>
</header>

<div class="hx-body">
  <!-- ================= NAVIGAČNÝ STROM ================= -->
  <?php
  /* Strom je zámerne krátky: šesť vetiev, otvorená je len tá, v ktorej
     používateľ práve je. Ostatné sa rozbalia ťuknutím a prehliadač si to
     zapamätá. Políčko hore hľadá naprieč celým stromom. */
  $TREE = [
      ['sklad', 'Sklad', 'warehouse', [
          ['stock',     'Stav skladu',      'clipboard-list', 'stock.view'],
          ['movements', 'História pohybov', 'arrows-up-down', 'movement.view'],
          ['relocate',  'Presun lokácií',   'right-from-bracket', 'doc:PP:edit'],
          ['inventory', 'Inventúry',        'list-check',     'inventory.view'],
          ['blocked',   'Blokovaná zásoba', 'ban',            'stock.view'],
          ['claims',    'Reklamácie a vratky', 'rotate-left', 'claim.view'],
          ['serials',   'Sériové čísla',    'barcode',        'serial.view'],
          ['kits',      'Montáž sád',       'boxes-packing',  'stock.view'],
          ['shipments', 'Expedícia',        'truck',          'shipment.view'],
          ['pallets',   'Palety a SSCC',    'pallet',         'pallet.edit'],
      ]],
      ['doklady', 'Doklady', 'copy', [
          ['documents?type=PR', 'Príjemky',       'inbox',                 'doc.in.view'],
          ['documents?type=VY', 'Výdajky',        'arrow-up-from-bracket', 'doc.out.view'],
          ['documents?type=PP', 'Prevodky',       'right-left',            'doc.transfer.view'],
          ['documents?type=VO', 'Vratky od odberateľov', 'rotate-left',    'doc.in.view'],
          ['documents?type=VD', 'Vratky dodávateľom',    'rotate-right',   'doc.out.view'],
          ['documents?type=IP', 'Inv. prebytky',  'square-plus',           'inventory.view'],
          ['documents?type=IM', 'Inv. manká',     'square-minus',          'inventory.view'],
          ['documents',         'Všetky doklady', 'layer-group',           null],
      ]],
      ['nakup', 'Nákup a predaj', 'cart-shopping', [
          ['sales',              'Objednávky odberateľov', 'truck-fast',    'sales.view'],
          ['orders',             'Objednávky u dodávateľa','cart-shopping', 'order.view'],
          ['waves',              'Vlnové vychystávanie',   'layer-group',   'wave.view'],
          ['reports?r=lowstock', 'Čo treba objednať',      'triangle-exclamation', 'report.view'],
      ]],
      ['cis', 'Číselníky', 'table-list', [
          ['products',   'Tovar / skladové karty', 'box',               'product.view'],
          ['categories', 'Kategórie',              'tags',              'product.view'],
          ['partners',   'Partneri',               'users',             'partner.view'],
          ['carriers',   'Prepravcovia',           'truck-fast',        'shipment.view'],
          ['warehouses', 'Sklady',                 'warehouse',         'warehouse.view'],
          ['locations',  'Lokácie',                'table-cells-large', 'warehouse.view'],
          ['scanners',   'Skenery',                'mobile-screen-button', 'warehouse.view'],
          ['units',      'Merné jednotky',         'ruler',             'unit.view'],
          ['currencies', 'Meny a kurzy',           'coins',             'currency.view'],
          ['pricelevels','Cenové úrovne',          'tags',              'price.view'],
          ['series',     'Číselné rady',           'hashtag',           'admin.series'],
          ['import',     'Import z Excelu',        'file-arrow-up',     'product.edit'],
      ]],
      ['prehlady', 'Prehľady', 'chart-column', [
          ['reports?r=valuation',   'Ocenenie zásob',       'money-bill-wave',      'report.view'],
          ['reports?r=lowstock',    'Podlimitné zásoby',    'triangle-exclamation', 'report.view'],
          ['reports?r=turnover',    'Obrátkovosť tovaru',   'chart-line',           'report.view'],
          ['reports?r=abc',         'ABC analýza',          'chart-simple',         'report.view'],
          ['reports?r=partners',    'Obrat podľa partnerov','users',                'report.view'],
          ['reports?r=monthly',     'Mesačná štatistika',   'calendar-days',        'report.view'],
          ['reports?r=dead',        'Ležiaky (bez pohybu)', 'hourglass-half',       'report.view'],
          ['reports?r=performance', 'Výkon obsluhy',        'gauge-high',           'report.view'],
          ['reports?r=capacity',    'Naplnenosť lokácií',   'warehouse',            'report.view'],
          ['accounting',            'Export do účtovníctva','file-export',          'export.accounting'],
      ]],
      ['sprava', 'Správa systému', 'gear', [
          ['users',     'Používatelia',      'id-badge',           'admin.users'],
          ['sessions',  'Kto je prihlásený', 'user-clock',         'admin.users'],
          ['roles',     'Role a práva',      'user-shield',        'admin.roles'],
          ['company',   'Spoločnosti',       'building',           'admin.company'],
          ['integrity', 'Kontrola integrity','shield-halved',      'admin.company'],
          ['data_reset','Vymazanie a reset dát','eraser',          'data.reset'],
          ['license',   'Licencia a značka',   'key',             'admin.license'],
          ['audit',     'Auditný denník',    'clock-rotate-left',  'admin.audit'],
          ['errors',    'Chyby aplikácie',   'triangle-exclamation', 'admin.errors'],
          ['update',    'Aktualizácia systému', 'cloud-arrow-down', 'super'],
      ]],
  ];

  /** Smie používateľ vidieť túto položku? `doc:PP:edit` je právo na typ dokladu. */
  $treeCan = static function (?string $perm): bool {
      if ($perm === null) {
          return true;
      }
      if ($perm === 'super') {
          return Auth::isSuperadmin();
      }
      if (str_starts_with($perm, 'doc:')) {
          [, $t, $act] = explode(':', $perm);
          return Auth::canDoc($t, $act);
      }
      return Auth::can($perm);
  };
  /** Z 'documents?type=PR' spraví routu aj odkaz. */
  $treeUrl = static function (string $ref): array {
      [$p, $qs] = array_pad(explode('?', $ref, 2), 2, '');
      $args = [];
      if ($qs !== '') {
          parse_str($qs, $args);
      }
      return [$p, url($p, $args), $args];
  };
  ?>
  <nav class="hx-sidebar" id="hxSidebar">
    <div class="hx-tree-find">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="search" id="hxTreeFind" placeholder="Hľadať v strome…"
             aria-label="Hľadať v navigačnom strome" autocomplete="off">
    </div>

    <div class="hx-tree">
      <a class="hx-node root <?= $CURRENT_PAGE === 'dashboard' ? 'active' : '' ?>"
         href="<?= url('dashboard') ?>"><i class="fa-solid fa-gauge-high"></i> Nástenka</a>

      <?php foreach ($TREE as [$trGid, $trGname, $trGicon, $trItems]):
          $trVis = [];
          foreach ($trItems as $trIt) {
              /* položka modulu, ktorý licencia nemá, sa neukáže ani pri bežnom práve (napr. Montáž sád) */
              $trPage = explode('?', (string)$trIt[0], 2)[0];
              if ($treeCan($trIt[3] ?? null) && License::pageAllowed($trPage)) {
                  $trVis[] = $trIt;
              }
          }
          if (!$trVis) {
              continue;
          }
          /* otvorená je vetva, v ktorej je práve otvorená obrazovka */
          $trOpen = false;
          foreach ($trVis as $trIt) {
              [$trRp, , $trArgs] = $treeUrl($trIt[0]);
              if ($trRp === $CURRENT_PAGE) {
                  $trOpen = true;
              }
          }
      ?>
        <div class="hx-group" data-group="<?= h($trGid) ?>">
          <div class="hx-group-title<?= $trOpen ? '' : ' collapsed' ?>" data-toggle-group="g-<?= h($trGid) ?>">
            <i class="fa-solid fa-caret-down"></i>
            <i class="fa-solid fa-<?= h($trGicon) ?> gi"></i>
            <span><?= h($trGname) ?></span>
          </div>
          <div class="hx-group-items<?= $trOpen ? '' : ' hidden' ?>" id="g-<?= h($trGid) ?>">
            <?php foreach ($trVis as [$trRef, $trLabel, $trIcon]):
                [$trRp, $trHref, $trArgs] = $treeUrl($trRef);
                /* Položka bez parametra (Všetky doklady) svieti len vtedy,
                   keď ani obrazovka parameter nemá – inak by svietili dve. */
                $trAct = $trRp === $CURRENT_PAGE
                    && (string)get_str('type') === (string)($trArgs['type'] ?? '')
                    && (!isset($trArgs['r']) || (string)get_str('r') === (string)$trArgs['r']);
            ?>
              <a class="hx-node<?= $trAct ? ' active' : '' ?>" href="<?= $trHref ?>">
                <i class="fa-solid fa-<?= h($trIcon) ?>"></i> <?= h($trLabel) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="hx-side-foot">
      <a href="legal.php?d=privacy">Ochrana osobných údajov</a>
      <a href="legal.php?d=cookies">Cookies</a>
      <a href="legal.php?d=terms">Podmienky používania</a>
      <span><?= h(app_name()) ?> <?= h(app_version()) ?></span>
    </div>
  </nav>

  <!-- ================= OBSAH ================= -->
  <main class="hx-main" id="hxMain">
    <?php
    /* Hlavička papiera. Na obrazovke nie je vidieť, pri tlači nahrádza
       pás kariet a stavový riadok: kto to tlačil, z akej spoločnosti,
       z ktorého skladu a kedy. Bez toho je vytlačený hárok len tabuľka
       bez majiteľa a o týždeň sa nedá dohľadať, odkiaľ je. */
    $hdrPrintWhRow = Context::warehouse();
    $hdrPrintWh    = $hdrPrintWhRow
        ? trim((string)$hdrPrintWhRow['code'] . ' ' . (string)$hdrPrintWhRow['name'])
        : '';
    ?>
    <div class="hx-printhead">
      <div class="ph-top">
        <span class="ph-co"><?= h((string)(Auth::company()['name'] ?? '')) ?></span>
        <span class="ph-when"><?= h(date('d.m.Y H:i')) ?></span>
      </div>
      <div class="ph-title"><?= h($PAGE_TITLE) ?></div>
      <div class="ph-meta">
        <?php if ($hdrPrintWh !== ''): ?>sklad <?= h($hdrPrintWh) ?> · <?php endif; ?>
        tlačil <?= h((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? '')) ?>
      </div>
    </div>

    <?php
    require_once __DIR__ . '/ribbon.php';
    pagebar_render_header($CURRENT_PAGE, $RIBBON ?? [], (string)$PAGE_TITLE,
                          (string)($PAGE_ICON ?? 'window-maximize'), (string)($PAGE_SUBTITLE ?? ''));
    ?>

    <?php $hdrLic = License::current();
    if ($hdrLic['warn'] !== '' && ($CURRENT_PAGE ?? '') !== 'license' && Auth::can('admin.license')): ?>
      <div class="alert <?= $hdrLic['mode'] === 'trial' ? 'alert-info' : 'alert-warning' ?> hx-alert py-2">
        <i class="fa-solid fa-key"></i> <?= h($hdrLic['warn']) ?>
        <a href="<?= url('license') ?>" class="ms-2">Licencia a značka</a>
      </div>
    <?php endif; ?>
    <?php if (($CURRENT_PAGE ?? '') !== 'license' && Auth::can('admin.license') && ($hdrOver = License::overLimits())): ?>
      <div class="alert alert-warning hx-alert py-2">
        <i class="fa-solid fa-triangle-exclamation"></i> Prekročený limit licencie: <?= h(implode(' ', $hdrOver)) ?>
        Ľudia a skenery nad limit sa neprihlásia. <a href="<?= url('license') ?>" class="ms-1">Licencia a značka</a>
      </div>
    <?php endif; ?>
    <?php foreach (flash_take() as $hdrFlash): ?>
      <div class="alert alert-<?= h($hdrFlash['type']) ?> alert-dismissible fade show hx-alert" role="alert">
        <?= $hdrFlash['msg'] ?>
        <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert" aria-label="Zavrieť"></button>
      </div>
    <?php endforeach; ?>
    <?php pagebar_render_viewbar(); ?>
