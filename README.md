# WMS – skladový systém

Webová evidencia zásob s terminálom pre ručné čítačky čiarových kódov.
PHP 8.x, MySQL/MariaDB, Bootstrap 5. Bez Composera a bez externých knižníc –
nasadenie je rozbalenie archívu.

> **Kompletná dokumentácia je v príručke:** `docs/prirucka.html` (otvorte
> v prehliadači, tlač klávesmi Ctrl+P) alebo `docs/prirucka.pdf`.
>
> **Pre toho, kto systém spravuje:** `docs/prevadzka.md` – nasadenie,
> migrácie, zálohy a obnova, čo sledovať a čo robiť, keď sa niečo pokazí.
> Tento súbor je len technický rozcestník pre toho, kto systém inštaluje.

### Skener pre Android (RGA WMS Skener)

Zdrojové súbory aplikácie sú v priečinku `android/`. Inštalačný súbor zostaví
GitHub sám (`.github/workflows/android.yml`) pri každej zmene v `android/` alebo
ručne (Actions → Android skener → Run workflow) a zverejní ho ako vydanie
`android-v<číslo>`. Stránka **Sklad → Skenery** ponúka odkaz na stiahnutie
a aplikácie v zariadeniach sa podľa `scan/app.php` aktualizujú samy.

Na zverejnenie treba v repozitári (Settings → Secrets and variables → Actions)
dve tajomstvá: `ANDROID_KEYSTORE_BASE64` a `ANDROID_KEYSTORE_PASSWORD`. Všetky
verzie musia byť podpísané tým istým kľúčom – inak sa aktualizácia nenainštaluje.
Kľúč si uložte bezpečne mimo repozitára.

- **Sklad → Skenery** – koľko zariadení smie mať sklad, zoznam zaregistrovaných
  zariadení, premenovanie, blokovanie, odstránenie (uvoľní miesto).
- **Používatelia → tlačidlo s čiarovým kódom** – čo smie používateľ v skeneri:
  Príjem, Výdaj, Zmena umiestnenia, Kontrola, Inventúra (rola platí stále).
- Dlaždica Inventúra sa v skeneri ukáže, len keď na sklade beží inventúra.
- Aplikácia je natívna (vlastné obrazovky, nie web): prihlásenie, menu dlaždíc,
  Príjem, Výdaj, Zmena umiestnenia, Kontrola, Inventúra. S serverom komunikuje
  cez `scan/api.php` (prihlásenie tokenom – v profile ako prihlásené zariadenie).
- Čítačky v režime klávesnice fungujú hneď; čítačky so systémovými správami
  (Zebra DataWedge, Honeywell, Urovo, Newland, Sunmi…) aplikácia počúva sama,
  ďalšie sa dajú doplniť v Nastaveniach aplikácie.

### Automatická aktualizácia z GitHubu

Správca systému (superadmin) má v menu používateľa a v strome *Správa systému*
položku **Aktualizácia systému**. Stránka ukáže nainštalovanú verziu, čo je nové
v repozitári `richardgogola12/wms-hu-` (vetva `main`) a tlačidlo
**Nainštalovať**. Aktualizácia:

1. stiahne presne tú verziu, ktorú správca videl,
2. zálohuje súbory (`storage/backups/subory_….zip`) a databázu (`databaza_….sql.gz`),
3. na čas inštalácie zapne údržbu – ostatní vidia „prebieha aktualizácia",
4. prepíše súbory, odstráni tie, ktoré v novej verzii nie sú,
5. spustí `install/wms.sql` (len dopĺňa, nič nemaže),
6. údržbu vypne.

`config.php` a `storage/` nikdy neprepíše. Keď zlyhá zápis súborov, vráti
pôvodné zo zálohy. Hosting potrebuje rozšírenie PHP `zip` a možnosť sťahovať
z internetu (curl). Repozitár a vetvu možno zmeniť v `config.php`, sekcia `update`.

**Do repozitára nikdy nepatrí `config.php`** – obsahuje heslá (je v `.gitignore`).
Novú verziu vydáte tak, že zvýšite číslo v súbore `VERSION` a nahráte zmeny na GitHub.

---

## Rýchla inštalácia

