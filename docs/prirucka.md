---
title: "Skladový systém WMS"
subtitle: "Kompletná používateľská a správcovská príručka"
lang: sk
---

\newpage

# O tejto príručke

Príručka opisuje skladový systém WMS – webovú aplikáciu na evidenciu zásob
s terminálom pre ručné čítačky čiarových kódov.

Je rozdelená do piatich častí. **Časť I** je pre každého, kto systém vidí
prvýkrát. **Časť II** je pre kanceláriu, **časť III** pre skladníkov v hale.
**Časť IV** patrí správcovi systému a **časť V** obsahuje prílohy, ktoré sa
hodí mať poruke.

Nemusíte ju čítať celú. Ak systém práve nasadzujete, prejdite si kapitoly
2 a 3, potom časť IV. Ak v ňom budete pracovať, stačí vám časť II alebo III
podľa toho, kde sedíte.

> **Značenie v texte**
>
> `Takto` sú zapísané príkazy, názvy súborov a hodnoty v nastaveniach.
> *Kurzívou* sú názvy tlačidiel a položiek menu.
> Bloky uvedené zvislou čiarou obsahujú upozornenia a vysvetlenia,
> prečo je niečo navrhnuté tak, ako je.

\newpage

# ČASŤ I — ZÁKLADY

# 1. Čo systém robí

Systém stráži tri veci: **čo** máte na sklade, **kde** to leží a **kto**
s tým hýbal.

Kancelária pripraví doklad – príjemku, výdajku alebo prevodku. Skladník ho
v hale vybaví čítačkou: naskenuje tovar, potvrdí množstvo a regál. Stav zásob
sa prepočíta sám, vrátane cien, šarží a expirácií. Každý pohyb zostane
v histórii.

## 1.1 Hlavné vlastnosti

| Oblasť | Čo systém vie |
|---|---|
| Zásoby | stav po skladoch, lokáciách a šaržách; rozlíšenie voľné / rezervované |
| Oceňovanie | vážený priemer, automaticky pri každom príjme |
| Doklady | príjemky, výdajky, prevodky, inventúrne príjmy a manká |
| Objednávky | u dodávateľa, s návrhom podľa podlimitných zásob |
| Terminál | príjem, výdaj, prevod, zmena umiestnenia, kontrola, inventúra |
| Šarže | sledovanie šarží a expirácií, výdaj metódou FEFO |
| Viac firiem | jedna inštalácia obslúži viac spoločností oddelene |
| Prehľady | podlimitné zásoby, ležiaky, obrátkovosť, hodnota skladu, výkon obsluhy |

## 1.2 Technické požiadavky

- PHP 8.0 alebo novšie (odporúčané 8.2+)
- MySQL 5.7+ alebo MariaDB 10.3+
- Webový server Apache alebo Nginx
- Pre terminál: telefón alebo ručná čítačka s prehliadačom
- Pre obnovu hesla a upozornenia: prístup k SMTP serveru

Systém nepoužíva Composer ani iné externé knižnice. Nasadenie znamená
rozbaliť archív, vytvoriť databázu a upraviť jeden súbor s nastaveniami.

\newpage

# 2. Inštalácia

## 2.1 Nová inštalácia

**1. Databáza.** Vytvorte prázdnu databázu a naimportujte schému:

```bash
mysql -u root -p -e "CREATE DATABASE wms_helios
      CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p wms_helios < install/schema.sql
```

**2. Nastavenia.** Otvorte `config.php` a doplňte prístup k databáze:

```php
'db' => [
    'host' => 'localhost',
    'name' => 'wms_helios',
    'user' => 'wms',
    'pass' => 'heslo',
],
```

**3. Demonštračné dáta** (voliteľné, na vyskúšanie):

```bash
php install/demo_data.php      # vytvorí účet admin / admin123
```

**4. Webový server.** Koreňom webu musí byť priečinok `public/`.
Ostatné priečinky nesmú byť prístupné z internetu – obsahujú zdrojový kód
a nastavenia s heslami.

```apache
DocumentRoot /cesta/wms/public
<Directory /cesta/wms/public>
    AllowOverride All
    Require all granted
</Directory>
```

**5. Prvé prihlásenie.** Otvorte adresu v prehliadači. Po prihlásení vás
privíta *Sprievodca systémom*, ktorý krok po kroku ukáže, čo ešte chýba.

> **Zmeňte predvolené heslo.** Účet `admin` s heslom `admin123` z demo dát
> je verejne známy. Prvá vec po prihlásení je jeho zmena v *Profile*.

## 2.2 Aktualizácia existujúcej inštalácie

Po nahratí novej verzie kódu treba **vždy** spustiť migrácie databázy:

```bash
php tools/backup.php            # najprv záloha
php tools/check_db.php          # vypíše, ktoré migrácie chýbajú
mysql -u root -p wms_helios < install/migrate_00X_….sql
```

Migrácie sú nezávislé, bezpečné na opakované spustenie a spúšťajú sa
v poradí od 001. Prehľad je v prílohe B.

> **Čo sa stane, keď na migráciu zabudnete.** Aplikácia to rozpozná sama
> a namiesto chybovej stránky zobrazí zoznam chýbajúcich migrácií
> aj s príkazmi na ich spustenie. Nehrozí teda tichá strata dát –
> len sa nedostanete ďalej, kým ich nespustíte.

## 2.3 Priečinky a práva

| Priečinok | Obsah | Prístup z webu |
|---|---|---|
| `public/` | vstupný bod, obrázky, štýly | áno (koreň webu) |
| `public/scan/` | terminál pre čítačky | áno |
| `src/` | jadro aplikácie | **nie** |
| `pages/` | obrazovky | **nie** |
| `views/` | spoločné časti vzhľadu | **nie** |
| `install/` | schéma a migrácie | **nie** |
| `tools/` | nástroje príkazového riadka | **nie** |
| `storage/` | zálohy, archívy, importy | **nie** |
| `config.php` | nastavenia vrátane hesiel | **nie** |

Priečinok `storage/` musí byť zapisovateľný pre používateľa webového servera:

```bash
chmod -R 770 storage/
chown -R www-data:www-data storage/
```

\newpage

# 3. Prihlásenie, používatelia a práva

## 3.1 Ako sú práva usporiadané

Systém pozná tri úrovne:

1. **Spoločnosť** – jedna inštalácia môže obsluhovať viac firiem. Dáta sú
   medzi nimi oddelené; používateľ sa medzi spoločnosťami prepína v hlavičke.
2. **Rola** – súbor práv. Používateľ má v **každej spoločnosti vlastnú rolu**,
   takže ten istý človek môže byť v Bratislave manažér a v Košiciach čitateľ.
3. **Sklad** – voliteľné obmedzenie na konkrétne sklady v rámci spoločnosti.

Roly sú systémové (Administrátor, Manažér, Skladník, Čitateľ – spoločné pre
všetky firmy) alebo vlastné (patria konkrétnej spoločnosti).

## 3.2 Pridanie používateľa

1. Prepnite sa do správnej **spoločnosti** – všetko, čo nastavíte, sa týka
   práve aktívnej firmy. Toto je najčastejší zdroj zmätku.
2. *Správa → Používatelia → Nový* alebo *Pripojiť existujúceho*, ak je
   človek už v systéme z inej firmy.
3. Vyberte rolu pre túto spoločnosť.
4. Voliteľne obmedzte prístup na sklady (ikona domčeka).

## 3.3 Obmedzenie na sklady

Bez pridelenia vidí používateľ **všetky** sklady spoločnosti. Len čo mu
zaškrtnete konkrétne, obmedzí sa výhradne na ne – v dokladoch, zásobách,
pohyboch, inventúrach, objednávkach aj v termináli.

Obmedzenie sa kontroluje na ôsmich miestach, nie len skrytím v rozhraní:
v SQL dotazoch zoznamov, pri otvorení dokladu, v editore, pri tlači,
pri objednávke, pri inventúre, vo výbere skladu a pri prepnutí v termináli.

> **Prečo príznak a nie počet pridelených skladov.** Prvá verzia odvodzovala
> obmedzenie z toho, či má používateľ nejaké pridelené sklady. Lenže zmazaním
> prideleného skladu by sa mu ticho otvorili všetky ostatné. Preto o obmedzení
> rozhoduje samostatný príznak: ak je zapnutý a zoznam je prázdny, používateľ
> nevidí **nič**. Plný prístup sa vracia len vedomým zrušením zaškrtnutí.

## 3.4 Ochrana prihlásenia

| Vrstva | Hranica | Chráni pred |
|---|---|---|
| Blokovanie účtu | 10 neúspešných pokusov / 15 minút | hádaním hesla ku konkrétnemu účtu |
| Blokovanie IP | 25 neúspešných pokusov / 15 minút | skúšaním rôznych mien z jednej adresy |

Zablokovaný účet odomkne správca v *Správe používateľov*, alebo sa odomkne
sám po uplynutí času.

## 3.5 Zabudnuté heslo

Na prihlasovacej obrazovke je odkaz *Zabudli ste heslo?*. Používateľ zadá
meno alebo e-mail, systém mu pošle odkaz a na ňom si nastaví nové heslo.

Podrobnosti o nastavení a bezpečnostných zásadách sú v kapitole 19.

## 3.6 Zmena práv platí okamžite

Práva sa načítavajú do relácie, ale pri každej požiadavke sa porovná ich
verzia. Zmena roly, zmena práv roly aj odobratie používateľa zo spoločnosti
sa prejavia **ihneď**, bez odhlásenia.

\newpage

# ČASŤ II — PRÁCA V KANCELÁRII

# 4. Ovládanie systému

## 4.1 Strom vľavo

Vľavo je **strom** – šesť vetiev a nič viac: *Sklad*, *Doklady*,
*Nákup a predaj*, *Číselníky*, *Prehľady* a *Správa systému*. Otvorená je
vždy len tá, v ktorej práve ste; ostatné sa rozbalia ťuknutím a systém si
to zapamätá.

Nad stromom je políčko **Hľadať v strome**. Pri písaní sa vetvy s nájdenými
položkami samy otvoria, Enter skočí na prvú nájdenú a Esc hľadanie zruší.
Pri dvadsiatich obrazovkách je to rýchlejšie než klikanie.

Dole sú štyri ikony: *Sprievodca*, *Príručka*, *Terminál* a *Môj profil*.
Tlačidlo **Strom** v páse kariet celý panel schová, keď treba na mriežku
viac miesta.

## 4.2 Pás kariet

Hore je **pás kariet** – rovnaké ovládanie, aké poznáte z Heliosu. Karty
sú štyri a vždy v tom istom poradí:

| Karta | Čo je na nej |
|---|---|
| **HELIOS** | samotný program – nástenka, sprievodca, príručka, terminál, prepnutie spoločnosti, odhlásenie |
| **Prehľad** | ovládanie zoznamu, ktorý máte pred sebou; na každej obrazovke rovnaké |
| **Akcie** | to, čo vie práve táto obrazovka – tlač dokladu, etikety, terminál, súvisiace prehľady |
| **Systém** | nastavenia a dohľad; vidí ju len ten, kto na ňu má právo |

Prechádzanie po moduloch je v strome vľavo, v páse sa už neopakuje.
Karta, ktorú si vyberiete, vám zostane aj po prechode na inú obrazovku –
pás sa sám nevracia na *Prehľad*.

Po otvorení obrazovky je aktívna karta **Prehľad**, pretože s mriežkou sa
pracuje najčastejšie. V každej skupine je prvé tlačidlo veľké s ikonou nad
textom, ostatné malé v dvoch radoch. Zosvetlené tlačidlo znamená, že úkon
tu nemá čo robiť – napríklad *Nový* v prehľade všetkých typov dokladov,
kde systém nevie, aký doklad by mal založiť. Šípka vpravo pás zbalí a
systém si to zapamätá.

### Karta Prehľad

| Skupina | Tlačidlá |
|---|---|
| **Základné** | *Nový*, *Oprava*, *Zrušiť*, *Obnoviť* |
| **Zostavy** | *Nastav* (ktoré stĺpce vidieť), *Uložené zostavy*, *Jednoduchý rýchly filter*, *Kontingenčné tabuľky* (zoskupenie) |
| **Výstupy dát** | *Tlač*, *MS Office* (export do Excelu), *Export* |
| **Ostatné** | *Nájsť* |
| **Akcie** | *Strom* – schová alebo vráti ľavý panel |

