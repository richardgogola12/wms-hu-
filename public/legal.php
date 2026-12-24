<?php
declare(strict_types=1);
/**
 * Právne informácie – dostupné aj bez prihlásenia:
 *   ?d=privacy  Ochrana osobných údajov
 *   ?d=cookies  Cookies
 *   ?d=terms    Podmienky používania
 *
 * Údaje o prevádzkovateľovi sa berú z config.php (sekcia 'legal'),
 * inak z prvej spoločnosti v systéme. Texty sú vzor – pred ostrou
 * prevádzkou ich má skontrolovať človek, ktorý pozná vašu firmu.
 */
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/legal.php';

$docs = [
    'privacy' => 'Ochrana osobných údajov',
    'cookies' => 'Cookies',
    'terms'   => 'Podmienky používania',
];
$d = get_str('d');
if (!isset($docs[$d])) {
    $d = 'privacy';
}
$op  = Legal::operator();
$na  = '<span class="hx-doc-fill">doplňte v config.php</span>';
$opName  = $op['name'] !== '' ? h($op['name']) : $na;
$opAddr  = $op['address'] !== '' ? h($op['address']) : $na;
$opIco   = $op['ico'] !== '' ? h($op['ico']) : '';
$opMail  = $op['email'] !== '' ? '<a href="mailto:' . h($op['email']) . '">' . h($op['email']) . '</a>' : $na;
$opPhone = $op['phone'] !== '' ? h($op['phone']) : '';
$sess    = (string)cfg('app.session_name', 'WMSSESSID');
$idle    = (int)cfg('app.session_timeout', 0);
$back    = Auth::check() ? url('dashboard') : 'login.php';
$updated = '24. 12. 2026';
?><!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($docs[$d]) ?> – <?= h(app_name()) ?></title>
<?= favicon_tags() ?>
<link href="<?= asset('assets/vendor/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fontawesome/css/all.min.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/vendor/fonts/fonts.css') ?>" rel="stylesheet">
<link href="<?= asset('assets/css/layout.css') ?>" rel="stylesheet">
</head>
<body class="hx-doc-body">
<header class="hx-doc-top">
  <a class="hx-doc-brand" href="<?= h($back) ?>"><img src="assets/img/icon.svg" alt="" width="26" height="26"> <?= h(app_name()) ?></a>
  <a class="hx-doc-back" href="<?= h($back) ?>"><i class="fa-solid fa-arrow-left"></i> <?= Auth::check() ? 'Späť do systému' : 'Na prihlásenie' ?></a>
</header>

<div class="hx-doc-wrap">
  <nav class="hx-doc-nav" aria-label="Právne informácie">
    <?php foreach ($docs as $k => $t): ?>
      <a href="legal.php?d=<?= $k ?>" class="<?= $k === $d ? 'on' : '' ?>"<?= $k === $d ? ' aria-current="page"' : '' ?>><?= h($t) ?></a>
    <?php endforeach; ?>
  </nav>

  <article class="hx-doc">
    <h1><?= h($docs[$d]) ?></h1>
    <p class="hx-doc-date">Platné od <?= $updated ?></p>