```bash
# 1. databáza
mysql -u root -p -e "CREATE DATABASE wms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p wms < install/schema.sql

# 2. nastavenia
cp config.sample.php config.php
#    v config.php doplňte prístup k databáze (sekcia 'db') a e-mail (sekcia 'smtp')

# 3. voliteľné demo dáta – vytvorí účet admin / admin123
php install/demo_data.php

# 4. práva na priečinok pre zálohy a importy
chmod -R 770 storage/
```

Koreňom webu (DocumentRoot) musí byť priečinok `public/`. Ostatné priečinky
nesmú byť dostupné z internetu – obsahujú zdrojový kód a heslá.

**Rozšírená evidencia** (meny, merné jednotky, cenové úrovne, odberateľské
objednávky, FIFO, súvisiace náklady, prílohy, palety, vlny, export do
účtovníctva) sa zapína migráciou 011:

```bash
mysql -u root -p wms < install/migrate_011_erp.sql
mysql -u root -p wms < install/migrate_012_context.sql
```

Migrácia nič nemaže ani neprepisuje – iba pridáva – a dá sa spustiť
opakovane: každý stĺpec si najprv overí, či už nie je. Keď databáza
po migrácii napriek tomu nesedí, `php tools/fix_schema.php` ukáže
rozdiel oproti `schema.sql` a s `--apply` ho dorovná. Nové obrazovky sa
objavia až potom, čo správca pridelí príslušné práva v *Role a práva*.

**Aktualizácia staršej inštalácie:** najprv `php tools/backup.php`, potom
`php tools/check_db.php` vypíše chýbajúce migrácie a príkazy na ich spustenie.
Keď migrácia chýba, aplikácia to sama rozpozná a namiesto chyby zobrazí, čo treba spustiť.

---

## Štruktúra

```
wms/
├── config.php          nastavenia: databáza, aplikácia, SMTP, obnova hesla
├── install/            schema.sql + migrácie 001–010 + demo dáta
├── src/                jadro aplikácie (mimo web root)
│   ├── bootstrap.php   inicializácia, session, časový limit
│   ├── db.php          PDO vrstva (DB::all/one/val/insert/update/begin…)
│   ├── auth.php        prihlásenie, práva, spoločnosti, obmedzenie na sklady
│   ├── stock.php       skladové jadro – pohyby, oceňovanie, rezervácie, presuny
│   ├── inventory.php   inventúra vrátane slepej
│   ├── orders.php      objednávky u dodávateľa, cenníky, návrh z podlimitných zásob
│   ├── salesorders.php odberateľské objednávky, rezervácie, výdajka z objednávky
│   ├── waves.php       vlnové vychystávanie – jedna obchôdzka pre viac výdajok
│   ├── money.php       meny a kurzy · units.php prepočet merných jednotiek
│   ├── pricing.php     cenové úrovne, množstevné zľavy, akcie
│   ├── landedcosts.php doprava, clo a balné rozpustené do ceny tovaru
│   ├── capacity.php    limity lokácií · notes.php prílohy a komentáre
│   ├── accounting.php  export do účtovníctva (ISDOC, XML, CSV)
│   ├── gridquery.php   filtrovanie, triedenie a stránkovanie na serveri
│   ├── context.php     pracovný sklad · settings.php nastavenia používateľa
│   ├── mailer.php      SMTP klient (STARTTLS/SSL, bez knižníc)
│   ├── passwordreset.php  obnova zabudnutého hesla
│   ├── integrity.php   kontrola konzistencie dát
│   ├── schema_check.php   rozpozná chýbajúce migrácie
│   ├── spreadsheet.php    čítač .xlsx / .csv
│   ├── importer.php · export.php · barcode.php · locrange.php · helpers.php · audit.php
├── pages/              45 stránok aplikácie
│   └── scan/           obrazovky terminálu
├── views/              spoločné časti vzhľadu
├── public/             DOCUMENT ROOT
│   ├── index.php       router s kontrolou práv
│   ├── login.php · register.php · forgot.php · reset.php
│   └── scan/           terminál (vlastný router, PWA, service worker)
├── storage/            zálohy, archívy, importy – jediný zapisovateľný priečinok
├── tools/              nástroje príkazového riadka (nižšie)
└── docs/               príručka pre obsluhu + prevádzkový postup
```

