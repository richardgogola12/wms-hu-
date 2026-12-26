# Licenčný portál WMS

Samostatná aplikácia **pre predajcu** (nie pre zákazníkov). Slúži na:

- evidenciu **zákazníkov**,
- vydávanie **licencií** – moduly, limity (používatelia, skenery, sklady,
  spoločnosti), platnosť, doména – s podpísaným licenčným kódom,
- **PDF potvrdenie o predaji licencie** s licenčným kódom,
- prehľad **kto akú licenciu používa** – každá inštalácia WMS sa každú hodinu
  nahlási (doména, verzia, počty používateľov/skenerov/skladov), portál
  upozorní na licenciu na viacerých inštaláciách, prekročené limity alebo
  inštaláciu, ktorá sa dlho nehlási,
- **zmena, zrušenie** a **obnovenie/rozšírenie** licencie – portál ju po
  uložení **hneď pošle** inštaláciám (podpísaná správa na
  `…/license_push.php` servera zákazníka); ak server nie je z internetu
  dostupný, prevezme ju pri najbližšom hlásení (do hodiny). Výsledok
  posledného odoslania je pri licencii v stĺpci *Posledné odoslanie*.

Na servery zákazníkov sa portál **nekopíruje** (aktualizácia WMS priečinok
`portal/` preskakuje).

## Inštalácia

1. Nahrajte obsah priečinka `portal/` na vlastnú (sub)doménu, napr.
   `https://licencie.vasafirma.sk/`. Stačí PHP 8.1+ s pdo_mysql a openssl.
2. Vytvorte **samostatnú** databázu a spustite v nej `install.sql`.
3. Skopírujte `config.sample.php` ako `config.php` a doplňte databázu
   a `portal_url` (verejná adresa portálu – dostane ju každá licencia).
4. Súkromný kľúč `wms-licencie-sukromny-kluc.pem` (dostali ste ho
   samostatne) nahrajte ako `storage/private.pem`. Priečinky `storage/`
   a `lib/` sú chránené `.htaccess`; na nginx zakážte prístup ručne.
5. Otvorte portál – pri prvom spustení založíte správcu (heslo aspoň 10
   znakov). V *Nastaveniach* vyplňte údaje predajcu – tlačia sa na PDF.

## Súkromný kľúč – dôležité

- Kľúčom sa podpisujú licencie. **Kto ho má, vie vyrábať licencie.**
- Nikdy ho nedávajte do repozitára, e-mailu zákazníkovi ani na server WMS.
- Majte ho zálohovaný na bezpečnom mieste. Keby sa stratil, nové licencie
  by nebolo čím podpísať – do WMS by sa musel dať nový verejný kľúč
  (`src/license_key.php`) a všetky licencie vydať znova.
- WMS obsahuje len **verejný** kľúč (`src/license_key.php`) – ním sa licencia
  dá overiť, ale nie vyrobiť.

## Formát licenčného kódu

`WMS1.<údaje v base64url>.<podpis RSA-SHA256 v base64url>`

Údaje: číslo licencie, zákazník, moduly, limity, platnosť, doména, adresa
portálu, dátum vydania, verzia kódu. Moduly musia sedieť so zoznamom vo WMS
(`src/license.php` → `License::MODULES`) a v portáli (`lib/app.php` → `MODULES`).

## Hlásenie inštalácií

`POST /api/checkin.php` (JSON) – volá ho WMS každú hodinu a pošle aj adresu, na ktorú mu portál môže zmenu licencie poslať hneď. Odpoveď je
podpísaná súkromným kľúčom (falošný server licenciu nezruší ani nepridá)
a obsahuje stav licencie (`active` / `revoked` / `unknown`), správu
a aktuálny licenčný kód.

## Bezpečnosť

- **HTTPS** – portál prevádzkujte len cez https. Kód licencie posiela
  inštalácia ako dôkaz vlastníctva iba cez https (alebo na localhost).
- **Súkromný kľúč** dajte mimo webový priečinok (`private_key` v config.php).
  `storage/.htaccess` ho chráni len na Apache – na nginx musí byť mimo webu.
- **admin_ips** – obmedzte správu portálu na svoje IP adresy.
- Prihlásenie: po 5 neúspešných pokusoch z jednej adresy alebo na jedno
  meno sa na 15 minút zablokuje (v databáze – zmazanie cookie nepomôže).
  Odhlásenie po 30 minútach nečinnosti, najneskôr po 12 hodinách; zmena
  hesla ukončí ostatné prihlásenia.
- Prvého správcu založí len ten, kto pozná heslo k databáze portálu.
- **Hlásenie inštalácie** dostane stav licencie a nový kód, len keď pošle
  platný (portálom podpísaný) kód tej istej licencie. Kto pozná len číslo
  licencie, nedostane nič a jeho „inštalácia" sa ukáže ako neznáma.
- Okamžité odoslanie zmeny ide len na verejné adresy (ochrana vnútornej
  siete), bez presmerovaní; správa je podpísaná a platí 10 minút.
- Všetky formuláre majú ochranu CSRF, výstupy sú escapované, SQL len
  s parametrami, hlavičky CSP / X-Frame-Options / HSTS.
