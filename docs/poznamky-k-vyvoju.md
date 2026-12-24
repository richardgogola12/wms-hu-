### Zadávanie bez prekážok
Skenovacie pole má `inputmode="none"`, takže na Androide **nevyskočí
systémová klávesnica** – pole je zaostrené pre pripojenú čítačku a obrazovku
nič nezakryje. Pole pre množstvo je bežné číselné, takže sa dá ťuknúť
a prepísať; žiadna vlastná klávesnica v obrazovke nie je.

### Postupnosť pri vybavovaní
```
Hlavné menu
  └ Príjem / Výdaj / Prevod       tabuľka dokladov
      └ Výber                      → rovno SKENOVANIE
          └ Funkcie                → menu dokladu
              ├ Informácie hlavičky
              ├ Položky dokladu · Naskenované · Nenaskenované
              ├ Opraviť množstvo · Zrušiť sken položky
              ├ Korekcia umiestnenia · Zrušiť všetky skeny
              └ Generuj · Odložiť doklad
```
Doklad sa otvára **priamo na skenovacej obrazovke** – skladník nemusí po
každom doklade preklikávať menu. Všetko ostatné je pod tlačidlom **Funkcie**.

# HELIOS WMS – skladový systém

Kompletný skladový a WMS systém v štýle **Helios iNuvio**.
PHP 8.1+ · MySQL 8 / MariaDB 10.5+ · Bootstrap 5 · bez závislostí (žiadny Composer).

---

## 1. Inštalácia

### Požiadavky
- PHP 8.1 alebo novší, rozšírenia: `pdo_mysql`, `mbstring`
- MySQL 8.0 / MariaDB 10.5+
- webserver (Apache, Nginx) alebo vstavaný PHP server

### Postup

```bash
# 1. vytvorenie databázy a štruktúry
mysql -u root -p < install/schema.sql

# 2a. aktualizácia existujúcej inštalácie (nová inštalácia to nepotrebuje)
mysql -u root -p wms_helios < install/migrate_001_picking.sql
mysql -u root -p wms_helios < install/migrate_002_target_location.sql
mysql -u root -p wms_helios < install/migrate_003_operations.sql
mysql -u root -p wms_helios < install/migrate_004_offline.sql
mysql -u root -p wms_helios < install/migrate_005_orders.sql
mysql -u root -p wms_helios < install/migrate_006_purchasing.sql
mysql -u root -p wms_helios < install/migrate_007_warehouse_access.sql
mysql -u root -p wms_helios < install/migrate_008_operations2.sql
mysql -u root -p wms_helios < install/migrate_009_relocation.sql

# 2. úprava prístupových údajov
nano config.php          # sekcia 'db'

# 3. (voliteľné) demo dáta – 3000 kariet, doklady, pohyby
php install/demo_data.php

# 4. spustenie
php -S localhost:8000 -t public
```

Otvorte `http://localhost:8000/` a prihláste sa.
Po demo dátach: **admin / admin123**. Bez nich použite `register.php`
a vytvorte si vlastnú spoločnosť.

> **DÔLEŽITÉ:** dokumentový koreň webservera musí smerovať do adresára
> `public/`. Adresáre `src/`, `pages/`, `views/`, `install/` a súbor
> `config.php` nesmú byť prístupné z internetu.

### Apache – vhost

```apache
<VirtualHost *:80>
    DocumentRoot /cesta/k/wms/public
    <Directory /cesta/k/wms/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

### Produkčné nastavenie
V `config.php`:
```php
'debug'          => false,   // vypnúť výpis chýb
'allow_register' => false,   // vypnúť verejnú registráciu
```

---

## 2. Štruktúra projektu

```
wms/
├── config.php              nastavenia DB a aplikácie
├── install/
│   ├── schema.sql          20 tabuliek + číselníky + práva + roly
│   ├── migrate_001_picking.sql          aktualizácia staršej inštalácie
│   ├── migrate_002_target_location.sql  cieľové lokácie prevodiek
│   └── demo_data.php       generátor testovacích dát
├── src/                    jadro (mimo web root)
│   ├── bootstrap.php       inicializácia, session, timeout
│   ├── db.php              PDO vrstva (DB::all/one/val/insert/update/begin…)
│   ├── helpers.php         formátovanie, CSRF, flash, stránkovanie
│   ├── auth.php            prihlásenie, registrácia, práva, multi-company
│   ├── audit.php           Audit (denník) + Numbering (číselné rady)
│   ├── stock.php           skladový engine – realizácia, storno, multiplikácia
│   ├── inventory.php       inventúrny engine
│   ├── spreadsheet.php     natívny čítač .xlsx / .csv (bez knižníc)
│   ├── importer.php        definície importov, validácia, zápis
│   └── barcode.php         generátor Code 128 do SVG
├── pages/                  22 stránok aplikácie
│   └── scan/               obrazovky terminálu (menu, úlohy, vybavenie, zásoby, sklad)
├── views/                  header / footer / 403
├── public/                 DOCUMENT ROOT
│   ├── index.php           router s kontrolou práv
│   ├── login.php · register.php · logout.php
│   ├── api/product_search.php   AJAX našepkávač tovaru
│   ├── scan/               TERMINÁLOVÝ SKENER
│   │   ├── index.php       router terminálu
│   │   ├── _boot.php       stav terminálu (sklad, doklady, hľadanie kódu)
│   │   ├── login.php · logout.php
│   │   └── assets/         scan.css, scan.js
│   └── assets/             helios.css, app.js
└── tools/
    ├── check_schema.py     kontrola schéma ↔ SQL v kóde
    └── check_app.py        kontrola routiek, práv, includov
```

---

## 3. Funkcie

### Doklady
| Typ | Kód | Pohyb |
|---|---|---|
| Príjemka | PR | príjem na sklad |
| Výdajka | VY | výdaj zo skladu |
| Prevodka | PP | výdaj zo zdroja + príjem do cieľa |
| Inventúrny prebytok | IP | príjem (z inventúry) |
| Inventúrne manko | IM | výdaj (z inventúry) |

**Stavy dokladu:** Rozpracovaný → Potvrdený → Realizovaný, plus Stornovaný.
Editovať možno len rozpracovaný doklad. Storno realizovaného dokladu vytvorí
protipohyby – pôvodné pohyby zostávajú v histórii (auditná stopa).

**Multiplikácia** – z jedného dokladu vytvorí 1–50 kópií, voliteľne so zmenou
typu (napr. z príjemky urobí výdajku), skladu, dátumu a s prevzatím alebo
vynulovaním cien. Väzba sa eviduje cez `source_document_id`.

**Číslovanie** – atomické cez `SELECT … FOR UPDATE` na tabuľke `document_series`,
formát `PREFIX + ROK - poradie`, napr. `PR2026-00001`. Systém navyše kontroluje
kolízie čísel.

### Sklad
- viac skladov a lokácií (regál / polica / pozícia), sledovanie šarží a exspirácie
- ocenenie **váženým priemerom** (`stock_items.avg_price`), prepočet pri každom príjme
- kontrola zápornej zásoby pri výdaji – doklad sa nerealizuje
- kompletná história pohybov so stavom pred/po každom pohybe

### Inventúra
Generovanie položiek zo stavu skladu → zápis napočítaných množstiev →
uzavretie, ktoré automaticky vytvorí a zrealizuje doklady IP/IM.

### Práva
34 oprávnení v 7 moduloch, 4 systémové roly (Administrátor, Vedúci skladu,
Skladník, Čitateľ) + možnosť vytvoriť vlastné roly s ľubovoľnou kombináciou práv.
Práva sa priraďujú **per spoločnosť** – jeden používateľ môže mať v každej
spoločnosti inú rolu a medzi spoločnosťami prepínať.

### Prehľady
Ocenenie zásob · Podlimitné zásoby s návrhom objednávky · Obrátkovosť ·
ABC analýza · Obrat podľa partnerov · Mesačná štatistika · Ležiaky bez pohybu.

---

## 3b. Terminálový skener

Dotykové rozhranie pre ručné čítačky a mobily: **`/scan/`**.

> **Terminál doklady nevytvára.** Príjemky, výdajky a prevodky pripravuje
> kancelária v plnej verzii na PC. Skladník v hale ich len **fyzicky vybaví** –
> naskenuje tovar proti pripravenému dokladu a ukončí ho. Tým sa udrží
> disciplína v číslovaní, partneroch aj cenách.

### Priebeh práce
```
kancelária (PC)                     sklad (terminál)
─────────────────                   ────────────────
vytvorí doklad  ─────────────────►  doklad sa objaví v ÚLOHÁCH
vytlačí ho (s čiarovým kódom)  ──►  skladník naskenuje číslo dokladu
                                    → skenuje tovar proti položkám
                                    → UKONČIŤ = realizácia na sklad