<?php if ($d === 'privacy'): ?>
    <h2>Kto spracúva vaše údaje</h2>
    <p>Prevádzkovateľom skladového systému <?= h(app_name()) ?> a zodpovednou osobou za spracúvanie osobných
      údajov je <b><?= $opName ?></b>, <?= $opAddr ?><?= $opIco !== '' ? ', IČO ' . $opIco : '' ?>.
      Kontakt pre otázky k osobným údajom: <?= $opMail ?><?= $opPhone !== '' ? ', tel. ' . $opPhone : '' ?>.</p>
    <p>Údaje spracúvame podľa nariadenia Európskeho parlamentu a Rady (EÚ) 2016/679 (GDPR)
      a zákona č. 18/2018 Z. z. o ochrane osobných údajov.</p>

    <h2>Aké údaje spracúvame a prečo</h2>
    <table class="hx-doc-table">
      <thead><tr><th>Údaje</th><th>Účel</th><th>Právny základ</th></tr></thead>
      <tbody>
        <tr><td>Používatelia systému: meno a priezvisko, prihlasovacie meno, e-mail, telefón, rola, pridelené sklady</td>
            <td>Prístup do systému, pridelenie práv, obnova zabudnutého hesla</td>
            <td>Plnenie zmluvy, pracovnoprávneho vzťahu (čl. 6 ods. 1 písm. b) GDPR)</td></tr>
        <tr><td>Heslo</td>
            <td>Overenie pri prihlásení. Heslo neukladáme – ukladá sa len jeho jednosmerný odtlačok (hash),
                z ktorého sa pôvodné heslo nedá zistiť.</td>
            <td>Bezpečnosť (čl. 32 GDPR)</td></tr>
        <tr><td>IP adresa, prehliadač, čas prihlásenia a zmien</td>
            <td>Ochrana pred zneužitím účtu, prehľad prihlásených zariadení (Môj profil), dohľadanie,
                kto čo v systéme zmenil (auditný denník)</td>
            <td>Oprávnený záujem na bezpečnosti (čl. 6 ods. 1 písm. f) GDPR)</td></tr>
        <tr><td>Obchodní partneri: názov, IČO, DIČ, adresa, kontaktná osoba, e-mail, telefón</td>
            <td>Objednávky, príjem a výdaj tovaru, zásielky, reklamácie</td>
            <td>Plnenie zmluvy (písm. b), účtovné a daňové povinnosti (písm. c)</td></tr>
        <tr><td>Doručovacie adresy a kontakty na zásielkach</td>
            <td>Odoslanie tovaru prepravcom</td>
            <td>Plnenie zmluvy (písm. b)</td></tr>
      </tbody>
    </table>
    <p>Nespracúvame osobitné kategórie údajov (napr. o zdraví) a nerobíme automatizované rozhodovanie ani profilovanie.</p>

    <h2>Ako dlho údaje uchovávame</h2>
    <ul>
      <li>Záznamy o pokusoch o prihlásenie: <b>7 dní</b>, potom sa zmažú samy.</li>
      <li>IP adresa a prehliadač v auditnom denníku: <b>1 rok</b>, potom sa vymažú; záznam o zmene zostáva.</li>
      <li>Zoznam prihlásených zariadení (prehliadač, IP adresa, čas): <b>30 dní</b> od poslednej aktivity,
        odhlásené zariadenie do 1 dňa.</li>
      <li>Odkaz na obnovu hesla: platí <?= (int)cfg('reset.ttl_minutes', 60) ?> minút a dá sa použiť raz.</li>
      <li>Účet používateľa: kým trvá spolupráca; po jej skončení sa účet zablokuje alebo zmaže.</li>
      <li>Doklady (príjemky, výdajky, objednávky) s údajmi partnerov: <b>10 rokov</b> podľa zákona
        č. 431/2002 Z. z. o účtovníctve.</li>
    </ul>

    <h2>Kto má k údajom prístup</h2>
    <p>Len prihlásení používatelia v rozsahu svojej roly a firmy – každá spoločnosť v systéme vidí iba svoje údaje.
      Údaje sú uložené na serveri poskytovateľa webhostingu v rámci EÚ, ktorý ich spracúva ako sprostredkovateľ.
      E-maily (napr. obnova hesla) odchádzajú cez poštový server prevádzkovateľa.</p>
    <p>Systém nenačítava nič od tretích strán – písma a knižnice sú uložené na vlastnom serveri,
      nepoužívame reklamu ani meranie návštevnosti. Údaje neposielame mimo EÚ.</p>

    <h2>Ako údaje chránime</h2>
    <ul>
      <li>spojenie je šifrované (HTTPS), heslá sú uložené ako odtlačok (hash),</li>
      <li>po opakovaných zlých heslách sa účet aj sieť dočasne zablokujú,</li>
      <li>každý formulár je chránený proti podvrhnutiu (CSRF), každá zmena sa zapisuje do auditného denníka,</li>
      <li>nečinný používateľ sa automaticky odhlási<?= $idle > 0 ? ' po ' . (int)round($idle / 60) . ' minútach' : '' ?>,</li>
      <li>pred každou aktualizáciou sa robí záloha, ktorá nie je dostupná z internetu.</li>
    </ul>

    <h2>Vaše práva</h2>
    <p>Máte právo požadovať prístup k svojim údajom, ich opravu, vymazanie alebo obmedzenie spracúvania,
      právo na prenosnosť údajov a právo namietať proti spracúvaniu na základe oprávneného záujmu.
      Stačí napísať na <?= $opMail ?>. Odpovieme bez zbytočného odkladu, najneskôr do jedného mesiaca.</p>
    <p>Ak si myslíte, že s vašimi údajmi zaobchádzame nesprávne, môžete podať návrh na
      <b>Úrad na ochranu osobných údajov Slovenskej republiky</b>, Hraničná 12, 820 07 Bratislava 27,
      <a href="https://dataprotection.gov.sk" rel="noopener">dataprotection.gov.sk</a>.</p>

