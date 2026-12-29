# Licenčný portál WMS

Samostatná aplikácia **pre predajcu** (nie pre zákazníkov). Slúži na:

- evidenciu **zákazníkov**,
- vydávanie **licencií** – moduly, limity (používatelia, skenery, sklady,
  spoločnosti), platnosť, doména – s podpísaným licenčným kódom,
- **PDF potvrdenie o predaji licencie** s licenčným kódom,
- prehľad **kto akú licenciu používa** – každá inštalácia WMS sa každých 5 minút
  nahlási (doména, verzia, počty používateľov/skenerov/skladov), portál
  upozorní na licenciu na viacerých inštaláciách, prekročené limity alebo
  inštaláciu, ktorá sa dlho nehlási,
- **zmena, zrušenie** a **obnovenie/rozšírenie** licencie – portál ju po
  uložení **hneď pošle** inštaláciám (podpísaná správa na
  `…/license_push.php` servera zákazníka); ak server nie je z internetu
  dostupný, prevezme ju pri najbližšom hlásení (do 5 minút). Výsledok
  posledného odoslania je pri licencii v stĺpci *Posledné odoslanie*.

Na servery zákazníkov sa portál **nekopíruje** (aktualizácia WMS priečinok
`portal/` preskakuje).

## Inštalácia

1. Nahrajte obsah priečinka `portal/` na vlastnú (sub)doménu alebo do
   priečinka. Stačí PHP 8.1+ s pdo_mysql, openssl, curl a zip.
2. Vytvorte **samostatnú** prázdnu databázu (nie tú, v ktorej je WMS).
3. Otvorte portál v prehliadači – sprievodca (`install.php`) zapíše
   `config.php`, založí tabuľky, prevezme súkromný kľúč
   `wms-licencie-sukromny-kluc.pem` (overí, že patrí k WMS) a správcu.
4. V *Nastaveniach* doplňte údaje predajcu – tlačia sa na PDF.

Priečinky `storage/` a `lib/` chráni `.htaccess`; na nginx zakážte prístup ručne.


## Štatistiky používania

Stránka **Štatistiky** ukazuje, ktoré inštalácie sa používajú a ako
(7 / 30 / 90 dní / rok), zoradené od najaktívnejšej: skeny, požiadavky
z aplikácie a z webového skenera, zobrazenia webu, prihlásenia (PC /
skener), zaúčtované doklady, najviac ľudí a skenerov naraz (aplikácia /
web), počet aktívnych dní a čas, keď v systéme niekto pracoval. Ťuknutím na
inštaláciu sa zobrazia jednotlivé dni. WMS (od 1.22.0) posiela len počty – po udalosti hneď (najviac raz za 10 s), inak každých 5 minút –
žiadne mená, tovar, množstvá ani obsah dokladov; údaje sú v tabuľke
`install_stats` (po dňoch, staršie než rok sa mažú).

## Počet inštalácií

Pri licencii sa zadá **Počet inštalácií** (0 = bez obmedzenia). Inštalácia je
jedna databáza WMS – nový počítač alebo vymazaná databáza je nová inštalácia.
Nad počet sa licencia neaktivuje a zákazník dostane kontakt na predajcu.
V detaile licencie: *Uvoľniť* (stará inštalácia príde o miesto a po 7 dňoch sa
zastaví), *Povoliť*, *Vymazať* (zo zoznamu). Úplný reset vo WMS miesto uvoľní sám.
Počet sa overuje online – inštalácia bez internetu sa započíta, až keď sa ozve.

## Aktualizácia z GitHubu

*Nastavenia → Aktualizácia portálu*. Berie sa len priečinok `portal/` a ponúkne
sa, len keď je vyššie číslo v `portal/VERSION` – pri každej zmene portálu ho
zvýšte. `config.php` a `storage/` sa neprepisujú, pôvodné súbory sa zálohujú do
`storage/backups`. Samočinná aktualizácia (raz za deň) je predvolene vypnutá:
kto vie zapisovať do repozitára, menil by tým aj server so súkromným kľúčom.
(Samočinná funguje len na PHP-FPM.)

## Úplný reset

*Nastavenia → Úplný reset portálu* zálohuje databázu, zmaže tabuľky a otvorí
sprievodcu inštaláciou. Súkromný kľúč ostáva a číslovanie licencií pokračuje.

Po resete portál vydané licencie nepozná – WMS hlási „portál túto licenciu
nepozná". Netreba vydávať nové: keď sa inštalácia ohlási (do 5 minút, alebo
hneď tlačidlom *Overiť teraz* na stránke Licencia vo WMS), objaví sa v
Prehľade v časti *Inštalácie bez platnej licencie* s tlačidlom **Obnoviť
licenciu z kódu**. Portál overí podpis kódu (vydal ho on), založí licenciu s
rovnakým číslom, modulmi, limitmi a platnosťou (zákazníka nájde podľa názvu,
inak ho založí) a zmenu hneď pošle do WMS. Cenu, údaje zákazníka a počet
inštalácií potom skontrolujte. Kód s cudzím alebo pokazeným podpisom sa
neuloží a obnoviť sa nedá.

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

`POST /api/checkin.php` (JSON) – volá ho WMS každých 5 minút (aj zo skenera) a pošle aj adresu, na ktorú mu portál môže zmenu licencie poslať hneď. Odpoveď je
podpísaná súkromným kľúčom (falošný server licenciu nezruší ani nepridá)
a obsahuje stav licencie (`active` / `revoked` / `install_limit` / `unknown`), správu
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
- Inštaláciu dokončí len prehliadač, ktorý ju začal, alebo kto pozná heslo k databáze.
- **Hlásenie inštalácie** dostane stav licencie a nový kód, len keď pošle
  platný (portálom podpísaný) kód tej istej licencie. Kto pozná len číslo
  licencie, nedostane nič a jeho „inštalácia" sa ukáže ako neznáma.
- Okamžité odoslanie zmeny ide len na verejné adresy (ochrana vnútornej
  siete), bez presmerovaní; správa je podpísaná a platí 10 minút.
- Všetky formuláre majú ochranu CSRF, výstupy sú escapované, SQL len
  s parametrami, hlavičky CSP / X-Frame-Options / HSTS.