```

### Vzhľad a tok obrazoviek
Terminál kopíruje rozhranie priemyselných klientov k ERP systémom:

- biele pozadie, **sivé zaoblené tlačidlá** s čiernym textom; vedľajšie
  akcie biele s tenkým rámom, nedostupné svetlosivé
- **zelená hlavička tabuliek**, vybraný riadok **oranžový**
- názov obrazovky tučne v strede, pod ním *Doklad č. … · Org.: …*
- spodné lišty s pomenovanými tlačidlami (*Nový · Všetky doklady · Výber*,
  *Funkcie · sklad · Späť*, *OK · OK Foto · Späť*) **držia dolný okraj
  obrazovky** aj pri dlhom zozname – na *Späť* či *Výber* sa vždy dosiahne
  bez skrolovania
- päta s menom prihláseného a názvom skladu

### Hlavné menu
Obsahuje výhradne moduly pre prácu v hale, očíslované tak, aby sa dali
spustiť číslom na klávesnici čítačky:

```
1-Príjem..      2-Výdaj..
3-Zmena umiestnenia..   4-Prevod..
5-Kontrola..
6-Zmena skladu  7-Odhlásenie
```

### Automat
Pri skenovacom poli je prepínač **Automat**, ktorý je **predvolene vypnutý** –
terminál sa po každom skene opýta na množstvo. Zapnutý znamená, že sken rovno
odpíše celé zostávajúce množstvo a vráti sa ku skenovaniu.

### Po vybavení položky ide terminál ďalej
Keď sa riadok naplní do plánovaného množstva, terminál sa automaticky posunie
na **nasledujúcu nevybavenú položku** – skladník nemusí hľadať, čo ho čaká.
Po poslednej sa vráti na začiatok dokladu; ak je vybavené všetko, zostane na
mieste a doklad sa dá ukončiť tlačidlom *Generuj*.

### Príjem musí ísť na skutočný regál
Naskladnenie **bez umiestnenia** alebo na zástupný kód `-` systém nepovolí –
takú zásobu by v hale nikto nenašiel. Pri príjme sa tieto možnosti ani
neponúkajú vo výbere lokácie. Pri výdaji a prevode obmedzenie neplatí.

### Výber dokladu
Po vstupe do príjmu či výdeja sa zobrazia doklady, ktoré má prihlásený
skladník **práve rozpracované** – teda tie, na ktoré sám skenoval alebo
ich má otvorené.

| Tlačidlo | Čo ukáže |
|---|---|
| **Nový** | doklady, ktoré ešte **nikto neotvoril** a nikto na ne neskenoval |
| **Všetky rozprac.** | doklady rozpracované **kýmkoľvek**; opätovným stlačením (*Moje doklady*) sa vrátite k svojim |
| **Výber** | otvorí označený doklad (rovnako ako dvojité ťuknutie) |
| **Zrušiť** | vymaže všetky skeny na označenom doklade |

*Zrušiť* pritom vráti rozdelené riadky späť do pôvodných, takže doklad je
presne v stave, v akom prišiel z kancelárie.

### Skenovanie a oprava
Po naskenovaní sa hore ukáže detail poslednej položky – umiestnenie, kód,
názov, množstvo a pozícia `(1/75)`. Pod ním sú štyri tlačidlá:

| | |
|---|---|
| `<-` `->` | listovanie **všetkými položkami dokladu**; po otvorení sa terminál postaví na prvú nevybavenú |
| `+` | pripočíta, ako keby sa položka naskenovala znova |
| `…` | výber lokácie pre túto položku |

Tlačidlo **Funkcie** ponúka *Opraviť množstvo*, *Zrušiť sken položky*,
*Položky dokladu* a *Zrušiť všetky skeny*.

### Generovanie dokladu
Cesta: *skenovanie → **Funkcie** → **Generuj***.

Terminál najprv porovná naskenované množstvá s dokladom:

- **všetko sedí** → *Ukončiť a zaskladniť*
- **niečo nesedí** → vypíše rozdiely (+/− pri každej položke) a ponúkne
  *Prevziať skutočné a ukončiť*; doklad sa upraví na naskenované množstvá
  a riadky bez naskenovania sa odstránia

Kto má právo realizovať, tomu sa doklad rovno zaúčtuje do zásob. Kto ho nemá,
odovzdá doklad vedúcemu na realizáciu. Po ukončení sa terminál vráti na zoznam
dokladov.

### Kontrola
Submenu s dvoma možnosťami:

- **Kontrola položky** – čaká na sken tovaru; tlačidlo `…` ponúkne zoznam,
  v ktorom je **len tovar so zásobou aspoň 1 ks** na aktívnom sklade
- **Kontrola lokácie** – čaká na sken regálu; zoznam ponúka **len lokácie,
  na ktorých nejaký tovar naozaj leží**

### Zmena umiestnenia
```
čaká sa na sken
 ├ naskenovaný TOVAR   → okno s informáciami o tovare
 │                        · Umiestnenie – odkiaľ (len regály, kde tovar je)
 │                        · Umiestnenie – kam
 │                        · Množstvo (predvyplnené voľným množstvom)
 │                        OK vľavo dole, Späť vpravo
 └ naskenovaná LOKÁCIA → výpis obsahu ako grid
                          · ťuknutím sa presúva **konkrétna položka**
                          · alebo sa presunie celý obsah naraz
```

### Výber umiestnenia
Tlačidlo `…` pri poli otvorí grid regálov. Predvolene sa ponúkajú len tie,
kde tovar naozaj je; tlačidlom **Všetky regály** sa zobrazia všetky vrátane prázdnych.

### Výber v tabuľke
Všade, kde sa niečo vyberá – doklady, sklady, lokácie, objednávky, regály
v inventúre, riadky dokladu – je **rovnaká výberová tabuľka**:

- **jedno ťuknutie** riadok označí (oranžovo)
- **dvojité ťuknutie** ho potvrdí a otvorí
- zelené tlačidlo **Výber** dole potvrdí označený riadok

Dvojité ťuknutie sa vyhodnocuje ručne (dve ťuknutia na ten istý riadok
do 400 ms), pretože dotykové prehliadače posielajú `dblclick` nespoľahlivo.

### Bez vyskakovania klávesnice
Skenovacie pole má `inputmode="none"`, takže na Androide **nevyskočí
systémová klávesnica** – pole je zaostrené pre pripojenú čítačku, ale
obrazovku nič nezakryje. Keď treba písať ručne, klávesnicu vyvoláte
tlačidlom **⌨** vedľa poľa. Pri množstve je rovnako potlačená, lebo
terminál má vlastnú numerickú klávesnicu.

### Postupnosť pri vybavovaní
```
Hlavné menu
  └ Príjem / Výdaj / Prevod        tabuľka dokladov, riadok sa vyberie ťuknutím
      └ Výber                       → menu dokladu
          ├ Informácie hlavičky     všetky údaje dokladu
          ├ Položky dokladu         všetky / naskenované / nenaskenované
          ├ Skenovať tovar          čiarový kód → množstvo → späť na skenovanie
          └ Generuj                 kontrola rozdielov → realizácia