*Oprava* a *Zrušiť* pracujú s **označeným riadkom**. Riadok sa označí
kliknutím; keď nie je označený žiadny, systém to pripomenie hláškou dole.
*MS Office* vyexportuje presne to, čo máte pred sebou – aj s filtrom,
ktorý je práve nastavený.

## 4.3 Mriežka

Zoznamy sa ovládajú všade rovnako:

| Úkon | Ako |
|---|---|
| označiť riadok | kliknutie; šípky hore/dole posúvajú, Enter otvorí |
| otvoriť záznam | dvojklik na riadok, alebo *Prehľad → Oprava* |
| zoradiť | ťuknutie na hlavičku stĺpca, druhé obráti poradie |
| filtrovať | dva riadky pod hlavičkou – hore spôsob porovnania, dole hodnota |
| vybrať stĺpce | pravé tlačidlo na hlavičke, alebo *Prehľad → Nastav* |
| zoskupiť | potiahnutie hlavičky do pásu nad mriežkou, alebo *Kontingenčné tabuľky* |
| akcie riadku | pravé tlačidlo nad riadkom |

### Filtrovanie so spôsobom porovnania

Nad každým stĺpcom je voľba, ako sa má hodnota porovnávať. Predvolené je
*začína na*, pretože tak sa najčastejšie hľadá kód alebo názov.

| Voľba | Nájde |
|---|---|
| začína na | všetko, čo sa začína napísaným textom |
| obsahuje | text kdekoľvek v hodnote |
| sa rovná / nerovná sa | presnú zhodu, prípadne všetko ostatné |
| končí na | koniec hodnoty |
| je väčšie / menšie ako | čísla, množstvá, ceny aj dátumy |
| je prázdne / nie je prázdne | nevyplnené, prípadne vyplnené políčka |

Pri číselných porovnaniach sa hodnota prevedie na číslo, takže *je väčšie
ako 100* funguje aj na stĺpec s cenou „1 250,00 €". Diakritika a veľké
písmená sa pri porovnávaní neriešia – *vrut* nájde aj *Vŕtaný*.

Tlačidlo *Jednoduchý rýchly filter* oba riadky schová a zároveň zruší
všetko, čo je nafiltrované.

### Úprava skladovej karty

Karta má cez dvadsať políčok, preto je formulár rozdelený na prepínacie
karty — *Základné údaje*, *Ceny a DPH*, *Sklad*, *Vlastnosti*. Na
obrazovke je naraz jeden okruh údajov. Medzi kartami sa prepína kliknutím
alebo šípkami vľavo/vpravo, keď je karta zameraná.

Uloží sa vždy celý formulár, nielen otvorená karta. Keď na niektorej
karte niečo chýba, systém po stlačení *Uložiť* sám prepne na ňu, postaví
kurzor do chybného políčka a kartu označí červeným — nestane sa, že by
tlačidlo zdanlivo nereagovalo. Naposledy otvorená karta sa pamätá, takže
po uložení pokračujete tam, kde ste boli.

### Uložené zostavy

Keď si nastavíte stĺpce, zoradenie, zoskupenie **a filtre** tak, ako ich
potrebujete, *Prehľad → Uložené zostavy → Uložiť túto zostavu* si to
zapamätá pod menom, ktoré zadáte. Zostava si pamätá aj to, čo je
nafiltrované – po jej otvorení teda vidíte presne ten výber, pre ktorý
ste si ju robili, nielen poprehadzované stĺpce.

V okne pri ukladaní sa zároveň určí, **kto zostavu uvidí**:

| Voľba | Kto ju vidí |
|---|---|
| *Len ja* | nikto okrem vás |
| *Všetci v spoločnosti* | každý, kto má prístup na túto obrazovku |
| *Vybraní ľudia* | vy a tí, ktorých v zozname zaškrtnete |

Prístup sa dá zmeniť aj neskôr – v ponuke *Uložené zostavy* je pri každej
vašej zostave ozubené koliesko. Hviezdičkou sa zostava označí ako tá,
ktorá sa použije hneď po otvorení obrazovky, krížikom sa zmaže. Meniť a
mazať môže len ten, kto zostavu vytvoril; kolegovi sa v zozname ukáže
s jeho menom v zátvorke a môže si ju len otvoriť.

Zostavy sú uložené na serveri, takže ich máte aj na inom počítači. Keď
server práve nie je dostupný, uloží sa zostava aspoň do prehliadača a
systém na to upozorní.

Nastavenie stĺpcov a zoskupenia si prehliadač pamätá pre každú obrazovku
zvlášť aj bez ukladania, takže sa po návrate nemusí nastavovať znova.
Súhrnné riadky dole sa nefiltrujú ani nezoraďujú – vždy zostávajú na
mieste. Stĺpec s tlačidlami sa nedá triediť ani filtrovať, nie je v ňom
čo porovnávať.

\newpage

# 5. Číselníky

Číselníky sú základ – bez nich sa nedá vystaviť doklad.

## 5.1 Sklady

Sklad je miesto, kde tovar fyzicky leží. Väčšine firiem stačí jeden; viac ich
má zmysel pri oddelených prevádzkach alebo pri sklade reklamácií.

*Číselníky → Sklady*. Jeden sklad môže byť označený ako predvolený.

## 5.2 Lokácie

Lokácia je konkrétny regál, polica alebo paleta. Bez nej systém vie len to,
že tovar „je na sklade", nie kde ho hľadať.

Pri zakladaní sa dajú použiť **rozsahy**: zápis `A1.01.01–A2.05.05` vytvorí
naraz všetky lokácie medzi nimi. Pred vytvorením systém ukáže náhľad
a počet, aby ste si omylom nezaložili tisícky regálov.

> Lokácia s kódom `-` má v systéme zvláštny význam: znamená „bez umiestnenia".
> Pri príjme sa na ňu nedá naskladniť – taký tovar by v hale nikto nenašiel.

## 5.3 Skladové karty (tovar)

*Číselníky → Tovar*. Karta obsahuje:

- **kód** – vaše interné označenie, musí byť jedinečné
- **názov**, **merná jednotka**, **sadzba DPH**
- **nákupná a predajná cena** – nákupnú systém priebežne prepočítava sám
- **minimálna a maximálna zásoba** – podklad pre návrh objednávky
- **balenie** – koľko kusov je v kartóne
- **hlavný dodávateľ** – podľa neho sa delí návrh objednávky
- **sledovanie šarží** – zapnite pri tovare s expiráciou
- **čiarové kódy** – ľubovoľný počet, každý s údajom koľko MJ predstavuje
- **ceny dodávateľov** – s históriou a množstvennými pásmami

Pri stovkách položiek ich nezadávajte ručne – použite import z Excelu
(kapitola 11).

## 5.4 Partneri

Dodávatelia a odberatelia, ktorí sa objavia na dokladoch. U dodávateľa je
dôležitý **e-mail** – bez neho sa nedá odoslať objednávka.

## 5.5 Číselné rady

Určujú formát čísel dokladov, napríklad `PR2026-00001`. Každý typ dokladu
má vlastný rad. Číslo sa prideľuje atomicky, takže ani pri súbežnej práci
viacerých ľudí nevzniknú duplicity.

\newpage

# 6. Doklady

## 6.1 Typy dokladov

| Skratka | Názov | Čo robí so zásobou |
|---|---|---|
| PR | Príjemka | pridáva |
| VY | Výdajka | odoberá |
| PP | Prevodka | presúva medzi skladmi |
| VO | Vratka od odberateľa | pridáva (reklamácia, vrátený tovar) |
| VD | Vratka dodávateľovi | odoberá (vadný tovar ide späť) |
| IP | Inventúrny prebytok | pridáva (výsledok inventúry) |
| IM | Inventúrne manko | odoberá (výsledok inventúry) |

## 6.2 Tri stavy dokladu

Toto je najdôležitejší koncept celého systému.

**Rozpracovaný** – doklad sa dá ľubovoľne meniť, mazať riadky, prepisovať
množstvá. So zásobou nerobí nič.

**Potvrdený** – doklad je hotový a čaká na realizáciu. Výdajka a prevodka
v tomto stave **rezervujú** zásobu, aby ju medzitým nikto nevydal.

**Zrealizovaný** – doklad zmenil stav skladu. Opraviť sa dá už len stornom.

> **Prečo sa zrealizovaný doklad nedá upraviť.** História musí sedieť.
> Keby sa dal spätne prepísať, nikdy by ste nevedeli, či stav zásob
> zodpovedá tomu, čo sa naozaj stalo. Storno nie je mazanie – je to
> protipohyb, ktorý pôvodný doklad ponechá v histórii.

## 6.3 Vytvorenie dokladu

*Doklady → Nový príjem / výdaj / prevod*. V hlavičke vyberiete sklad,
partnera a dátum, do riadkov tovar s množstvom a cenou.

Užitočné drobnosti:

- tovar sa hľadá napovedaním podľa kódu, názvu aj EAN
- riadok sa dá **rozdeliť** na viac lokácií
- pri prevodke sa zadáva aj **cieľová lokácia**
- súčty sa prepočítavajú priebežne

## 6.4 Rezervácie

Potvrdením výdajky alebo prevodky sa tovar rezervuje. Rezervácia sa uvoľní
pri realizácii, storne, vrátení dokladu do rozpracovania aj pri jeho zmazaní.

Rezervácia **nie je len informatívna**. Pri realizácii výdaja sa kontroluje
a doklad sa odmietne, ak by siahol na kusy rezervované iným dokladom:

```
Zásoba je rezervovaná: Skrutka M8 – na sklade 100,
z toho rezervované 30, voľné iba 70 (požadované 100).
Rezervuje: VY2026-00042.
```

Vlastnú rezerváciu si doklad neblokuje – pred realizáciou ju uvoľní.

## 6.5 Uzávierka obdobia

*Správa → Spoločnosť → Uzávierka*. Zamkne doklady staršie než zvolený dátum –
nedajú sa realizovať ani stornovať. Používajte ju po odovzdaní podkladov
účtovníčke, inak sa vám môžu meniť už uzavreté mesiace.

\newpage

# 7. Objednávky u dodávateľa

## 7.1 Stavy objednávky

```
DRAFT (rozpracovaná) → SENT (odoslaná) → PARTIAL (čiastočne dodaná)
                                       → COMPLETED (dodaná)
                                       → CANCELLED (zrušená)
```

## 7.2 Návrh z podlimitných zásob

*Objednávky → Nová → Návrh z podlimitných zásob*. Systém nájde tovar pod
minimálnou zásobou a navrhne doplnenie po maximum. Návrh je **rozdelený
podľa hlavných dodávateľov**, takže vidíte, čo objednať u koho.

Keď má objednávka nastaveného dodávateľa, predvolene sa zaškrtnú len jeho
položky – ostatné si objednáte samostatnou objednávkou.

## 7.3 Cenník dodávateľov

Na karte tovaru je panel *Ceny dodávateľov*. Každý dodávateľ môže mať vlastnú
cenu, voliteľne množstevnú (od 100 ks lacnejšie). Pri zadaní novej ceny sa
predchádzajúca automaticky ukončí dňom pred jej platnosťou – vzniká **história**,
takže viete, za koľko ste tovar kupovali vlani.

Dá sa uložiť aj kód tovaru u dodávateľa; ten sa použije v e-maile objednávky.

## 7.4 Odoslanie e-mailom

V detaile objednávky tlačidlo *Odoslať e-mailom*. Odošle sa textová podoba
so zoznamom položiek, množstvami, cenami, termínom a adresou dodania.
Objednávka v stave *Rozpracovaná* sa odoslaním prepne na *Odoslanú*.

Vyžaduje nastavené odosielanie pošty (kapitola 18.3).

## 7.5 Príjemka z objednávky

Tlačidlo *Vytvoriť príjemku* predvyplní zostávajúce množstvá a doklad naviaže
na objednávku. Po jeho realizácii sa prepočíta dodané množstvo a stav
objednávky. Storno príjemky objednávku vráti späť na *čiastočne dodanú*.

Príjemku sa dá vytvoriť aj priamo z terminálu – skladník naskenuje číslo
objednávky a začne prijímať.

\newpage

# 8. Zásoby, pohyby a oceňovanie

## 8.1 Stav zásob