---

## Nástroje príkazového riadka

| Príkaz | Čo robí |
|---|---|
| `php tools/check_db.php` | overí pripojenie a vypíše chýbajúce migrácie |
| `php tools/fix_schema.php` | porovná databázu so schémou; `--apply` doplní chýbajúce stĺpce |
| `php tools/backup.php` | záloha databázy do `storage/backups/` |
| `php tools/check_integrity.php` | kontrola konzistencie zásob a pohybov |
| `php tools/archive_audit.php` | archivácia starého auditu (overí zápis pred mazaním) |
| `php tools/notify_lowstock.php` | e-mail o podlimitných zásobách |
| `php tools/test_mail.php` | skúšobný e-mail cez SMTP, `--debug` vypíše dialóg so serverom |
| `php tools/restore.php --verify` | overí, že záloha je celá a čitateľná (nič nemení) |
| `php tools/restore.php --test` | obnoví zálohu do dočasnej databázy a porovná ju s ostrou |
| `php tools/restore.php --into <db>` | obnoví zálohu do inej databázy; `--force` prepíše ostrú |
| `php tools/notify_errors.php` | e-mail o nových chybách aplikácie |
| `php tools/archive.php --report` | koľko starých pohybov by sa archivovalo; `--run` archivuje |
| `php tools/selftest.php` | testovacia sada nad databázou |
| `php tools/concurrency_test.php` | overí zámky – spustí naraz viac procesov na tú istú zásobu |
| `php tools/smoke_scan.php` | vykreslí každú obrazovku terminálu – bez databázy |
| `php tools/smoke_app.php` | to isté pre kancelársku časť – 59 obrazoviek |
| `python3 tools/icons_to_fontawesome.py` | prevod ikon na Font Awesome |
| `python3 tools/check_schema.py` | kontrola SQL v kóde proti schéme |
| `python3 tools/check_app.py` | kontrola routiek, práv, includov, CSRF, `php -l` |
| `python3 tools/build_docs.py` | zostaví `docs/prirucka.html` a `.pdf` z `docs/prirucka.md` |

---

## Nastavenia (config.php)

Okrem databázy sa nastavuje najmä odosielanie pošty – používa sa na obnovu
hesla, odosielanie objednávok a upozornenia na podlimitné zásoby:

```php
'smtp' => [
    'host'       => 'mail.example.sk',
    'port'       => 587,
    'encryption' => 'STARTTLS',   // STARTTLS (587) alebo SSL (465)
    'username'   => 'postmaster@example.sk',
    'password'   => '…',
    'from_email' => 'postmaster@example.sk',
    'from_name'  => 'WMS',
    'timeout'    => 15,
    'verify_peer'=> true,
],
'reset' => ['enabled' => true, 'ttl_minutes' => 60, 'max_per_hour' => 5],
```

Podrobnosti ku všetkým voľbám sú v príručke, kapitola 17.

---

## Dokumentácia

Príručka je priamo v aplikácii – v ľavom menu **Príručka**. Má obsah nabok,
vyhľadávanie v kapitolách, tlač klávesmi Ctrl+P a stiahnutie PDF.

| Súbor | Obsah |
|---|---|
| `docs/prirucka.md` | zdrojový text príručky – tu sa edituje |
| `docs/prirucka-web.html` | stránka *Príručka* v aplikácii (vkladá `pages/prirucka.php`) |
| `docs/prirucka.html` | samostatná príručka na čítanie aj tlač (A4, Ctrl+P) |
| `docs/prirucka.pdf` | hotové PDF s obsahom a číslovaním strán |
| `docs/prevadzka.md` | prevádzkový postup: nasadenie, zálohy, obnova, čo robiť pri chybe |
| `docs/poznamky-k-vyvoju.md` | pôvodné vývojové poznámky, ponechané ako archív |

Po úprave `docs/prirucka.md` spustite `python3 tools/build_docs.py` – prepíše
všetky tri výstupy naraz.

Po prvom prihlásení je v aplikácii aj *Sprievodca systémom* – prevedie
nového používateľa nastavením krok po kroku.