```
Skenovanie je **samostatná obrazovka**, nie zmes všetkého naraz. Po zápise
množstva sa skladník vracia rovno k skenovaniu, takže sériu položiek vybaví
bez preklikávania. Menu dokladu ostáva miestom, kam sa vráti, keď potrebuje
prehľad alebo doklad ukončiť.

### Vybavovanie dokladu
- doklad sa otvorí zo zoznamu **alebo naskenovaním jeho čísla** z vytlačenej
  zostavy (v hlavičke tlače je čiarový kód Code 128)
- po naskenovaní tovaru systém nájde príslušný riadok dokladu a ponúkne
  množstvo – **predvyplnené plánovaným množstvom**, dá sa upraviť
- ak je tovar na doklade viackrát (rôzne lokácie alebo šarže), terminál
  sa opýta, ktorý riadok sa vybavuje
- **tovar, ktorý na doklade nie je, terminál nepridá** – oznámi to a odkáže
  na kanceláriu; tak sa doklady nezanášajú neplánovanými položkami
- priebeh sa priebežne ukladá (stĺpec `document_items.picked_quantity`),
  úlohu možno kedykoľvek **odložiť** a neskôr v nej pokračovať
- pri výdaji a prevode sa stráži skutočná zásoba na sklade

### Ukončenie
Pred realizáciou terminál zobrazí **prehľad rozdielov** oproti dokladu
(naskenované vs. plánované). Skladník potvrdí prevzatie skutočných množstiev –
doklad sa upraví na to, čo naozaj prešlo cez ruky, riadky bez naskenovania sa
odstránia a doklad sa zrealizuje na sklad. Ak skladník nemá právo
`doc.*.post`, doklad sa označí ako **Potvrdený** a realizáciu dokončí vedúci.

### Rýchly režim (predvolene zapnutý)
Sken položky **rovno odpíše celé zostávajúce množstvo** a vráti sa na
skenovanie. Jeden sken = jedna vybavená položka, žiadne ťuknutie navyše.
Doklad s desiatimi položkami tak znamená desať úkonov namiesto tridsiatich.

Rýchly režim sa **sám vypne**, keď hrozí omyl:
- tovar je na doklade viackrát (rôzne lokácie alebo šarže) → skener sa opýta, ktorý riadok
- pri výdaji či prevode nie je na sklade dosť kusov → otvorí sa zadanie skutočného množstva
- opakovaný sken hotovej položky nič nepripočíta, len to oznámi

Kto chce potvrdzovať každé množstvo ručne, vypne ho vo *Viac možností*.

### Krok späť
Po každom zápise sa na hlavnej obrazovke objaví riadok
*Naposledy: TOV000123 · 50* s tlačidlom **Vrátiť**. Omyl sa tak opraví
jedným ťuknutím bez hľadania v zozname položiek.

### Pokročilé možnosti sú skryté
Obrazovka množstva ukazuje len číslo, plus/mínus a POTVRDIŤ. Zmena lokácie,
rozdelenie na viac regálov, návrh šarží FEFO a stav na sklade sú pod
rozbaľovacím **Viac možností** – rozbalí sa samo len vtedy, keď je čo ukázať
(napr. tovar už je čiastočne rozmiestnený).

### Výpadok signálu v hale
Hluché miesta v sklade sú bežné a skladník o nich vopred nevie. Terminál je
na to pripravený tromi vrstvami:

**1. Fronta skenov.** Keď zariadenie stratí spojenie, sken sa neodošle
naprázdno – uloží sa priamo v termináli a hore sa objaví oranžový pruh
*Bez signálu – uložené skeny: 3*. Skladník pokračuje v práci ďalej.
Len čo je signál späť, skeny sa samy odošlú v pôvodnom poradí a obrazovka
sa obnoví. Ak server neodpovedá, fronta sa **nezmaže** a skúsi to znova –
práca sa nestratí ani pri páde servera.

**2. Ochrana proti dvojitému započítaniu.** Každý sken nesie jednorazový
token. Ak sa tá istá požiadavka pošle znova (opakovaný pokus, obnovenie
stránky, replay z fronty), server podľa tokenu rozpozná, že už bola
spracovaná, a **nezapočíta ju druhýkrát**. Bez toho by pri slabom signále
vznikali fantómové kusy na sklade – to je najzákernejšia chyba, lebo sa
prejaví až pri inventúre.

**3. Kontrola príslušnosti.** Sken z fronty nesie aj číslo dokladu.
Ak sa medzitým prešlo na iný doklad, oneskorený sken sa nezapočíta
a terminál to oznámi, namiesto aby ticho pripísal kusy inam.

Ukazovateľ spojenia je hore pod hlavičkou: oranžový = bez signálu,
modrý = odosielam uloženú prácu, zelený = spojenie obnovené.

> Testované simuláciou celého cyklu: výpadok → zadržanie skenov →
> obnova signálu → automatické odoslanie → rozpoznanie duplicity →
> zlyhanie servera bez straty fronty.

### Skenovanie kódov
Terminál podporuje tri spôsoby, medzi ktorými sa netreba prepínať:

1. **Pripojená čítačka** (USB/Bluetooth v režime klávesnice) – primárny spôsob.
   Pole je vždy zaostrené, kód sa odošle po `Enter`, ktorý čítačka posiela
   ako suffix. Fokus sa obnovuje aj po ťuknutí inam.
2. **Kamera telefónu** – tlačidlo *Skenovať kamerou* otvorí celoobrazovkový
   skener postavený na knižnici **html5-qrcode**. Číta EAN-13, EAN-8,
   CODE-128, CODE-39, UPC-A, UPC-E, ITF aj QR. Podporuje **prepínanie kamier**
   (automaticky uprednostní zadnú) a **baterku**, ak ju zariadenie ponúka.
   Kde je k dispozícii natívny `BarcodeDetector`, použije sa – čítanie je
   potom výrazne rýchlejšie.
3. **Ručné zadanie** kódu alebo EAN.

Video sa zobrazuje v režime `contain` a snímaciu oblasť vykresľuje samotná
knižnica – to, čo skladník vidí v rámiku, je presne to, čo sa sníma.
Po načítaní kódu terminál pípne, zavibruje, zavrie kameru a rovno pokračuje.
Ďalší sken počas odosielania sa ignoruje, takže sa nemôže stať, že
sa jeden kód započíta dvakrát.

> Kamera je z bezpečnostných dôvodov prehliadačov dostupná len cez **HTTPS**
> (alebo na `localhost`). Pri pripojenej čítačke to nevadí.
> Knižnica sa načítava z CDN – ak je terminál offline, kamera sa slušne
> odmietne a čítačka aj ručné zadanie fungujú ďalej.

### Lokácie – skenovanie aj výber
Terminál má samostatnú položku **LOKÁCIE**: naskenujte regálovú etiketu
(alebo lokáciu vyberte zo zoznamu s vyhľadávaním) a uvidíte, čo na nej leží.

Lokácie sú zapojené aj do vybavovania dokladu:
- **naskenovanie etikety regálu** počas vybavovania nastaví *pracovnú lokáciu* –
  zoznam sa zúži na položky, ktoré sa berú práve odtiaľto; štítok sa dá jedným
  ťuknutím zrušiť. Ak na lokácii z dokladu nič nezostáva, terminál to povie
  a zoznam nechá celý.
- na obrazovke množstva je **lokácia ťuknuteľná** – dá sa naskenovať alebo
  vybrať zo zoznamu, ktorý je zoradený tak, že lokácie so skutočnou zásobou
  daného tovaru sú hore. Zmena sa uloží do riadku dokladu, takže je zapísané,
  odkiaľ sa tovar bral alebo kam sa uložil.

**Etikety pre regály** vytlačíte v plnej verzii: *Číselníky → Lokácie →
Tlač etikiet pre skener*. Zostava vygeneruje etikety s kódom lokácie
a čiarovým kódom Code 128 v troch veľkostiach (1, 2 alebo 3 v rade),
voliteľne len pre jednu zónu.

### Rozdelenie položky na viac lokácií
Jedna položka dokladu sa dá uložiť (alebo vybrať) po častiach z viacerých
regálov. Na obrazovke množstva sú dve tlačidlá:

| Tlačidlo | Význam |
|---|---|
| **POTVRDIŤ** | zadané množstvo je celé z tejto lokácie – položka je hotová |
| **ULOŽIŤ SEM A POKRAČOVAŤ INDE** | uloží zadanú časť na zvolenú lokáciu a vráti vás späť so zvyškom |

Príklad – príjemka 100 ks:
```
100 ks  →  60 ks na A-01-01   (Uložiť sem a pokračovať inde)
        →  30 ks na B-02-03   (Uložiť sem a pokračovať inde)
        →  10 ks na C-05-01   (Potvrdiť)