*Sklad → Zásoby*. Stav sa eviduje v najjemnejšom členení:

```
sklad → lokácia → tovar → šarža
```

Pre každú kombináciu systém vedie množstvo, rezervované množstvo,
priemernú cenu, dátum expirácie a čas posledného pohybu.

## 8.2 Oceňovanie váženým priemerom

Pri každom príjme sa cena prepočíta:

```
nová priemerná cena = (stav × stará cena + prijaté × nákupná cena)
                      ÷ (stav + prijaté)
```

Príklad: 100 ks za 10 € a potom 100 ks za 20 € dá priemernú cenu 15 €.
Výdaj cenu **nemení** – odpisuje sa priemernou cenou.

> Do nákupnej ceny nezasahujte ručne, pokiaľ presne neviete, čo robíte.
> Prepíšete tým základ, z ktorého sa počíta hodnota celého skladu.

## 8.3 FEFO a FIFO

Pri výdaji tovaru so šaržami systém navrhne šaržu s **najbližšou expiráciou**
(FEFO – First Expired, First Out). Ak tovar expiráciu nemá, použije sa
poradie podľa dátumu príjmu (FIFO).

Návrh je odporúčanie, nie príkaz – skladník môže vybrať inú šaržu, ak je
na to dôvod.

## 8.4 História pohybov

*Sklad → História pohybov*. Každý pohyb obsahuje: čo, koľko, odkiaľ, kam,
kedy, kto a na základe akého dokladu. Nič sa nemaže ani neprepisuje.

Typy pohybov zodpovedajú typom dokladov, plus **Presun lokácie** (PL),
ktorý vzniká pri premiestnení v rámci skladu.

## 8.5 Presun medzi lokáciami

*Sklad → Presun lokácií*, v termináli *Zmena umiestnenia*.

Nie je to doklad – celkové množstvo na sklade sa nemení, mení sa len
umiestnenie. V histórii vzniknú dva pohyby typu PL (výdaj zo zdroja,
príjem na cieľ), takže je dohľadateľné, kto a kedy tovar presunul.

**Rezervované kusy zostávajú na pôvodnej lokácii** – potvrdený doklad s nimi
počíta práve tam. Presúva sa len voľné množstvo.

\newpage

# 9. Inventúra

## 9.1 Priebeh

1. *Sklad → Inventúra → Nová*. Vyberiete sklad a dátum.
2. Systém vygeneruje položky – všetko, čo na sklade podľa evidencie je.
3. Skladníci počítajú – v termináli voľbou *6-Inventúra* (kapitola 16)
   alebo na papieri.
4. Zapíšu sa napočítané množstvá.
5. Uzavretím inventúry vzniknú doklady IP (prebytok) a IM (manko).
   Uzavrieť sa dá aj priamo z terminálu tlačidlom *Generuj*.

## 9.2 Slepá inventúra

Pri zakladaní je **predvolene zapnutá** voľba *Slepá inventúra*. Počítajúci
potom nevidí, koľko tovaru „má byť" – ani v termináli, ani v plnej verzii.
Systémový stav aj rozdiel sa odhalia až **po zapísaní** napočítaného množstva.

> **Prečo na tom záleží.** Keď skladník vidí *systém 40*, nepočíta – potvrdzuje.
> Inventúra tým stráca zmysel. Pri slepej inventúre je zároveň vypnuté
> hromadné *Zvyšok sedí so systémom*, inak by sa dala obísť jedným ťuknutím.

Inventúry so slepým režimom sú v zozname označené ikonou prečiarknutého oka.

\newpage

# 10. Prehľady a export

## 10.1 Dostupné prehľady

| Prehľad | Čo ukáže |
|---|---|
| Podlimitné zásoby | tovar pod minimom, podklad pre objednávku |
| Ležiaky | tovar bez pohybu dlhšie než zvolený čas |
| Obrátkovosť | ako rýchlo sa tovar otáča |
| Hodnota skladu | ocenenie zásob k dátumu |
| Pohyby za obdobie | súhrn príjmov a výdajov |
| Výkon obsluhy | koľko kto vybavil |
| Expirácie | čo sa blíži ku koncu trvanlivosti |

## 10.2 Výkon obsluhy

Prehľad ukazuje doklady, riadky, množstvo, minúty na doklad, riadkov za
hodinu, storná a počet dokladov, kde sa skutočnosť líšila od predpisu.

> **Ako čísla čítať.** *Min. na doklad* je rozpätie medzi prvým a posledným
> skenom; doklady s jediným riadkom sa do priemeru nerátajú. Vysoký počet
> úprav nemusí znamenať chybu skladníka – častejšie ukazuje na nepresné
> zadania z kancelárie alebo nepresný stav zásob. Kusový výdaj a paletový
> príjem sa porovnávať nedajú. Je to podklad na rozhovor, nie hodnotenie.

## 10.3 Export

Takmer každý zoznam má v páse kariet tlačidlo *MS Office* – tovar,
zásoby, pohyby, doklady (aj s položkami) a všetky prehľady. Stiahne sa
zošit `.xlsx`, ktorý sa otvorí dvojklikom: hlavička je tučná a zamrznutá,
nad stĺpcami je zapnutý filter, čísla sú čísla a dátumy dátumy, takže sa
s nimi dá rovno počítať a triediť. Exportuje sa presne to, čo máte na
obrazovke – aj s nastaveným filtrom.

Jediná výnimka je *Podklad pre prepravcu* v expedícii: ten zostáva CSV,
pretože ho načítava systém prepravcu, nie človek.

\newpage

# 11. Tlač a etikety

## 11.1 Tlač dokladu

Formát A4 s hlavičkou, položkami, rekapituláciou DPH a podpisovými poľami.
Číslo dokladu je vytlačené aj ako čiarový kód Code128, takže sa doklad dá
v termináli otvoriť naskenovaním.

Voľby: *Originál + kópia*, stornovaný doklad dostane vodoznak STORNO.

## 11.2 Dodací list bez cien

Vodičovi ani príjemcovi sa nákupné ceny ukazovať nemajú. Tlačidlo
*Dodací list* vytlačí doklad bez cien, DPH aj súčtového bloku; namiesto nich
pribudne stĺpec *Prevzal / poznámka* na ručné odškrtávanie. Zostáva celkové
množstvo a počet položiek.

## 11.3 Etikety

**Lokácie** – *Číselníky → Lokácie → Etikety*. Tri veľkosti, filter podľa zóny.

**Tovar** – *Číselníky → Tovar → Etikety*. Kód sa vytlačí ako Code128
z EAN alebo interného kódu.

\newpage

# 12. Import z Excelu

*Nástroje → Import*. Systém číta `.xlsx` aj `.csv` natívne, bez knižníc.

| Typ importu | Na čo slúži |
|---|---|
| Skladové karty | hromadné založenie tovaru |
| Partneri | dodávatelia a odberatelia |
| Počiatočné stavy | čo na sklade leží dnes |
| Položky dokladu | riadky do rozpracovaného dokladu |
| Inventúra | napočítané množstvá z papiera |

Postup je vždy rovnaký: nahráte súbor, systém ukáže **náhľad s kontrolou**
(zelené prejdú, červené nie, s uvedením dôvodu) a až po potvrdení sa dáta
zapíšu. Chybné riadky sa dajú stiahnuť späť do Excelu, opraviť a nahrať znova.

\newpage

# ČASŤ III — PRÁCA V HALE

# 13. Terminál

## 13.1 Spustenie

Terminál beží na adrese `.../scan/`. Funguje v prehliadači telefónu alebo
ručnej čítačky – nič sa neinštaluje.

Dá sa pridať na plochu a spúšťať ako aplikácia; v menu sa objaví tlačidlo
*Nainštalovať na plochu* (podrobnosti v kapitole 17).

## 13.2 Ovládanie

Rozhranie je navrhnuté pre prácu v rukaviciach a v zlom svetle:

- veľké sivé tlačidlá s čiernym textom
- zelená hlavička tabuliek, **oranžový vybraný riadok**
- spodné lišty držia dolný okraj obrazovky – na *Späť* sa vždy dosiahne
- päta ukazuje prihláseného a aktívny sklad

**Výber v tabuľke** je všade rovnaký: jedno ťuknutie riadok označí,
**dvojité ťuknutie ho potvrdí**. Tlačidlá pod tabuľkou (*Výber*, *Vykryť*,
*Presun*, *Zrušiť*) pracujú vždy s práve označeným riadkom – prepnú sa
hneď, ako ťuknete na iný.

**Hlavička tabuľky zoradí zoznam.** Prvé ťuknutie zoradí vzostupne, druhé
zostupne. Pri kontrole sa hodí zostupné poradie – posledný záznam je hore.
Funguje na ľubovoľný stĺpec.

Nad tabuľkou je lišta `<<` · názov a počet · `F` · `>>`. Počet sa číta
ako *(celkom) [zobrazené]*, takže `(50) [31]` znamená 50 položiek, z toho
31 prejde cez zapnutý filter. Tlačidlo `F` filter zapína a vypína.

**Klávesnica nevyskakuje.** Skenovacie pole je pripravené pre pripojenú
čítačku a systémovú klávesnicu nevyvoláva – obrazovku nič nezakryje.

## 13.3 Hlavné menu

```
1-Príjem..        2-Výdaj..
3-Objednávka..    4-Inventúra
5-Zmena umiest..  6-Prevod..
7-Kontrola..      8-Dokumenty..
9-Zmena skladu    10-Odhlásenie
```

Každá dlaždica má ikonu, aby sa menu dalo prečítať aj letmým pohľadom.
Voľby, na ktoré obsluha nemá právo, zostávajú viditeľné a zošednuté –
skladník vidí rovnaké menu ako kolega a vie sa opýtať, prečo mu niečo nejde.

**Farba tlačidla hovorí, čo sa stane**, skôr než si skladník prečíta nápis:

| Farba | Význam |
|---|---|
| zelená | potvrdiť – *OK*, *Výber*, *Generuj* |
| oranžová | späť |
| červená | zrušiť, zmazať |
| sivá | ostatné voľby; svetlosivá = nedostupné |

*Príjem* a *Výdaj* otvárajú podmenu, nie rovno zoznam dokladov –
rovnako ako v SD Clientovi.

Čísla sú **klávesové skratky** – na čítačke s fyzickou klávesnicou stačí
stlačiť číslo. Číslovanie sa prispôsobí právam, takže rad je vždy súvislý.

\newpage

# 14. Príjem a výdaj v termináli

## 14.1 Výber dokladu

*Príjem → Kontrola príjmu*, resp. *Výdaj → Kontrola výdaja*.
Zobrazia sa doklady, ktoré má prihlásený skladník **rozpracované**.

| Tlačidlo | Čo ukáže |
|---|---|
| **Nový** | doklady, ktoré ešte nikto neotvoril |
| **Všetky rozprac.** | doklady rozpracované kýmkoľvek |
| **Výber** | otvorí označený doklad |
| **Zrušiť** | vymaže všetky skeny na označenom doklade |

*Zrušiť* vráti aj rozdelené riadky do pôvodných, takže doklad je presne
v stave, v akom prišiel z kancelárie.

Doklad sa dá otvoriť aj naskenovaním jeho čiarového kódu z tlače.

## 14.2 Skenovanie

Doklad sa otvára **priamo na skenovacej obrazovke**. Hore je detail aktuálnej
položky – umiestnenie, kód, názov, naskenované/plánované množstvo a pozícia
`(3/75)`. Pod ním štyri tlačidlá:

| Tlačidlo | Funkcia |
|---|---|
| `<-` `->` | listovanie všetkými položkami dokladu |
| `+` | pripočíta, ako keby sa položka naskenovala znova |
| `…` | výber lokácie pre túto položku |

Po otvorení dokladu sa terminál postaví na **prvú nevybavenú** položku.

## 14.3 Riadený výber pri výdaji

Výdajka a prevodka sa neotvárajú na zozname položiek, ale na **trase výberu**.
Terminál si pri otvorení spočíta mapu skladu a povie skladníkovi, kam ísť:

```
Umiestnenie:  C19.1.a1.01      ← veľkým modrým písmom
600 UVC_6HR
Pedal FP-803
Množ.:  40 ks           (1/12)
Šarža:  L2026-03  exp. 31.03.2027
```