<?php elseif ($d === 'cookies'): ?>
    <p>Súbor cookie je malý textový súbor, ktorý si prehliadač uloží a pri ďalšej návšteve pošle späť.
      <?= h(app_name()) ?> používa <b>len nevyhnutné cookies</b> – bez nich by sa nedalo prihlásiť ani bezpečne
      odoslať formulár. Takéto cookies podľa § 109 zákona č. 452/2021 Z. z. o elektronických komunikáciách
      nevyžadujú súhlas; lišta pri prvej návšteve vás o nich iba informuje.</p>

    <h2>Cookies, ktoré používame</h2>
    <table class="hx-doc-table">
      <thead><tr><th>Názov</th><th>Na čo slúži</th><th>Platnosť</th></tr></thead>
      <tbody>
        <tr><td><code><?= h($sess) ?></code></td>
            <td>Udrží vás prihláseného a chráni formuláre (bezpečnostný token). Nedá sa čítať skriptom
                a posiela sa len cez zabezpečené spojenie.</td>
            <td>Do zatvorenia prehliadača alebo odhlásenia</td></tr>
        <tr><td><code><?= h(Legal::COOKIE) ?></code></td>
            <td>Pamätá si, že ste lištu o cookies už videli.</td>
            <td>1 rok</td></tr>
        <tr><td><code>rga_hr</code></td>
            <td>Technická značka pri presmerovaní z nešifrovaného spojenia na HTTPS.</td>
            <td>10 minút</td></tr>
        <tr><td><code>rga_dev</code></td>
            <td>Náhodné číslo zariadenia pre skener v prehliadači – podľa neho správca vidí, koľko skenerov
                sklad používa (Sklad → Skenery). Nedá sa čítať skriptom.</td>
            <td>2 roky</td></tr>
      </tbody>
    </table>

    <h2>Nastavenia uložené v prehliadači</h2>
    <p>Systém si v prehliadači (local storage) pamätá aj vaše nastavenia obrazovky – napríklad skryté menu,
      šírku a poradie stĺpcov v zoznamoch alebo zapnutý riadok filtrov. Skener v prehliadači si tam drží
      prihlásenie skenera, polohu a veľkosť kamery, naposledy hľadaný text a denník posledných krokov,
      ktorý sa odošle len vtedy, keď sami stlačíte „Nahlásiť problém“. Sú to len vaše voľby, nič sa z nich
      neodosiela tretím stranám.</p>

    <h2>Čo nepoužívame</h2>
    <p>Žiadne reklamné, analytické ani sledovacie cookies, žiadne služby tretích strán (Google Fonts, CDN, sociálne siete).
      Keby sa to niekedy zmenilo, požiadame vás najprv o súhlas.</p>

    <h2>Ako cookies vymazať</h2>
    <p>Cookies môžete kedykoľvek vymazať v nastaveniach prehliadača. Po vymazaní sa budete musieť znova prihlásiť.</p>

<?php else: ?>
    <h2>Úvodné ustanovenia</h2>
    <p>Tieto podmienky upravujú používanie skladového systému <?= h(app_name()) ?>, ktorý prevádzkuje
      <b><?= $opName ?></b>, <?= $opAddr ?><?= $opIco !== '' ? ', IČO ' . $opIco : '' ?>.</p>

    <h2>Prístup do systému</h2>
    <ul>
      <li>Systém je určený len pre používateľov, ktorým prevádzkovateľ alebo správca firmy založil účet.</li>
      <li>Prihlasovacie údaje sú osobné. Heslo nikomu neprezrádzajte a neposielajte e-mailom ani v správach.</li>
      <li>Pri podozrení na zneužitie účtu si heslo hneď zmeňte a informujte správcu.</li>
      <li>Po skončení práce sa odhláste, najmä na zdieľanom počítači alebo termináli.</li>
    </ul>

    <h2>Povinnosti používateľa</h2>
    <ul>
      <li>Zadávať pravdivé údaje o pohyboch tovaru, dokladoch a partneroch.</li>
      <li>Nepokúšať sa obísť prístupové práva, dostať sa k údajom inej firmy ani narušiť chod systému.</li>
      <li>S osobnými údajmi partnerov a kolegov zaobchádzať dôverne a len na pracovné účely.</li>
    </ul>

    <h2>Dostupnosť a zodpovednosť</h2>
    <p>Prevádzkovateľ sa snaží o nepretržitú dostupnosť; počas aktualizácie môže byť systém na niekoľko minút
      nedostupný. Pred každou aktualizáciou sa robí záloha údajov. Prevádzkovateľ nezodpovedá za škodu spôsobenú
      nesprávne zadanými údajmi alebo zneužitím prihlasovacích údajov, ktoré používateľ neochránil.</p>

    <h2>Osobné údaje</h2>
    <p>Spracúvanie osobných údajov popisuje stránka <a href="legal.php?d=privacy">Ochrana osobných údajov</a>,
      používanie cookies stránka <a href="legal.php?d=cookies">Cookies</a>.</p>

    <h2>Kontakt</h2>
    <p><?= $opName ?>, <?= $opMail ?><?= $opPhone !== '' ? ', tel. ' . $opPhone : '' ?>.</p>
<?php endif; ?>
  </article>
</div>
<?= Legal::banner() ?>
</body>
</html>