```
Z jedného riadku dokladu vzniknú tri riadky, každý s vlastnou lokáciou
a množstvom. **Súčet plánovaných množstiev zostáva 100** – nič sa nestratí
ani nepribudne. Na obrazovke množstva vidíte priebežne, koľko a kam už bolo
uložené.

Rozdelené riadky sú označené značkou ⤇ v termináli aj v detaile dokladu
v plnej verzii a v poznámke riadku je *Rozdelené v termináli*.
Ak sa picker pomýli, vynulovaním rozdeleného riadku sa množstvo **vráti späť
do pôvodného riadku**, takže doklad zostane úplný.

### Skenovať alebo vybrať – vždy oboje
Každé zadanie má v termináli dve rovnocenné cesty a nikde sa netreba prepínať:

| Čo zadávate | Naskenovaním | Výberom |
|---|---|---|
| Doklad | čiarový kód z tlače | zoznam úloh s filtrom podľa typu |
| Tovar | EAN alebo kód | ťuknutie na položku v zozname dokladu |
| Lokácia | etiketa regálu | zoznam s vyhľadávaním |
| Sklad | — | zoznam s počtom čakajúcich dokladov |

Pod skenovacím poľom je vždy tlačidlo **VYBRAŤ ZO ZOZNAMU**, takže keď
čítačka nefunguje alebo je kód poškodený, práca pokračuje bez zdržania.

### Prehľadnosť rozhrania
- **jeden hlavný úkon na obrazovku**, ostatné akcie sú vedľajšie
- menu má len tri položky: *Úlohy*, *Zásoby*, *Sklad*
- základné písmo 17 px, tlačidlá min. 58 px, veľké číselné údaje
- stav vybavenia dokladu ako farebný pruh (oranžová → zelená)
- v zoznamoch sa dá ťuknúť na položku a zadať množstvo ručne bez skenovania

Priebeh vybavovania vidí kancelária aj v plnej verzii – detail dokladu
zobrazí stĺpec *Naskenované* a informačný pruh o rozpracovanosti.

---

## 3c. Import z Excelu

**Číselníky → Import z Excelu** (`?p=import`), prípadne tlačidlo priamo
v module Tovar, Partneri, v editore dokladu a v inventúrnom zápise.

Čítač `.xlsx` je napísaný natívne nad `ZipArchive` + `XMLReader` — **žiadny
Composer ani PhpSpreadsheet**. Zvláda zdieľané reťazce, inline texty,
viac hárkov a rozpozná dátumové bunky podľa formátu. `.csv` sa načíta
s automatickou detekciou oddeľovača (`;` `,` tab) a kódovania (UTF-8 / Windows-1250).

### Čo sa dá importovať
| Typ | Použitie |
|---|---|
| **Skladové karty** | prvotné naplnenie číselníka, hromadná aktualizácia cien podľa kódu |
| **Partneri** | dodávatelia a odberatelia z účtovného systému |
| **Počiatočné stavy zásob** | vytvorí príjemku so všetkými množstvami a voliteľne ju hneď zrealizuje |
| **Položky do dokladu** | objednávka či dodací list od dodávateľa priamo do rozpracovaného dokladu |
| **Napočítané množstvá** | zápis fyzickej inventúry z terminálu alebo tabuľky |

### Priebeh
1. **Výber typu + nahranie** — pri každom type je odkaz na stiahnutie vzorovej
   CSV šablóny so správnymi hlavičkami a ukážkovým riadkom.
2. **Priradenie stĺpcov** — hlavičky sa priradia automaticky (tolerantne
   k diakritike, veľkosti písmen aj synonymám: `kod`/`code`/`katalógové číslo`).
   Priradenie sa dá ručne prepísať, dá sa zvoliť hárok a riadok hlavičky.
   Nechýba náhľad prvých riadkov s označením hlavičkového riadka.
3. **Kontrola a zápis** — pred zápisom sa všetko zvaliduje: existencia tovaru,
   merných jednotiek, kategórií a lokácií, duplicitné kódy v súbore, kladné
   množstvá. Zobrazí sa počet nových / aktualizovaných / preskočených riadkov
   a **zoznam chýb s číslami riadkov**. Zápis prebehne v transakcii — buď
   celý, alebo nič. Chybné riadky sa dajú vedome preskočiť.

### Poznámky
- pri kartách a partneroch je kľúčom **kód**; voliteľne sa existujúce
  aktualizujú alebo preskočia
- chýbajúce kategórie sa vedia založiť automaticky
- merná jednotka sa páruje podľa kódu (`ks`, `kg`, `bal`…); neznáma MJ je chyba,
  nie tiché nahradenie
- nahrané súbory idú do `storage/imports/` (mimo web rootu) a po dokončení
  alebo zrušení importu sa mažú
- pri veľkých súboroch skontrolujte `upload_max_filesize`, `post_max_size`
  a `max_execution_time` v `php.ini`

---

## 3d. Tlač dokladov

Tlačová zostava (`?p=document_print&id=…`) je navrhnutá na A4 s presnými
milimetrovými rozmermi:

- **farebné odlíšenie podľa typu** – príjemka zelená, výdajka červená,
  prevodka modrá; farba sa premieta do hlavičky, tabuľky aj súčtového bloku
- **čiarový kód Code 128** s číslom dokladu v hlavičke – terminál ním doklad
  priamo otvorí (generovaný natívne do SVG, teda ostrý pri akomkoľvek DPI)
- adresné bloky partnera a skladu, pri prevodke aj cieľový sklad
- pás kľúčových údajov (dátum, externé číslo, referencia, počet položiek)
- položky s doplnkovým riadkom (EAN, šarža, expirácia, výrobné číslo, poznámka)
- **rekapitulácia DPH po sadzbách** a zvýraznený súčet s DPH
- tri podpisové polia prispôsobené typu dokladu
- pečiatka **STORNO** cez stornované doklady
- tlačidlo *Originál + kópia* vytlačí dva očíslované listy

Technicky: `@page A4`, zákaz zalomenia vnútri riadkov (`page-break-inside:avoid`),
opakovanie hlavičky tabuľky na ďalších stranách (`display:table-header-group`)
a vynútená tlač farieb (`print-color-adjust:exact`).


---

## 3e. Jeden tovar na viacerých lokáciách

Systém vedie zásoby na úrovni **sklad → lokácia → šarža**, takže tá istá
položka môže byť na jednom doklade viackrát s rôznymi množstvami
a rôznymi lokáciami.

| Kde | Ako to spravíte |
|---|---|
| **Plná verzia – nový riadok** | tovar pridáte znova s inou lokáciou |
| **Plná verzia – rozdelenie** | tlačidlo ⤇ pri riadku oddelí časť množstva do nového riadku s vlastnou lokáciou |
| **Terminál** | *Uložiť sem a pokračovať inde* rozdelí položku počas skenovania |
| **Import** | každý riadok súboru = jedna lokácia, tovar sa môže opakovať |

Príklad príjemky 100 ks: 60 na `A-01-01`, 30 na `B-02-03`, 10 na `C-05-01`.
Realizácia vytvorí tri samostatné pohyby a stav sa navýši na každej lokácii
zvlášť. Výdaj funguje rovnako – 45 ks sa dá vziať z dvoch rôznych regálov
a systém kontroluje dostupnosť **na konkrétnej lokácii**, nie len na sklade.

### Prevodky: zdrojová aj cieľová lokácia
Riadok prevodky má obidve lokácie, takže jedna položka sa dá presunúť
z viacerých zdrojových regálov na rôzne cieľové:
```
25 ks  A-01-01 → X-01-01
20 ks  B-02-03 → X-02-02
```
(Predtým prichádzal tovar do cieľového skladu vždy „bez lokácie" –
opravené stĺpcom `document_items.target_location_id`, viď migráciu 002.)

---

## 3e2. Delenie na lokácie bez prepínania

Skladník nič neprepína – zadá množstvo a systém si odvodí, čo sa deje:

| Zadané | Lokácia | Čo sa stane |
|---|---|---|
| ≥ zostáva | ľubovoľná | riadok je hotový |
| < zostáva | **iná** než na riadku | časť sa uloží na zvolenú lokáciu ako samostatný riadok a terminál sa vráti so zvyškom |
| < zostáva | **tá istá** | len čiastočný odpis, riadok sa nedelí |

Príjem 100 ks tak vybavíte tromi zadaniami (60 na A-01, 30 na B-02,
10 na C-05) bez jediného prepínača. Súčet plánovaných množstiev zostáva 100.

**Neskoršia úprava:** v *Položkách dokladu* sú všetky riadky vrátane
rozdelených (označené ⤇). Dvojitým ťuknutím sa otvorí obrazovka množstva,
kde sa dá zmeniť počet aj lokácia. Vynulovanie rozdeleného riadku vráti
jeho množstvo späť do pôvodného.

---

## 3f. Hromadné vytvorenie lokácií

*Číselníky → Lokácie → **Hromadné vytvorenie***. Zadáte krajné kódy
a systém vygeneruje všetky kombinácie medzi nimi:

| Od | Po | Výsledok |
|---|---|---|
| `A1.01.01` | `A2.05.05` | 2 × 5 × 5 = **50 lokácií** |
| `A-01-01` | `A-03-04` | 3 × 4 = **12 lokácií** |
| `REG01` | `REG10` | **10 lokácií** |
| `B1-01` | `D2-03` | 6 × 3 = **18 lokácií** |

Pravidlá:
- kódy musia mať **rovnaký počet častí aj rovnaké oddeľovače**
  (`.`, `-`, `/` … podľa toho, čo použijete)
- každá časť môže byť číslo (`01→05`), písmeno (`A→D`) alebo kombinácia (`A1→C3`)
- **doplnenie núl sa zachová** – z `01` vznikne `01, 02 … 10`
- pred zápisom sa zobrazí **náhľad** so zoznamom kódov a rozlíšením, ktoré
  sú nové a ktoré už existujú (tie sa preskočia)
- naraz najviac 2 000 lokácií; zóna, kapacita a názov sa dajú predvyplniť
  pre celú dávku (v názve funguje zástupný text `{kod}`)

Po vygenerovaní si rovno vytlačte etikety – *Tlač etikiet pre skener*.


---

## 3g. Prevádzková bezpečnosť a kontrola

### Rezervácie zásob
Potvrdením výdajky alebo prevodky sa tovar **rezervuje**. Rezervácia sa
uvoľní pri realizácii, storne, vrátení dokladu do rozpracovania aj pri
jeho zmazaní.

Rezervácia **nie je len informatívna** – pri realizácii výdaja sa kontroluje
a doklad sa odmietne, ak by siahol na kusy rezervované iným potvrdeným
dokladom. Hláška povie, koľko je na sklade, koľko z toho je rezervované,
koľko zostáva voľných a ktoré doklady rezervujú:

> Zásoba je rezervovaná: Skrutka M8 – na sklade 100, z toho rezervované 30,
> voľné iba 70 (požadované 100). Rezervuje: VY2026-00042.

Vlastnú rezerváciu si doklad neblokuje – pred realizáciou ju uvoľní, takže
kontrola sa týka výhradne cudzích rezervácií. Terminál pracuje s **dostupným**
množstvom (stav mínus rezervované), takže skladník rezervovaný tovar
nenaskenuje ani omylom; v prehľade zásob vidí voľné aj rezervované zvlášť.

### Uzávierka obdobia
*Správa → Spoločnosti → Uzávierka obdobia*: po nastavení dátumu sa doklady
s dátumom do toho dňa **nedajú zaúčtovať ani stornovať**. Chráni to už
odovzdané mesiace pred spätnými zásahmi.

### Blokovanie účtu
Po 10 neúspešných prihláseniach sa účet zamkne na 15 minút. Prihlasovacia
obrazovka to zrozumiteľne oznámi vrátane času odomknutia; administrátor
môže účet odomknúť hneď v *Správa → Používatelia*.

### Súbeh dvoch skladníkov
Keď terminál otvorí doklad, označí ho ako obsadený. Druhý skladník ho
v zozname vidí s menom kolegu a nemôže ho otvoriť, kým ho vedome
**neprevezme** (naskenované množstvá zostanú zachované). Zámok po 30
minútach nečinnosti prepadne sám. Kancelária vidí v detaile dokladu, kto
ho práve vybavuje.

---

## 3h. Export do Excelu

Tlačidlo **Export do Excelu** je v moduloch Tovar, Stav skladu, História
pohybov, Doklady a vo všetkých siedmich prehľadoch. Exportuje sa vždy to,
čo je práve odfiltrované, bez ohľadu na stránkovanie. Pri dokladoch je
navyše *Export s položkami* – rozpis riadok po riadku.

Súbor je zošit `.xlsx`, ktorý sa skladá priamo v `src/export.php`:
`.xlsx` je len ZIP s niekoľkými XML súbormi a toľko PHP vie samo, takže
nie je potrebná žiadna knižnica. Hlavička je tučná a zamrznutá, nad
stĺpcami je `autoFilter`, šírky stĺpcov sa odhadnú z obsahu a hodnoty idú
do buniek podľa druhu: celé číslo a desatinné číslo ako číslo, dátum a
dátum s časom ako dátum s vlastným formátom, zvyšok ako text. Dlhé
číselné reťazce (EAN, SSCC, IČO) zostávajú textom – inak by z nich Excel
urobil `8,586E+12`. Keď na serveri chýba rozšírenie `zip`, export
nespadne, len sa odošle CSV (`Export::csvRaw()`).

CSV zostáva pre strojové odovzdanie – podklad pre prepravcu. Každý export
sa zapisuje do auditu.

---

## 3i. Etikety, balenia a FEFO

- **Etikety na tovar** – *Tovar → Etikety tovaru*: čiarový kód z EAN
  (alebo z kódu karty), tri veľkosti, filter podľa kategórie.
- **Balenia** – na karte tovaru je pole *Balenie (MJ v balení)*. Ak je
  vyplnené, v termináli pribudne tlačidlo **+1 balenie (12 ks)**, takže
  skladník nemusí počítať kusy.
- **FEFO** – expirácia sa pri príjme zapíše k šarži na skladovej karte.
  Pri výdaji šaržovaného tovaru terminál ukáže **odporúčané šarže zoradené
  podľa expirácie**, aby sa najskôr vydávalo to, čo skôr expiruje.
  Ak expirácia chýba alebo je pri viacerých šaržiach rovnaká, rozhodne
  **najstarší príjem** (FIFO) – nie abecedné poradie čísla šarže.

---

## 3j. Upozornenie na podlimitné zásoby

```bash
php tools/notify_lowstock.php --test    # len vypíše prehľad
php tools/notify_lowstock.php           # odošle e-mailom
```
Do cronu napríklad `0 6 * * 1` (každý pondelok ráno). Odosielanie sa
zapína v `config.php` v sekcii `mail`; bez nej skript beží v testovacom
režime a prehľad iba vypíše.


---

## 3k. Objednávky u dodávateľa

*Doklady → **Objednávky*** – evidencia toho, čo má prísť na sklad,
a prepojenie na príjem.

### Priebeh
```
Rozpracovaná → Odoslaná → Čiastočne dodaná → Dodaná
                    ↓
              vytvor príjemku (predvyplnená zvyšnými množstvami)
                    ↓
              realizácia príjemky → objednávke sa doplní, čo prišlo