Zásoby sa prechádzajú v poradí **lokácia predpísaná kanceláriou → najskôr
expirujúca šarža (FEFO) → najstarší príjem (FIFO)** a kroky sa zoradia podľa
kódu regálu, aby sa hala prešla jedným ťahom. Keď jedna položka leží na
viacerých regáloch, rozpadne sa na toľko krokov, koľko je regálov.

Pod detailom sú štyri tlačidlá: celá trasa, `+`, výber inej lokácie
a prechod na listovanie položkami dokladu. Z listovania sa späť k riadenému
výberu vráti tlačidlo *Späť na riadený výber*.

*Funkcie → Trasa výberu* ukáže celú trasu naraz; hotové kroky sú zelené.

> **Keď tovar na sklade chýba**, terminál to napíše hneď na skenovacej
> obrazovke – aj s tým, koľko a čoho chýba. Doklad sa dá vybaviť čiastočne
> a zvyšok rieši kancelária.

## 14.4 Automat

Pri skenovacom poli je prepínač *Automat*, **predvolene vypnutý**:

- **vypnutý** – po každom skene sa terminál opýta na množstvo
- **zapnutý** – sken rovno odpíše celé zostávajúce množstvo

## 14.5 Zadanie množstva

Obrazovka ukazuje kód a názov tovaru, celkové množstvo na sklade a pod tým
polia v tomto poradí:

| Pole | Kedy sa vypĺňa |
|---|---|
| **Šarža** s tlačidlom `…` | pri príjme tovaru vedeného po šaržiach; `…` ponúkne šarže, ktoré už na sklade sú |
| **Dátum expirácie** | pri príjme; práve podľa neho sa potom vydáva (FEFO) |
| **Popis šarže** | pri príjme, voliteľný |
| **Umiestnenie** s tlačidlom `…` | vždy; výber ponúka najprv regály, kde tovar leží |
| **Množstvo** s údajom *Požiadavka* | vždy |

Výber umiestnenia má prepínač **Zobraziť všetky umiestnenia** /
**Zobraziť len živé umiestnenia** – predvolene sa ponúkajú len regály,
na ktorých tovar naozaj je.

> **Tovar vedený po šaržiach sa bez šarže neprijme.** Bez nej by systém
> nevedel, čo vydať ako prvé, a FEFO by stratilo zmysel.

**Pri príjme musí byť zadaný skutočný regál.** Naskladnenie bez umiestnenia
alebo na kód `-` systém odmietne – taký tovar by v hale nikto nenašiel.

Po vybavení položky sa terminál automaticky posunie na nasledujúcu nevybavenú.

## 14.6 Delenie na viac lokácií

Skladník nič neprepína – zadá množstvo a systém si odvodí, čo sa deje:

| Zadané | Lokácia | Čo sa stane |
|---|---|---|
| ≥ zostáva | ľubovoľná | riadok je hotový |
| < zostáva | iná než na riadku | časť sa uloží tam a terminál sa vráti so zvyškom |
| < zostáva | tá istá | len čiastočný odpis, riadok sa nedelí |

Príjem 100 ks tak vybavíte tromi zadaniami (60 na A-01, 30 na B-02,
10 na C-05) bez jediného prepínača. Rozdelené riadky sú v *Položkách dokladu*
označené a dajú sa dodatočne upraviť.

## 14.7 Skenovanie balení

Ak má tovar čiarový kód kartóna s údajom „12 MJ", naskenovaním kartóna sa
započíta rovno 12 kusov. Dá sa skenovať opakovane; posledný sken sa oreže
tak, aby sa neprekročilo plánované množstvo.

## 14.8 Funkcie a oprava

Tlačidlo *Funkcie* otvorí menu dokladu:

| Voľba | Čo robí |
|---|---|
| Informácie hlavičky | číslo dokladu, zdrojový doklad, organizácia, priebeh |
| Položky príjemky / výdajky | všetky riadky dokladu s filtrom |
| Nasnímané položky (N) | len to, čo už bolo naskenované – množstvo, MJ, šarža a regál, s tlačidlami *Zrušiť* a *Oprava* |
| Trasa výberu | pri výdaji celá trasa naraz, hotové kroky zelené |
| Nasnímané položky Σ | súčet za celý doklad, jeden riadok na tovar |
| Nenasnímané (N) | čo ešte zostáva |
| Oprava položky | otvorí aktuálnu položku na opravu množstva alebo lokácie |
| Zrušiť sken položky | po potvrdení *Zmazať položku? …* vynuluje riadok |
| Korekcia umiestnenia | preskočí do zmeny umiestnenia |
| Zrušiť všetky skeny | vráti doklad do stavu, v akom prišiel |

Dole sú *Generuj*, *Odložiť doklad* a *Späť*. Na skenovacej obrazovke
otvára toto menu tlačidlo s tromi čiarkami (☰), rovnako ako v SD Clientovi.

**Zoznam položiek dokladu** má stĺpce `#`, *Množstvo*, *Nasnímané*,
*Zostáva*, *MJ*, *Reg. číslo*, *Názov* a *Lokácia*. Tlačidlo `F` v hlavičke
zobrazí len nenasnímané položky.

Pod zoznamom sú dve tlačidlá na vybavenie bez skenovania:

- **Vykryť** – označený riadok sa zapíše tak, ako keby sa naskenoval
- **Vykryť všetky nenasnímané** – to isté naraz pre celý doklad

> **Pri výdaji sa nevykrýva naslepo.** Systém najprv overí, či je tovar
> naozaj na sklade. Keď nie je, vykrytie odmietne a napíše, ktorý tovar
> chýba – inak by do dokladu zapísal množstvo, ktoré v regáli nie je.

## 14.9 Ukončenie dokladu

Tlačidlo *Generuj*. Terminál porovná naskenované množstvá s dokladom:

- **všetko sedí** → *Ukončiť a zaskladniť*
- **niečo nesedí** → vypíše rozdiely a ponúkne *Prevziať skutočné a ukončiť*;
  doklad sa upraví na naskenované množstvá a riadky bez naskenovania sa odstránia

Kto má právo realizovať, tomu sa doklad zaúčtuje do zásob. Kto ho nemá,
odovzdá doklad vedúcemu.

\newpage

# 15. Zmena umiestnenia

Premiestnenie tovaru v rámci jedného skladu.

```
čaká sa na sken
 ├ naskenovaný TOVAR   → okno s informáciami
 │                        · Umiestnenie – odkiaľ (len regály, kde tovar je)
 │                        · Umiestnenie – kam
 │                        · Množstvo (predvyplnené voľným množstvom)
 │                        OK vľavo dole, Späť vpravo
 └ naskenovaná LOKÁCIA → výpis obsahu ako tabuľka
                          · ťuknutím sa presúva konkrétna položka
                          · alebo sa presunie celý obsah naraz
```

Pri výbere cieľa sú **voľné regály hore** – systém ponúka najskôr prázdne
miesta.

# 16. Kontrola

Kontrola je v hale najpoužívanejšia časť terminálu. Odpovedá na štyri
otázky a bez nej sa chyba odhalí až pri inventúre.

```
1-Kontrola čiarového kódu tovaru
2-Kontrola umiestnenia tovaru
3-Kontrola tovaru na umiestnení
4-Rozpracované doklady
5-Späť
```

## 16.1 Kontrola čiarového kódu tovaru

Odpovedá na otázku **„čo je to za tovar a koľko ho je"**. Obrazovka má
tri stavy:

1. **Vstup** – prázdne pole, tlačidlo *Umiestnenia* je zošednuté, lebo
   sa ešte nehľadalo.
2. **Karta tovaru** – po naskenovaní sa pole podfarbí zeleno a pod ním
   sa ukáže reg. číslo, názov, *Skladom*, *Objednané* (čo je u dodávateľa
   objednané a ešte nedodané) a stav na všetkých skladoch. Keď je časť
   zásoby rezervovaná, rozpíše sa aj *Voľné*.
3. **Umiestnenia** – tlačidlo *Umiestnenia* vypíše regály na aktívnom
   sklade aj so šaržami. Súčet riadkov sedí na údaj *Skladom*.

## 16.2 Kontrola umiestnenia tovaru

Odpovedá na otázku **„kde všade ten tovar leží"** a ide **naprieč
skladmi**, nielen po aktívnom. Má navyše stĺpec *Šarža* a pod tabuľkou
súčty po skladoch. Riadky aktívneho skladu sú podfarbené.

Keď hľadanie nevráti nič, skontrolujte kód a zopakujte ho – ide o ten
istý postup ako v SD Clientovi.

## 16.3 Kontrola tovaru na umiestnení

Odpovedá na otázku **„čo leží na tomto regáli"**. Naskenujte etiketu
regálu. Zoznam má stĺpce `#`, *Reg. číslo*, *Názov*, *Šarža*, *Množstvo*
a *MJ*. Pod ním:

| Tlačidlo | Použitie |
|---|---|
| **Presun** | preskladní označenú položku inam |
| **Oprava** | otvorí kartu označeného tovaru |
| **+** | pridá tovar na umiestnenie |
| **Iná lokácia** | návrat na skenovanie regálu |

Dostupnosť tlačidiel závisí od práv prihláseného používateľa.

## 16.4 Rozpracované doklady

Vypíše doklady, ktoré prihlásený používateľ otvoril a nedokončil, vrátane
rozpracovanej inventúry. Tlačidlo *Všetky rozprac.* prepne na doklady
rozpracované kýmkoľvek.

Je to kontrola po každej operácii: **ak sa stav po operácii nezmenil,
doklad pravdepodobne zostal rozpracovaný.**

\newpage

# 17. Inventúra v termináli

Inventúru zakladá kancelária (kapitola 8), v hale sa iba počíta. Terminál
ju vedie rovnako ako príjem či výdaj, takže skladník nemusí prepínať
myslenie.

## 17.1 Výber inventúry