```

### Čo systém rieši sám
- **Čiastočné dodávky** – z jednej objednávky sa dá vytvoriť príjemka
  koľkokrát treba, vždy predvyplnená len tým, čo ešte nedorazilo.
  Stav sa mení na *Čiastočne dodaná* a po doplnení na *Dodaná*.
- **Storno príjemky** vráti objednávku späť na čiastočne dodanú –
  množstvá sa neevidujú ako dodané.
- **Naddodávka** sa na objednávke neeviduje nad objednané množstvo;
  prebytok zostáva viditeľný na príjemke.
- **Ten istý tovar na viacerých riadkoch** objednávky sa napĺňa postupne
  (45 prijatých kusov naplní riadok 30 a potom 15 z ďalšieho).

### Návrh objednávky z podlimitných zásob
Tlačidlo *Návrh z podlimitných zásob* vypíše všetok tovar pod minimom
s predvyplneným množstvom na doplnenie po maximum (alebo po minimum,
ak maximum nie je nastavené). Položky sa dajú odškrtnúť a množstvá upraviť
pred prevzatím do objednávky.

### Ostatné
- tlačová zostava A4 s čiarovým kódom, adresou dodania a rekapituláciou DPH
- *Uzavrieť* pre prípad, že dodávateľ zvyšok už nepošle (zvyšok zostane
  evidovaný ako nedodaný), *Zrušiť* s povinným dôvodom
- na nástenke pribudol prehľad **Očakávané dodávky** s červeným
  zvýraznením prekročených termínov
- export do Excelu, filtre podľa stavu, skladu, dodávateľa a dátumu
- nové práva `order.view`, `order.edit`, `order.delete`; skladník a čitateľ
  dostávajú `order.view`, manažér a administrátor všetko


---

## 3l. Prehľad výkonu obsluhy

*Prehľady → **Výkon obsluhy*** – koľko kto vybavil za zvolené obdobie:
doklady, riadky, množstvo, minúty na doklad, riadkov za hodinu,
zrealizované a stornované doklady a počet dokladov, kde sa skutočnosť
líšila od predpisu.

Čas na doklad sa počíta ako rozpätie medzi prvým a posledným skenom;
doklady s jediným riadkom sa do priemeru nerátajú, lebo z nich trvanie
určiť nejde.

> Prehľad je podklad na rozhovor, nie hodnotenie. Vysoký počet úprav
> množstiev častejšie ukazuje na nepresné zadania z kancelárie alebo
> nepresný stav zásob než na chybu skladníka. Kusový výdaj a paletový
> príjem sa porovnávať nedajú – to je v prehľade aj napísané.

---

## 3m. Poistky: integrita, zálohy, testy

### Kontrola integrity
*Správa → **Kontrola integrity*** alebo `php tools/check_integrity.php`.
Prepočíta stav zásob z histórie pohybov a porovná so skladovými kartami.
Overuje šesť vecí: zásoby vs. pohyby, súčty dokladov, záporné zásoby,
rezervácie, plnenie objednávok a osirené záznamy.

Kontrola **iba číta**. Tlačidlo *Opraviť opraviteľné* prepočíta stav
z pohybov (história je zdroj pravdy), súčty dokladov, rezervácie
a objednávky. Záporné zásoby a osirené záznamy neopravuje – môžu mať
legitímnu príčinu, ktorú treba najprv objasniť.

```bash
php tools/check_integrity.php          # len kontrola, kód 1 pri probléme
php tools/check_integrity.php --fix    # aj oprava
```
Vhodné do cronu týždenne: `0 3 * * 1`.

### Zálohovanie
```bash
php tools/backup.php           # vytvorí zálohu do storage/backups
php tools/backup.php --list    # zoznam existujúcich záloh
php tools/backup.php --check   # overí, že posledná nie je staršia než 36 h
```
Denne v noci: `30 2 * * * php /cesta/wms/tools/backup.php`.
Počet ponechaných záloh sa nastavuje v `config.php` (`backup.keep`,
predvolene 14). Heslo sa odovzdáva cez premennú prostredia, takže sa
neobjaví v zozname procesov.

**Obnova** (prepíše celú databázu):
```bash
gunzip < storage/backups/wms_2026-08-13_0230.sql.gz | mysql -u root -p wms_helios
```

### Testovacia sada
```bash
php tools/selftest.php
```
Vytvorí dočasnú testovaciu spoločnosť, prebehne v nej **12 skupín
scenárov** proti skutočnej databáze a po sebe upratá:

| Skupina | Čo overuje |
|---|---|
| Príjem | stav, pohyb, prechod do POSTED |
| Vážená cena | 100×10 + 100×20 musí dať priemer 15 |
| Výdaj | odpočet, odmietnutie výdaja nad stav, cena sa výdajom nemení |
| Viac lokácií | kontrola dostupnosti je na úrovni **lokácie**, nie skladu |
| Prevod | ubudlo na zdroji, pribudlo na cieľovej lokácii, celok nezmenený |
| Storno | protipohyby, pôvodné pohyby zostávajú v histórii |
| Rezervácie | potvrdenie rezervuje, uvoľnenie vynuluje, dostupné = stav − rezervované |
| Uzávierka | doklad v uzavretom období sa nezaúčtuje |
| Objednávky | čiastočná dodávka → PARTIAL, doplnenie → COMPLETED, storno → späť PARTIAL |
| Číslovanie | žiadne duplicitné číslo |
| Inventúra | naplnenie položiek, výpočet rozdielu |
| Cenník dodávateľov | základná aj množstevná cena, fallback na kartu |
| Čiarové kódy | priradenie kartónu, veľkosť balenia, zákaz duplicity |
| Prístup na sklady | obmedzenie, bezpečné zlyhanie pri strate pridelenia |
| Presun lokácií | zachovanie celkového množstva, odmietnutie chybných presunov |
| Rezervácie | výdaj nad voľné množstvo je odmietnutý |
| Slepá inventúra | príznak, uloženie systémového stavu, zápis počtu |
| Verzia práv | zvýšenie pri zmene → okamžitá platnosť |
| Pokusy o prihlásenie | evidencia podľa IP a hranica blokovania |
| Integrita | kontrola nájde **úmyselne rozbitý stav** a oprava ho odstráni |

Posledný bod je dôležitý: test rozbije zásoby priamym zásahom do databázy
a overí, že to kontrola integrity odhalí a napraví – čiže že poistka
naozaj funguje, nielen že prejde.

> Testy pracujú výhradne vo vlastnej dočasnej spoločnosti a na konci ju
> zmažú. Napriek tomu ich púšťajte radšej na testovacej kópii databázy.
> Návratový kód 1 pri zlyhaní ich umožňuje zapojiť do nasadzovania.


---

## 3n. Nákup: dodávatelia, ceny a čiarové kódy

### Hlavný dodávateľ na karte
Karta tovaru má pole **Hlavný dodávateľ**. Návrh objednávky z podlimitných
zásob sa podľa neho **rozdelí do skupín**, takže vidíte, čo objednať u koho.
Keď má objednávka nastaveného dodávateľa, predvolene sa zaškrtnú len jeho
položky – ostatné si objednáte samostatnou objednávkou.

### Cenník dodávateľov s históriou
Na karte tovaru je panel **Ceny dodávateľov**:
- každý dodávateľ má vlastnú cenu, voliteľne **množstevnú** (od 100 ks lacnejšie)
- pri zadaní novej ceny sa predchádzajúca automaticky ukončí dňom pred jej
  platnosťou – vzniká **história**, takže viete, za koľko ste tovar kupovali vlani
- dá sa uložiť aj **kód tovaru u dodávateľa**; ten sa použije v e-maile objednávky
- objednávka aj príjemka z objednávky berú cenu z cenníka; ak preň záznam nie je,
  použije sa nákupná cena z karty

### Viac čiarových kódov na kartu
Tovar má bežne tri kódy: kus, kartón a kód dodávateľa. Panel **Čiarové kódy**
na karte umožňuje pridať ľubovoľný počet, každý s údajom **koľko MJ predstavuje**.

V termináli to má priamy dopad: naskenovaním kartónu s hodnotou 12 sa započíta
rovno **12 kusov** a dá sa skenovať opakovane. Posledný sken sa oreže tak,
aby sa neprekročilo plánované množstvo dokladu. Skladník tak neráta kusy.

> Existujúce EAN kódy z kariet sa pri migrácii automaticky prenesú
> do novej tabuľky, takže doterajšie skenovanie funguje bez zásahu.

### Odoslanie objednávky e-mailom
V detaile objednávky je tlačidlo **Odoslať e-mailom**. Odošle sa textová
podoba so zoznamom položiek, množstvami, cenami, termínom a adresou dodania;
ak má tovar u dodávateľa vlastný kód, použije sa ten. Objednávka v stave
*Rozpracovaná* sa odoslaním automaticky prepne na *Odoslanú*.
Vyžaduje zapnutú sekciu `mail` v `config.php`.

---

## 3o. Dodací list bez cien

Vodičovi ani príjemcovi sa nákupné ceny ukazovať nemajú. V detaile dokladu
je vedľa tlače tlačidlo **Dodací list** (alebo `?prices=0` v tlačovej zostave):

- vypadnú stĺpce cena, DPH a suma, aj celý súčtový blok s rekapituláciou
- namiesto nich pribudne prázdny stĺpec **Prevzal / poznámka** na ručné odškrtávanie
- ostáva celkové množstvo a počet položiek, aby sa dala zásielka skontrolovať
- hlavička sa premenuje zo *skladový doklad* na *dodací list*


---

## 3p. Prístup na konkrétne sklady

Pri viacerých prevádzkach nemá skladník z Bratislavy vidieť doklady Košíc.
*Správa → Používatelia → ikona domčeka* umožní prideliť konkrétne sklady.

**Bez pridelenia vidí používateľ všetky sklady spoločnosti** – existujúce
inštalácie sa po migrácii nezmenia. Len čo mu zaškrtnete konkrétne sklady,
obmedzí sa výhradne na ne.

Obmedzenie nie je len skryté v rozhraní, kontroluje sa vo viacerých vrstvách:

| Miesto | Ako |
|---|---|
| Zoznamy dokladov, zásob, pohybov, inventúr, objednávok | podmienka priamo v SQL |
| Detail, editor a tlač dokladu | `Auth::requireWarehouse()` → 403 |
| Objednávka, inventúra | `Auth::requireWarehouse()` → 403 |
| Výber skladu vo formulároch | ponúkajú sa len povolené |
| Uloženie dokladu | overí sa aj odoslaný `warehouse_id` |
| Terminál | prepnutie na nepovolený sklad sa odmietne |

### Prečo príznak a nie počet riadkov
Prvá verzia odvodzovala obmedzenie z toho, či má používateľ nejaké pridelené
sklady. Test odhalil, že **zmazaním prideleného skladu** by sa mu ticho
otvorili všetky ostatné – presne opačne, než by človek čakal. Preto o obmedzení
rozhoduje samostatný príznak `user_companies.restrict_warehouses`:
ak je zapnutý a zoznam je prázdny, používateľ nevidí **nič**. Plný prístup sa
vracia len vedomým zrušením všetkých zaškrtnutí.

---

## 3r. Navigácia

Strom v ľavom paneli je rozdelený do šiestich rozbaľovacích skupín –
**Doklady, Nákup, Sklad, Číselníky, Prehľady, Správa systému**. Skupina,
na ktorú používateľ nemá práva, sa vôbec nezobrazí, takže skladník vidí
podstatne kratšie menu než správca. Stav rozbalenia si prehliadač pamätá.


---

## 3s. Po aktualizácii kódu vždy spustite migrácie

Najčastejšia príčina bielej stránky alebo chyby 500 po nasadení novej verzie
je **novší kód nad starou databázou**. Aplikácia to teraz rozpozná sama:
namiesto holej päťstovky zobrazí stránku so **zoznamom chýbajúcich migrácií
a hotovými príkazmi** na ich spustenie.

```bash
php tools/check_db.php     # vypíše, čo chýba; návratový kód 1 = nie je aktuálna
php tools/backup.php       # záloha PRED migráciou
mysql -u root -p wms_helios < install/migrate_00X_….sql
```

Migrácie sú nezávislé, bezpečné na opakované spustenie a spúšťajú sa
v poradí 001 → 007. Router navyše zachytáva všetky neošetrené výnimky:
pri zapnutom `'debug' => true` vypíše podrobnosti, inak stručnú hlášku
a plný záznam pošle do chybového logu servera.


---

## 3t. Slepá inventúra

Pri zakladaní inventúry je **predvolene zapnutá** voľba *Slepá inventúra*.
Počítajúci potom nevidí, koľko tovaru „má byť“ – ani v termináli, ani v plnej
verzii. Systémový stav aj rozdiel sa odhalia až **po zapísaní** napočítaného
množstva.

Bez toho inventúra stráca zmysel: keď skladník vidí *systém 40*, nepočíta,
ale potvrdzuje. Pri slepej inventúre je zároveň vypnuté hromadné
*Zvyšok sedí so systémom* – inak by sa dala obísť jedným ťuknutím.

Inventúry so slepým režimom sú v zozname označené ikonou prečiarknutého oka.

---

## 3u. Zmena práv platí okamžite

Práva sa načítavajú do relácie, takže doteraz sa zmena prejavila až po
odhlásení – správca urobil zmenu a zdanlivo sa nič nedialo.

Rola má teraz stĺpec `perms_version`, ktorý sa pri každom uložení práv zvýši.
Aplikácia raz za požiadavku porovná uloženú a aktuálnu verziu a pri rozdiele
práva znova načíta. Prejaví sa tak aj **zmena roly** používateľa a jeho
**odobratie zo spoločnosti** – vtedy stratí prístup hneď, nie až po odhlásení.

Réžia je jeden malý indexovaný dotaz na požiadavku.

---

## 3v. Obmedzenie prihlasovania podľa IP

Blokovanie účtu po 10 pokusoch nechránilo pred útočníkom, ktorý strieda
mená – každé meno má vlastné počítadlo. Preto sa pokusy evidujú aj podľa
adresy: **25 neúspešných pokusov z jednej IP za 15 minút** zablokuje
prihlasovanie z nej bez ohľadu na použité meno.

| Vrstva | Chráni pred |
|---|---|
| Blokovanie účtu (10 / 15 min) | hádaním hesla ku konkrétnemu účtu |
| Blokovanie IP (25 / 15 min) | skúšaním rôznych mien z jednej adresy |

Záznamy staršie než 7 dní sa priebežne mažú. Evidencia pokusov je zámerne
odolná voči chybe – ak by zlyhala, prihlasovanie funguje ďalej.

---

## 3w. Archivácia auditného denníka

Denník rastie donekonečna; pri desiatkach tisíc pohybov mesačne to za rok
znamená milióny riadkov.

```bash
php tools/archive_audit.php --dry-run    # ukáže, čoho sa to týka
php tools/archive_audit.php              # archivuje do CSV.gz a zmaže z databázy
php tools/archive_audit.php --anonymize  # len zbaví staré záznamy IP a prehliadača
```

Nastavenie je v `config.php` (`audit.keep_months`, predvolene 24 mesiacov).
Archív ide do `storage/archives` mimo web rootu. Do cronu mesačne:
`0 4 1 * *`.

**Poistka:** mazanie sa spustí len vtedy, keď počet zapísaných záznamov
presne sedí s počtom nájdených. Ak zápis archívu zlyhá, v databáze zostane
všetko.

Voľba `--anonymize` je pre prípad, že si záznamy potrebujete ponechať dlhšie:
odstráni z nich IP adresu a identifikáciu prehliadača (osobné údaje z pohľadu
GDPR), ale samotné záznamy o zmenách zachová.


---

## 3x. Presun medzi lokáciami

Premiestnenie tovaru **v rámci jedného skladu** – z regálu na regál.
Nie je to doklad: celkové množstvo na sklade sa nemení, mení sa len
umiestnenie. V histórii vzniknú dva pohyby typu **Presun lokácie**
(výdaj zo zdroja, príjem na cieľ), takže je vždy dohľadateľné,
kto a kedy tovar presunul.

### V termináli – *Zmena umiestnenia*
```
zdrojový regál (sken alebo výber)
  └ obsah regálu
      ├ tovar (sken alebo výber) → množstvo → cieľový regál → Presunúť
      └ Presunúť všetko           → cieľový regál
```
Množstvo je predvyplnené celým voľným množstvom, takže bežný presun
celej položky je jedno potvrdenie. Pri výbere cieľa sú **voľné regály
hore** – systém ponúka najskôr prázdne miesta.

### V plnej verzii
*Sklad → Presun lokácií*: vyberiete sklad a zdrojovú lokáciu, uvidíte jej
obsah so stĺpcami *Na lokácii / Rezervované / Voľné*, a presuniete
jednotlivú položku alebo celý obsah naraz.

### Rezervácie
Rezervované kusy **zostávajú na pôvodnej lokácii** – potvrdený doklad
s nimi počíta práve tam. Presúva sa len voľné množstvo; pri hromadnom
presune systém oznámi, pri koľkých položkách časť zostala.

> Overené simuláciou aj testom v sade: po ľubovoľnej sérii presunov
> zostáva celkové množstvo na sklade nezmenené, presun na tú istú lokáciu
> aj presun nad stav sú odmietnuté.

---

## 3y. Terminál ako aplikácia (PWA)

Terminál sa dá **nainštalovať na plochu** a spúšťať bez panela prehliadača –
na displeji tak zostane viac miesta na zoznamy. V hlavnom menu sa objaví
tlačidlo *Nainštalovať na plochu* (Android/Chrome), na iOS sa použije
*Pridať na plochu* v ponuke prehliadača.

Súbory: `public/scan/manifest.webmanifest`, `public/scan/sw.js`,
ikony v `public/scan/assets/`.

**Zámerne to nie je plne offline aplikácia.** Ukladá sa len vzhľad
(CSS, JavaScript, ikony), aby sa terminál spustil okamžite aj pri slabom
signáli. Doklady a zásoby idú **vždy zo servera** – so starými číslami by
skladník robil chyby. Pri výpadku sa zobrazí zrozumiteľná stránka a skeny
podrží fronta v prehliadači, ktorá ich odošle po obnovení spojenia.

| Požiadavka | Ako sa obslúži |
|---|---|
| CSS, JS, ikony | z cache, na pozadí sa obnovia |
| stránky terminálu | vždy zo siete, pri výpadku offline hláška |
| zápisy (POST) | vždy na server, nikdy z cache |

> Inštaláciu vyžaduje **HTTPS** (výnimkou je `localhost`).

---

## 3z. Sprievodca pre nového používateľa

*Sprievodca* v ľavom paneli je úvodná stránka pre každého, kto systém vidí prvýkrát.
Nie je to statický návod – **pozrie sa do databázy a ukáže skutočný stav**:

- **Prvé kroky** – sedem krokov od založenia skladu po prvý zrealizovaný doklad.
  Hotové sa odškrtnú zeleno, nasledujúci sa zvýrazní oranžovo a má tlačidlo,
  ktoré vedie rovno tam, kde treba pokračovať. Hore je pruh s percentom prípravy.
- **Ako tovar prechádza systémom** – objednávka → príjemka → naskladnenie →
  výdaj → inventúra, s vysvetlením, čo systém v ktorom kroku stráži.
- **Čo kde nájdete** – karty modulov s odkazmi; zobrazia sa len tie, na ktoré
  má používateľ práva.
- **Dobré vedieť hneď na začiatku** – tri stavy dokladu, vážený priemer,
  uzávierka obdobia a zálohovanie.

Kým nie je zrealizovaný prvý doklad, na nástenke sa navyše zobrazí pozvánka
so skratkou na sprievodcu; po prvom doklade sama zmizne.

---

## 4. Výkon pri tisícoch položiek

- indexy na `(company_id, code)`, `(company_id, name)`, `(company_id, ean)`,
  `(company_id, is_active)`, `(product_id, movement_date)` a ďalšie
- serverové stránkovanie (50 riadkov, konfigurovateľné)
- výber tovaru cez **AJAX našepkávač** namiesto načítania celého číselníka
  do `<select>` – kľúčové pri tisíckach kariet
- radenie cez whitelist stĺpcov (ochrana proti SQL injection)
- `stock_items` drží predpočítaný stav – nepočíta sa zo sumy pohybov

Otestované na 3 000 kartách; pri desiatkach tisíc kariet odporúčam zvýšiť
`innodb_buffer_pool_size`.

---

## 5. Bezpečnosť

- výhradne **prepared statements** (PDO, `EMULATE_PREPARES = false`)
- **CSRF token** vo všetkých POST formulároch
- heslá cez `password_hash()` / `password_verify()`
- kontrola práv na dvoch úrovniach: router + samotná stránka
- multi-tenant izolácia – každý dotaz filtruje `company_id`
- session cookie `httponly` + `samesite=Lax`, automatické odhlásenie po nečinnosti
- escapovanie výstupu funkciou `h()` (htmlspecialchars)
- auditný denník všetkých operácií vrátane IP adresy

---

## 6. Kontrolné nástroje

Keďže systém nebolo možné spustiť proti živej databáze, sú priložené dva
statické analyzátory, ktoré overia konzistenciu kódu voči schéme:

```bash
php tools/check_db.php           # je databáza aktualizovaná na úroveň kódu?
python3 tools/check_schema.py    # neexistujúce tabuľky a stĺpce v SQL
python3 tools/check_app.py       # duplicitné deklarácie, routy, práva, includy, CSRF
php tools/notify_lowstock.php --test   # kontrola podlimitných zásob
php tools/check_integrity.php          # zásoby vs. história pohybov
php tools/selftest.php                 # 12 scenárov proti skutočnej databáze
php tools/backup.php                   # záloha databázy
php tools/archive_audit.php --dry-run  # čo by sa archivovalo z auditu
```

`check_app.py` kontroluje aj **duplicitné deklarácie funkcií a tried** – tie
v PHP končia fatal chybou (HTTP 500) a pri ručných zásahoch do súborov je to
najčastejší zdroj pádu. Ďalej overuje, že **každý POST formulár má CSRF token**,
a zátvorky počíta plnohodnotným lexerom, ktorý rešpektuje reťazce, komentáre
aj heredoc – nehlási teda falošné poplachy pri apostrofoch v textoch.

**Aktuálny výsledok oboch: OK.**

`check_schema.py` naparsuje `schema.sql`, prejde všetky SQL dotazy v PHP,
zmapuje aliasy tabuliek (aj naprieč reťazcami skladanými cez premenné)
a overí každý odkaz `alias.stĺpec`, holé stĺpce jednotabuľkových dotazov
aj kľúče polí v `DB::insert()` / `DB::update()`.

---

## 7. Klávesové skratky

| Klávesa | Akcia |
|---|---|
| `F2` | uložiť aktuálny formulár |
| `↑` `↓` | pohyb v našepkávači tovaru |
| `Enter` | výber tovaru z našepkávača |
| `Esc` | zatvorenie našepkávača |

---

## 8. Typický pracovný postup

1. **Číselníky** → Sklady, Lokácie, Kategórie, Partneri
2. **Tovar** → založenie skladových kariet (min./max. zásoba pre sledovanie limitov)
3. **Príjemka** → hlavička → položky (našepkávač / EAN) → *Realizovať na sklad*
4. **Výdajka** → rovnako; systém kontroluje dostupnú zásobu
5. **Prevodka** → presun medzi skladmi (dva pohyby na jednu položku)
6. **Inventúra** → generovanie → zápis → uzavretie (automatické IP/IM doklady)
7. **Prehľady** → sledovanie hodnoty zásob, ležiakov a obrátkovosti

## Inštalácia je jeden súbor

`install/wms.sql` robí novú inštaláciu aj aktualizáciu z ktorejkoľvek
staršej verzie. Generuje ho `tools/build_sql.py` z `install/schema.sql`,
ktorý je jediným zdrojom pravdy – **ručne sa neupravuje**.

Migračné súbory `migrate_0NN_*.sql` zostávajú len ako história. Ich
problém bol, že `schema.sql` sa písal vedľa nich a časom sa rozišli:
dvanásť cudzích kľúčov a indexov existovalo iba v migráciách, takže
čerstvá inštalácia mala inú databázu než aktualizovaná a chybu
zákazníka sa na nej nedalo zopakovať.

Po zmene schémy:

```
python3 tools/build_sql.py     # pregenerovať
php tools/check_all.php        # overiť všetko naraz
```

`check_all.php` spúšťa päť kontrol, ktoré nepotrebujú databázu:
schéma vs. SQL v kóde, inštalačný súbor, konzistencia aplikácie a dva
dymové testy (92 kancelárskych + 75 terminálových obrazoviek).
Test proti skutočnej databáze je `tools/selftest.php` – 454 overení
v 37 skupinách.

## Transakcie sa dajú vnárať

`DB::begin()` počíta hĺbku: prvé volanie otvorí transakciu, každé ďalšie
založí `SAVEPOINT`. Vďaka tomu môže operácia volať inú operáciu, ktorá
má vlastnú transakciu, a celok zostane jeden – keď vonkajšia zlyhá,
vráti sa aj vnútorná práca.

Predtým to tak nebolo a prejavilo sa to takto: realizácia dokladu
uvoľnila rezerváciu, tá sa potvrdila, realizácia potom spadla na
kontrole zásoby – a doklad zostal potvrdený bez odloženého tovaru.
Prvý ďalší výdaj ho odniesol.

`DB::abortAll()` zahodí všetko bez ohľadu na hĺbku; volá sa z obsluhy
neočakávanej chyby pred zápisom do `app_errors`, aby sa záznam o chybe
neodroloval spolu s transakciou, ktorá ju spôsobila.

## Rezervácia sa zapisuje, nie dopočítava

`document_items.reserved_quantity` drží, koľko riadok naozaj odložil.
Pri uvoľnení sa vracia presne toľko. Rozdeľuje sa medzi riadky zásoby
podľa toho, kde je voľné miesto – nie podľa lokácie z dokladu.

Dôvod: riadok môže mať lokáciu 0 („nezadaná"), a vtedy sa staré
`UPDATE … WHERE location_id = 0` netrafilo do ničoho. Doklad sa tváril
ako rezervovaný a zásobu nedržal. A keď terminál riadok rozdelil,
vrátilo sa inam, než sa odložilo: na jednej lokácii zostala rezervácia
bez dokladu, inej sa odhryzlo.

## `avg_price` platí aj pri FIFO

Po každom pohybe sa pri metóde FIFO dopočíta z otvorených vrstiev.
Výdaj pri FIFO odchádza za cenu vrstvy, ale priemer sa pri výdaji
neprepočítaval – a práve ten používajú všetky prehľady. Platilo preto
„počiatočná zásoba + príjmy − výdaje ≠ konečná zásoba" a rozdiel sa
kumuloval. Namiesto prepisovania dotazov v šiestich zostavách sa
udržiava jedna hodnota, ktorá zodpovedá skutočnosti.

`Integrity` k tomu má novú kontrolu „Nákladové vrstvy vs. skladová
karta". Opraviť sa automaticky nedá – nedá sa uhádnuť, za akú cenu
chýbajúce kusy prišli.

## Sklad z pätičky a tlačidlá v páse kariet (2026-11-11)

- Každá obrazovka, ktorá pracuje so skladom, berie sklad z pätičky (`Context::warehouseId()`).
  Vlastné výbery skladu na obrazovkách sú preč. Nový záznam (doklad, objednávka, inventúra,
  zásielka, reklamácia, paleta, vlna, sada, presun, počiatočný stav z importu, lokácia)
  sa zakladá cez `require_context_wh()` a vo formulári je len informácia `wh_badge()`.
  Rozpracovaný záznam si svoj sklad ponecháva. Výber zostáva len pri cieľovom sklade prevodky.
- Odkaz `locations&wh=X` (zo zoznamu skladov) prepne sklad v pätičke a adresu očistí.
- Zásoba v zozname skladových kariet a operácie sád rešpektujú sklad z pätičky.
- Horné lišty s tlačidlami na obrazovkách sú zrušené – akcie posiela stránka cez
  `$RIBBON['actions']`. Nové voľby tlačidla: `'on'` (zapnutý filter), `'bsmodal'` (otvorí okno
  pripravené na stránke). F2 uloží `form[data-main]`, keď stránka tlačidlo Uložiť nemá.
- Formulár otvorený v okne (frag=1) pás kariet nemá – Uložiť doň vloží `modal_save_button()`.
- Na stránke ostali len vyhľadávacie/filtrovacie polia (audit, inventúra, sériové čísla,
  presun – zdrojová lokácia, sady – výber sady, prehľady – obdobie a zóna).