Po vstupe sa zobrazia **rozpracované inventúry** aktívneho skladu so
stĺpcami `#`, *Číslo*, *Sklad* a *Inventúra* (vrátane postupu
„spočítaných / celkom"). Slepá inventúra je označená.

| Tlačidlo | Čo robí |
|---|---|
| **Nový** | inventúry, ktoré ešte nikto nezačal počítať |
| **Všetky inventúry** | obidve skupiny |
| **Výber** | otvorí označenú inventúru |
| **Zrušiť** | vymaže všetky zápisy na označenej inventúre |

Pri prvom otvorení si terminál sám pripraví položky zo stavu skladu
a inventúra prejde do stavu *Počíta sa*.

## 17.2 Počítanie

```
naskenuj REGÁL
 └ naskenuj TOVAR  → Umiestnenie (pevné) · Množstvo · OK
                      · po zápise skočí na ďalšiu nespočítanú položku regálu
                      · iný regál sa naskenuje kedykoľvek, lokácia sa prepne
                      · neznámy tovar sa zapíše ako NÁLEZ
```

Hore je regál a počet spočítaných položiek, pod ním aktuálna položka.
Tlačidlá `<-` a `->` listujú položkami regálu, `…` otvorí celý zoznam
a *Iný regál* sa vráti na skenovanie regálu.

> **Slepá inventúra nikde neukáže systémový stav.** Ani na karte položky,
> ani v zozname. Počítajúci musí napísať, koľko naozaj napočítal – inak
> by sa čísla len odklikali a inventúra by nič neoverila.

## 17.3 Funkcie inventúry

| Voľba | Čo robí |
|---|---|
| Informácie hlavičky | číslo, sklad, dátum, spôsob, priebeh, prebytok a manko |
| Položky inventúry | všetky riadky s filtrom `F` na nespočítané |
| Nasnímané položky (N) | len spočítané, s možnosťou opravy |
| Nasnímané položky Σ | súčet za celú inventúru, jeden riadok na tovar |
| Zmena regálu | vráti sa na skenovanie regálu |
| Zrušiť zápis položky | vynuluje zápis na aktuálnej položke |

V zozname položiek sú navyše **Vykryť** a **Vykryť všetky nespočítané** –
zapíšu systémový stav bez počítania. Pri slepej inventúre sú zošednuté.

## 17.4 Ukončenie

Tlačidlo *Generuj* je dostupné, až keď je spočítané všetko. Ukáže, koľko
položiek má prebytok a koľko manko, a po potvrdení vytvorí doklady
inventúrneho prebytku a manka a rovno ich zrealizuje na sklad.

Rozpracovanú inventúru možno kedykoľvek **odložiť** a vrátiť sa k nej.

\newpage

# 18. Terminál ako aplikácia (PWA)

Terminál sa dá nainštalovať na plochu a spúšťať bez panela prehliadača –
na displeji zostane viac miesta na zoznamy.

V hlavnom menu sa objaví tlačidlo *Nainštalovať na plochu* (Android/Chrome),
na iOS sa použije *Pridať na plochu* v ponuke prehliadača.
Inštalácia vyžaduje **HTTPS** (výnimkou je `localhost`).

> **Zámerne to nie je plne offline aplikácia.** Ukladá sa len vzhľad
> (CSS, JavaScript, ikony), aby sa terminál spustil okamžite aj pri slabom
> signáli. Doklady a zásoby idú **vždy zo servera** – so starými číslami by
> skladník robil chyby. Pri výpadku sa zobrazí zrozumiteľná stránka a skeny
> podrží fronta v prehliadači, ktorá ich odošle po obnovení spojenia.

\newpage

# ČASŤ IV — SPRÁVA A ÚDRŽBA

# 19. Nastavenia (config.php)

Všetky nastavenia sú v jedinom súbore `config.php` v koreni projektu.

## 19.1 Databáza

```php
'db' => [
    'host'    => 'localhost',
    'name'    => 'wms_helios',
    'user'    => 'wms',
    'pass'    => 'heslo',
    'charset' => 'utf8mb4',
],
```

## 19.2 Aplikácia

```php
'app' => [
    'name'            => 'HELIOS WMS',
    'debug'           => false,   // v prevádzke vždy false
    'rows_per_page'   => 50,
    'session_timeout' => 3600 * 8,
    'allow_register'  => true,
],
```

> `debug => true` vypisuje podrobnosti o chybách vrátane ciest k súborom.
> V prevádzke ho nechajte vypnutý; zapnite ho len na chvíľu pri hľadaní chyby.

## 19.3 Odosielanie pošty (SMTP)

```php
'smtp' => [
    'host'        => 'mail.poskytovatel.sk',
    'port'        => 587,              // 587 = STARTTLS, 465 = SSL
    'encryption'  => 'STARTTLS',       // 'STARTTLS' | 'ssl' | ''
    'username'    => 'postmaster@firma.sk',
    'password'    => 'heslo',
    'from_email'  => 'postmaster@firma.sk',
    'from_name'   => 'WMS',
    'timeout'     => 15,
    'verify_peer' => true,
],
```

Keď je `host` prázdny, použije sa funkcia `mail()` zo servera podľa sekcie
`mail` nižšie. SMTP je spoľahlivejšie – správy menej často končia
v nevyžiadanej pošte.

**Overenie nastavenia:**

```bash
php tools/test_mail.php vasa@adresa.sk
php tools/test_mail.php vasa@adresa.sk --debug   # vypíše komunikáciu
```

## 19.4 Obnova hesla

```php
'reset' => [
    'enabled'      => true,
    'ttl_minutes'  => 60,   // ako dlho platí odkaz z e-mailu
    'max_per_hour' => 5,    // koľko žiadostí z jednej IP za hodinu
],
```

## 19.5 Zálohovanie a audit

```php
'backup' => [
    'dir'       => __DIR__ . '/storage/backups',
    'keep'      => 14,
    'mysqldump' => 'mysqldump',
],
'audit' => [
    'keep_months'            => 24,
    'anonymize_after_months' => 6,
    'archive_dir'            => __DIR__ . '/storage/archives',
],
```

\newpage

# 20. Zabudnuté heslo

## 20.1 Ako to funguje

1. Používateľ klikne na *Zabudli ste heslo?* a zadá meno alebo e-mail.
2. Systém vytvorí jednorazový token a pošle odkaz na e-mail z karty používateľa.
3. Na odkaze si nastaví nové heslo (aspoň 8 znakov, písmeno aj číslica).
4. Token sa znehodnotí a ostatné nevyužité odkazy toho istého používateľa
   prestanú platiť.

## 20.2 Bezpečnostné zásady

| Zásada | Prečo |
|---|---|
| V databáze je len **odtlačok** tokenu | kto sa dostane k databáze, heslo neobnoví |
| Token platí **60 minút** a použije sa **raz** | ukradnutý e-mail má krátke okno |
| Odpoveď **neprezradí**, či účet existuje | inak by sa formulár dal zneužiť na zisťovanie adries |
| **5 žiadostí z IP za hodinu** | ochrana pred zahltením schránky |
| Zrušený účet odkaz nedostane | bývalý zamestnanec sa nevráti |

> Formulár odpovedá rovnako pre existujúci aj neexistujúci účet – vrátane
> rovnakého oneskorenia, aby sa existencia nedala odvodiť ani z rýchlosti
> odpovede.

## 20.3 Keď e-mail nepríde

1. Overte odosielanie: `php tools/test_mail.php vasa@adresa.sk --debug`
2. Skontrolujte, či má používateľ v systéme vyplnený e-mail.
3. Pozrite do priečinka s nevyžiadanou poštou.
4. Pozrite chybový log servera – dôvod zlyhania sa doň zapisuje.

Správca môže heslo vždy nastaviť priamo v *Správe používateľov*.

\newpage

# 21. Údržba a poistky

## 21.1 Zálohovanie

```bash
php tools/backup.php           # vytvorí zálohu
php tools/backup.php --list    # zoznam existujúcich
php tools/backup.php --check   # overí, že posledná nie je staršia než 36 h
```

Do cronu denne v noci:

```
30 2 * * * php /cesta/wms/tools/backup.php
```

Heslo sa odovzdáva cez premennú prostredia, takže sa neobjaví v zozname
procesov. Staršie zálohy sa automaticky mažú podľa `backup.keep`.

**Obnova** (prepíše celú databázu):

```bash
gunzip < storage/backups/wms_2026-10-06_0230.sql.gz | mysql -u root -p wms_helios
```

## 21.2 Kontrola integrity

*Správa → Kontrola integrity* alebo `php tools/check_integrity.php`.

Prepočíta stav zásob z histórie pohybov a porovná so skladovými kartami.
Overuje šesť vecí: zásoby vs. pohyby, súčty dokladov, záporné zásoby,
rezervácie, plnenie objednávok a osirené záznamy.

Kontrola **iba číta**. Tlačidlo *Opraviť opraviteľné* prepočíta stav
z pohybov (história je zdroj pravdy). Záporné zásoby a osirené záznamy
neopravuje – môžu mať legitímnu príčinu, ktorú treba najprv objasniť.

Vhodné do cronu týždenne: `0 3 * * 1`.

## 21.3 Archivácia auditu

Denník rastie donekonečna; pri desiatkach tisíc pohybov mesačne to za rok
znamená milióny riadkov.

```bash
php tools/archive_audit.php --dry-run    # ukáže, čoho sa to týka
php tools/archive_audit.php              # archivuje do CSV.gz a zmaže z DB
php tools/archive_audit.php --anonymize  # len zbaví staré záznamy IP
```

> **Poistka:** mazanie sa spustí len vtedy, keď počet zapísaných záznamov
> presne sedí s počtom nájdených. Ak zápis archívu zlyhá, v databáze
> zostane všetko.

## 21.4 Upozornenie na podlimitné zásoby

```bash
php tools/notify_lowstock.php --test     # suchý beh
php tools/notify_lowstock.php            # odošle e-mail
```

Do cronu napríklad každý pondelok ráno: `0 7 * * 1`.

## 21.5 Testovacia sada

```bash
php tools/selftest.php
```

Vytvorí dočasnú testovaciu spoločnosť, prebehne v nej 19 skupín scenárov
proti skutočnej databáze a po sebe upratá. Overuje veci, ktoré statická
analýza nevidí: či vážená cena vychádza, či sa výdaj nad stav odmietne,
či storno vráti presne to, čo odobralo.

> Testy pracujú výhradne vo vlastnej dočasnej spoločnosti. Napriek tomu
> ich púšťajte radšej na testovacej kópii databázy. Návratový kód 1 pri
> zlyhaní ich umožňuje zapojiť do nasadzovania.

## 21.6 Dymový test terminálu

```bash
php tools/smoke_scan.php
```

**Databázu nepotrebuje.** Urobí si dočasnú kópiu projektu, v ktorej
nahradí vrstvu databázy náhradou vracajúcou vymyslené riadky, a potom
vykreslí každú obrazovku terminálu a spustí každú jeho akciu – príjem,
výdaj, zmenu umiestnenia, kontrolu aj celú inventúru.

Odhalí to, čo kontrola zdrojového kódu nevidí: preklep v názve stĺpca,
chýbajúcu premennú, volanie neexistujúcej funkcie. Beží za pár sekúnd,
takže sa oplatí spustiť po každej úprave terminálu – ešte pred tým, než
sa systém nahrá na server.

\newpage

# 22. Riešenie problémov

## 22.1 Biela stránka alebo chyba 500

Najčastejšia príčina po nasadení novej verzie je **novší kód nad starou
databázou**. Aplikácia to rozpozná a zobrazí zoznam chýbajúcich migrácií.

```bash
php tools/check_db.php
```

Ak zoznam nepomôže, zapnite `'debug' => true` v `config.php` a pozrite
podrobný výpis. Plný záznam chyby sa vždy zapisuje do chybového logu servera
(`/var/log/apache2/error.log` alebo `/var/log/nginx/error.log`).

## 22.2 Chyba „headers already sent"

Znamená, že sa niečo vypísalo pred presmerovaním. Najčastejšie medzera
alebo prázdny riadok za `?>` na konci súboru.

## 22.3 Nesedí stav zásob

```bash
php tools/check_integrity.php
```

Nástroj prepočíta zásoby z histórie pohybov. Ak sa líšia, ukáže, kde.
Pred opravou spravte zálohu.

## 22.4 Terminál nevidí doklad

- je doklad v stave *Rozpracovaný* alebo *Potvrdený*? Zrealizovaný už nie je úloha
- patrí doklad **aktívnemu skladu**? Terminál ukazuje len doklady svojho skladu
- má skladník **prístup na ten sklad**? Overte v *Správe používateľov*
- nemá ho otvorený niekto iný? Skúste *Všetky rozprac.*

## 22.5 Nedá sa vydať tovar

Hláška *Zásoba je rezervovaná* znamená, že kusy patria inému potvrdenému
dokladu. Buď ten doklad zrealizujte, alebo ho vráťte do rozpracovania –
tým sa rezervácia uvoľní.

## 22.6 E-mail sa neodosiela

```bash
php tools/test_mail.php vasa@adresa.sk --debug
```

Výpis komunikácie so serverom ukáže, kde to zlyhalo. Najčastejšie príčiny:
nesprávny port k šifrovaniu (587 patrí k STARTTLS, 465 k ssl), menom býva
celá e-mailová adresa, alebo hosting blokuje odchádzajúci port.

\newpage

# ČASŤ IV½ — ROZŠÍRENÁ EVIDENCIA

Táto časť popisuje, čo pribudlo nad rámec základnej skladovej evidencie.
Všetko je voliteľné: kto to nepotrebuje, nemusí nastaviť nič a systém sa
správa ako predtým.

# 23. Meny a kurzy

Číselník mien si napĺňate sami – systém dopredu nevie, s čím firma
pracuje. Nájdete ho v **Číselníky → Meny**.

| Pole | Načo je |
|---|---|
| Kód | trojpísmenový kód (EUR, CZK, USD) |
| Názov a symbol | čo sa ukazuje na dokladoch |
| Desatinné miesta | na koľko miest sa zaokrúhľuje |
| Kurz za | koľko jednotiek je kurz (napr. 100 HUF) |
| Domáca mena | práve jedna; voči nej sa prepočítava všetko |

Kurzy sa zadávajú s platnosťou od dátumu. Doklad si pri uložení zapamätá
kurz platný k svojmu dátumu, takže neskoršia zmena kurzu staré doklady
neprepočíta – to je správne, účtovná hodnota sa spätne nemení.

Keď k dátumu dokladu kurz chýba, systém doklad neuloží a povie to.
Radšej zastaviť, než ticho počítať s jednotkou.

# 24. Merné jednotky a prepočet

Karta má jednu **evidenčnú** jednotku – v nej sa drží zásoba. Okrem nej
môže mať ľubovoľne veľa ďalších, ktoré sa na ňu prepočítavajú:
**Číselníky → Merné jednotky**.

Príklad: karta sa eviduje v kusoch, ale nakupuje sa po kartónoch po 24 ks
a predáva po paletách po 1 200 ks. Zadáte dva prevody a na doklade si
vyberiete, v čom práve zadávate; systém si prepočet urobí sám a do skladu
uloží kusy.

Každý prevod môže mať **vlastný čiarový kód**. Keď sa načíta, terminál
vie, že ide o kartón, nie o kus – nemusí sa nič prepínať ručne.

Pre každú kartu sa dá povedať, ktorá jednotka je predvolená pri nákupe
a ktorá pri predaji. Nákup býva po baleniach, predaj po kusoch.

# 25. Cenové úrovne a cenotvorba

Cenová úroveň je pravidlo, ako sa z jednej ceny odvodí iná:
**Číselníky → Cenové úrovne**.

| Druh | Čo robí |
|---|---|
| Pevná cena | cena sa zadá na karte ručne |
| Zľava z predajnej | percento dole z predajnej ceny |
| Prirážka k nákupnej | percento hore z nákupnej ceny |
| Marža | cena sa dopočíta na požadovanú maržu |

Partnerovi sa priradí úroveň a jeho objednávky ju dostanú automaticky.
Nad tým sa dá nastaviť **množstevná zľava** – od určitého počtu kusov
nižšia cena – a **termínovaná akcia** s platnosťou od–do.

Poradie je dané: najprv sa hľadá akcia, potom množstevná cena, potom
úroveň partnera, nakoniec predajná cena z karty. Prvé, čo sa nájde,
platí – takže akcia prebije všetko ostatné.

# 26. Odberateľské objednávky

**Nákup a predaj → Objednávky odberateľov.** Opak objednávky
u dodávateľa: tovar si pýta zákazník.

Objednávka prejde týmito stavmi:

| Stav | Čo to znamená pre sklad |
|---|---|
| Rozpracovaná | sklad sa jej zatiaľ netýka |
| Potvrdená | tovar je **odložený bokom** – nikto iný ho nevydá |
| Čiastočne vybavená | časť už odišla, zvyšok zostáva odložený |
| Vybavená | odišlo všetko, rezervácie sú uvoľnené |
| Zrušená | odložený tovar sa vrátil medzi voľný |

Potvrdenie odloží, čo je na sklade. Keď niečo chýba, objednávka sa
potvrdí aj tak a chýbajúce množstvo sa vypíše – zákazník si objednal
a sklad má vidieť, že mu dlhuje. Keď tovar neskôr pribudne, tlačidlo
**Doodložiť tovar** rezerváciu doplní.

**Vytvoriť výdajku** založí výdajku na to, čo je naozaj na sklade.
Výdajka, ktorú by sklad nevedel zrealizovať, by nikomu nepomohla.
Po jej zrealizovaní sa objednávke doplní, koľko odišlo, a zvyšok si
odloží znova.

# 27. Vlnové vychystávanie

Keď má sklad vybaviť dvadsať výdajok, nemá zmysel prejsť ho dvadsaťkrát.
**Nákup a predaj → Vlnové vychystávanie** zlúči viac výdajok do jednej
obchôdzky.

Poradie krokov si vyberiete:

| Poradie | Kedy sa hodí |
|---|---|
| Podľa lokácií | najkratšia cesta skladom – väčšinou najrýchlejšie |
| Podľa výdajok | jedna za druhou; keď sa balí rovno do krabíc |
| Podľa tovaru | rovnaký tovar naraz; keď sa triedi až na konci |

Riadkom, ktoré nemajú určenú lokáciu, systém navrhne tú, kde je tovaru
najviac – označí ich žiarovkou, nech je vidieť, že to je návrh.

Obchôdzka sa dá **vytlačiť** (A4, veľké písmo, políčko na odškrtnutie),
takže sa dá pracovať aj bez terminálu.

Vlna sama nič neodpisuje. Zásobu odpíše až realizácia jednotlivých
výdajok – vlna je len poradie, v akom sa chodí.

# 28. FIFO a ocenenie zásob

V **Správa systému → Spoločnosti** sa nastavuje, ako sa oceňuje výdaj:

- **Vážený priemer** – pri každom príjme sa prepočíta priemerná cena
  a výdaj ide v nej.
- **FIFO** – vydáva sa v cenách jednotlivých príjmov od najstaršieho.

Vrstvy príjmov systém vedie **vždy**, aj pri váženom priemere. Vďaka tomu
sa dá FIFO zapnúť kedykoľvek bez dopočítavania histórie. Prepnutie platí
od najbližšieho výdaja; už zaúčtované doklady sa spätne neprepočítavajú.

Presun medzi lokáciami jedného skladu vrstvy nehýbe – tovar sklad
neopustil. Prevodka do iného skladu vrstvu prenesie aj s jej cenou.

# 29. Súvisiace náklady

Doprava, clo, balné a poistenie patria do ceny tovaru, nie do réžie. Bez
nich je sklad ocenený nižšie, než koľko tovar stál, a každá marža
vychádza optimisticky.

Na **nerealizovanej príjemke** je panel *Súvisiace náklady*. Náklad sa
rozpustí medzi riadky jedným zo štyroch kľúčov:

| Kľúč | Na čo sedí |
|---|---|
| podľa hodnoty | clo, poistenie |
| podľa počtu kusov | balné |
| podľa hmotnosti | doprava ťažkého tovaru |
| podľa objemu | doprava objemného tovaru |

Keď kľúč nedáva zmysel (doprava podľa hmotnosti, ale karty hmotnosť
nemajú), rozdelí sa rovným dielom – lepšie než nerozdeliť nič.

Po realizácii príjemky sa náklad pripočíta k obstarávacej cene a prejaví
sa v priemere aj vo vrstvách FIFO. K realizovanej príjemke sa náklad
doplniť nedá: to už je zásah do zaúčtovaného ocenenia a patrí do
opravného dokladu.

# 30. Prílohy a komentáre

Na detaile dokladu, karty, partnera, objednávky aj inventúry je panel
s **prílohami** a **komentármi**.

Prilepiť sa dá dodací list, atest, faktúra od dopravcu, fotka poškodenia.
Najviac 10 MB, povolené sú PDF, obrázky, Office, CSV, XML a ZIP. Súbory
sa ukladajú do `storage/attachments` pod náhodným menom – pôvodný názov
sa do priečinka nikdy nedostane.

Komentár je odkaz pre kolegu. Dôležitý sa dá **pripnúť navrch**.

# 31. Kapacita lokácií

Lokácia má tri limity: počet kusov, hmotnosť a objem. Nula znamená „bez
limitu". Čo sa stane po prekročení, sa nastavuje pri každej lokácii
zvlášť:

| Režim | Správanie |
|---|---|
| nestrážiť | systém príjem nad limit prepustí bez slova |
| upozorniť | doklad prejde, ale systém to povie |
| neprijať | doklad sa nad limit nezrealizuje |

Prísnosť je zámerne na lokácii, nie globálna. Paletové miesto treba
strážiť tvrdo, policu s drobným spojovacím materiálom nemá zmysel
strážiť vôbec.

Prehľad **Naplnenosť lokácií** ukazuje, kde už nie je kam ukladať.
Naplnenosť je najvyššia z troch pomerov – lokácia môže byť na 20 % podľa
kusov a pritom na 100 % podľa hmotnosti.

# 32. Cyklická inventúra

Inventúra sa dá obmedziť na časť skladu, takže sa počíta priebežne
namiesto raz ročne celý sklad naraz:

- **jedna zóna** alebo **jeden regál**
- **jedna skupina kariet**
- **trieda ABC** – A sú karty, ktoré tvoria prvých 80 % hodnoty výdaja
  za posledný rok; tie sa oplatí počítať najčastejšie, lebo chyba
  v nich bolí najviac

Trieda ABC sa počíta načerstvo pri generovaní položiek, nie z uloženého
stĺpca, ktorý by postupne prestal sedieť.

# 33. Palety a SSCC

**Sklad → Palety a SSCC.** SSCC je 18-miestne číslo, ktorým sa paleta
označí na celej ceste – dopravca aj odberateľ ju podľa neho načítajú.

Paleta tu je zoznam tovaru, nie skladová zásoba: zásobu drží sklad,
paleta len hovorí, čo je naskladané spolu a kam to ide. Etiketa sa tlačí
na A5 s kódom 128 cez celú šírku.

SSCC aj **EAN-13** sa generujú z GS1 prefixu firmy (nastavuje sa
v Spoločnosti). Bez prefixu systém použije náhradný – dobrý na vnútorné
použitie, nie na výmenu s obchodnými partnermi.

# 34. Export do účtovníctva

**Prehľady → Export do účtovníctva.** Vyberie sa obdobie a typy dokladov,
systém ukáže, čo do výberu spadá, a až potom sa súbor stiahne.

| Formát | Komu |
|---|---|
| ISDOC 6.0.1 | Pohoda, Money, Helios, Abra |
| XML | účtovníkovi, ktorý si píše prevod na mieru |
| CSV | do Excelu – stredníky a desatinné čiarky |

Exportujú sa len **zrealizované** doklady. Export doklady neoznačí ani
nezamkne – ten istý mesiac sa dá stiahnuť znova, keď účtovník vypýta
opravu. Čo sa už meniť nemá, zavrite uzávierkou obdobia.

\newpage

# 35. Pracovný sklad

V pätičke vpravo od mena je **pracovný sklad**. Dvojklik naň otvorí okno
s tabuľkou skladov; jeden klik riadok označí, dvojklik ho rovno potvrdí,
šípky posúvajú a Enter potvrdí. Odkiaľkoľvek sa okno otvorí aj klávesmi
**Ctrl+Shift+S**.

Zvolený sklad platí pre **celý systém** – stav zásob, doklady, pohyby,
objednávky aj vlny sa ním zúžia. Voľba sa zapamätá na server, takže
platí aj po odhlásení a na inom počítači.

Voľba **všetky sklady** je plnohodnotná, nie prázdny stav – vedúci
potrebuje vidieť naprieč skladmi. Kto má prístup len k jednému skladu,
dostane ho nastavený sám a okno sa ho nepýta.

Výber skladu nad tabuľkou (tam, kde je) pracovný sklad dočasne prebije –
hodí sa, keď treba len nazrieť inam bez prepínania celého systému.

# 36. Filtrovanie v tabuľkách

Pod hlavičkou každej tabuľky sú dva riadky: **ako porovnávať** a **čo
hľadať**.

Ľavý riadok je tlačidlo s ikonou. Po ťuknutí sa rozbalí ponuka spôsobov
porovnania; ikona na tlačidle ukazuje, ktorý je zvolený, a tlačidlo
zmodrie, keď je nastavený iný než predvolený.

| Ikona | Spôsob | Nájde |
|---|---|---|
| lupa | **obsahuje** (predvolené) | text kdekoľvek v hodnote |
| ›› | začína na | začiatok hodnoty |
| ‹‹ | končí na | koniec hodnoty |
| = | sa rovná | presnú zhodu |
| ≠ | nerovná sa | všetko ostatné |
| > ≥ < ≤ | porovnania | čísla, množstvá, ceny aj dátumy |
| ⊘ | je prázdne | nevyplnené políčka |
| ✓ | nie je prázdne | vyplnené políčka |

Pri stĺpcoch s pevným zoznamom hodnôt (typ dokladu, stav) je namiesto
políčka rovno výber – nedá sa tam preklepnúť.

**Filtrovanie beží na serveri.** Je to dôležitejšie, než to znie: keď
filter pracuje len s načítanou stranou, hľadaná položka z tretej strany
sa na prvej nenájde a systém tvrdí, že neexistuje. To je horšie než
žiadny filter, lebo to vyzerá ako odpoveď. Tu sa prehľadáva celá
tabuľka a vráti sa správna strana správneho výsledku.

Po dopísaní sa zoznam obnoví sám asi po pol sekunde. **Enter** obnoví
hneď, **Esc** políčko vyprázdni. Ťuknutie na názov stĺpca triedi,
druhé ťuknutie obráti poradie.

Krátke číselníky (kategórie, merné jednotky, meny) sa načítavajú celé
naraz, takže im filter v prehliadači stačí – vyzerajú a ovládajú sa
rovnako.

# 37. Výbery s vyhľadávaním

Dlhé výbery – partner, tovar, sklad, lokácia, používateľ – sa po
ťuknutí rozbalia s políčkom na hľadanie. Píše sa bez ohľadu na
diakritiku a veľké písmená: *vrut* nájde aj *Vŕtaný*. Šípky posúvajú,
Enter vyberie, Esc zatvorí.

Krátke výbery zostávajú obyčajné – vyhľadávanie v piatich položkách by
len zavadzalo.

# 38. Úpravy v okne

Nový záznam aj oprava krátkych formulárov (skladová karta, partner,
číselník, lokácia) sa otvoria v **okne nad zoznamom**. Človek tak
nestratí miesto, kde bol, a po uložení vidí zmenu rovno v tabuľke.

Okno zavrie **Esc**, krížik alebo kliknutie vedľa neho.

Keď uloženie neprejde – chýba povinné políčko, kód už existuje – okno
**zostane otvorené** a hláška je navrchu. Nič sa nestratí a netreba
nič písať znova.

Doklady a objednávky sa naďalej otvárajú na celú stránku: majú položky,
prepočty a viac krokov, na ktoré je okno primalé.

Technicky ide o tú istú stránku, len bez hlavičky, stromu a pätičky.
Beží teda rovnaký kód aj rovnaká kontrola vstupov. Keby skript zlyhal,
odkaz sa otvorí po starom ako celá stránka – nič sa nestratí.

# 39. Čo si systém pamätá

Nastavenie, ktoré si človek spraví, sa ukladá **na server**, nie do
prehliadača:

- ktoré stĺpce sú zobrazené a v akom poradí,
- podľa čoho sa triedi a zoskupuje,
- uložené zostavy (aj tie zdieľané s kolegami),
- naposledy zvolený pracovný sklad.

Dôvody sú tri: prejde to s používateľom na iný počítač, je to v zálohe
databázy a správca to vidí, keď niekto hlási, že „mu zmizli stĺpce".
Keď server práve nie je dostupný, nastavenie zostane aspoň v prehliadači
a pošle sa, keď sa spojenie vráti.

# 40. Blokovaná zásoba (karanténa)

Tovar je fyzicky na sklade, ale vydať sa nesmie: čaká na reklamáciu, je
poškodený, po záruke alebo ho pozastavila kvalita.

Bez systému sa to rieši presunom na „odkladaciu" lokáciu. Nikde potom
nie je napísané, prečo tovar odložili, kto to rozhodol a dokedy to
platí – a výdaju z tej lokácie nič nebráni.

Blokovanie je oddelené od umiestnenia: tovar zostáva tam, kde je, len sa
z neho nedá brať.

**Sklad → Blokovaná zásoba**, tlačidlo *Zablokovať zásobu*. Vyberie sa
riadok zásoby, množstvo, dôvod (karanténa, poškodené, pozastavené
kvalitou, po dobe použiteľnosti, stiahnutie z trhu) a popis. Popis je
povinný – bez neho po týždni nikto nevie, prečo tovar leží.

Čo blokovanie znamená v praxi:

- voľná zásoba = množstvo − rezervované − **blokované**, takže sa
  prejaví všade, kde sa pozerá na to, čo je k dispozícii,
- výdaj aj presun na inú lokáciu systém zastaví s vysvetlením,
- vychystávanie blokované kusy vôbec nenavrhne.

Z blokovania sa vychádza dvoma cestami:

| Tlačidlo | Čo sa stane |
|---|---|
| Uvoľniť | tovar sa vráti medzi voľnú zásobu |
| Odpísať výdajkou | pripraví sa výdajka a zásoba sa podrží, aby ju medzitým nikto nevydal |

Záznamy sa nemažú. Aj po uvoľnení zostáva v zozname (filtrom stavu) to,
čo bolo kedy zablokované, kto to urobil a ako to skončilo.

# 41. Riadené zakladanie

Pri príjme systém navrhne, kam tovar uložiť. Poradie návrhov:

1. **predvolená lokácia karty** – ak ju niekto nastavil, je to
   rozhodnutie skladu a má prednosť,
2. **kde tovar už leží** – aby nebol na piatich miestach; vychystávanie
   je potom kratšie a inventúra jednoduchšia,
3. **prázdne miesto v jeho zóne** – tovar zostane pri svojom sortimente,
4. **čokoľvek, kam sa zmestí**.

Z návrhov vypadne všetko, kam sa množstvo nezmestí podľa kapacity.

Návrh sa dá vždy prebiť. Systém nerozhoduje za obsluhu – paleta je
rozbitá, cesta zatarasená, tovar ide hneď von.

- **V kancelárii:** na rozpracovanej príjemke tlačidlo *Doplniť
  lokácie*. Riadky, ktoré lokáciu už majú, zostanú nedotknuté.
- **V termináli:** pri výbere lokácie sú navrchu zelené návrhy s
  dôvodom; pod nimi zostáva celý zoznam regálov.

Predvolená lokácia karty sa zadáva na karte tovaru.

# 42. Reklamácie a vratky

Reklamácia nie je doklad – je to prípad, ktorý trvá. Tovar príde, leží,
niekto ho posúdi a až potom sa rozhodne, čo s ním.

**Sklad → Reklamácie a vratky.** Postup, ktorým obrazovka vedie:

1. **Založiť** – odberateľ alebo dodávateľ, čo sa vytýka, číslo
   u partnera.
2. **Položky** – čo presne sa reklamuje a aká je závada.
3. **Prevziať tovar** – systém pripraví *vratku od odberateľa* (VO).
   Doplní sa lokácia a vratka sa zrealizuje.
4. **Zablokovať do posúdenia** – reklamovaný tovar sa dostane do
   karantény, aby ho nikto omylom nevydal. Toto je najdôležitejší krok:
   bez neho sa poškodený tovar skôr či neskôr vydá ďalšiemu zákazníkovi
   a reklamácia sa vráti druhý raz.
5. **Vybaviť** – podľa výsledku sa s tovarom naozaj niečo stane:

| Vybavenie | Čo systém urobí |
|---|---|
| Vrátené do zásoby | uvoľní blokovanie |
| Odpísané | pripraví výdajku na odpis |
| Poslané dodávateľovi | založí *vratku dodávateľovi* (VD) |
| Vrátené odberateľovi | uvoľní tovar, aby sa dal vydať |
| Dobropis, oprava, výmena | so zásobou nehýbe |

Reklamáciu so zrealizovanými dokladmi nemožno zrušiť – najprv treba
doklady stornovať, inak by zásoba nesúhlasila.

V termináli sa vratky preberajú v **Príjem → Vratky od odberateľov**,
tým istým postupom ako bežný príjem.

# 43. Sériové čísla

Karta tovaru má prepínač *Sledovať sériové čísla*. Keď je zapnutý,
každý kus má v systéme vlastný záznam a vie sa, kde je a komu odišiel.

Na doklade sa pri takej karte objaví tlačidlo s počtom (napr. **0/3**).
Otvorí okno, do ktorého sa čísla naskenujú jedno za druhým alebo nalepia
z e-mailu dodávateľa – oddeľovačom môže byť medzera, nový riadok,
čiarka, bodkočiarka aj tabulátor.

Čo systém vynucuje:

- **Doklad sa bez čísel nezrealizuje.** Počet čísel musí sedieť
  s množstvom na riadku.
- **Ten istý kus sa nedá vydať dvakrát.** Číslo, ktoré už odišlo alebo
  je na inom sklade, systém nepustí.
- **Neznáme číslo prejde s upozornením.** Sledovanie sa zapína kedykoľvek
  a na sklade vtedy už tovar leží – odmietnuť výdaj by znamenalo, že
  sklad stojí, kým niekto nedoplní evidenciu spätne.

**Sklad → Sériové čísla** odpovedá na otázku „kde je kus s týmto
číslom": kedy prišiel, na ktorej lokácii je, komu a kedy odišiel a na
ktorých dokladoch sa objavil. Pri reklamácii a záruke je to prvá vec,
ktorú treba vedieť.

Storno dokladu vráti kus presne tam, kde bol. Nič sa nemaže – história
kusa zostáva čitateľná.

# 44. Montáž sád

Sada je karta, ktorá sa skladá z iných kariet – darčekové balenie,
zostava náradia, stroj s príslušenstvom.

Zloženie sa zadáva na **karte tovaru** v časti *Zloženie sady*: ktoré
karty a koľko z nich ide na jednu sadu. Karta nemôže obsahovať samu
seba ani viesť do kruhu.

**Sklad → Montáž sád** potom montuje a rozoberá:

- **Zmontovať** – výdajka na komponenty + príjemka na sadu,
- **Rozobrať** – výdajka na sadu + príjemka na komponenty.

**Cena sa nezadáva.** Sada sa prijme presne za to, čo komponenty pri
výdaji stáli, takže montážou nevznikne ani nezmizne hodnota. Pri
rozobraní sa cena sady rozdelí medzi komponenty podľa ich podielu na
hodnote zostavy.

Keď príjem neprejde, výdaj sa automaticky stornuje – na sklade nikdy
nezostane polovičný stav.

V zložení je pri každom komponente vidieť, koľko je ho voľného a na
koľko sád to stačí. Hore je číslo, koľko sád sa dá z aktuálnej zásoby
zmontovať.

# 45. Balenie a expedícia

Výdajka hovorí, čo odišlo zo skladu. Nehovorí, čím to odišlo, v koľkých
balíkoch, koľko to vážilo a pod akým číslom to má odberateľ sledovať.
To je zásielka – a je to iná vec než doklad:

- jedna zásielka môže niesť viac výdajok (ten istý odberateľ, jeden
  odvoz),
- jedna výdajka sa môže rozpadnúť do viacerých zásielok,
- zásielka žije aj po realizácii dokladu – číslo od prepravcu príde
  niekedy až na druhý deň.

**Sklad → Expedícia.** Postup:

1. **Nová zásielka** – odberateľ, sklad, prepravca, dátum odvozu.
2. **Pridať výdajky** – ponúkajú sa potvrdené a realizované výdajky toho
   istého odberateľa a skladu, ktoré v žiadnej zásielke ešte nie sú.
3. **Baliaci list** – papier do krabice, zoskupený po kartách zo
   všetkých výdajok zásielky. Balič skladá krabice, nie doklady. Ceny na
   ňom nie sú.
4. **Zabalené** – počet balíkov a skutočná hmotnosť. Hmotnosť
   z kariet je len návrh; obal a výplň sa na kartách neevidujú.
5. **Odoslať** – zapíše sa číslo od prepravcu. Zásielka s nezrealizovanou
   výdajkou neodíde: inak by tovar odišiel a v systéme by stále bol na
   sklade.

Číslo od prepravcu nie je povinné a dá sa doplniť aj po odoslaní.

**Prepravcovia** (Sklad → Expedícia → Prepravcovia) majú vzor adresy na
sledovanie s `{t}` namiesto čísla zásielky. Systém doplní číslo a odkaz
v zozname funguje. Nového prepravcu tak pridáte bez zásahu do kódu.

**Podklad pre prepravcu** vypíše zabalené zásielky do CSV – adresa,
počet balíkov, hmotnosť, referencia. Súbor sa nahrá do portálu
prepravcu. Je to zámerne takto a nie napojenie na jedno konkrétne
rozhranie: každý prepravca má vlastný formát a pri jeho zmene by sa
napojenie zahodilo.

# 46. Chyby aplikácie

Chyby končili v logu PHP na serveri. Vedel o nich len ten, kto má
prístup na server – teda nikto z tých, kto so systémom pracuje.

**Správa systému → Chyby aplikácie** ich zbiera do databázy. Rovnaká
chyba na rovnakom mieste je jeden riadok s počítadlom; inak by jedna
chyba v cykle zoznam zavalila a to podstatné by sa v ňom stratilo.

Pri každej je vidieť, kedy sa stala prvý a posledný raz, koľkokrát, na
ktorej obrazovke, komu a výpis zásobníka.

*Vyriešené* nie je zmazanie: keď sa chyba stane znova, záznam sa sám
vráti medzi otvorené. Vďaka tomu sa dá odlíšiť „opravili sme to" od
„už sa to nestalo, lebo to nikto nepoužíva".

Tlačidlo *Skúška zapisovania* zapíše skúšobný záznam – prázdny zoznam
sa tak dá odlíšiť od rozbitého zapisovania.

Na úvodnej obrazovke je upozornenie pre toho, kto chyby rieši.
Upozornenie e-mailom posiela `tools/notify_errors.php` z cronu; adresa
je v `config.php` → `mail` → `admin_to`.

# 47. Nákupné ceny majú vlastné právo

V sklade je bežné, že obsluha vidí stavy, doklady aj predajné ceny, ale
nákupné ceny a ocenenie zásob nie – to je informácia pre vedenie.

Právo **price.purchase** rozhoduje, či sa zobrazia:

- obstarávacia cena a hodnota zásob (stav skladu, karta tovaru,
  úvodná obrazovka),
- nákupná cena na karte tovaru a ceny dodávateľov,
- prehľady, ktoré sú celé o ocenení (Ocenenie zásob, ABC analýza, Obrat
  podľa partnerov).

Bez práva sa namiesto čísla zobrazí `•••`. Nula sa zámerne nevypisuje –
vyzerala by ako „tovar nič nestál".

Platí to aj pre **exporty do CSV**: čo je na obrazovke zakryté, neodíde
ani v súbore. Uloženie karty bez tohto práva nákupnú cenu neprepíše.

Role, ktoré nákupné ceny videli pred zavedením práva, ich vidia aj
naďalej – nové právo nikomu nič nezoberie.

\newpage

# ČASŤ V — PRÍLOHY

# Príloha A — Prehľad práv

| Právo | Umožňuje |
|---|---|
| `dashboard.view` | prístup na nástenku a sprievodcu |
| `product.view` / `product.edit` | tovar – čítanie / úpravy |
| `partner.view` / `partner.edit` | partneri |
| `warehouse.view` / `warehouse.edit` | sklady a lokácie |
| `doc.in.view` / `doc.in.edit` | príjemky |
| `doc.out.view` / `doc.out.edit` | výdajky |
| `doc.transfer.view` / `doc.transfer.edit` | prevodky a presun lokácií |
| `doc.post` | realizácia dokladu do zásob |
| `doc.cancel` | storno zrealizovaného dokladu |
| `stock.view` | zásoby a pohyby |
| `inventory.view` / `inventory.edit` | inventúry |
| `order.view` / `order.edit` | objednávky |
| `report.view` | prehľady a export |
| `admin.users` | správa používateľov |
| `admin.roles` | roly a práva |
| `admin.company` | nastavenia spoločnosti, uzávierka, integrita |
| `admin.series` | číselné rady |
| `admin.audit` | auditný denník |
| `admin.errors` | chyby aplikácie |
| `stock.block` | blokovanie zásoby (karanténa) a vyradenie sériového kusa |
| `price.purchase` | nákupné a obstarávacie ceny (bez neho sa zakryjú) |
| `claim.view` / `claim.edit` | reklamácie a vratky |
| `serial.view` | evidencia sériových čísel |
| `kit.edit` | montáž a rozobranie sád |
| `shipment.view` / `shipment.edit` | expedícia, zásielky a prepravcovia |

Používateľ s príznakom `is_superadmin` obchádza všetky kontroly – držte ho
len na jednom technickom účte.

\newpage

# Príloha B — Nástroje príkazového riadka

| Nástroj | Čo robí |
|---|---|
| `php tools/check_db.php` | je databáza aktualizovaná na úroveň kódu? |
| `php tools/backup.php` | záloha databázy (`--list`, `--check`) |
| `php tools/check_integrity.php` | zásoby vs. história pohybov (`--fix`) |
| `php tools/selftest.php` | 36 skupín scenárov proti skutočnej databáze |
| `php tools/test_mail.php adresa` | overenie odosielania pošty (`--debug`) |
| `php tools/notify_lowstock.php` | upozornenie na podlimitné zásoby (`--test`) |
| `php tools/archive_audit.php` | archivácia auditu (`--dry-run`, `--anonymize`) |
| `python3 tools/check_schema.py` | SQL dotazy vs. schéma databázy |
| `python3 tools/check_app.py` | konzistencia aplikácie, PHP lint, CSRF |
| `php tools/smoke_scan.php` | vykreslí každú obrazovku terminálu bez databázy |
| `php tools/smoke_app.php` | vykreslí každú kancelársku obrazovku bez databázy |
| `php tools/concurrency_test.php` | zámky pri súbežnom prístupe – spustí naraz viac procesov |
| `php tools/restore.php --verify` | overí, že záloha je celá a čitateľná (nič nemení) |
| `php tools/restore.php --test` | obnoví zálohu do dočasnej databázy a porovná ju s ostrou |
| `php tools/restore.php --into <db>` | obnoví zálohu do inej databázy; `--force` prepíše ostrú |
| `php tools/fix_schema.php` | porovná databázu so schémou (`--apply` doplní stĺpce) |
| `php tools/notify_errors.php` | e-mail o nových chybách aplikácie |
| `php tools/archive.php --report` | koľko starých pohybov by sa archivovalo (`--run` archivuje) |
| `python3 tools/build_docs.py` | zostaví túto príručku do HTML a PDF |

## Táto príručka

Zdrojom je `docs/prirucka.md`. Keď do nej doplníte vlastné postupy, spustite:

```bash
python3 tools/build_docs.py
```

Skript vytvorí `docs/prirucka.html` (na čítanie aj na tlač klávesmi Ctrl+P)
a `docs/prirucka.pdf` s obsahom a číslovaním strán. Prevod používa `pandoc`
a `xelatex`, ak sú na serveri; keď nie sú, HTML vznikne aj bez nich a vytlačiť
sa dá priamo z prehliadača.

## Migrácie

| Súbor | Prináša |
|---|---|
| `migrate_001_picking.sql` | naskenované množstvá v termináli |
| `migrate_002_target_location.sql` | cieľová lokácia pri prevodkách |
| `migrate_003_operations.sql` | blokovanie účtu, uzávierka, balenia, expirácie |
| `migrate_004_offline.sql` | idempotencia skenov pri výpadku |
| `migrate_005_orders.sql` | objednávky u dodávateľa |
| `migrate_006_purchasing.sql` | dodávatelia, cenníky, viac čiarových kódov |
| `migrate_007_warehouse_access.sql` | prístup na konkrétne sklady |
| `migrate_008_operations2.sql` | slepá inventúra, verzia práv, blokovanie IP |
| `migrate_009_relocation.sql` | presun medzi lokáciami |
| `migrate_010_password_reset.sql` | obnova zabudnutého hesla |
| `migrate_011_erp.sql` | meny, merné jednotky, cenotvorba, odberateľské objednávky, vlny, súvisiace náklady |
| `migrate_012_context.sql` | pracovný sklad a uložené nastavenia tabuliek |
| `migrate_013_order_status.sql` | stav „potvrdená" pre odberateľskú objednávku |
| `migrate_014_blocking.sql` | blokovaná zásoba (karanténa) a riadené zakladanie |
| `migrate_015_errors.sql` | evidencia chýb aplikácie |
| `migrate_016_claims.sql` | reklamácie a vratky, typy dokladov VO a VD |
| `migrate_017_serials.sql` | sériové čísla naprieč systémom |
| `migrate_018_kits.sql` | montáž a rozobranie sád |
| `migrate_019_shipments.sql` | balenie, expedícia a prepravcovia |
| `migrate_020_view_access.sql` | komu je uložená zostava prístupná |

\newpage

# Príloha C — Hlavné tabuľky databázy

| Tabuľka | Obsah |
|---|---|
| `companies` | spoločnosti, uzávierka obdobia |
| `users`, `roles`, `permissions` | používatelia a práva |
| `user_companies` | väzba používateľ – spoločnosť – rola |
| `user_warehouses` | obmedzenie na konkrétne sklady |
| `warehouses`, `locations` | sklady a regály |
| `products`, `product_barcodes` | tovar a jeho čiarové kódy |
| `supplier_prices` | cenníky dodávateľov s históriou |
| `partners`, `units`, `product_categories` | číselníky |
| `document_series`, `documents`, `document_items` | doklady |
| `stock_items` | stav zásob (sklad × lokácia × tovar × šarža) |
| `stock_movements` | história všetkých pohybov |
| `orders`, `order_items` | objednávky u dodávateľa |
| `inventories`, `inventory_items` | inventúry |
| `audit_log` | auditný denník |
| `password_resets` | jednorazové odkazy na obnovu hesla |
| `login_attempts` | pokusy o prihlásenie (ochrana podľa IP) |
| `scan_tokens` | idempotencia skenov z terminálu |

\newpage

# Príloha D — Pojmy

**FEFO** (First Expired, First Out) – výdaj najskôr tej šarže, ktorej skôr
končí trvanlivosť.

**FIFO** (First In, First Out) – výdaj najskôr toho, čo prišlo skôr.
Používa sa, keď tovar nemá expiráciu.

**Lokácia** – konkrétny regál, polica alebo paleta v rámci skladu.

**Rezervácia** – kusy pridelené potvrdenému dokladu. Fyzicky na sklade sú,
ale nikto iný ich nesmie vydať.

**Slepá inventúra** – počítanie, pri ktorom obsluha nevidí systémový stav.

**Storno** – protipohyb, ktorý zruší účinok zrealizovaného dokladu.
Pôvodný doklad zostáva v histórii.

**Šarža** – výrobná dávka tovaru, zvyčajne s vlastnou expiráciou.

**Vážený priemer** – metóda oceňovania, pri ktorej sa cena prepočítava
pri každom príjme podľa pomeru množstiev.

**Zrealizovaný doklad** – doklad, ktorý už zmenil stav skladu.

**Blokovaná zásoba** – tovar fyzicky na sklade, ktorý sa nesmie vydať:
karanténa, poškodené, pozastavené kvalitou. Nie je to to isté ako
rezervované – rezervované drží doklad alebo objednávka.

**Riadené zakladanie** – návrh systému, kam pri príjme tovar uložiť.
Je to návrh, nie povinnosť.

**Reklamácia** – prípad, ktorý trvá, nie doklad. Drží pohromade vratky,
blokovanie a odpis, ktoré k nej vznikli.

**Vratka** – doklad, ktorým sa tovar vracia: VO od odberateľa k nám,
VD od nás dodávateľovi.

**Sada** – karta, ktorá sa skladá z iných kariet. Montuje sa výdajkou na
komponenty a príjemkou na sadu.

**Zásielka** – čím a v koľkých balíkoch tovar odišiel. Nesie číslo od
prepravcu a môže obsahovať viac výdajok.

**Baliaci list** – papier do krabice s obsahom zásielky. Ceny na ňom
nie sú.

**ZPL** – textový jazyk termotlačiarní etikiet (Zebra a podobné).
Etiketa sa pošle na tlačiareň ako súbor, nie cez prehliadač.

\newpage

# Rýchly prehľad

## Denná prevádzka

| Chcem… | Kde |
|---|---|
| prijať tovar | *Doklady → Nová príjemka*, potom terminál *1-Príjem* |
| vydať tovar | *Doklady → Nová výdajka*, potom terminál *2-Výdaj* |
| presunúť v sklade | terminál *3-Zmena umiestnenia* |
| zistiť, koľko tovaru je | terminál *5-Kontrola → 1-Kontrola čiarového kódu* |
| zistiť, kde všade tovar leží | terminál *5-Kontrola → 2-Kontrola umiestnenia* |
| vidieť obsah regálu | terminál *5-Kontrola → 3-Kontrola tovaru na umiestnení* |
| nájsť, čo mám rozrobené | terminál *5-Kontrola → 4-Rozpracované doklady* |
| objednať u dodávateľa | *Objednávky → Nová → Návrh z podlimitných* |
| spočítať sklad | *Sklad → Inventúra → Nová* (slepá), potom terminál *6-Inventúra* |

## Správcovské úkony

| Chcem… | Príkaz alebo cesta |
|---|---|
| zálohovať | `php tools/backup.php` |
| overiť zásoby | `php tools/check_integrity.php` |
| overiť poštu | `php tools/test_mail.php adresa@firma.sk` |
| po aktualizácii | `php tools/check_db.php` + migrácie |
| pridať človeka | *Správa → Používatelia* |
| obmedziť na sklad | *Správa → Používatelia → ikona domčeka* |
| uzavrieť mesiac | *Správa → Spoločnosť → Uzávierka* |
